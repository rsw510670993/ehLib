# ehLib

本地漫画库管理系统：把 exhentai / nhentai 的搜索结果与收藏夹同步到本地 SQLite，提供浏览器端的浏览、筛选、下载、阅读与图片压缩能力。

跑在 NAS 上。PHP 直接服务前端（无构建流程），Python 负责抓取与图片处理，SQLite 存元数据与缓存索引。

---

## 目录

- [它解决什么问题](#它解决什么问题)
- [功能总览](#功能总览)
- [架构](#架构)
- [目录结构](#目录结构)
- [部署](#部署)
- [配置](#配置)
- [数据模型](#数据模型)
- [HTTP API](#http-api)
- [CLI](#cli)
- [开发约定](#开发约定)
- [已知限制](#已知限制)
- [安全须知](#安全须知)

---

## 它解决什么问题

在站点上翻画廊有三件事很烦：搜索慢、看不懂英文标签、翻完就忘了。ehLib 把这三件事搬到本地：

1. **一次爬、多次看。** 搜索结果落到本地 `search_cache`，之后列表、筛选、翻页全走本地 SQLite，不再每次打站点。
2. **标签汉化。** 基于 [EhTagTranslation](https://github.com/EhTagTranslation/Database) 社区库（4.3 万条）在写库时就把 `tags` 译成 `tags_cn`，界面只显示中文。
3. **自动追更。** 收藏夹里出现过的作者会派生为「定期刷新对象」，每周日 07:00 由 cron 自动入队重爬，新作自动进缓存。

再叠一层实用功能：拖一份清单批量下载、在线看图、把已下载的图集转成 AVIF 省盘、黑名单过滤不想要的内容。

---

## 功能总览

### Web 界面（7 个页面）

| 页面 | 做什么 |
|---|---|
| **图库** | 看过/下载过的本地画廊。按分类、语言、关键词筛选，卡片封面 + 页数，hover/展开看明细，点开进阅读器 |
| **缓存** | 爬取到的搜索结果索引（约 2 万条）。同款筛选栏，支持多选删除、长按展开盖板、点页数开详情弹窗、直接下载到本地 |
| **手动爬取** | 填关键词/分类/语言，提交爬取任务入队；看队列、历史、worker 运行状态；停止任务 |
| **定时同步** | 「定期刷新对象」的管理页：收藏夹派生的作者、手动添加的 tag、入队/停用、来源徽章 |
| **下载中心** | 批量下载、进度托盘、失败重试、下载完成后的压缩审核 |
| **系统设置** | Cookie 录入与解析、下载参数（路径/并发/重试）、AVIF 压缩参数、请求头与限速 |
| **工具 & 维护** | 黑名单标签、排除 sid、搜索预设、缓存校验、缩略图压缩、清理日志、数据库迁移 |

### 卡片交互（缓存页）

一张卡只有四样东西：**封面、页数、状态按钮、压缩按钮**。其余信息全部进盖板，从底边上揭。

- 单击页数胶囊 → 详情弹窗
- 长按 500ms → 展开/收起盖板
- 单击封面其余区域 → 切换选中（多选删除）
- 展开态点标题 → 详情弹窗

### 图片压缩

下载完成后可按档位转 AVIF（默认 quality 65 / speed 5），保留原图并记录 `compression_info`；「审核」页做逐张对比（原图 vs 压缩，三指标加权打分），确认后才切换。缩略图另有独立批处理（webp → avif）。

---

## 架构

```
浏览器
  │  HTML/JS（无框架，原生 DOM + fetch）
  ▼
nginx (DSM Web Station) ──► PHP 8.3（web/index.php + web/api.php 单文件路由，66 个 action）
                                 │
                                 │ exec('nohup ... &') 启动 Python 子进程
                                 ▼
                            Python 3.13（ehlib 包，22 个 CLI 子命令）
                                 ├── ehlib/sites/exhentai.py   HTML 解析 / 搜索 / 收藏夹
                                 ├── ehlib/sites/nhentai.py
                                 ├── ehlib/core/downloader.py   并发下载 / 断点 / 重试
                                 ├── ehlib/core/anti_bot.py     Cloudflare 降级（nodriver）
                                 ├── ehlib/utils/image_compression.py  AVIF 编码
                                 └── SQLite（WAL）data/ehlib.db
```

**为什么 PHP 前端不套框架**：NAS 上的 PHP 是现成的，改文件即生效，没有构建链、没有 node_modules 要维护。代价是 `api.php` 一个文件 4000 行——所有 action 按 `switch` 分支平铺，找东西靠 `grep "case 'action_name':"`。

**为什么爬取放 Python**：站点反爬涉及 TLS 指纹、Cloudflare 挑战、HTML 结构解析、图片编码，PHP 做这些事成本太高。前端只负责排队与展示，长任务全部后台进程跑，关掉浏览器不影响。

---

## 目录结构

```
ehLib/
├── ehlib/                    Python 包（抓取 / 下载 / 压缩 / 数据库）
│   ├── main.py               CLI 入口，22 个子命令
│   ├── config.py             config.yaml 读写
│   ├── models/
│   │   ├── database.py       全部 SQL 与数据访问（12 张表）
│   │   └── schemas.py        数据结构
│   ├── sites/
│   │   ├── exhentai.py       搜索 / 详情 / 收藏夹 / 图片页解析
│   │   ├── nhentai.py
│   │   └── base.py           Site 抽象
│   ├── core/
│   │   ├── downloader.py     画廊下载（并发、重试、断点）
│   │   ├── session_manager.py  httpx 会话池 + 全局限速
│   │   └── anti_bot.py       nodriver 浏览器降级
│   ├── utils/
│   │   ├── image_compression.py  AVIF/WebP 压缩
│   │   ├── tag_blacklist.py      黑名单匹配
│   │   └── helpers.py            路径归一化等
│   ├── storage/file_manager.py   目录命名与落盘
│   └── translate/tag_translator.py  标签汉化
├── web/                      前端（PHP 直接服务，改文件即生效）
│   ├── index.php             外壳：侧栏 + 顶栏 + include 各 section
│   ├── _nav.php              图库 / 缓存两个 section 的骨架
│   ├── _pages.php            设置 / 工具 section
│   ├── _pages2.php           下载 / 同步 / 爬取 section
│   ├── _overlays.php         阅读器与各类弹层
│   ├── api.php               全部接口（单文件 switch 路由）
│   ├── compression_apply_lib.php  压缩落盘（事务 + 文件锁 + 回滚）
│   └── assets/
│       ├── js/               按功能拆分：cache / gallery / download / reader / …
│       └── css/              app.css（变量与基础）+ next.css（分节样式）
├── cron/update_artists.sh    每周日 07:00 定期刷新入队（由 DSM 任务计划器调用）
├── downloads/                下载的图集（按 source/id 命名）
├── data/                     运行数据（不入库）
│   ├── ehlib.db              SQLite 主库（WAL）
│   ├── thumbs/<source>/      缩略图（约 2.1 万张，~480 MB）
│   ├── progress/*.json       后台任务进度
│   ├── logs/                 抓取与定时任务日志
│   ├── downloads/compress_work/  压缩审核的临时工作区
│   └── eh_tag_translation.json   汉化词库（4 MB）
├── tests/                    pytest（压缩相关 5 个文件）
├── config.example.yaml       配置模板
└── requirements.txt
```

---

## 部署

### 环境要求

| 组件 | 版本 | 说明 |
|---|---|---|
| PHP | 8.3+ | 需要 PDO SQLite |
| Python | 3.11+ | 建议 3.13 |
| SQLite | 3.38+ | 需要 JSON1 扩展（`json_each`）与 WAL |
| Web 服务器 | nginx（DSM Web Station） | 静态文件 + PHP-FPM |

### 步骤

```bash
# 1. 取代码
git clone git@github.com:rsw510670993/ehLib.git /volume1/web/ehLib
cd /volume1/web/ehLib

# 2. Python 环境
python3 -m venv venv
venv/bin/pip install -r requirements.txt

# 3. 配置
cp config.example.yaml config.yaml
# 编辑 config.yaml 填入 cookie（见下一节）

# 4. 初始化词库与数据库
venv/bin/python -m ehlib update-translations    # 拉 EhTagTranslation 词库
venv/bin/python -m ehlib list                  # 首次运行任意命令会自动建表 + 迁移（幂等）

# 5. 定时任务（DSM 任务计划器 → 用户自定义脚本）
#    命令：/volume1/web/ehLib/cron/update_artists.sh
#    周期：每周日 07:00
```

浏览器打开 `http://<nas>/ehLib/web/`。

> **前端无构建步骤。** 改 `web/` 下的文件刷新即生效；但 CSS/JS 有 `?v=` 版本号，改完必须同步 bump（见[开发约定](#开发约定)）。

---

## 配置

`config.yaml` 在项目根，**不入库**（`.gitignore` 已排除），含凭据。

```yaml
cookies:
  nhentai:
    cf_clearance: ""
  exhentai:
    ipb_member_id: ""
    ipb_pass_hash: ""
    sk: ""
    hath_perks: ""

download:
  path: "./downloads"          # 下载根目录
  max_concurrent: 3            # 并发下载数
  retry_times: 3
  retry_delay: 5
  convert_to_avif: true        # 下载后转 AVIF
  avif_quality: 65
  avif_speed: 5
  avif_min_savings_percent: 5  # 省不到 5% 就不转

request:
  user_agent: "Mozilla/5.0 ..."
  delay_between_requests: 3    # 秒，全局限速

browser:
  headless: true               # nodriver 降级时是否显示窗口
```

Cookie 可以在「系统设置」页粘贴整段 cookie 字符串，点解析自动填各字段。

**凭据获取**：浏览器登录 exhentai → F12 → Application → Cookies → 抄 `ipb_member_id` / `ipb_pass_hash` / `sk`。`hath_perks` 用于原图配额，没有也能用。

---

## 数据模型

15 张表，`data/ehlib.db`（WAL 模式）。

| 表 | 作用 | 关键点 |
|---|---|---|
| `galleries` | 已下载到本地的画廊 | `(source, source_id)` 唯一；`compression_*` 记录压缩状态与省下的百分比 |
| `search_cache` | 爬取到的搜索结果索引 | 主索引表，约 2 万行；`thumb_path` 存**相对项目根**的路径（跨端共享，不存绝对路径） |
| `tags` / `gallery_tags` | 标签归一化与关联 | 只在本地图库侧使用 |
| `search_presets` | 保存的搜索条件 | 名称走汉化 |
| `refresh_targets` | 定期刷新对象 | `origin_kind`：`favorite_artist` / `manual_tag` / 空（preset）；`enabled` 控制是否入队 |
| `crawl_jobs` | 爬取队列与历史 | `status`：`pending` / `running` / `completed` / `failed` / `cancelled` |
| `remote_favorites` | 远端收藏夹镜像 | `favcat` 分档；**自动同步只扫 0/1/9 档**（7/8 刻意排除） |
| `excluded_sids` | 手动排除的作品 sid | 爬取与展示都跳过 |
| `excluded_participants` | 排除的作者 / 社团 | 与 sid 排除互补 |
| `blacklist_hits` | 黑名单命中的物化结果 | 避免每次查询都做 JSON 扫描，规则变更或差 >100 时重建（约 0.5 s） |
| `blacklist_hits_meta` | 物化表规则指纹 | 记录规则版本与行数，判断是否需要重建 |
| `tag_blacklist` | 黑名单规则 | 命中即从缓存列表隐藏 |
| `tag_translation` | 标签汉化词库 | 4.3 万条，从 `eh_tag_translation.json` 导入，查表 0.05 ms |
| `migration_flags` | 一次性迁移标记 | 避免重复执行 |

**列表可见口径**（重要，2026-11-23 实测）：

```
search_cache 全集            20576
  − 黑名单命中               1724
  − 非目标语种                 77    （english/korean/thai/… 保留数据但不展示）
  + 两类重叠                   1
  = 列表可见 total           18776   ← GET cache_search 返回的 total
```

语言白名单只有四条：`japanese` / `chinese` / `speechless` / `text cleaned`。

---

## HTTP API

`web/api.php`，单文件 `switch` 路由。请求方式 `GET` 或 `POST`，参数 `action=<name>`，返回 JSON，统一带 `ok` 字段。

```bash
curl "http://<nas>/ehLib/web/api.php?action=cache_search&page=1&per_page=30"
```

66 个 action，按域分组：

| 域 | action |
|---|---|
| 配置与系统 | `get_config` `save_config` `parse_cookie_string` `get_stats` `db_migrate_v2` `clear_log` |
| 图库 | `get_galleries` `get_gallery_detail` `refresh_metadata` `delete_gallery` `get_image_list` `serve_image` `recover_orphans` `retry` `retry_status` `export` `list_cached` `verify_single` |
| 缓存 | `cache_search` `cache_artists` `cache_categories` `cache_languages` `delete_cache` `batch_delete_cache` `serve_cache_thumb` `translate_tag` |
| 下载 | `download` `batch_download` `stop_download` `get_download_progress` |
| 爬取 | `crawl` `crawl_queue` `crawl_worker_runtime_status` `stop_crawl` `stop_crawl_worker` `crawl_history` `clear_crawl_history` |
| 定期刷新 | `refresh_targets` `add_refresh_targets` `delete_refresh_target` `toggle_refresh_target` |
| 收藏夹同步 | `sync_favorite_authors` `get_sync_fav_progress` `clear_sync_fav_progress` |
| 过滤 | `list_blacklist_tags` `add_blacklist_tag` `delete_blacklist_tag` `list_excluded_sids` `add_excluded_sid` `remove_excluded_sid` |
| 预设 | `save_search_preset` `list_search_presets` `delete_search_preset` `translate_search_preset_name` |
| 校验 | `start_verify` `stop_verify` `verify_status` |
| 压缩 | `list_compression_galleries` `start_compression_batch` `start_compression_task` `get_compress_review_one` `serve_compress_work_image` `approve_compress_whole` `cleanup_compression_artifacts` `compress_thumbs_sample` `rerun_compress_default` |

长任务（爬取、批量下载、压缩、校验）统一走后台：API 写进度到 `data/progress/<task>.json`，前端轮询读取。

---

## CLI

```bash
python -m ehlib --help
```

| 命令 | 作用 |
|---|---|
| `crawl` | 爬取搜索结果入缓存 |
| `crawl-worker` | 消费队列（网页点爬取会自动拉起） |
| `update-artists` | 执行启用的定期刷新对象（cron 调这个） |
| `sync-exhentai-favorite-authors` | 同步收藏夹 0/1/9 档，派生作者级刷新对象 |
| `download` / `batch` | 单条 / 批量下载 |
| `retry` / `count-retry-pages` | 补下未完成的图集 |
| `list` / `export` / `export-package` | 查看与导出（含 zip 打包） |
| `verify` / `verify-single` / `refresh-metadata` | 校验元数据、补封面、重抓详情 |
| `recover-orphans` | 扫描下载目录，恢复无 DB 记录的书 |
| `migrate-dirs` | 目录名迁移成纯 ID |
| `compress-thumbs` | 缩略图 webp → avif |
| `update-translations` / `translate-tags` / `translate-query-label` / `backfill-search-names` | 词库更新与汉化回填 |
| `config` | 查看/修改配置 |

---

## 开发约定

### 版本号必须 bump

nginx 对 CSS/JS 只给 ETag，浏览器会启发式缓存。**改 CSS 必须 bump `web/index.php` 的 `$v`；改 JS 必须 bump 该文件自己的 `?v=`。**

```php
// web/index.php:5
$v = 'dev32';
...
<script src="assets/js/cache.js?v=43"></script>
```

### 分支

- `master` —— 低频里程碑，由维护者决定合并时机
- `develop` —— 主线，日常提交都在这
- `feature/*` —— 大改动开分支，先进 develop

### 测试

```bash
python -m pytest tests/ -q
```

覆盖集中在图片压缩（AVIF 编码、体积门槛、边界值）、标签别名翻译、压缩批处理 SQL。抓取解析与状态机暂无测试。

### 前端约束

- `api.php` 是纯 action dispatcher，**任何视图文件禁止 include 它**
- 事件用 `data-*` 属性 + 委托，禁止拼 `onclick="fn('a','b')"` 字符串
- 文件扩展名/文件名一律扫磁盘，不靠猜
- `web/_nav_new_body.php` 已废弃，无 include，勿改

---

## 已知限制

- **爬取覆盖率约 45%**：远端能搜到的作品合计约 36,055 条，本地只覆盖 16,271 条。原因是增量更新「第一页遇到已缓存条目就停止翻页」+ 首次抓取因限速与中断从未跑完，中间与尾部的页此后补不上。作品量越大的作者覆盖率越低（`crimson` 1100 条对 9%）。
- **缩略图存量有 1271 条缺失**（约占可见列表 6.8%），列表里显示灰块。成因是抓取时「列表页写入」与「详情页补元数据」两步走，第二步异常被吞，任务仍记为 `completed`。既有历史数据也可回填。
- **缩略图目录有 2262 个孤儿文件**（DB 无引用），约 50 MB，可安全清理。
- **列表接口每行都返回 `tags`/`tags_cn` 两个大 JSON**，占响应体积约 75%，但列表根本不用（只有详情弹窗用）。
- **深翻页随 offset 线性变慢**（末页约 320 ms），排序走临时 B 树。
- **`total_pages` 是爬取时的快照**，没有远端校验机制；站点改页数后本地不会自动同步。
- **单条/批量下载接口是同步阻塞的**（最长 7200 / 21600 秒），与爬取的后台模型不一致。

---

## 安全须知

**本站设计为内网自用，没有任何登录鉴权。** 66 个 action 全部匿名可调，包括删缓存、删画廊、改配置。

如果部署目录位于 Web 根下（例如 `/volume1/web/ehLib`），必须确保 nginx 拒绝访问以下路径，否则 `data/ehlib.db`（完整元数据）与 `config.yaml`（含 cookie 明文）可被直接下载：

```nginx
location ~ ^/ehLib/(?:data|\.git|venv|downloads|docs)/ {
    deny all;
    return 403;
}
location ~ ^/ehLib/(?:config\.yaml.*|requirements\.txt|run\.sh|setup\.sh|cron/.*)$ {
    deny all;
    return 403;
}
```

或者把文档根直接指向 `web/`，让 `data/` 落在 Web 根之外——这是更彻底的做法。

**不要把站点暴露到公网。** 没有鉴权的删除接口 + 明文凭据，暴露即是事故。
