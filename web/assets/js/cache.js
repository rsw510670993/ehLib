// ─── Local Cache Index ───
let _cacheResults = [];
let _cachePage = 1;
let _cachePerPage = 30;
let _cacheTotal = 0;
let _selectedIds = new Set();
var CAT_COLORS = {
    'Doujinshi': '#e74c3c', 'Manga': '#3498db', 'Artist CG': '#9b59b6',
    'Game CG': '#e67e22', 'Western': '#27ae60', 'Non-H': '#95a5a6',
    'Image Set': '#1abc9c', 'Cosplay': '#e91e63', 'Asian Porn': '#795548',
    'Misc': '#607d8b'
};

// ─── Category chips (shared builder) ──────────────────────
// 分类定义只此一份：key 是 exhentai 的英文分类键（传参/存库用），label 是中文显示名。
// 缓存页与爬取页都调 buildCategoryTags()，避免两页各写一遍静态 HTML（爬取页以前还是英文）。
var CATEGORY_DEFS = [
    { key: 'Doujinshi',  label: '同人志',   color: '#e2565f' },
    { key: 'Manga',      label: '漫画',     color: '#4a72c4' },
    { key: 'Artist CG',  label: '艺术家CG', color: '#8b5cc7' },
    { key: 'Game CG',    label: '游戏CG',   color: '#c07f34' },
    { key: 'Western',    label: '西方',     color: '#3f8a63' },
    { key: 'Non-H',      label: '非H',      color: '#7c8598' },
    { key: 'Image Set',  label: '图集',     color: '#3d8f9c' },
    { key: 'Cosplay',    label: '角色扮演', color: '#b7568f' },
    { key: 'Asian Porn', label: '亚洲色情', color: '#8a6a4f' },
    { key: 'Misc',       label: '其他',     color: '#5b6b86' }
];

// 幂等：同一个容器只构建一次。切页时 DOM 不销毁（section-hidden 只改 display），
// 已构建的不重建，用户选中的分类状态因此不会被 loadCacheLanguages 之类的重复调用清掉。
function buildCategoryTags(containerId, onToggleName) {
    var box = document.getElementById(containerId);
    if (!box || box.dataset.catBuilt === '1') return;
    var html = '<button class="cat-tag active" data-cat="all" onclick="' + onToggleName + '(this)" style="--cat-color:#6d8bff">全部</button>';
    CATEGORY_DEFS.forEach(function (c) {
        html += '<button class="cat-tag" data-cat="' + c.key + '" onclick="' + onToggleName + '(this)" style="--cat-color:' + c.color + '">' + c.label + '</button>';
    });
    box.innerHTML = html;
    box.dataset.catBuilt = '1';
}

function _catBox(containerId) {
    return document.getElementById(containerId);
}

function _toggleCategoryChip(el, containerId) {
    var box = _catBox(containerId);
    if (!box || !el) return;
    var allBtn = box.querySelector('.cat-tag[data-cat="all"]');
    if (!allBtn) return;
    if (el.dataset.cat === 'all') {
        var allActive = allBtn.classList.contains('active');
        box.querySelectorAll('.cat-tag').forEach(function (t) { t.classList.toggle('active', !allActive); });
        return;
    }
    el.classList.toggle('active');
    var allTags = box.querySelectorAll('.cat-tag[data-cat]:not([data-cat="all"])');
    var activeTags = box.querySelectorAll('.cat-tag.active[data-cat]:not([data-cat="all"])');
    allBtn.classList.toggle('active', activeTags.length === allTags.length);
}

function _selectedCategoryKeys(containerId) {
    var box = _catBox(containerId);
    if (!box) return null;
    var allBtn = box.querySelector('.cat-tag[data-cat="all"]');
    if (allBtn && allBtn.classList.contains('active')) return null;
    var cats = [];
    box.querySelectorAll('.cat-tag.active[data-cat]').forEach(function (t) {
        if (t.dataset.cat !== 'all') cats.push(t.dataset.cat);
    });
    return cats.length > 0 ? cats : null;
}

// ─── Category toggles (local cache) ───────────────────────

function cacheToggleCategory(el) { _toggleCategoryChip(el, 'cache_category_tags'); }
function getCacheSelectedCategories() { return _selectedCategoryKeys('cache_category_tags'); }
function resetCacheCategories() {
    var box = _catBox('cache_category_tags');
    if (!box) return;
    box.querySelectorAll('.cat-tag').forEach(function (t) { t.classList.add('active'); });
}

// ─── Category toggles (crawl) ─────────────────────────────

function crawlToggleCategory(el) { _toggleCategoryChip(el, 'crawl_category_tags'); }
function getCrawlSelectedCategories() { return _selectedCategoryKeys('crawl_category_tags'); }

// 将分类列表应用到爬取标签组（书签恢复用）
function _applyCrawlCategoryTags(cats) {
    var box = _catBox('crawl_category_tags');
    if (!box) return;
    box.querySelectorAll('.cat-tag').forEach(function (t) { t.classList.remove('active'); });
    if (!cats || cats.length === 0) {
        box.querySelectorAll('.cat-tag').forEach(function (t) { t.classList.add('active'); });
        return;
    }
    cats.forEach(function (c) {
        var btn = box.querySelector('.cat-tag[data-cat="' + c + '"]');
        if (btn) btn.classList.add('active');
    });
    var allBtn = box.querySelector('.cat-tag[data-cat="all"]');
    var allTags = box.querySelectorAll('.cat-tag[data-cat]:not([data-cat="all"])');
    var activeTags = box.querySelectorAll('.cat-tag.active[data-cat]:not([data-cat="all"])');
    if (allBtn && activeTags.length === allTags.length) allBtn.classList.add('active');
}

// ─── Language tags (shared builder) ───────────────────────
// 常用语种固定显示在折叠栏外（speechless 在外，english 收进折叠栏）
var LANG_PRIORITY = ['japanese', 'chinese', 'speechless', 'text cleaned'];
// 默认选中日语（2026-11-23 用户定）：缓存浏览打开即只看日文作品，点「全部」可放开
var LANG_DEFAULTS = ['japanese'];

async function _fetchSiteLanguages() {
    try {
        var resp = await fetch(API + '?action=cache_languages&source=exhentai');
        var data = await resp.json();
        if (!data.ok || !data.languages) return null;
        return data.languages.filter(function(l) { return l; });
    } catch (e) {
        return null;
    }
}

// 渲染语言标签：只出常用语种（日/中/无字/去字）。其他语种（english/korean/thai…）
// 用户明确不要——本来就不在下载范围，折叠区去掉；同时清理历史选中项，避免不可见的过滤残留。
function _buildLanguageTags(container, langs, stateSet, onToggle) {
    if (stateSet && typeof stateSet.delete === 'function') {
        Array.from(stateSet).forEach(function(l) {
            if (LANG_PRIORITY.indexOf(l) === -1) stateSet.delete(l);
        });
    }
    container.innerHTML = '';

    var allBtn = document.createElement('button');
    allBtn.className = 'cat-tag';
    allBtn.dataset.lang = 'all';
    allBtn.style.setProperty('--cat-color', '#6d8bff');
    allBtn.textContent = '全部';
    allBtn.onclick = function() { onToggle(this); };
    container.appendChild(allBtn);

    LANG_PRIORITY.forEach(function(l) {
        var btn = document.createElement('button');
        btn.className = 'cat-tag' + (stateSet.has(l) ? ' active' : '');
        btn.dataset.lang = l;
        btn.style.setProperty('--cat-color', '#6b7280');
        // 显示走紧凑译名（日/中/无字/去字），data-lang 仍保留原文给筛选逻辑
        btn.textContent = (typeof compactGalleryLanguage === 'function') ? compactGalleryLanguage(l) : l;
        btn.title = l;
        btn.onclick = function() { onToggle(this); };
        container.appendChild(btn);
    });
    _syncLanguageAllState(container);
}

// 同步「全部」按钮点亮状态：空选择 = 不过滤 = 全部
function _syncLanguageAllState(container) {
    var allBtn = container.querySelector('.cat-tag[data-lang="all"]');
    if (!allBtn) return;
    var allTags = container.querySelectorAll('.cat-tag[data-lang]:not([data-lang="all"])');
    var activeTags = container.querySelectorAll('.cat-tag.active[data-lang]:not([data-lang="all"])');
    allBtn.classList.toggle('active', activeTags.length === 0 || activeTags.length === allTags.length);
}

function _toggleLanguageTag(el, container, stateSet) {
    if (el.dataset.lang === 'all') {
        // 「全部」= 清空筛选（不过滤），自身保持点亮
        stateSet.clear();
        container.querySelectorAll('.cat-tag[data-lang]:not([data-lang="all"])').forEach(function(t) {
            t.classList.remove('active');
        });
        el.classList.add('active');
    } else {
        el.classList.toggle('active');
        if (el.classList.contains('active')) stateSet.add(el.dataset.lang);
        else stateSet.delete(el.dataset.lang);
        _syncLanguageAllState(container);
    }
}

// 重置为默认语种（默认空=不过滤）并同步 DOM
function _resetLanguageTags(container, stateSet) {
    stateSet.clear();
    LANG_DEFAULTS.forEach(function(l) { stateSet.add(l); });
    container.querySelectorAll('.cat-tag[data-lang]').forEach(function(t) {
        t.classList.toggle('active', t.dataset.lang !== 'all' && stateSet.has(t.dataset.lang));
    });
    _syncLanguageAllState(container);
}

// 将给定语种列表应用到标签组（书签恢复用）
function _applyLanguageTags(container, stateSet, langs) {
    stateSet.clear();
    (langs || []).forEach(function(l) { stateSet.add(l); });
    container.querySelectorAll('.cat-tag[data-lang]').forEach(function(t) {
        t.classList.toggle('active', t.dataset.lang !== 'all' && stateSet.has(t.dataset.lang));
    });
    _syncLanguageAllState(container);
}

// ─── Language toggle (local cache) ────────────────────────

let _cacheLanguages = new Set(LANG_DEFAULTS);

function cacheToggleLanguage(el) {
    _toggleLanguageTag(el, document.getElementById('cache_language_tags'), _cacheLanguages);
    // 显式触发：移除自动 cacheSearch()，等用户按"筛选"按钮或 Enter
}

function getCacheSelectedLanguages() {
    if (_cacheLanguages.size === 0) return null;
    return Array.from(_cacheLanguages);
}

function resetCacheLanguage() {
    _resetLanguageTags(document.getElementById('cache_language_tags'), _cacheLanguages);
}

async function loadCacheLanguages() {
    buildCategoryTags('cache_category_tags', 'cacheToggleCategory');
    // 默认不选（空=不过滤），在 fetch 前就设置好，loadCachePage 能立刻生效
    _cacheLanguages = new Set(LANG_DEFAULTS);
    var langs = await _fetchSiteLanguages();
    _buildLanguageTags(document.getElementById('cache_language_tags'), langs, _cacheLanguages, cacheToggleLanguage);
}

// ─── Language toggle (crawl) ──────────────────────────────

let _crawlLanguages = new Set(LANG_DEFAULTS);

function crawlToggleLanguage(el) {
    _toggleLanguageTag(el, document.getElementById('crawl_language_tags'), _crawlLanguages);
}

function getCrawlSelectedLanguages() {
    if (_crawlLanguages.size === 0) return null;
    return Array.from(_crawlLanguages);
}

async function loadCrawlLanguages() {
    buildCategoryTags('crawl_category_tags', 'crawlToggleCategory');
    _crawlLanguages = new Set(LANG_DEFAULTS);
    var langs = await _fetchSiteLanguages();
    _buildLanguageTags(document.getElementById('crawl_language_tags'), langs, _crawlLanguages, crawlToggleLanguage);
}

// ─── Local cache listing ─────────────────────────────────

var _cacheLoadSeq = 0;
var _presetsDirty = true;

async function loadCachePage(page) {
    _cachePage = page || 1;
    // 请求序号：快速连点翻页/叠加筛选时，旧响应返回后直接丢弃，避免覆盖新结果
    var seq = ++_cacheLoadSeq;
    // 托盘已有 2s 轮询（download.js 的 _progressPoller）在跑时，不必每翻一页再拉一次进度；
    // 轮询没启动时也只在「上次发现有任务在跑」或「还不知道有没有任务」时才补拉
    if (typeof _progressPoller === 'undefined' || !_progressPoller) {
        if (typeof _hasActiveTasks === 'undefined' || _hasActiveTasks !== false) checkDownloadProgress();
    }
    const body = document.getElementById('cache_grid_body');
    body.innerHTML = '<div class="text-center text-muted py-5"><i class="fas fa-spinner fa-spin me-1"></i>加载中...</div>';

    var keyword = document.getElementById('cache_keyword').value.trim();
    var cats = getCacheSelectedCategories();

    let params = '?action=cache_search&page=' + _cachePage + '&per_page=' + _cachePerPage;
    if (keyword) params += '&title=' + encodeURIComponent(keyword);
    var scope = getCacheSearchScope();
    if (scope !== 'all') params += '&search_fields=' + encodeURIComponent(scope);
    if (cats) params += '&categories=' + encodeURIComponent(cats.join(','));
    if (_cacheLanguages.size > 0) params += '&language=' + encodeURIComponent(getCacheSelectedLanguages().join(','));

    const resp = await fetch(API + params);
    if (seq !== _cacheLoadSeq) return;
    const data = await resp.json();
    if (seq !== _cacheLoadSeq) return;

    if (!data.ok) {
        body.innerHTML = '<div class="text-center text-danger py-5">' + escapeHtml(data.error || '加载失败') + '</div>';
        return;
    }

    _cacheResults = data.results || [];
    _cacheTotal = data.total || 0;
    renderCacheGrid();
    renderCachePagination();
    if (_presetsDirty) loadSearchPresets();
}

function renderCacheBatchBar() {
    var hasSel = _selectedIds.size > 0;
    var allSel = _cacheResults.length > 0 && _selectedIds.size === _cacheResults.length;
    var bar = document.getElementById('cache_batch_bar');
    if (!bar) return;
    var dis = hasSel ? '' : ' disabled';
    bar.innerHTML =
        '<div class="cache-batch">' +
        '<button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" id="cache_select_all" onclick="toggleSelectAllCache()" title="全选/取消全选">' +
        (allSel ? '取消全选' : '全选') + '</button>' +
        '<span class="cache-batch-count" id="batch_count">' + (hasSel ? '已选 ' + _selectedIds.size + '/' + _cacheResults.length + ' 项' : '未选中') + '</span>' +
        '<span class="cache-batch-spacer"></span>' +
        '<button class="btn btn-sm btn-outline-primary py-0 px-2" onclick="cacheBatchDownload()" title="批量下载"' + dis + '><i class="fas fa-download me-1"></i>批量下载</button>' +
        '<button class="btn btn-sm btn-outline-danger py-0 px-2" onclick="batchDeleteCache()" title="批量删除"' + dis + '><i class="fas fa-trash-alt me-1"></i>删除选中</button>' +
        '<button class="btn btn-sm btn-outline-secondary py-0 px-2' + (hasSel ? '' : ' d-none') + '" onclick="clearCacheSelection()">取消选择</button>' +
        '</div>';
}

function normalizeTitle(title) {
    return String(title || '').replace(/\s+/g, ' ').trim();
}
var normalizeCacheTitle = normalizeTitle;

// ─── Tooling: ZWSP 强制软换行（Chromium -webkit-box + CJK 不换行老坑）───
// 在 ① CJK 字符之间 / ② ASCII 与 CJK 相变点 / ③ 连续 8 个以上 ASCII 字母数字之间
// 插入 U+200B ZERO WIDTH SPACE，保证 -webkit-box 下 word-break:break-all 能真正断行
function _zwspWrap(s) {
    if (!s) return '';
    var zwsp = '\u200b';
    var out = '';
    var run = 0;
    var prevC = '';
    var prevType = 0; // 0=none, 1=CJK(汉/日/韩/符号), 2=ASCII 字母数字
    function _type(c) {
        var code = c.charCodeAt(0);
        if (!c) return 0;
        if (code <= 0x20) return -1;
        if ((code >= 0x30 && code <= 0x39) || (code >= 0x41 && code <= 0x5a) || (code >= 0x61 && code <= 0x7a)) return 2;
        if (code < 0x80) return -1;
        return 1;
    }
    for (var i = 0; i < s.length; i++) {
        var ch = s.charAt(i);
        var t = _type(ch);
        if (t !== -1) {
            if (prevType !== 0 && prevC && ((t === 1 && prevType === 1) || (t !== prevType))) {
                out += zwsp;
                run = 0;
            } else if (t === 2 && prevType === 2) {
                run++;
                if (run >= 8) { out += zwsp; run = 0; }
            }
            prevType = t;
            prevC = ch;
        } else {
            run = 0; prevType = 0; prevC = '';
        }
        out += ch;
    }
    return out;
}

function getGalleryDisplayTitles(gallery) {
    var original = normalizeTitle(gallery.title);
    var japanese = normalizeTitle(gallery.title_jp);
    return {
        primary: japanese || original || '(无标题)',
        secondary: ''
    };
}
var getCacheDisplayTitles = getGalleryDisplayTitles;

// ─── Tooling: 公共 tag 解析 + 多别名兜底显示（统一给 图库/缓存详情渲染共用）─────────
// 输入：gallery.tags / gallery.tags_cn（JSON 字符串或对象数组）
// 输出：Object { <type>: Array<{type, raw, cn, display, aliases, tooltip}> }
//   display 选择逻辑（优先最短 alias：1) name_cn（翻译命中）2) 否则对 raw 按 | 拆：挑最短 alias（让 'kirito' 优先于 'kazuto kirigaya'），tooltip 写全所有别名方便用户知道完整原名
var _TAG_SPLIT_RE = /\s*\|\s*/;
function parseGalleryTagsForDisplay(tagSource) {
    var grouped = {};
    if (!tagSource) return grouped;
    var parsed = null;
    if (typeof tagSource === 'string') {
        try { parsed = JSON.parse(tagSource); } catch (e) { return grouped; }
    } else if (Array.isArray(tagSource)) {
        parsed = tagSource;
    }
    if (!Array.isArray(parsed)) return grouped;
    for (var i = 0; i < parsed.length; i++) {
        var t = parsed[i];
        if (!t || typeof t !== 'object') continue;
        var type = String(t.type || t.namespace || 'other');
        if (type === 'reclass') type = 'category';
        var raw = String(t.name || t.raw || '');
        var cn = String(t.name_cn || t.cn || '');
        var aliases = [];
        if (raw) {
            var parts = raw.split(_TAG_SPLIT_RE);
            for (var j = 0; j < parts.length; j++) {
                var p = (parts[j] || '').trim();
                if (p) aliases.push(p);
            }
        }
        // 若有后端已给的 match_keys，也并入别名池（方便兜底查找翻译）
        if (Array.isArray(t.match_keys)) {
            for (var k = 0; k < t.match_keys.length; k++) {
                var mm = String(t.match_keys[k] || '').trim();
                if (mm && aliases.indexOf(mm) < 0) aliases.push(mm);
            }
        }
        var display = '';
        if (cn) {
            display = cn;
        } else if (aliases.length > 0) {
            var shortest = aliases[0];
            for (var m = 1; m < aliases.length; m++) {
                if (aliases[m].length < shortest.length) shortest = aliases[m];
            }
            display = shortest;
        } else {
            display = raw;
        }
        var tooltip = '';
        if (cn && aliases.length > 0) {
            tooltip = cn + ' — ' + aliases.join(' | ');
        } else if (aliases.length > 1) {
            tooltip = aliases.join(' | ');
        } else {
            tooltip = display;
        }
        if (!grouped[type]) grouped[type] = [];
        grouped[type].push({
            type: type,
            raw: raw,
            cn: cn,
            display: display,
            aliases: aliases,
            tooltip: tooltip,
            match_keys: Array.isArray(t.match_keys) ? t.match_keys : []
        });
    }
    return grouped;
}

function renderCacheGrid() {
    const body = document.getElementById('cache_grid_body');
    if (!_cacheResults || _cacheResults.length === 0) {
        body.innerHTML = '<div class="text-center text-muted py-5">暂无缓存数据。点「后台爬取」填充缓存。</div>';
        renderCacheBatchBar();
        return;
    }

    renderCacheBatchBar();
    body.innerHTML = '<div class="gallery-flex-grid" id="cache_grid">' +
        _cacheResults.map(function(g, idx) {
            var displayTitles = getGalleryDisplayTitles(g);
            var catColor = CAT_COLORS[g.category] || '#6c757d';
            // 分类与语种沿用图库的紧凑译名（gallery.js 的 compactGalleryCategory / compactGalleryLanguage），
            // 两页同一套写法，短译名才放得进一行；任一函数缺失时退回原文
            var catLabel = (typeof compactGalleryCategory === 'function') ? compactGalleryCategory(g.category) : (g.category || '');
            var catBadge = g.category ? '<span class="badge" style="background:' + catColor + ';font-size:.65rem">' + escapeHtml(catLabel) + '</span>' : '';
            var langColor = { 'japanese': '#0dcaf0', 'chinese': '#dc3545' };
            var lang = g.language || '';
            var langLabel = (typeof compactGalleryLanguage === 'function') ? compactGalleryLanguage(lang) : lang;
            var langBadge = lang ? '<span class="lang-badge" style="color:' + (langColor[lang.toLowerCase()] || '#6b7280') + '">' + escapeHtml(langLabel) + '</span>' : '';
            var thumbHtml = g.thumb_url
                ? '<img src="' + g.thumb_url + '" class="card-img-top" alt="cover" loading="lazy" style="aspect-ratio:3/4;object-fit:cover" onerror="this.style.display=\'none\'" onload="onCoverLoad(this)">'
                : '<div class="placeholder-thumb" style="aspect-ratio:3/4;background:#f0f0f0;display:flex;align-items:center;justify-content:center;color:#ccc;font-size:2rem"><i class="far fa-image"></i></div>';
            var source_id = g.source_id || '';
            var escapedSid = escapeAttr(source_id);
            var downloadBtn = g.is_local
                ? '<button class="btn btn-sm btn-outline-success py-0 px-1" onclick="openReader(\'' + escapeAttr(g.source) + '\',\'' + escapedSid + '\')" title="本地阅览"><i class="fas fa-book-open"></i></button>'
                : '<button class="btn btn-sm btn-outline-primary py-0 px-1" onclick="cacheDownloadSingle(\'' + escapedSid + '\')" title="下载"><i class="fas fa-download"></i></button>';
            var sourceBtn = '<a class="btn btn-sm btn-outline-secondary py-0 px-1" href="https://exhentai.org/g/' + escapedSid + '/" target="_blank" rel="noopener noreferrer" title="在 ExHentai 打开"><i class="fas fa-arrow-up-right-from-square"></i></a>';
            return '<div>' +
                '<div class="card gallery-card' + (_selectedIds.has(source_id) ? ' is-selected' : '') + '" data-sid="' + escapedSid + '">' +
                '<div class="card-img-wrapper" data-sid="' + escapedSid + '" aria-pressed="' + (_selectedIds.has(source_id) ? 'true' : 'false') + '" style="aspect-ratio:3/4;overflow:hidden;background:#f0f0f0;cursor:pointer" onclick="cacheCardClick(event,\'' + escapedSid + '\')">' +
                thumbHtml +
                '<div class="delete-overlay"><button class="btn btn-sm btn-dark py-0 px-1" style="font-size:.7rem;line-height:1.4" onclick="event.stopPropagation();cacheDeleteItem(\'' + escapedSid + '\')" title="删除缓存"><i class="fas fa-trash-alt"></i></button></div>' +
                // 沿用图库 F4 的页数标记：封面右下大字实底胶囊（纯标记，不可点）
                '<span class="gallery-page-count cache-page-count" role="button" tabindex="0" data-idx="' + idx + '" aria-expanded="false" aria-label="打开明细（长按展开信息，共 ' + (g.total_pages || 0) + ' 页）" title="打开明细（长按展开信息）" onpointerdown="cachePageCountDown(event,this)" onpointerup="cachePageCountUp(event,this)" onpointercancel="cachePageCountCancel(event,this)" onpointerleave="cachePageCountCancel(event,this)" oncontextmenu="return false" onclick="event.stopPropagation();event.preventDefault();" onkeydown="if(event.key===\'Enter\'||event.key===\' \'){event.preventDefault();cachePageCountTap(this);}">' + (g.total_pages || 0) + '<small>页</small></span>' +
                '</div>' +
                '<div class="card-body px-2 py-1 card-info-body">' +
                // 第 1~3 行：中文标题 + 日语标题，合占严格 3 行（主最多 2 行 / 副 1 行；无副时主占满 3 行）
                // ZWSP 注入保证 -webkit-box 容器下 CJK/假名/罗马字序列能真正换行
                '<div class="title-double-clamp" style="cursor:pointer" title="' + escapeAttr(displayTitles.primary + (displayTitles.secondary ? '\n' + displayTitles.secondary : '')) + '" onclick="showCacheDetail(' + idx + ')">' +
                '<div class="title-primary" style="color:var(--bs-link-color)">' + _zwspWrap(escapeHtml(displayTitles.primary)) + '</div>' +
                (displayTitles.secondary ? '<div class="title-secondary text-muted">' + _zwspWrap(escapeHtml(displayTitles.secondary)) + '</div>' : '') +
                '</div>' +
                // 第 4 行（左对齐）：分类 badge + 语种 badge（页数已挪到封面右下，见下方页数标记）
                '<div class="d-flex align-items-center gap-1 card-info-row card-row-top">' +
                catBadge +
                langBadge +
                '</div>' +
                // 第 5 行（右对齐）：本地阅览 / 下载 / ExHentai 外链
                '<div class="d-flex align-items-center gap-1 card-info-row card-row-bottom">' +
                '<span class="d-inline-flex gap-1">' + downloadBtn + sourceBtn + '</span>' +
                '</div>' +
                '</div>' +
                '</div>' +
                '</div>';
        }).join('') +
        '</div>';
}

function renderCachePagination() {
    const el = document.getElementById('cache_pagination');
    if (!el) return;
    var totalPages = Math.max(1, Math.ceil(_cacheTotal / _cachePerPage));
    // totalPages 只有 1 页时也保留「共 N 条」与「每页 30/60」—— 否则筛选到不足一页时整条信息消失
    var pager = '';
    if (totalPages > 1) {
        pager += '<nav aria-label="Cache pagination"><ul class="pagination pagination-sm mb-0">';
        pager += '<li class="page-item' + (_cachePage <= 1 ? ' disabled' : '') + '"><a class="page-link" href="#" onclick="event.preventDefault();loadCachePage(' + (_cachePage - 1) + ')">&laquo;</a></li>';
        var start = Math.max(1, _cachePage - 2);
        var end = Math.min(totalPages, _cachePage + 2);
        if (start > 1) {
            pager += '<li class="page-item"><a class="page-link" href="#" onclick="event.preventDefault();loadCachePage(1)">1</a></li>';
            if (start > 2) pager += '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
        }
        for (var i = start; i <= end; i++) {
            pager += '<li class="page-item' + (i === _cachePage ? ' active' : '') + '"><a class="page-link" href="#" onclick="event.preventDefault();loadCachePage(' + i + ')">' + i + '</a></li>';
        }
        if (end < totalPages) {
            if (end < totalPages - 1) pager += '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
            pager += '<li class="page-item"><a class="page-link" href="#" onclick="event.preventDefault();loadCachePage(' + totalPages + ')">' + totalPages + '</a></li>';
        }
        pager += '<li class="page-item' + (_cachePage >= totalPages ? ' disabled' : '') + '"><a class="page-link" href="#" onclick="event.preventDefault();loadCachePage(' + (_cachePage + 1) + ')">&raquo;</a></li>';
        pager += '</ul></nav>';
    }
    var html = '<div class="d-flex flex-wrap align-items-center justify-content-center gap-3">';
    html += pager;
    html += '<span class="text-muted small me-2">共 ' + _cacheTotal + ' 条</span>';
    if (totalPages > 1) {
        html += '<div class="input-group input-group-sm" style="width:150px"><span class="input-group-text">跳转</span>' +
        '<input type="number" class="form-control" id="cache_page_jump" value="' + _cachePage + '" min="1" max="' + totalPages + '" onkeydown="if(event.key===\'Enter\')cacheJumpPage(' + totalPages + ')">' +
        '<button type="button" class="btn btn-outline-primary" onclick="cacheJumpPage(' + totalPages + ')">确定</button>' +
        '</div>';
    }
    html += '<div class="d-flex align-items-center gap-1 text-nowrap"><span class="text-muted small">每页</span>' +
        '<div class="btn-group btn-group-sm" role="group" aria-label="每页显示数量">' +
        '<button type="button" class="btn ' + (_cachePerPage === 30 ? 'btn-primary' : 'btn-outline-secondary') + '" onclick="setCachePerPage(30)">30</button>' +
        '<button type="button" class="btn ' + (_cachePerPage === 60 ? 'btn-primary' : 'btn-outline-secondary') + '" onclick="setCachePerPage(60)">60</button>' +
        '</div></div>';
    html += '</div>';
    el.innerHTML = html;
}

// 每页数量切换：30 与 60 都能被 2/3/5/6 列整除（4 列只有 60 整除），故两档并存
function setCachePerPage(n) {
    _cachePerPage = n;
    loadCachePage(1);
}

function cacheJumpPage(totalPages) {
    var input = document.getElementById('cache_page_jump');
    var page = input ? parseInt(input.value, 10) : 0;
    if (page >= 1 && page <= totalPages) loadCachePage(page);
}


function cacheSearch() {
    _cachePage = 1;
    loadCachePage(1);
}

// ─── Search scope toggles ─────────────────────────────

function getCacheSearchScope() {
    var el = document.getElementById('cache_search_scope');
    if (!el) return 'all';
    return (el.value || 'all').trim() || 'all';
}

function resetSearchScope() {
    var el = document.getElementById('cache_search_scope');
    if (el) el.value = 'all';
}

function cacheClearFilter() {
    document.getElementById('cache_keyword').value = '';
    resetCacheCategories();
    resetCacheLanguage();
    resetSearchScope();
    _cachePage = 1;
    loadCachePage(1);
}

// ─── Crawl dialog category toggles ────────────────────────

async function loadCrawlQueue() {
    var el = document.getElementById('crawl_queue_list');
    if (!el) return;
    var res = await api('crawl_queue');
    if (!res.ok) {
        el.innerHTML = '<span class="text-danger">' + escapeHtml(res.error || '队列读取失败') + '</span>';
        return;
    }
    var jobs = res.jobs || [];
    if (!jobs.length) {
        el.innerHTML = '<span class="text-muted">暂无任务</span>';
        return;
    }
    var labels = { pending:'排队中', running:'执行中', cancel_requested:'停止中' };
    var colors = { pending:'warning', running:'primary', cancel_requested:'danger' };
    el.innerHTML = '<div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">' +
        '<thead><tr><th>顺序</th><th>状态</th><th>关键词</th><th>语言</th><th>创建时间</th><th></th></tr></thead><tbody>' +
        jobs.map(function(job, index) {
            var statusText = labels[job.status] || job.status;
            var canStop = job.status === 'pending' || job.status === 'running';
            return '<tr><td title="任务 #' + job.id + '">' + (index + 1) + '</td>' +
                '<td><span class="badge bg-' + (colors[job.status] || 'secondary') + '">' + escapeHtml(statusText) + '</span></td>' +
                '<td class="text-break">' + escapeHtml(job.query || '') + '</td>' +
                '<td class="text-break">' + escapeHtml(job.languages || '全部') + '</td>' +
                '<td class="text-nowrap">' + escapeHtml(job.created_at || '') + '</td>' +
                '<td>' + (canStop ? '<button class="btn btn-sm btn-outline-danger" onclick="stopCrawlJob(' + job.id + ')"><i class="fas fa-stop"></i></button>' : '') + '</td></tr>';
        }).join('') + '</tbody></table></div>';
}

async function stopCrawlJob(jobId) {
    if (!await confirmDialog({ title: '停止爬取任务', message: '只停止任务 #' + jobId + '，队列中的其他任务会继续执行。', okText: '停止', okClass: 'btn-danger' })) return;
    var res = await api('stop_crawl', { form: { action: 'stop_crawl', job_id: jobId } });
    showToast(res.ok ? '停止请求已提交' : (res.error || '停止失败'), res.ok ? 'success' : 'danger');
    loadCrawlQueue();
}
// ─── Crawl action ─────────────────────────────────────────

async function startCrawl() {
    var query = document.getElementById('crawl_keyword').value.trim();
    if (!query) { showToast('请输入爬取关键词', 'warning'); return; }
    var force = document.getElementById('crawl_force').classList.contains('active');
    var allBtn = document.querySelector('#crawl_category_tags .cat-tag[data-cat="all"]');
    var categories = (allBtn && allBtn.classList.contains('active')) ? 'all' : [];
    if (categories !== 'all') {
        document.querySelectorAll('#crawl_category_tags .cat-tag.active[data-cat]').forEach(function(t) {
            if (t.dataset.cat !== 'all') categories.push(t.dataset.cat);
        });
        categories = categories.join(',');
    }
    var form = { action: 'crawl', source: 'exhentai', query: query, force: force ? '1' : '' };
    if (categories) form.categories = categories;
    var langs = getCrawlSelectedLanguages();
    if (langs && langs.length) form.languages = langs.join(',');
    showToast('正在启动爬取任务...', 'info');
    var res = await api('crawl', { form: form });
    if (res.ok) {
        showToast('爬取任务已加入队列，当前排队位置：' + (res.position || 1), 'success');
        loadCrawlQueue();
        _crawlActive = true;
        _crawlEverSeen = false;
        startProgressPoller();
    } else if (res.error && res.error.indexOf('已有爬取任务') !== -1) {
        showToast(res.error, 'warning');
    } else {
        showToast(res.error || '启动失败', 'danger');
    }
}

async function clearCrawlLog() {
    if (!await confirmDialog({ title: '清理工作文件', message: '确定清理所有工作文件吗？' })) return;
    var res = await api('clear_log', { form: { action: 'clear_log' } });
    showToast(res.ok ? '已清理' : (res.error || '清理失败'), res.ok ? 'success' : 'danger');
}

// ─── Single download from cache ───────────────────────────

async function cacheDownloadSingle(sid) {
    if (!sid) return;
    var url = 'https://exhentai.org/g/' + sid + '/';
    if (!await confirmDialog({ title: '下载画廊', message: '确定下载这个画廊吗？', detail: url })) return;
    clearOutput('dl_output');
    document.getElementById('dl_output').classList.add('show');
    document.getElementById('dl_output').innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>下载中...';
    trackDownloadProgress('exhentai', sid);
    var res = await api('download', { form: { action: 'download', url: url } });
    clearDownloadProgress();
    showOutput('dl_output', res.output || '下载完成', !res.ok);
    if (res.ok) {
        showToast('下载成功!', 'success');
        await loadCachePage(_cachePage);
    }
}

async function cacheDeleteItem(sid) {
    if (!sid) return;
    if (!await confirmDialog({ title: '删除缓存记录', message: '确定删除这条缓存记录吗？', detail: '仅删除缓存索引，不影响已下载的文件。' })) return;
    var res = await api('delete_cache', { form: { action: 'delete_cache', source: 'exhentai', source_id: sid } });
    if (res.ok) {
        showToast('缓存已删除', 'success');
        await loadCachePage(_cachePage);
    } else {
        showToast(res.error || '删除失败', 'danger');
    }
}

// ─── Saved Search Presets ─────────────────────────────────

async function saveSearchPreset() {
    var keyword = document.getElementById('crawl_keyword').value.trim();
    var cats = getCrawlSelectedCategories();
    var langs = getCrawlSelectedLanguages();
    var force = document.getElementById('crawl_force').classList.contains('active');
    var defaultName = keyword || '未命名';
    if (keyword) {
        var translated = await api('translate_search_preset_name', {
            form: { action: 'translate_search_preset_name', query: keyword }
        });
        if (translated.ok && translated.name) defaultName = translated.name;
    }
    var name = await promptDialog({ title: '保存检索条件', message: '为当前检索条件命名：', defaultValue: defaultName });
    if (!name) return;
    var res = await api('save_search_preset', {
        form: {
            action: 'save_search_preset',
            name: name,
            keyword: keyword,
            categories: cats ? JSON.stringify(cats) : '',
            languages: langs ? JSON.stringify(langs) : '',
            force: force ? '1' : '',
        }
    });
    if (res.ok) {
        showToast('检索条件已保存', 'success');
        await loadSearchPresets();
    } else {
        showToast(res.error || '保存失败', 'danger');
    }
}

var _bookmarkCollapsed = false;

function toggleBookmarkCollapse() {
    _bookmarkCollapsed = !_bookmarkCollapsed;
    var row = document.getElementById('saved_presets_row');
    var icon = document.getElementById('bookmark_collapse_icon');
    if (_bookmarkCollapsed) {
        row.classList.add('collapsed');
        icon.className = 'fas fa-chevron-down';
    } else {
        row.classList.remove('collapsed');
        icon.className = 'fas fa-chevron-up';
    }
}

async function loadSearchPresets() {
    var row = document.getElementById('saved_presets_row');
    var count = document.getElementById('bookmark_count');
    if (!row) return;
    _presetsDirty = false;
    var res = await api('list_search_presets', { params: { action: 'list_search_presets' } });
    if (!res.ok || !res.presets || res.presets.length === 0) {
        row.innerHTML = '';
        if (count) count.textContent = '0';
        return;
    }
    if (count) count.textContent = res.presets.length;
    var html = '<div class="d-inline-flex flex-wrap gap-1 align-items-center">';
    res.presets.forEach(function(p) {
        var cats = p.categories || '';
        var force = p.force_crawl ? ' (强制)' : '';
        var detail = p.keyword;
        if (cats) detail += ' | ' + cats;
        if (p.languages) detail += ' | ' + p.languages;
        html += '<span class="saved-search-tag" onclick="applySearchPreset(\'' + escapeAttr(p.name) + '\')" title="' + escapeAttr(detail) + '">' +
            '<i class="far fa-bookmark me-1" style="font-size:.65rem"></i>' + escapeHtml(p.name) + force +
            '<span class="saved-search-del" onclick="event.stopPropagation();deleteSearchPreset(' + p.id + ')" title="删除">&times;</span>' +
            '</span>';
    });
    html += '</div>';
    row.innerHTML = html;
    if (_bookmarkCollapsed) row.classList.add('collapsed');
}

async function applySearchPreset(name) {
    var res = await api('list_search_presets', { params: { action: 'list_search_presets' } });
    if (!res.ok || !res.presets) return;
    var preset = res.presets.find(function(p) { return p.name === name; });
    if (!preset) { showToast('未找到该预设', 'warning'); return; }
    // 书签只恢复爬取侧控件，不影响本地浏览筛选
    document.getElementById('crawl_keyword').value = preset.keyword || '';
    document.getElementById('crawl_force').classList.toggle('active', !!preset.force_crawl);
    var cats = preset.categories ? preset.categories.split(',').map(function(s) { return s.trim(); }).filter(function(s) { return s; }) : [];
    _applyCrawlCategoryTags(cats);
    // 旧预设无 languages 字段时用默认（中日+speechless+text cleaned），空串表示不限制
    var presetLangs;
    if (preset.languages === null || preset.languages === undefined) {
        presetLangs = LANG_DEFAULTS.slice();
    } else {
        presetLangs = preset.languages.split(',').map(function(s) { return s.trim(); }).filter(function(s) { return s; });
    }
    _applyLanguageTags(document.getElementById('crawl_language_tags'), _crawlLanguages, presetLangs);
}

async function deleteSearchPreset(id) {
    if (!await confirmDialog({ title: '删除预设', message: '确定删除这个检索条件预设吗？' })) return;
    var res = await api('delete_search_preset', { form: { action: 'delete_search_preset', id: id } });
    if (res.ok) {
        showToast('已删除', 'success');
        await loadSearchPresets();
    } else {
        showToast(res.error || '删除失败', 'danger');
    }
}

// ─── Batch Delete ────────────────────────────────────────────

function toggleCacheSelect(sid) {
    if (!sid) return;
    if (_selectedIds.has(sid)) _selectedIds.delete(sid);
    else _selectedIds.add(sid);
    updateCacheCardState(sid);
    updateBatchBar();
}

// 点封面切换选中；点到盖板里的按钮/链接时放行（记忆教训：别用 stopPropagation 砍掉整卡入口）
// 缓存卡页数胶囊：单击=打开详情弹窗；长按 500ms=展开/收起盖板（触屏看下载与原地址按钮）。
// 用 pointer 事件统一鼠标与触摸；长按后抑制随后的单击；滚动导致的 pointercancel 只取消计时。
var _pcTimer = null;
var _pcLongPressed = false;
var _pcEl = null;
var _PC_LONG_MS = 500;

function cachePageCountTap(el) {
    var card = el && el.closest ? el.closest('.gallery-card') : null;
    if (!card) return;
    var idx = parseInt(el.dataset.idx, 10);
    if (isNaN(idx)) return;
    if (typeof showCacheDetail === 'function') showCacheDetail(idx);
}

function cachePageCountDown(ev, el) {
    if (ev) {
        ev.stopPropagation();
        if (ev.pointerType === 'mouse' && ev.button !== 0) return;
    }
    _pcEl = el;
    _pcLongPressed = false;
    if (_pcTimer) { clearTimeout(_pcTimer); }
    _pcTimer = setTimeout(function () {
        _pcTimer = null;
        _pcLongPressed = true;
        toggleCacheCardOpen(null, el);
    }, _PC_LONG_MS);
}

function cachePageCountUp(ev, el) {
    if (ev) ev.stopPropagation();
    if (_pcTimer) { clearTimeout(_pcTimer); _pcTimer = null; }
    if (_pcEl !== el) { _pcEl = null; return; }
    var wasLong = _pcLongPressed;
    _pcLongPressed = false;
    _pcEl = null;
    if (wasLong) return;   // 长按已处理，抑制单击
    cachePageCountTap(el);
}

function cachePageCountCancel(ev, el) {
    if (ev) ev.stopPropagation();
    if (_pcTimer) { clearTimeout(_pcTimer); _pcTimer = null; }
    if (_pcEl === el) { _pcEl = null; _pcLongPressed = false; }
}

// 缓存卡：点页数胶囊切换盖板（data-open）。触屏没有 hover，靠这个入口展开明细再点标题看详情；
// 桌面点一下会把盖板钉住（鼠标移开不收起），再点收起。打开一张时互斥关闭其他卡。
function toggleCacheCardOpen(ev, el) {
    if (ev) {
        ev.preventDefault();
        ev.stopPropagation();
    }
    var card = el && el.closest ? el.closest('.gallery-card') : null;
    if (!card) return;
    var willOpen = card.getAttribute('data-open') !== 'true';
    var cards = document.querySelectorAll('#cache_grid .gallery-card[data-open="true"]');
    for (var i = 0; i < cards.length; i++) {
        if (cards[i] === card) continue;
        cards[i].removeAttribute('data-open');
        var prevBtn = cards[i].querySelector('.cache-page-count');
        if (prevBtn) prevBtn.setAttribute('aria-expanded', 'false');
    }
    if (willOpen) {
        card.setAttribute('data-open', 'true');
        el.setAttribute('aria-expanded', 'true');
    } else {
        card.removeAttribute('data-open');
        el.setAttribute('aria-expanded', 'false');
    }
}

function cacheCardClick(ev, sid) {
    if (ev && ev.target && ev.target.closest && ev.target.closest('a,button,input,label,.cache-page-count')) return;
    toggleCacheSelect(sid);
}

function updateCacheCardState(sid) {
    var cards = document.querySelectorAll('#cache_grid .gallery-card');
    var on = _selectedIds.has(sid);
    for (var i = 0; i < cards.length; i++) {
        if (cards[i].getAttribute('data-sid') !== sid) continue;
        cards[i].classList.toggle('is-selected', on);
        var w = cards[i].querySelector('.card-img-wrapper');
        if (w) w.setAttribute('aria-pressed', on ? 'true' : 'false');
        break;
    }
}

function toggleSelectAllCache() {
    var allSel = _cacheResults.length > 0 && _selectedIds.size === _cacheResults.length;
    selectAllCache(!allSel);
}

function selectAllCache(checked) {
    _selectedIds.clear();
    if (checked) _cacheResults.forEach(function(g) { _selectedIds.add(g.source_id); });
    updateBatchBar();
    renderCacheGrid();
}

function clearCacheSelection() {
    _selectedIds.clear();
    updateBatchBar();
    renderCacheGrid();
}

function updateBatchBar() {
    var bar = document.getElementById('cache_batch_bar');
    if (!bar) return;
    var hasSel = _selectedIds.size > 0;
    var allSelected = _cacheResults.length > 0 && _selectedIds.size === _cacheResults.length;
    var countEl = document.getElementById('batch_count');
    var delBtn = bar.querySelector('.btn-outline-danger');
    var dlBtn = bar.querySelector('.btn-outline-primary');
    var cancelBtn = bar.querySelector('.btn-outline-secondary');
    var selectAllBtn = bar.querySelector('#cache_select_all');
    if (countEl) countEl.textContent = hasSel ? '已选 ' + _selectedIds.size + '/' + _cacheResults.length + ' 项' : '未选中';
    if (delBtn) delBtn.disabled = !hasSel;
    if (dlBtn) dlBtn.disabled = !hasSel;
    if (cancelBtn) cancelBtn.classList.toggle('d-none', !hasSel);
    if (selectAllBtn) selectAllBtn.textContent = allSelected ? '取消全选' : '全选';
}

async function batchDeleteCache() {
    if (_selectedIds.size === 0) { showToast('请先选择项目', 'warning'); return; }
    if (!await confirmDialog({ title: '批量删除', message: '确定删除选中的 ' + _selectedIds.size + ' 条缓存记录吗？', detail: '仅删除缓存索引，不影响已下载的文件。' })) return;
    var ids = Array.from(_selectedIds);
    var res = await api('batch_delete_cache', { form: { action: 'batch_delete_cache', ids: JSON.stringify(ids) } });
    if (res.ok) {
        showToast('已删除 ' + (res.deleted || ids.length) + ' 条记录', 'success');
        _selectedIds.clear();
        await loadCachePage(_cachePage);
    } else {
        showToast(res.error || '删除失败', 'danger');
    }
}

async function cacheBatchDownload() {
    if (_selectedIds.size === 0) { showToast('请先选择项目', 'warning'); return; }
    var urls = [];
    _cacheResults.forEach(function(g) {
        if (_selectedIds.has(g.source_id)) {
            if (g.source === 'exhentai') urls.push('https://exhentai.org/g/' + g.source_id + '/');
            else if (g.source === 'nhentai') urls.push('https://nhentai.net/g/' + g.source_id + '/');
        }
    });
    if (urls.length === 0) { showToast('无法构建下载链接', 'warning'); return; }
    if (!await confirmDialog({ title: '批量下载', message: '确定下载选中的 ' + urls.length + ' 个画廊吗？' })) return;
    document.getElementById('batch_urls').value = urls.join('\n');
    var tabEl = document.querySelector('[data-bs-target="#download"]');
    if (tabEl) { var tab = new bootstrap.Tab(tabEl); tab.show(); }
    doBatchDownload();
}

// ─── 校对 ───

function renderVerifyStatus(data) {
    var el = document.getElementById('verify_progress');
    if (!el) return;
    if (!data || !data.running || !data.progress) {
        el.classList.remove('show');
        el.innerHTML = '';
        document.getElementById('verify_start_btn')?.classList.remove('d-none');
        document.getElementById('verify_stop_btn')?.classList.add('d-none');
        return;
    }
    document.getElementById('verify_start_btn')?.classList.add('d-none');
    document.getElementById('verify_stop_btn')?.classList.remove('d-none');
    el.classList.add('show');

    var p = data.progress;
    var total = parseInt(p.total_pages, 10) || 0;
    var cur = parseInt(p.current, 10) || 0;
    var pct = total > 0 ? Math.min(100, Math.round(cur / total * 100)) : 0;
    var msg = escapeHtml(p.message || '');
    var isWaiting = p.status === 'waiting';
    var barColor = isWaiting ? '#6c757d' : '#0d6efd';
    el.innerHTML = '<div class="mb-1 small">' + msg + '</div>' +
        '<div class="progress" style="height:8px"><div class="progress-bar progress-bar-striped progress-bar-animated" style="width:' + pct + '%;background:' + barColor + '">' + pct + '%</div></div>';
}

async function startVerify() {
    var source = 'exhentai';
    var res = await api('start_verify', { form: { action: 'start_verify', source: source } });
    if (res.ok) {
        showToast(res.output || '校对任务已启动', 'success');
        renderVerifyStatus({ running: true, progress: { total_pages: 0, current: 0, message: '启动中...', status: 'running' } });
    } else {
        showToast(res.error || res.output || '启动失败', 'danger');
    }
}

async function stopVerify() {
    if (!await confirmDialog({ title: '终止校对', message: '确定终止正在运行的校对任务吗？', okText: '终止', okClass: 'btn-danger' })) return;
    await api('stop_verify', { form: { action: 'stop_verify', source: 'exhentai' } });
    renderVerifyStatus(null);
}

function addTagToCacheSearch(type, rawName, nameCn) {
    // 把 popup 点的标签累加到缓存检索框（AND 关系用逗号分隔），scope 根据标签 type 设定下拉框
    // —— 显式触发搜索：仅修改输入框/下拉，不自动调用 cacheSearch()，等用户点"筛选"按钮或按 Enter（避免 NAS/大库点 tag 时强制 4s+ 延迟）
    var input = document.getElementById('cache_keyword');
    var scopeSel = document.getElementById('cache_search_scope');
    var value = (nameCn && nameCn.trim()) ? nameCn.trim() : (rawName || '').trim();
    if (!value) return;
    // 1) scope 设定（只在当前 scope 仍是默认 all 时覆盖；用户手动改过就保留）
    if (scopeSel && scopeSel.value === 'all') {
        var CONTENT_TYPES = new Set(['male','female','parody','character','mixed','other','language','category','cosplayer']);
        if (type === 'artist' || type === 'group') scopeSel.value = 'author';
        else if (CONTENT_TYPES.has(type)) scopeSel.value = (nameCn && nameCn.trim()) ? 'tags_cn' : 'tags';
    }
    // 2) 去重 + 累加（用逗号做 AND 分隔符）
    var parts = input.value.split(/[\s]*[,;，&][\s]*|[\s]{2,}/).map(function (s) { return s.trim(); }).filter(Boolean);
    var exists = false;
    for (var i = 0; i < parts.length; i++) {
        if (parts[i].toLowerCase() === value.toLowerCase()) { exists = true; break; }
    }
    if (!exists) parts.push(value);
    input.value = parts.join(', ');
    // —— 不再自动触发 cacheSearch() + 不关弹窗，允许用户连续点多个 tag 后手动按"筛选"
    //    用户如果想立刻搜，直接按 Enter 或点"筛选"按钮即可（符合 project_memory 显式触发原则）
}

// ─── Detail Popup ─────────────────────────────────────────

function showCacheDetail(idx) {
    var gallery = _cacheResults[idx];
    if (!gallery) return;

    var catColor = CAT_COLORS[gallery.category] || '#6c757d';
    var langColor = { 'japanese': '#0dcaf0', 'chinese': '#dc3545' };
    var lang = gallery.language || '';
    var langColorVal = langColor[lang.toLowerCase()] || '#6b7280';

    var titleEl = document.getElementById('cache_detail_title');
    var bodyEl = document.getElementById('cache_detail_body');
    if (!bodyEl) return;
    var detailTitles = getCacheDisplayTitles(gallery);
    if (titleEl) titleEl.textContent = detailTitles.primary;

    // 分类/语言走跨页统一的译名函数（gallery.js 里的 compactGalleryCategory/Language），
    // 缺失时退回原文，避免图库页有依赖顺序导致这里报错
    var compactCat = function (v) {
        return (typeof compactGalleryCategory === 'function') ? compactGalleryCategory(v) : (v || '');
    };
    var compactLang = function (v) {
        if (typeof compactGalleryLanguage === 'function') {
            var c = compactGalleryLanguage(v);
            return ({ '日': '日语', '中': '中文', '无字': '无字', '去字': '去字' })[c] || c;
        }
        return v || '';
    };

    // tags 已从列表接口剥离（占响应体积 75%），先渲染骨架，再按需拉这一条的完整字段
    bodyEl.innerHTML =
        '<div class="row g-3">' +
        '<div class="col-md-4">' +
        (gallery.thumb_url
            ? '<div style="background:#1a1a1a;border-radius:0.375rem;display:flex;align-items:center;justify-content:center;min-height:200px"><img src="' + escapeAttr(gallery.thumb_url) + '" class="img-fluid rounded" alt="cover" style="max-width:100%;max-height:400px;object-fit:contain"></div>'
            : '<div style="aspect-ratio:3/4;background:#f0f0f0;display:flex;align-items:center;justify-content:center;color:#ccc;font-size:3rem"><i class="far fa-image"></i></div>') +
        '</div>' +
        '<div class="col-md-8">' +
        '<table class="table table-sm table-borderless mb-0">' +
        '<tr><td class="text-muted" style="width:80px">标题</td><td>' + escapeHtml(detailTitles.primary) + '</td></tr>' +
        (detailTitles.secondary ? '<tr><td class="text-muted">原标题</td><td><small class="text-muted">' + escapeHtml(detailTitles.secondary) + '</small></td></tr>' : '') +
        (gallery.artist ? '<tr><td class="text-muted">作者</td><td>' + escapeHtml(gallery.artist) + '</td></tr>' : '') +
        (gallery.group_name ? '<tr><td class="text-muted">社团</td><td>' + escapeHtml(gallery.group_name) + '</td></tr>' : '') +
        '<tr><td class="text-muted">分类</td><td><span class="cache-tag-badge cache-tag-static" style="--tag-c:' + catColor + '">' + escapeHtml(compactCat(gallery.category)) + '</span></td></tr>' +
        (lang ? '<tr><td class="text-muted">语言</td><td><span class="cache-tag-badge cache-tag-static" style="--tag-c:' + langColorVal + '">' + escapeHtml(compactLang(lang)) + '</span><small class="text-muted ms-2">' + escapeHtml(lang) + '</small></td></tr>' : '') +
        '<tr><td class="text-muted">页数</td><td>' + (gallery.total_pages || 0) + 'p</td></tr>' +
        (gallery.uploaded_at ? '<tr><td class="text-muted">上传日期</td><td>' + escapeHtml(gallery.uploaded_at) + '</td></tr>' : '') +
        '<tr><td class="text-muted">下载状态</td><td>' + (gallery.is_local ? '<span class="text-success"><i class="fas fa-check me-1"></i>已下载</span>' : '<span class="text-muted">未下载</span>') + '</td></tr>' +
        '</table>' +
        '<div class="mt-2 pt-2 border-top" id="cache_detail_tags"><span class="text-muted small"><i class="fas fa-spinner fa-spin me-1"></i>标签加载中…</span></div>' +
        '</div>' +
        '</div>';

    var modalEl = document.getElementById('cache_detail_modal');
    if (modalEl && typeof bootstrap !== 'undefined') {
        var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        modal.show();
    }

    // 按需取 tags/tags_cn（也用返回值校正 is_local，列表里的标记可能是几分钟前的）
    var reqSid = gallery.source_id;
    fetch(API + '?action=cache_detail&source=' + encodeURIComponent(gallery.source || 'exhentai') +
          '&source_id=' + encodeURIComponent(reqSid))
        .then(function (r) { return r.json(); })
        .then(function (res) {
            var box = document.getElementById('cache_detail_tags');
            if (!box) return;                       // 弹窗已关或已切换
            var g2 = (res && res.ok && res.gallery) || null;
            if (!g2) {
                box.innerHTML = '<span class="text-danger small">标签加载失败' +
                    (res && res.error ? '：' + escapeHtml(res.error) : '') + '</span>';
                return;
            }
            if (g2.is_local !== undefined && g2.is_local !== gallery.is_local) {
                gallery.is_local = g2.is_local;
                if (typeof updateCacheCardState === 'function') updateCacheCardState(reqSid);
            }
            var grouped = parseGalleryTagsForDisplay(g2.tags_cn || g2.tags);
            if (grouped && g2.category) { delete grouped['category']; }
            if (!grouped || Object.keys(grouped).length === 0) {
                box.innerHTML = '<span class="text-muted small">无标签</span>';
                return;
            }
            var typeLabels = { 'artist':'作者', 'parody':'原作', 'character':'角色', 'group':'社团', 'male':'男性', 'female':'女性', 'language':'语言', 'category':'分类', 'mixed':'混合', 'cosplayer':'Coser', 'other':'其他' };
            var typeColors = { 'artist':'#e74c3c', 'male':'#3498db', 'female':'#e91e63', 'parody':'#9b59b6', 'character':'#27ae60', 'group':'#f39c12', 'language':'#0dcaf0', 'category':'#95a5a6', 'mixed':'#607d8b', 'cosplayer':'#00bcd4', 'other':'#6b7280' };
            var order = ['parody', 'character', 'artist', 'group', 'male', 'female', 'cosplayer', 'mixed', 'language', 'category', 'other'];
            // 每类一行，行内 flex 换行：行高由 badge 自身高度决定。
            // 原来用 inline + 父级 line-height 19.5px，badge 实际 23px，每行少算 3.5px，多行累积成垂直重叠。
            box.className = 'cache-tag-list';
            box.innerHTML = order.map(function (type) {
                if (!grouped[type] || grouped[type].length === 0) return '';
                var color = typeColors[type] || '#6b7280';
                var label = typeLabels[type] || type;
                var badges = grouped[type].map(function (tag) {
                    var display = tag.display || tag.cn || tag.raw;
                    var tooltip = tag.tooltip || display;
                    var cnArg = tag.cn || (tag.display && tag.display !== tag.raw ? tag.display : '');
                    return '<span class="cache-tag-badge" style="--tag-c:' + color + '" title="' + escapeAttr(tooltip) + '" onclick="addTagToCacheSearch(\'' + escapeAttr(tag.type) + '\',\'' + escapeAttr(tag.raw) + '\',\'' + escapeAttr(cnArg) + '\')">' + escapeHtml(display) + '</span>';
                }).join('');
                return '<div class="cache-tag-row"><span class="cache-tag-type" style="--tag-c:' + color + '">' + label + ':</span>' + badges + '</div>';
            }).filter(function (s) { return s; }).join('');
        })
        .catch(function (e) {
            var box = document.getElementById('cache_detail_tags');
            if (box) box.innerHTML = '<span class="text-danger small">标签加载失败：' + escapeHtml(e.message || String(e)) + '</span>';
        });
}

async function pollVerifyStatus() {
    var data = await api('verify_status&source=exhentai');
    pollVerifyStatus._running = data && data.running;
    renderVerifyStatus(data);
}
