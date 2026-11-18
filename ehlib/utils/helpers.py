import re
from pathlib import Path
from urllib.parse import unquote_plus


_TAG_HREF_RE = re.compile(r"/tag/[a-zA-Z_]+:([^?#$]+)", re.IGNORECASE)
_LEGACY_TAG_HREF_RE = re.compile(
    r"/(?:artist|group|parody|character|cosplayer|female|male|misc|language|other)/([^?#/]+)/?$",
    re.IGNORECASE,
)


def extract_tag_match_keys_from_href(href: str) -> list[str]:
    """Extract decoded translation keys from an E-Hentai tag link."""
    if not href:
        return []

    decoded = unquote_plus(str(href).strip())
    match = _TAG_HREF_RE.search(decoded) or _LEGACY_TAG_HREF_RE.search(decoded)
    if not match:
        return []

    raw_key = match.group(1).rstrip("$").strip()
    if not raw_key:
        return []
    return [part.strip() for part in re.split(r"\s*\|\s*", raw_key) if part.strip()]


def sanitize_filename(filename: str) -> str:
    filename = str(filename)
    illegal_chars = r'[<>:"/\\|?*]'
    sanitized = re.sub(illegal_chars, "_", filename)
    sanitized = sanitized.strip(". ")
    if not sanitized:
        sanitized = "unnamed"
    max_len = 200
    if len(sanitized) > max_len:
        sanitized = sanitized[:max_len]
    return sanitized


def slugify(text: str) -> str:
    text = text.lower().strip()
    text = re.sub(r'[^\w\s-]', '', text)
    text = re.sub(r'[-\s]+', '-', text)
    text = text.strip('-')
    if not text:
        text = "untitled"
    return text


def parse_nhentai_url(url: str) -> str | None:
    url = str(url)
    patterns = [
        r'nhentai\.(?:net|to)/g/(\d+)',
        r'nhentai\.(?:net|to)/g/(\d+)/',
    ]
    for pattern in patterns:
        match = re.search(pattern, url)
        if match:
            return match.group(1)
    return None


def parse_exhentai_url(url: str) -> tuple[str, str] | None:
    url = str(url)
    patterns = [
        r'(?:exhentai|e-hentai)\.org/g/(\d+)/([a-f0-9]+)',
        r'(?:exhentai|e-hentai)\.org/g/(\d+)/([a-f0-9]+)/',
    ]
    for pattern in patterns:
        match = re.search(pattern, url)
        if match:
            return match.group(1), match.group(2)
    return None


def format_gallery_dir(source: str, gallery_id: str, title: str) -> str:
    del source, title
    return sanitize_filename(gallery_id)


def format_page_filename(page_num: int, total: int) -> str:
    digits = len(str(total))
    return f"{page_num:0{digits}d}"


def ensure_dir(path: Path) -> Path:
    path.mkdir(parents=True, exist_ok=True)
    return path


def format_file_size(size_bytes: int) -> str:
    for unit in ("B", "KB", "MB", "GB"):
        if size_bytes < 1024:
            return f"{size_bytes:.1f} {unit}"
        size_bytes /= 1024
    return f"{size_bytes:.1f} TB"


_PROJECT_ROOT = Path(__file__).resolve().parents[2]


def thumb_db_path(path) -> str:
    """把缩略图的文件系统路径转成写库用的「相对项目根」路径。

    为什么不用绝对路径：这份库同时被 NAS 的 PHP 和 Windows 端的 Python 使用。
    .resolve() 在 NAS 上得到 /volume1/web/ehLib/...，在 Windows 共享盘上却变成
    \\\\DiskStation\\web\\ehLib\\...（UNC），NAS 的 PHP realpath 认不出 UNC，
    封面就会整批变空白。存相对路径，由调用方按各自的根目录拼接即可跨平台通用。
    """
    raw = str(path or "")
    if not raw:
        return ""
    try:
        resolved = Path(raw).resolve()
        try:
            rel = resolved.relative_to(_PROJECT_ROOT)
            return str(rel).replace("\\", "/")
        except ValueError:
            return str(resolved).replace("\\", "/")
    except Exception:
        return raw.replace("\\", "/")
