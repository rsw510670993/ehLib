import json
import httpx
from asyncio import sleep, to_thread
from math import ceil
from pathlib import Path
from urllib.parse import urljoin, urlencode, unquote

from bs4 import BeautifulSoup

from ehlib.config import Config
from ehlib.core.session_manager import SessionManager
from ehlib.models.schemas import Gallery, Tag
from ehlib.sites.base import SiteBase
from ehlib.translate.tag_translator import TagTranslator
from ehlib.utils.helpers import extract_tag_match_keys_from_href, parse_exhentai_url, thumb_db_path
from ehlib.utils.image_compression import ImageCompressor
from ehlib.utils.logger import get_logger

logger = get_logger(__name__)

_translator = TagTranslator()
_translator_loaded = False

EXHENTAI_BASE = "https://exhentai.org"
EHENTAI_BASE = "https://e-hentai.org"


def parse_watched_tags(html: str) -> list[dict]:
    """解析 https://exhentai.org/mytags 里的用户标签标记（Watched / Hidden）。

    返回：[{"ns": "artist", "key": "yaminabe", "watched": True, "hidden": False, "raw": "artist:yaminabe"}]
    只返回打了 Watched 或 Hidden 标记的标签；结构变了解析不到时返回空列表（不抛错）。
    """
    try:
        soup = BeautifulSoup(html or "", "html.parser")
    except Exception:
        return []
    out: list[dict] = []
    for block in soup.select('div[id^="usertag_"]'):
        tid = str(block.get("id") or "").replace("usertag_", "").strip()
        if not tid.isdigit() or tid == "0":
            continue  # usertag_0 是「新增标签」模板块
        raw = ""
        preview = block.select_one("div[id^='tagpreview_']")
        if preview is not None:
            raw = str(preview.get("title") or preview.get_text(strip=True) or "").strip()
        if not raw:
            link = block.select_one("a[href*='/tag/']")
            if link is not None:
                href = str(link.get("href") or "")
                marker = "/tag/"
                if marker in href:
                    raw = unquote(href.split(marker, 1)[1]).replace("+", " ").strip()
        if ":" not in raw:
            continue
        ns, key = raw.split(":", 1)
        ns = ns.strip().lower()
        key = key.strip()
        if not ns or not key:
            continue
        watch_el = block.select_one("input[id='tagwatch_%s']" % tid)
        hide_el = block.select_one("input[id='taghide_%s']" % tid)
        is_watched = bool(watch_el is not None and watch_el.has_attr("checked"))
        is_hidden = bool(hide_el is not None and hide_el.has_attr("checked"))
        if not (is_watched or is_hidden):
            continue
        out.append({
            "ns": ns,
            "key": key,
            "watched": is_watched,
            "hidden": is_hidden,
            "raw": raw,
        })
    return out


class ExhentaiSite(SiteBase):
    name = "exhentai"
    PAGE_SIZE = 25

    def __init__(self, config: Config, session: SessionManager):
        super().__init__(config, session)
        self.current_page: int = 1
        self.next_cursor: str = ""
        self.has_next: bool = False
        self.total_results: int = 0
        self.total_pages: int = 0
        self._image_compressor = ImageCompressor(
            enabled=bool(config.download.get("convert_to_avif", True)),
            quality=config.download.get("avif_quality", 65),
            speed=config.download.get("avif_speed", 5),
            min_savings_percent=config.download.get("avif_min_savings_percent", 5),
        )

    def parse_gallery_id_from_url(self, url: str) -> str:
        result = parse_exhentai_url(url)
        if result:
            return f"{result[0]}/{result[1]}"
        raise ValueError(f"Cannot parse exhentai gallery ID from URL: {url}")

    def _parse_gid_token(self, combined_id: str) -> tuple[str, str]:
        parts = combined_id.split("/")
        if len(parts) == 2:
            return parts[0], parts[1]
        raise ValueError(f"Invalid combined_id format: {combined_id}")

    async def fetch_gallery(self, gallery_id: str) -> Gallery:
        gid, token = self._parse_gid_token(gallery_id)
        url = f"{EXHENTAI_BASE}/g/{gid}/{token}/"
        response = await self._session.fetch(self.name, url)
        if self._session.is_cloudflare_blocked(response):
            raise RuntimeError("Cloudflare blocked the request. Try browser mode or update cookies.")
        if response.status_code == 404:
            raise ValueError(f"Gallery {gallery_id} not found on exhentai")
        response.raise_for_status()
        gallery = self._parse_html(response.text, gallery_id)
        gallery.request_stats = {
            "gallery_page_requests": 1,
            "cover_requests": 0,
            "image_page_requests": 0,
            "image_file_requests": 0,
        }

        total_pages = gallery.total_pages
        if total_pages > len(gallery.page_urls):
            extra_urls = await self._collect_additional_page_urls(gid, token, total_pages, gallery.page_urls)
            gallery.page_urls.extend(extra_urls)
            gallery.page_urls = gallery.page_urls[:total_pages]
            gallery.request_stats["gallery_page_requests"] += self._gallery_page_count(total_pages) - 1
        return gallery

    async def fetch_metadata_and_thumb(self, source_id: str, thumbs_dir: str, cover_url: str = "", download_thumb: bool = True) -> tuple[str, str, str, str, str, str, str, str, str, str]:
        gid, token = self._parse_gid_token(source_id)
        url = f"{EXHENTAI_BASE}/g/{gid}/{token}/"
        response = await self._session.fetch(self.name, url)
        if self._session.is_cloudflare_blocked(response):
            raise RuntimeError("Cloudflare blocked")
        if response.status_code == 404:
            return ("",) * 10
        response.raise_for_status()
        gallery = self._parse_html(response.text, source_id)
        artist = gallery.artist or ""
        uploaded_at = gallery.uploaded_at or ""
        category = gallery.category or ""
        language = (gallery.language or "").lower()
        title_jp = gallery.title_jp or ""
        group_name = gallery.group_name or ""
        tags_json = json.dumps([t.to_dict() for t in gallery.tags], ensure_ascii=False) if gallery.tags else ""
        tags_cn_json = ""
        if tags_json:
            global _translator_loaded
            if not _translator_loaded:
                _translator_loaded = _translator.load()
            tags_cn_json = _translator.translate_tags(tags_json) if _translator_loaded else ""
        thumb_path = ""
        if gallery.cover_url:
            cover_url = gallery.cover_url
        if download_thumb:
            thumb_path = await self.fetch_thumb_only(source_id, thumbs_dir, cover_url)
        return artist, thumb_path, uploaded_at, category, cover_url, language, title_jp, group_name, tags_json, tags_cn_json

    async def fetch_thumb_only(self, source_id: str, thumbs_dir: str, cover_url: str) -> str:
        """只下载封面并保存为缩略图，返回库内路径；任何失败返回空串且不抛异常。"""
        if not cover_url:
            return ""
        try:
            safe = source_id.replace("/", "_").replace("\\", "_")
            ext = cover_url.rsplit(".", 1)[-1].split("?")[0] if "." in cover_url else "jpg"
            dest = Path(thumbs_dir) / f"{safe}.{ext}"
            client = await self._session.get_client(self.name)
            resp = await client.get(cover_url)
            resp.raise_for_status()
            saved_path = await to_thread(self._image_compressor.save_page_bytes, resp.content, dest)
            return thumb_db_path(saved_path)
        except Exception as e:
            print(f"    Thumb download failed for {source_id}: {e}")
            return ""

    async def verify_gallery(self, source_id: str, thumbs_dir: str, old_cover_url: str = "", old_thumb_path: str = "") -> dict:
        """校对单个画廊：获取最新数据并下载封面，返回新旧数据对比"""
        gid, token = self._parse_gid_token(source_id)
        url = f"{EXHENTAI_BASE}/g/{gid}/{token}/"
        client = await self._session.get_client(self.name)
        response = await client.get(url)
        if self._session.is_cloudflare_blocked(response):
            raise RuntimeError("Cloudflare blocked")
        if response.status_code == 404:
            return {"error": "not_found"}
        response.raise_for_status()
        gallery = self._parse_html(response.text, source_id)

        tags_json = json.dumps([t.to_dict() for t in gallery.tags], ensure_ascii=False) if gallery.tags else ""
        tags_cn_json = ""
        if tags_json:
            global _translator_loaded
            if not _translator_loaded:
                _translator_loaded = _translator.load()
            tags_cn_json = _translator.translate_tags(tags_json) if _translator_loaded else ""

        new = {
            "title": gallery.title or "",
            "title_jp": gallery.title_jp or "",
            "artist": gallery.artist or "",
            "group_name": gallery.group_name or "",
            "language": (gallery.language or "").lower(),
            "category": gallery.category or "",
            "total_pages": gallery.total_pages,
            "tags_json": tags_json,
            "tags_cn_json": tags_cn_json,
            "uploaded_at": gallery.uploaded_at or "",
        }

        thumb_path = ""
        cover_url = gallery.cover_url or ""
        if cover_url:
            safe = source_id.replace("/", "_").replace("\\", "_")
            ext = cover_url.rsplit(".", 1)[-1].split("?")[0] if "." in cover_url else "jpg"
            dest = Path(thumbs_dir) / f"{safe}.{ext}"
            current_thumb = Path(old_thumb_path) if old_thumb_path else None
            if cover_url == old_cover_url and current_thumb and current_thumb.is_file():
                thumb_path = thumb_db_path(current_thumb)
            elif cover_url == old_cover_url and dest.is_file():
                thumb_path = thumb_db_path(dest)
            else:
                client = await self._session.get_client(self.name)
                resp = await client.get(cover_url)
                resp.raise_for_status()
                saved_path = await to_thread(self._image_compressor.save_page_bytes, resp.content, dest)
                thumb_path = thumb_db_path(saved_path)

        new["cover_url"] = cover_url
        new["thumb_path"] = thumb_path
        return new

    async def search(self, query: str, page: int = 1, next_cursor: str = "", 
                     categories: list[int] | None = None,
                     prev_cursor: str = "", range_val: int | None = None) -> list[Gallery]:
        params = {"f_search": query, "f_sft": "on", "f_sfu": "on", "f_sfl": "on"}
        if categories is not None:
            if categories:
                params["f_cats"] = str(self._calc_categories_mask(categories))
            else:
                params["f_cats"] = "0"
        if next_cursor:
            params["next"] = next_cursor
        if prev_cursor:
            params["prev"] = prev_cursor
        if range_val is not None:
            params["range"] = str(range_val)
        self.current_page = page if (next_cursor or prev_cursor or range_val is not None) else 1
        url = f"{EXHENTAI_BASE}/"
        response = await self._session.fetch(self.name, url, params=params)
        if self._session.is_cloudflare_blocked(response):
            raise RuntimeError("Cloudflare blocked search request. Try updating cookies.")
        if response.status_code == 404:
            return []
        response.raise_for_status()
        return self._parse_search_results(response.text)

    async def crawl_all_pages(
        self, query: str, page_size: int = 25,
        categories: list[int] | None = None,
        resume_cursor: str = "",
        resume_page: int = 1,
        on_page: callable = None,
        on_wait: callable = None,
    ) -> list[dict]:
        """爬取所有搜索结果页，返回简化后的 dict 列表。
        resume_cursor: 从哪个 next_cursor 开始续传
        resume_page: 当前恢复的页码（仅用于回调）
        on_page: 每爬完一页的回调，接收 (page, items, next_cursor)。返回 False 则停止翻页
        """
        import time as time_module
        all_items: list[dict] = []
        page = resume_page
        next_cursor = resume_cursor
        has_next = True
        consecutive_empty = 0
        pages_in_batch = 0
        total_requests = 0
        start_time = time_module.time()
        page_times = []

        while has_next:
            params = {"f_search": query, "f_sname": "on", "s": "2", "f_sft": "on", "f_sfu": "on", "f_sfl": "on"}
            if categories is not None:
                params["f_cats"] = str(self._calc_categories_mask(categories))
            if next_cursor:
                params["next"] = next_cursor

            url = f"{EXHENTAI_BASE}/"
            t0 = time_module.time()
            response = await self._session.fetch(self.name, url, params=params)
            total_requests += 1
            if self._session.is_cloudflare_blocked(response):
                logger.warning("Cloudflare blocked on page %d, waiting 60s...", page)
                await sleep(60)
                response = await self._session.fetch(self.name, url, params=params)
                total_requests += 1
                if self._session.is_cloudflare_blocked(response):
                    raise RuntimeError("Cloudflare still blocking after retry")
            if response.status_code == 404:
                break
            response.raise_for_status()
            t1 = time_module.time()

            soup = BeautifulSoup(response.text, "html.parser")
            self._parse_next_cursor(soup)
            self._parse_total_results(soup)
            if page == 1:
                logger.info("ExHentai reports: %d total results, %d pages", self.total_results, self.total_pages)
            page_items = self._parse_search_results_flat(soup)
            page_times.append((page, len(page_items), t1 - t0, total_requests))

            if not page_items:
                consecutive_empty += 1
                if consecutive_empty >= 3:
                    break
            else:
                consecutive_empty = 0
                all_items.extend(page_items)

            if on_page:
                result = await on_page(page, page_items, self.next_cursor)
                if result is False:
                    break

            if self.has_next and self.next_cursor:
                next_cursor = self.next_cursor
                page += 1
                pages_in_batch += 1
                if pages_in_batch % 2 == 0:
                    import random
                    delay = random.randint(180, 300)
                    next_run = time_module.strftime("%H:%M:%S", time_module.localtime(time_module.time() + delay))
                    logger.info("Batch complete (%d pages), next at %s, waiting %ds...", pages_in_batch, next_run, delay)
                    if on_wait:
                        await on_wait(next_run, delay)
                    await sleep(delay)
            else:
                has_next = False

        elapsed = time_module.time() - start_time
        elapsed_str = f"{int(elapsed//60)}m{int(elapsed%60)}s"
        avg_freq = total_requests / elapsed if elapsed > 0 else 0
        logger.info("=" * 50)
        logger.info("Crawl finished: %d pages, %d items, %d requests", len(page_times), len(all_items), total_requests)
        logger.info("Total time: %s, avg frequency: %.2f req/min", elapsed_str, avg_freq * 60)
        for pt in page_times:
            logger.info("  Page %d: %d items, %.1fs, request #%d", pt[0], pt[1], pt[2], pt[3])
        logger.info("=" * 50)

        return all_items

    def _parse_search_results_flat(self, soup: BeautifulSoup) -> list[dict]:
        """解析搜索结果页，返回简化 dict 列表（不含 Gallery 对象构造）"""
        import re
        items: list[dict] = []
        table = soup.select_one("table.itg.gltm") or soup.select_one("table.itg.gld") or soup.select_one("table.itg")
        if table:
            for row in table.select("tr"):
                link = row.select_one("td a[href*='/g/']") or row.select_one("a[href*='/g/']")
                if not link:
                    continue
                href = link.get("href", "")
                parsed = parse_exhentai_url(href)
                if not parsed:
                    continue
                gid, token = parsed
                title_elem = row.select_one(".glink, .gl3m")
                title = title_elem.get_text(strip=True) if title_elem else ""
                cat_elem = row.select_one(".glcat")
                category = cat_elem.get_text(strip=True) if cat_elem else ""
                total_pages = 0
                uploaded_at = ""
                gl2m = row.select_one(".gl2m") or row.select_one(".gl4c")
                if gl2m:
                    text = gl2m.get_text(" ", strip=True)
                    m = re.search(r"(\d+)\s+pages?", text, re.IGNORECASE)
                    if m:
                        total_pages = int(m.group(1))
                    date_m = re.search(r"(\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2})", text)
                    if date_m:
                        uploaded_at = date_m.group(1)
                # cover thumbnail
                thumb = ""
                img = row.select_one(".glthumb img")
                if img:
                    src = img.get("data-src", "") or img.get("src", "")
                    if src and not src.startswith("data:"):
                        thumb = src
                items.append({
                    "source": "exhentai",
                    "source_id": f"{gid}/{token}",
                    "title": title,
                    "category": category,
                    "total_pages": total_pages,
                    "uploaded_at": uploaded_at,
                    "thumbnail": thumb,
                })
        if not items:
            container = soup.select_one("div.itg")
            if container:
                for item in container.find_all("div", class_=re.compile(r"^gl1"), recursive=False):
                    link = item.select_one("a[href*='/g/']")
                    if not link:
                        continue
                    href = link.get("href", "")
                    parsed = parse_exhentai_url(href)
                    if not parsed:
                        continue
                    gid, token = parsed
                    title_elem = item.select_one(".glink")
                    title = title_elem.get_text(strip=True) if title_elem else ""
                    cat_elem = item.select_one(".glcat, .gl3")
                    category = cat_elem.get_text(strip=True) if cat_elem else ""
                    total_pages = 0
                    uploaded_at = ""
                    gl5t = item.select_one(".gl5t")
                    if gl5t:
                        text = gl5t.get_text(" ", strip=True)
                        m = re.search(r"(\d+)\s+pages?", text, re.IGNORECASE)
                        if m:
                            total_pages = int(m.group(1))
                        posted_div = gl5t.select_one("div[id^='posted_']")
                        if posted_div:
                            uploaded_at = posted_div.get_text(strip=True)
                    thumb = ""
                    img = item.select_one(".glthumb img, .gl5t img")
                    if img:
                        src = img.get("data-src", "") or img.get("src", "")
                        if src and not src.startswith("data:"):
                            thumb = src
                    items.append({
                        "source": "exhentai",
                        "source_id": f"{gid}/{token}",
                        "title": title,
                        "category": category,
                        "total_pages": total_pages,
                        "uploaded_at": uploaded_at,
                        "thumbnail": thumb,
                    })
        return items

    def _parse_next_cursor(self, soup: BeautifulSoup) -> None:
        import re
        self.next_cursor = ""
        self.has_next = False
        self.prev_cursor = ""
        for a in soup.select("a"):
            href = a.get("href", "")
            m = re.search(r"[?&]next=(\d+)", href)
            if m:
                self.next_cursor = m.group(1)
                self.has_next = True
            m = re.search(r"[?&]prev=(\d+)", href)
            if m:
                self.prev_cursor = m.group(1)

    def _parse_total_results(self, soup: BeautifulSoup) -> None:
        import re
        el = soup.select_one(".searchtext")
        if el:
            m = re.search(r"Found\s+(?:about\s+)?([\d,]+)\s+result", el.get_text())
            if m:
                self.total_results = int(m.group(1).replace(",", ""))
        if self.total_results > 0:
            self.total_pages = (self.total_results + self.PAGE_SIZE - 1) // self.PAGE_SIZE

    def _parse_search_results(self, html: str) -> list[Gallery]:
        import re
        soup = BeautifulSoup(html, "html.parser")
        results: list[Gallery] = []

        self._parse_next_cursor(soup)
        self._parse_total_results(soup)

        table = soup.select_one("table.itg.gltm")
        if table:
            for row in table.select("tr"):
                link = row.select_one("td a[href*='/g/']")
                if not link:
                    continue
                href = link.get("href", "")
                parsed = parse_exhentai_url(href)
                if not parsed:
                    continue
                gid, token = parsed
                combined_id = f"{gid}/{token}"

                title_elem = row.select_one(".glink, .gl3m")
                title = title_elem.get_text(strip=True) if title_elem else ""

                cat_elem = row.select_one(".glcat")
                category = cat_elem.get_text(strip=True) if cat_elem else ""

                total_pages_gallery = 0
                uploaded_at = ""
                gl2m = row.select_one(".gl2m")
                if gl2m:
                    text = gl2m.get_text(" ", strip=True)
                    m = re.search(r"(\d+)\s+pages?", text, re.IGNORECASE)
                    if m:
                        total_pages_gallery = int(m.group(1))
                    date_m = re.search(r"(\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2})", text)
                    if date_m:
                        uploaded_at = date_m.group(1)

                results.append(Gallery(
                    source="exhentai",
                    source_id=combined_id,
                    title=title,
                    category=category,
                    total_pages=total_pages_gallery,
                    uploaded_at=uploaded_at,
                ))
            return results

        if not results:
            container = soup.select_one("table.itg.gld") or soup.select_one("table.itg")
            if container:
                for row in container.select("tr"):
                    link = row.select_one("a[href*='/g/']")
                    if not link:
                        continue
                    href = link.get("href", "")
                    parsed = parse_exhentai_url(href)
                    if not parsed:
                        continue
                    gid, token = parsed
                    combined_id = f"{gid}/{token}"

                    title_elem = row.select_one(".glink")
                    title = title_elem.get_text(strip=True) if title_elem else ""

                    cat_elem = row.select_one(".glcat")
                    category = cat_elem.get_text(strip=True) if cat_elem else ""

                    total_pages_gallery = 0
                    uploaded_at = ""
                    for cell in row.select("td"):
                        cls = " ".join(cell.get("class", []))
                        text = cell.get_text(" ", strip=True)
                        if "gl4c" in cls:
                            m = re.search(r"(\d+)\s+pages?", text, re.IGNORECASE)
                            if m:
                                total_pages_gallery = int(m.group(1))
                        elif "gl7c" in cls:
                            uploaded_at = text

                    results.append(Gallery(
                        source="exhentai",
                        source_id=combined_id,
                        title=title,
                        category=category,
                        total_pages=total_pages_gallery,
                        uploaded_at=uploaded_at,
                    ))

        if not results:
            container = soup.select_one("div.itg")
            if container:
                for item in container.find_all("div", class_=re.compile(r"^gl1"), recursive=False):
                    link = item.select_one("a[href*='/g/']")
                    if not link:
                        continue
                    href = link.get("href", "")
                    parsed = parse_exhentai_url(href)
                    if not parsed:
                        continue
                    gid, token = parsed
                    combined_id = f"{gid}/{token}"

                    title_elem = item.select_one(".glink")
                    title = title_elem.get_text(strip=True) if title_elem else ""

                    cat_elem = item.select_one(".glcat, .gl3")
                    category = cat_elem.get_text(strip=True) if cat_elem else ""

                    total_pages_gallery = 0
                    uploaded_at = ""
                    gl5t = item.select_one(".gl5t")
                    if gl5t:
                        text = gl5t.get_text(" ", strip=True)
                        m = re.search(r"(\d+)\s+pages?", text, re.IGNORECASE)
                        if m:
                            total_pages_gallery = int(m.group(1))
                        posted_div = gl5t.select_one("div[id^='posted_']")
                        if posted_div:
                            uploaded_at = posted_div.get_text(strip=True)

                    results.append(Gallery(
                        source="exhentai",
                        source_id=combined_id,
                        title=title,
                        category=category,
                        total_pages=total_pages_gallery,
                        uploaded_at=uploaded_at,
                    ))
        return results

    def _parse_html(self, html: str, combined_id: str) -> Gallery:
        soup = BeautifulSoup(html, "html.parser")

        title = ""
        title_jp = ""
        title_elem = soup.select_one("#gn")
        if title_elem:
            title = title_elem.get_text(strip=True)
        title_jp_elem = soup.select_one("#gj")
        if title_jp_elem:
            title_jp = title_jp_elem.get_text(strip=True)

        def _split_display_aliases(name: str) -> list[str]:
            if not name:
                return []
            out = []
            for part in str(name).split('|'):
                p = part.strip()
                if p:
                    out.append(p)
            return out

        artist = ""
        group_name = ""
        language = ""
        language_candidates = []
        category = ""
        tags: list[Tag] = []

        tag_rows = soup.select("#taglist tr")
        if not tag_rows:
            taglist = soup.select_one("#taglist")
            if taglist:
                tag_rows = taglist.find_all(["tr", "div", "li", "section"], class_=True) or taglist.find_all("tr")
        for row in tag_rows:
            td = row.select_one("td.tc") or row.select_one("td:first-child")
            if not td:
                continue
            tag_type = td.get_text(strip=True).rstrip(":").lower().replace(" ", "_")

            found_links = False
            for tag_div in row.select("div"):
                tag_link = tag_div.select_one("a")
                if not tag_link:
                    continue
                found_links = True
                tag_name = tag_link.get_text(strip=True)
                if not tag_name:
                    continue
                href = tag_link.get("href", "")
                match_keys: list[str] = []
                for k in extract_tag_match_keys_from_href(href):
                    if k and k not in match_keys:
                        match_keys.append(k)
                for k in _split_display_aliases(tag_name):
                    if k and k not in match_keys:
                        match_keys.append(k)
                if tag_name and tag_name not in match_keys:
                    match_keys.append(tag_name)
                tags.append(Tag(type=tag_type, name=tag_name, match_keys=match_keys))

                if tag_type == "artist":
                    artist = tag_name
                elif tag_type == "group":
                    group_name = tag_name
                elif tag_type == "language":
                    language_candidates.append(tag_name)

            if not found_links:
                for tag_link in row.select("a"):
                    tag_name = tag_link.get_text(strip=True)
                    if not tag_name or tag_name == tag_type.rstrip(":"):
                        continue
                    href = tag_link.get("href", "")
                    match_keys: list[str] = []
                    for k in extract_tag_match_keys_from_href(href):
                        if k and k not in match_keys:
                            match_keys.append(k)
                    for k in _split_display_aliases(tag_name):
                        if k and k not in match_keys:
                            match_keys.append(k)
                    if tag_name and tag_name not in match_keys:
                        match_keys.append(tag_name)
                    tags.append(Tag(type=tag_type, name=tag_name, match_keys=match_keys))

                    if tag_type == "artist":
                        artist = tag_name
                    elif tag_type == "group":
                        group_name = tag_name
                    elif tag_type == "language":
                        language_candidates.append(tag_name)

        # ultimate fallback: scan all links by URL pattern
        if not tags:
            TAG_URL_PATTERNS = {
                "artist": "/artist/", "group": "/group/", "language": "/language/",
                "parody": "/parody/", "character": "/character/",
                "female": "/female/", "male": "/male/", "misc": "/misc/",
                "other": "/other/", "cosplayer": "/cosplayer/",
            }
            seen = set()
            for a in soup.select("a[href]"):
                href = a.get("href", "")
                for tag_type, pattern in TAG_URL_PATTERNS.items():
                    if pattern in href:
                        tag_name = a.get_text(strip=True)
                        key = (tag_type, tag_name)
                        if tag_name and key not in seen:
                            seen.add(key)
                            match_keys: list[str] = []
                            for k in extract_tag_match_keys_from_href(href):
                                if k and k not in match_keys:
                                    match_keys.append(k)
                            for k in _split_display_aliases(tag_name):
                                if k and k not in match_keys:
                                    match_keys.append(k)
                            if tag_name and tag_name not in match_keys:
                                match_keys.append(tag_name)
                            tags.append(Tag(type=tag_type, name=tag_name, match_keys=match_keys))
                            if tag_type == "artist" and not artist:
                                artist = tag_name
                            elif tag_type == "group" and not group_name:
                                group_name = tag_name
                            elif tag_type == "language":
                                language_candidates.append(tag_name)
                        break

        # prefer 真实语言 over「处理方式」类标记。
        # translated = 被翻译；rewrite = 改写/重制版 —— 两者都不是语言，
        # 混进 language 会让 lang_filter 拿错值（实例：lang=rewrite，实际是 thai）
        if language_candidates:
            _NON_LANG = ("translated", "rewrite")
            specific = [l for l in language_candidates if l.lower() not in _NON_LANG]
            language = (specific[0] if specific else language_candidates[0]).lower()

        category_elem = soup.select_one("#gdc")
        if category_elem:
            cat_text = category_elem.get_text(strip=True)
            category = cat_text.strip()
            if category:
                tags.append(Tag(type="category", name=category))

        total_pages = self._extract_total_pages(soup)
        page_urls = self._extract_gallery_page_urls(soup)

        cover_url = ""
        # prefer actual page thumbnails over #gd1 (which may be a preview strip)
        cover_img = soup.select_one("#gdt .gdtl img") or soup.select_one("#gd1 img")
        if cover_img:
            cover_url = cover_img.get("data-src", "") or cover_img.get("src", "")
        if not cover_url or cover_url.startswith("data:"):
            # fallback: extract from CSS background (new ExHentai layout)
            cover_el = soup.select_one("#gd1 div[style*=background]")
            if cover_el:
                import re
                m = re.search(r'url\(([^)]+)\)', cover_el.get("style", ""))
                if m:
                    cover_url = m.group(1)
            if not cover_url or cover_url.startswith("data:"):
                cover_el = soup.select_one("#gdt a[style*=background]") or soup.select_one("#gdt a div[style*=background]")
                if cover_el:
                    import re
                    m = re.search(r'url\(([^)]+)\)', cover_el.get("style", ""))
                    if m:
                        cover_url = m.group(1)

        uploaded_at = ""
        posted_label = soup.select_one("#gdd td.gdt1")
        if posted_label:
            for row in soup.select("#gdd tr"):
                cells = row.select("td")
                if len(cells) >= 2 and cells[0].get_text(strip=True) == "Posted:":
                    uploaded_at = cells[1].get_text(" ", strip=True)
                    break

        if not language:
            for row in soup.select("#gdd tr"):
                cells = row.select("td")
                if len(cells) >= 2 and cells[0].get_text(strip=True) == "Language:":
                    language = cells[1].get_text(" ", strip=True).lower()
                    break

        gallery = Gallery(
            source=self.name,
            source_id=combined_id,
            title=title or title_jp,
            title_jp=title_jp,
            artist=artist,
            group_name=group_name,
            language=language,
            category=category,
            total_pages=total_pages or len(page_urls),
            cover_url=cover_url,
            thumbnail_url=cover_url,
            uploaded_at=uploaded_at,
            tags=tags,
            page_urls=page_urls,
        )
        return gallery

    async def resolve_display_image_url(self, image_page_url: str) -> str:
        response = await self._session.fetch(self.name, image_page_url)
        if self._session.is_cloudflare_blocked(response):
            raise RuntimeError("Cloudflare blocked while resolving exhentai image page.")
        response.raise_for_status()
        soup = BeautifulSoup(response.text, "html.parser")
        image = soup.select_one("#img")
        if not image:
            raise RuntimeError(f"Cannot find display image on page: {image_page_url}")
        image_url = image.get("src", "").strip()
        if not image_url:
            raise RuntimeError(f"Display image URL missing on page: {image_page_url}")
        return image_url

    @staticmethod
    def _calc_categories_mask(category_ids: list[int]) -> int:
        CAT_BITS = {1, 2, 4, 8, 16, 32, 64, 128, 256, 512}
        include_bits = 0
        for cid in category_ids:
            if cid in CAT_BITS:
                include_bits |= cid
        return 1023 ^ include_bits

    @staticmethod
    def _extract_total_pages(soup: BeautifulSoup) -> int:
        for row in soup.select("#gdd tr"):
            cells = row.select("td")
            if len(cells) < 2:
                continue
            label = cells[0].get_text(strip=True)
            value = cells[1].get_text(" ", strip=True)
            if label == "Length:":
                first = value.split(" ", 1)[0]
                if first.isdigit():
                    return int(first)
        return 0

    @staticmethod
    def _extract_gallery_page_urls(soup: BeautifulSoup) -> list[str]:
        urls: list[str] = []
        for anchor in soup.select("#gdt a[href]"):
            href = anchor.get("href", "").strip()
            if "/s/" not in href:
                continue
            urls.append(urljoin(EXHENTAI_BASE, href))
        return urls

    @staticmethod
    def _gallery_page_count(total_pages: int) -> int:
        if total_pages <= 0:
            return 1
        return max(1, ceil(total_pages / 40))

    async def _collect_additional_page_urls(
        self,
        gid: str,
        token: str,
        total_pages: int,
        existing_urls: list[str],
    ) -> list[str]:
        collected = list(existing_urls)
        seen = set(existing_urls)
        gallery_pages = self._gallery_page_count(total_pages)
        for page in range(1, gallery_pages):
            url = f"{EXHENTAI_BASE}/g/{gid}/{token}/?p={page}"
            response = await self._session.fetch(self.name, url)
            if self._session.is_cloudflare_blocked(response):
                raise RuntimeError("Cloudflare blocked while fetching exhentai gallery pages.")
            response.raise_for_status()
            soup = BeautifulSoup(response.text, "html.parser")
            page_urls = self._extract_gallery_page_urls(soup)
            if not page_urls:
                break
            for page_url in page_urls:
                if page_url not in seen:
                    collected.append(page_url)
                    seen.add(page_url)
            if len(collected) >= total_pages:
                break
        return collected[len(existing_urls):]

    async def fetch_favorites_page(
        self,
        favcat: int,
        page: int = 0,
        next_cursor: str = "",
    ) -> tuple[list[dict], str, int]:
        """抓取收藏夹一页。返回 (items, next_cursor, total_in_favcat)。

        exhentai 收藏夹分页用的是游标 `next=<gid>`，传 `page=N` 会被服务端忽略、
        每次回同一页 50 条——所以翻页必须把上一页给出的 next 游标带回来；
        next_cursor 为空字符串表示已经到底。
        total_in_favcat 取自顶部收藏夹 tab 上的计数（拿不到时 -1），
        用来识别「收藏夹比 50 条多、但只抓到第一页」这种漏抓。
        """
        import re
        params: dict[str, str] = {}
        if favcat is not None and 0 <= favcat <= 9:
            params["favcat"] = str(favcat)
        cursor = str(next_cursor or "").strip()
        if cursor:
            params["next"] = cursor
        elif page and page > 0:
            # 兼容旧调用：page 对 exhentai 无效，但保留以免调用方写完才发现
            params["page"] = str(page)
        url = f"{EXHENTAI_BASE}/favorites.php"
        resp = await self._session.fetch(self.name, url, params=params)
        if self._session.is_cloudflare_blocked(resp):
            raise RuntimeError("Cloudflare blocked favorites page. Refresh cookies or try browser mode.")
        if resp.status_code == 404:
            return [], "", -1
        resp.raise_for_status()
        soup = BeautifulSoup(resp.text, "html.parser")
        items = self._parse_favorites_page(soup)

        next_out = ""
        if items:
            html = resp.text or ""
            m = re.search(r"favorites\.php\?[^\"'\s>]*next=(\d+)", html)
            if m:
                next_out = m.group(1)

        total = -1
        try:
            for fp in soup.select("div.fp, div.fps"):
                onclick = str(fp.get("onclick") or "")
                mm = re.search(r"favcat=(\d+)", onclick)
                if not mm or int(mm.group(1)) != int(favcat or 0):
                    continue
                # div.fp 的文本形如「177Favorites 7」—— 后面的数字是槽位号，不是数量。
                # 旧实现 re.sub 去掉所有非数字 → 拼成 "1777"（10 倍），进度条与计划页数全错。
                # 只取开头那段连续数字。
                text = fp.get_text(strip=True)
                mt = re.match(r"\s*(\d+)", text)
                if mt:
                    total = int(mt.group(1))
                break
        except Exception:
            total = -1
        return items, next_out, total

    async def fetch_watched_tags(self) -> list[dict]:
        """抓 https://exhentai.org/mytags，返回打了 Watched/Hidden 标记的用户标签。

        关注（Watched）的 artist 标签是自动爬取对象的第二个来源：
        收藏夹里没有这个作者的作品时，靠 watch 也能把它纳入定期刷新。
        """
        url = f"{EXHENTAI_BASE}/mytags"
        resp = await self._session.fetch(self.name, url)
        if self._session.is_cloudflare_blocked(resp):
            raise RuntimeError("Cloudflare blocked the mytags page. Refresh cookies or try browser mode.")
        if resp.status_code == 404:
            return []
        resp.raise_for_status()
        return parse_watched_tags(resp.text)

    def _parse_favorites_page(self, soup: BeautifulSoup) -> list[dict]:
        """解析 favorites.php 单页结构，只提取列表层能拿到的字段。
        作者解析放到详情页 _extract_artists_from_gallery_html 里做。
        """
        import re
        items: list[dict] = []
        # 先试紧凑视图（div.itg > div.gl1...），再回退到 table 布局
        container = soup.select_one("div.itg")
        if container:
            for item in container.find_all("div", class_=re.compile(r"^gl1"), recursive=False):
                link = item.select_one("a[href*='/g/']")
                if not link:
                    continue
                parsed = parse_exhentai_url(link.get("href", ""))
                if not parsed:
                    continue
                gid, token = parsed
                title_elem = item.select_one(".glink")
                title = title_elem.get_text(strip=True) if title_elem else ""
                title_jp = ""
                title_a = item.select_one("a[href*='/g/']")
                if title_a:
                    maybe_jp = title_a.get("title", "").strip()
                    if maybe_jp and maybe_jp != title:
                        title_jp = maybe_jp
                cat_elem = item.select_one(".glcat, .gl3")
                category = cat_elem.get_text(strip=True) if cat_elem else ""
                added_at = ""
                note = ""
                gl5t = item.select_one(".gl5t")
                if gl5t:
                    posted_div = gl5t.select_one("div[id^='posted_']")
                    if posted_div:
                        added_at = posted_div.get_text(strip=True)
                    note_el = gl5t.select_one("div[id^='note_']") or gl5t.select_one(".glnote, .gl5t span[title]")
                    if note_el:
                        note = note_el.get("title", note_el.get_text(strip=True)).strip()
                thumb = ""
                img = item.select_one(".glthumb img, .gl5t img")
                if img:
                    src = img.get("data-src", "") or img.get("src", "")
                    if src and not src.startswith("data:"):
                        thumb = src
                items.append({
                    "source": "exhentai",
                    "source_id": f"{gid}/{token}",
                    "title": title,
                    "title_jp": title_jp,
                    "category": category,
                    "added_at": added_at,
                    "note": note,
                    "thumbnail_url": thumb,
                })
            if items:
                return items
        # table 布局回退
        table = soup.select_one("table.itg.gltm") or soup.select_one("table.itg.gld") or soup.select_one("table.itg")
        if table:
            for row in table.select("tr"):
                link = row.select_one("td a[href*='/g/']") or row.select_one("a[href*='/g/']")
                if not link:
                    continue
                parsed = parse_exhentai_url(link.get("href", ""))
                if not parsed:
                    continue
                gid, token = parsed
                title_elem = row.select_one(".glink, .gl3m")
                title = title_elem.get_text(strip=True) if title_elem else ""
                title_jp = ""
                if link:
                    maybe_jp = link.get("title", "").strip()
                    if maybe_jp and maybe_jp != title:
                        title_jp = maybe_jp
                cat_elem = row.select_one(".glcat")
                category = cat_elem.get_text(strip=True) if cat_elem else ""
                added_at = ""
                note = ""
                info_cell = row.select_one(".gl2m, .gl4c, td:last-child")
                if info_cell:
                    text = info_cell.get_text(" ", strip=True)
                    m = re.search(r"(\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2})", text)
                    if m:
                        added_at = m.group(1)
                img = row.select_one(".glthumb img, img")
                thumb = ""
                if img:
                    src = img.get("data-src", "") or img.get("src", "")
                    if src and not src.startswith("data:"):
                        thumb = src
                items.append({
                    "source": "exhentai",
                    "source_id": f"{gid}/{token}",
                    "title": title,
                    "title_jp": title_jp,
                    "category": category,
                    "added_at": added_at,
                    "note": note,
                    "thumbnail_url": thumb,
                })
        return items

    async def fetch_gallery_artists(self, source_id: str) -> list[str]:
        """进入画廊详情页，仅抽取全部 artist 标签（保持顺序去重）。"""
        gid, token = self._parse_gid_token(source_id)
        url = f"{EXHENTAI_BASE}/g/{gid}/{token}/"
        resp = await self._session.fetch(self.name, url)
        if self._session.is_cloudflare_blocked(resp):
            raise RuntimeError("Cloudflare blocked gallery detail page while extracting artists.")
        if resp.status_code == 404:
            return []
        resp.raise_for_status()
        return self._extract_artists_from_gallery_html(resp.text)

    @staticmethod
    def _extract_artists_from_gallery_html(html: str) -> list[str]:
        """详情页只取 artist 标签。优先用 <a id='ta_artist:TAGKEY'> / href=/tag/artist:TAGKEY 里的 TAGKEY（真正的 tag 主键，
        而不是 <a> 内显示的「puyocha | yo」别名），取不到再兜底用显示文本。保持顺序去重。
        """
        import re as _re
        _ID_ARTIST = _re.compile(r"^ta_artist:(.+)$", _re.IGNORECASE)
        _HREF_ARTIST = _re.compile(r"[/=]artist:([^&?#/]+)", _re.IGNORECASE)
        soup = BeautifulSoup(html, "html.parser")
        artists: list[str] = []
        seen: set[str] = set()

        def _pick(tag_link) -> str | None:
            raw_id = (tag_link.get("id") or "").strip()
            m = _ID_ARTIST.match(raw_id)
            if m:
                v = m.group(1).strip()
                if v: return v
            href = (tag_link.get("href") or "").strip()
            m2 = _HREF_ARTIST.search(href)
            if m2:
                raw = m2.group(1).strip()
                try:
                    from urllib.parse import unquote as _unquote
                    v = _unquote(raw).strip()
                except Exception:
                    v = raw
                if v: return v
            text = tag_link.get_text(strip=True)
            return text.strip() or None

        tag_rows = soup.select("#taglist tr")
        if not tag_rows:
            taglist = soup.select_one("#taglist")
            if taglist:
                tag_rows = taglist.find_all(["tr", "div", "li", "section"], class_=True) or taglist.find_all("tr")
        for row in tag_rows:
            td = row.select_one("td.tc") or row.select_one("td:first-child")
            if not td:
                continue
            tag_type = td.get_text(strip=True).rstrip(":").lower().replace(" ", "_")
            if tag_type != "artist":
                continue
            for tag_div in row.select("div"):
                tag_link = tag_div.select_one("a")
                if not tag_link:
                    continue
                name = _pick(tag_link)
                if name and name not in seen:
                    seen.add(name)
                    artists.append(name)
            if not seen:
                for tag_link in row.select("a"):
                    name = _pick(tag_link)
                    if not name or name.lower() == "artist":
                        continue
                    if name not in seen:
                        seen.add(name)
                        artists.append(name)
        if artists:
            return artists
        # 兜底：扫整页所有 <a id^='ta_artist:' href=/tag/artist:>
        TAG_URL_PATTERN = "/tag/artist:"
        ID_PREFIX = "ta_artist:"
        for a in soup.select("a"):
            raw_id = (a.get("id") or "").strip()
            if raw_id.startswith(ID_PREFIX):
                v = raw_id[len(ID_PREFIX):].strip()
                if v and v not in seen:
                    seen.add(v); artists.append(v)
                    continue
            href = a.get("href", "")
            if TAG_URL_PATTERN in href:
                m2 = _HREF_ARTIST.search(href)
                if m2:
                    from urllib.parse import unquote as _unquote
                    try:
                        v = _unquote(m2.group(1)).strip()
                    except Exception:
                        v = m2.group(1).strip()
                    if v and v not in seen:
                        seen.add(v); artists.append(v)
                        continue
                name = a.get_text(strip=True)
                if name and name not in seen:
                    seen.add(name)
                    artists.append(name)
        return artists

