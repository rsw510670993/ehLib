<?php
// 生产口径：错误只进 error_log，不进响应体 —— warning/fatal 混进 JSON 会让前端 JSON.parse 直接失败
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
// 2026-11-27：移除 `Access-Control-Allow-Origin: *`。它让任意公网页面都能 fetch 本站 api 并读取响应体，
// 配上 get_config 返回明文 cookie，等于给所有网页开了一条凭据读取通道。本站与前端同源，不需要 CORS 头。

// 数组参数一律拒绝：交给 PHP 类型系统会抛 TypeError（explode/trim 等），而 TypeError 不被 catch (Exception) 捕获，
// 结果是一条非 JSON 的 Fatal 响应 + HTTP 200，前端拿到空数据却不知道原因
foreach (['_GET', '_POST'] as $__bagName) {
    $__bag = $GLOBALS[$__bagName];
    if (!is_array($__bag)) continue;
    foreach ($__bag as $__k => $__v) {
        if (is_array($__v)) {
            // 用 200 + ok:false 而不是 400：nginx 会用自定义错误页替换 4xx 的响应体，前端就拿不到原因了
            echo json_encode(['ok' => false, 'error' => '参数必须是标量: ' . $__k], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
}
unset($__bagName, $__bag, $__k, $__v);

$action = $_POST['action'] ?? $_GET['action'] ?? '';

// ── 写操作门禁（2026-11-27）──────────────────────────────────────────────
// 原先 67 个 action 全部可 GET 触发：任意外部页面写一个 <img src="...?action=delete_gallery&...">
// 就能让浏览器替他执行删除。前端所有写类调用本来就走 POST（core.js 的 api() 在有 form/body 时 method=POST），
// 所以这里禁 GET 是零前端改动的。
$__readOnly = false;
foreach (['cache_', 'get_', 'list_', 'serve_'] as $__p) {
    if (strncmp($action, $__p, strlen($__p)) === 0) { $__readOnly = true; break; }
}
if (!$__readOnly && in_array($action, [
    'crawl_history', 'crawl_queue', 'crawl_worker_runtime_status', 'retry_status',
    'verify_status', 'export', 'translate_tag', 'parse_cookie_string',
], true)) {
    $__readOnly = true;
}
if (!$__readOnly && $action !== '' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    echo json_encode(['ok' => false, 'error' => '写操作必须使用 POST: ' . $action], JSON_UNESCAPED_UNICODE);
    exit;
}
// 跨站请求：浏览器带 Origin 时必须与本站 Host 同源。内网可能用 IP / 主机名 / 反代域名访问，所以只比 host 部分。
$__origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($__origin !== '') {
    $__oHost = strtolower((string)parse_url($__origin, PHP_URL_HOST));
    $__sHost = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    if ($__oHost !== '' && $__oHost !== $__sHost) {
        echo json_encode(['ok' => false, 'error' => '跨站请求被拒绝'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
unset($__readOnly, $__p, $__origin, $__oHost, $__sHost);

$root = realpath(__DIR__ . '/..');
if (DIRECTORY_SEPARATOR === '\\') {
    $venv_python = $root . '/venv/Scripts/python.exe';
} else {
    $venv_python = $root . '/venv/bin/python';
}
$python = is_file($venv_python) ? $venv_python : (DIRECTORY_SEPARATOR === '\\' ? 'python' : 'python3');

function json_exit($data, $ok = true) {
    $data['ok'] = $ok;
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function error_exit($msg) {
    json_exit(['error' => $msg], false);
}

// ─── 列表 total 缓存 ───
// COUNT(*) 实测占 cache_search 单次耗时 50–62%（54–70ms），而 search_cache 只在爬取/删除/黑名单变更时变动。
// 按「WHERE 条件指纹」缓存 300 秒，变更时调 _total_cache_purge() 主动清空。
function _total_cache_dir($root) {
    $d = $root . '/data/cache_total';
    if (!is_dir($d)) { @mkdir($d, 0777, true); }
    return $d;
}
function _total_cache_get($root, $key) {
    $f = _total_cache_dir($root) . '/' . $key . '.json';
    if (!is_file($f)) return null;
    $raw = @file_get_contents($f);
    if ($raw === false || $raw === '') return null;
    $j = json_decode($raw, true);
    if (!is_array($j) || !isset($j['total'], $j['ts'])) return null;
    if (time() - (int)$j['ts'] > 300) return null;
    return (int)$j['total'];
}
function _total_cache_set($root, $key, $total) {
    $f = _total_cache_dir($root) . '/' . $key . '.json';
    @file_put_contents($f, json_encode(['total' => (int)$total, 'ts' => time()]), LOCK_EX);
}
function _total_cache_purge($root) {
    $d = $root . '/data/cache_total';
    if (!is_dir($d)) return 0;
    $n = 0;
    foreach ((array)@glob($d . '/*.json') as $f) { if (@unlink($f)) $n++; }
    return $n;
}

// ─── Word-boundary match helpers v6 (bounded per-token/per-field PCRE patterns) ───
//
// 核心设计：SQL LIKE 只负责缩小候选集；PHP 按关键词、按字段运行有界正则。
// 同一关键词可命中任一允许字段，多个关键词必须全部命中，避免旧版 PCRE 编译超长组合正则失败。
//
//  词边界 (strict_token):
//    * 字母/数字/罗马音 token：  (?<![A-Za-z0-9_-])X(?![A-Za-z0-9_-])
//    * 日文假名/汉字 token：无词边界，直接包含匹配即可
//
//  非内容命名空间排除 (tags/tags_cn scope)：用「负向前瞻 + 两种字段顺序」写成一个单正则
function _has_ascii($s) {
    return (bool)preg_match('/[A-Za-z0-9]/', (string)$s);
}
function _regexp_safe($s) {
    static $special = ['\\','^','$','.','[',']','|','(',')','?','*','+','{','}','/'];
    $out = '';
    foreach (str_split((string)$s) as $c) {
        $out .= in_array($c, $special, true) ? '\\' . $c : $c;
    }
    return $out;
}
function _strict_token_safe($needle) {
    $safe = _regexp_safe(trim((string)$needle));
    if ($safe === '') return '';
    if (_has_ascii($needle)) {
        return '(?<![A-Za-z0-9_\-])' . $safe . '(?![A-Za-z0-9_\-])';
    }
    return $safe;
}
/** Split query into AND tokens. Separators: [ , ; ， & ] + 双空格 + CJK与任意词之间的单空格 */
function _split_and_tokens($kw) {
    $raw = trim((string)$kw);
    if ($raw === '') return [];
    $parts = preg_split('/[\s]*[,;，&][\s]*|[\s]{2,}|(?<=[^\x00-\x7F])[\s]+|[\s]+(?=[^\x00-\x7F])/u', $raw);
    $out = [];
    foreach ($parts as $p) {
        $t = trim((string)$p);
        if ($t !== '') $out[] = $t;
    }
    if (empty($out)) $out[] = $raw;
    return array_values(array_unique($out));
}
// ——————— 单 token pattern factory (返回纯 pattern 字符串) ———————
const _NON_CONTENT_TYPES = ['artist','group','cosplayer','language'];
/**
 * 内容类 tag pattern: 在一个 JSON entry `{...}` 内，type 不是非内容命名空间 且 name 或 name_cn 命中 token
 * 支持 type 在前或 name/name_cn 在前两种字段顺序
 */
function _pattern_content_tag($needle) {
    $n = trim((string)$needle);
    if ($n === '') return '^$';
    $ns = _strict_token_safe($n);
    $alt = implode('|', array_map('_regexp_safe', _NON_CONTENT_TYPES));
    $type_ok  = '"type"\s*:\s*"(?!(?:'.$alt.')")[^"]+"';
    $name_hit    = '"name"\s*:\s*"[^"]*' . $ns . '[^"]*"';
    $name_cn_hit = '"name_cn"\s*:\s*"[^"]*' . $ns . '[^"]*"';
    $any_name = '(?:' . $name_hit . '|' . $name_cn_hit . ')';
    return
        '\{' .
        '(?:' .
          '[^{}]{0,320}' . $type_ok . '[^{}]{0,320}' . $any_name .
          '|' .
          '[^{}]{0,320}' . $any_name . '[^{}]{0,320}' . $type_ok .
        ')' .
        '[^{}]{0,320}' .
        '\}';
}
/**
 * 作者 JSON 模式：在一个 entry 内 type=artist 且 name 或 name_cn 命中 token
 */
function _pattern_json_author($needle) {
    $n = trim((string)$needle);
    if ($n === '') return '^$';
    $ns = _strict_token_safe($n);
    $type_artist = '"type"\s*:\s*"artist"';
    $name_hit    = '"name"\s*:\s*"[^"]*' . $ns . '[^"]*"';
    $name_cn_hit = '"name_cn"\s*:\s*"[^"]*' . $ns . '[^"]*"';
    $any_name = '(?:' . $name_hit . '|' . $name_cn_hit . ')';
    return
        '\{' .
        '(?:' .
          '[^{}]{0,320}' . $type_artist . '[^{}]{0,320}' . $any_name .
          '|' .
          '[^{}]{0,320}' . $any_name . '[^{}]{0,320}' . $type_artist .
        ')' .
        '[^{}]{0,320}' .
        '\}';
}
/** sc.artist 列多值分隔匹配 */
function _pattern_artist_col($needle) {
    $n = trim((string)$needle);
    if ($n === '') return '^$';
    $safe = _regexp_safe($n);
    $sep = '(?:^|[\s,;&|\/]+)';
    return $sep . $safe . '(?=[\s,;&|\/]+|$)';
}
/** title / title_jp 列单 pattern */
function _pattern_title_col($needle) {
    $n = trim((string)$needle);
    if ($n === '') return '^$';
    return _strict_token_safe($n);
}
// ——————— pattern 列表合并 (OR merge / AND lookahead merge) ———————
/** 多个 patterns 用 OR 合并 → 1 次 REGEXP 调 用 */
function _merge_or_patterns(array $patterns) {
    $patterns = array_values(array_filter($patterns, function($p){ return $p !== '' && $p !== null; }));
    if (count($patterns) === 0) return '';
    if (count($patterns) === 1)  return $patterns[0];
    $wrapped = [];
    foreach ($patterns as $p) $wrapped[] = '(?:' . $p . ')';
    return implode('|', $wrapped);
}
/** 多个 patterns 用 AND 合并 (前瞻断言) → 仍只 1 次 REGEXP 调用 */
function _merge_and_patterns(array $patterns) {
    $patterns = array_values(array_filter($patterns, function($p){ return $p !== '' && $p !== null; }));
    if (count($patterns) === 0) return '';
    if (count($patterns) === 1)  return $patterns[0];
    $lookaheads = '';
    foreach ($patterns as $p) $lookaheads .= '(?=[\s\S]*' . $p . ')';
    // 加上任意字符匹配，满足大多数 PCRE 引擎的「主表达式必须匹配内容」
    return '(?s)' . $lookaheads . '[\s\S]*';
}
/** Final SQL helper: $field REGEXP ?  → 把合并好的 pattern push 到 params */
function _sql_regexp($field, $pattern, &$params) {
    if ($pattern === '' || $pattern === null) return '';
    $params[] = $pattern;
    return "$field REGEXP ?";
}


function normalize_path($path) {
    $path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string)$path);
    if (preg_match('/^[A-Za-z]:' . preg_quote(DIRECTORY_SEPARATOR, '/') . '/', $path)) {
        $prefix = strtoupper(substr($path, 0, 2));
        $rest = substr($path, 2);
        $parts = preg_split('/[\\\\\/]+/', ltrim($rest, '\\/'));
        $normalized = [];
        foreach ($parts as $part) {
            if ($part === '' || $part === '.') continue;
            if ($part === '..') {
                array_pop($normalized);
                continue;
            }
            $normalized[] = $part;
        }
        return $prefix . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $normalized);
    }
    if (substr($path, 0, strlen(DIRECTORY_SEPARATOR)) === DIRECTORY_SEPARATOR) {
        $parts = preg_split('/[\\\\\/]+/', ltrim($path, '\\/'));
        $normalized = [];
        foreach ($parts as $part) {
            if ($part === '' || $part === '.') continue;
            if ($part === '..') {
                array_pop($normalized);
                continue;
            }
            $normalized[] = $part;
        }
        return DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $normalized);
    }
    $parts = preg_split('/[\\\\\/]+/', $path);
    $normalized = [];
    foreach ($parts as $part) {
        if ($part === '' || $part === '.') continue;
        if ($part === '..') {
            array_pop($normalized);
            continue;
        }
        $normalized[] = $part;
    }
    return implode(DIRECTORY_SEPARATOR, $normalized);
}

function resolve_download_path() {
    global $root;
    $config = read_config();
    $download_path = $config['download']['path'] ?? './downloads';
    if (preg_match('/^[A-Za-z]:[\\\\\/]/', $download_path) || substr($download_path, 0, 1) === '/' || substr($download_path, 0, 1) === '\\') {
        return normalize_path($download_path);
    }
    return normalize_path($root . DIRECTORY_SEPARATOR . $download_path);
}

/**
 * 沙箱根（2026-11-27 硬化）：删除类操作的可写边界**不**跟随 config['download']['path']。
 * 那条配置项可被未鉴权的 save_config 改写，把它设成 "/" 就等于把任意目录交给 delete_dir_recursive。
 * 这里固定为 <项目根>/downloads：宁可拒绝越界路径（少删），也不让一个配置项变成任意目录删除的开关。
 */
function download_sandbox_root() {
    global $root;
    return normalize_path($root . DIRECTORY_SEPARATOR . 'downloads');
}

function resolve_compress_work_path() {
    global $root;
    // Keep this in sync with ehlib.cmd_compress's default work root.
    return normalize_path($root . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'downloads' . DIRECTORY_SEPARATOR . 'compress_work');
}

function resolve_compress_info_work_dir($work_dir) {
    global $root;
    $work_dir = trim((string)$work_dir);
    if ($work_dir === '') return '';
    $is_absolute = preg_match('/^[A-Za-z]:[\\\\\/]/', $work_dir)
        || substr($work_dir, 0, 1) === '/'
        || substr($work_dir, 0, 2) === '\\\\';
    if (!$is_absolute) {
        $work_dir = $root . DIRECTORY_SEPARATOR . $work_dir;
    }
    return normalize_path($work_dir);
}

function is_path_within($child, $parent) {
    $child = rtrim(strtolower(normalize_path($child)), DIRECTORY_SEPARATOR);
    $parent = rtrim(strtolower(normalize_path($parent)), DIRECTORY_SEPARATOR);
    // 2026-11-27 边界加固：根目录 normalize 后 rtrim 成空串，空串拼分隔符得 "/"，
    // 于是 substr($child, 0, 1) === "/" 对任何绝对路径都成立 —— 恒真。而 config['download']['path']
    // 可被未鉴权的 save_config 改成 "/"。根不足两级、或是盘符根（C:）一律判否。
    if (strlen($parent) < 2) return false;
    if (preg_match('/^[a-z]:$/', $parent)) return false;
    $parent_with_sep = $parent . DIRECTORY_SEPARATOR;
    return $child === $parent || substr($child, 0, strlen($parent_with_sep)) === $parent_with_sep;
}



function count_downloaded_pages($local_path) {
    $local_path = trim((string)$local_path);
    if ($local_path === '') return 0;
    $dir = normalize_path($local_path);
    if (!is_dir($dir)) return 0;
    $count = 0;
    $items = scandir($dir);
    if ($items === false) return 0;
    foreach ($items as $item) {
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (!is_file($path)) continue;
        $ext = strtolower(pathinfo($item, PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'], true)) continue;
        $name = pathinfo($item, PATHINFO_FILENAME);
        if (ctype_digit($name)) $count++;
    }
    return $count;
}

function public_image_url_from_path($path) {
    $download_base = resolve_download_path();
    $normalized = normalize_path($path);
    if (!is_path_within($normalized, $download_base)) return '';
    $base = rtrim(normalize_path($download_base), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    $relative = substr($normalized, strlen($base));
    if ($relative === false || $relative === '') return '';
    $parts = preg_split('/[\\\\\/]+/', $relative);
    $encoded = [];
    foreach ($parts as $part) {
        if ($part === '' || $part === '.' || $part === '..') return '';
        $encoded[] = rawurlencode($part);
    }
    return 'ehlib_images/' . implode('/', $encoded);
}

function gallery_image_api_url($source, $source_id, $page) {
    return 'api.php?action=serve_image'
        . '&source=' . rawurlencode((string)$source)
        . '&source_id=' . rawurlencode((string)$source_id)
        . '&page=' . rawurlencode((string)$page);
}

function find_gallery_image_path($local_path, $page) {
    $exts = ['avif', 'webp', 'jpg', 'jpeg', 'png', 'gif'];
    if ($page === 'cover') {
        foreach (['001', '1'] as $name) {
            foreach ($exts as $ext) {
                $candidate = $local_path . DIRECTORY_SEPARATOR . $name . '.' . $ext;
                if (is_file($candidate)) return $candidate;
            }
        }
        foreach ($exts as $ext) {
            $candidate = $local_path . DIRECTORY_SEPARATOR . 'cover.' . $ext;
            if (is_file($candidate)) return $candidate;
        }
        return '';
    }
    $page_num = (int)$page;
    if ($page_num < 1) return '';
    foreach ([sprintf('%03d', $page_num), (string)$page_num] as $name) {
        foreach ($exts as $ext) {
            $candidate = $local_path . DIRECTORY_SEPARATOR . $name . '.' . $ext;
            if (is_file($candidate)) return $candidate;
        }
    }
    return '';
}

function public_cover_url($local_path, $source = '', $source_id = '') {
    $dir = normalize_path((string)$local_path);
    $download_base = resolve_download_path();
    if (!is_path_within($dir, $download_base) || !is_dir($dir)) return '';
    $img_path = find_gallery_image_path($dir, 'cover');
    if (
        $img_path
        && strtolower(pathinfo($img_path, PATHINFO_EXTENSION)) === 'avif'
        && $source !== ''
        && $source_id !== ''
    ) {
        return gallery_image_api_url($source, $source_id, 'cover');
    }
    return $img_path ? public_image_url_from_path($img_path) : '';
}

function delete_dir_recursive($dir) {
    if (!is_dir($dir)) return true;
    $items = scandir($dir);
    if ($items === false) return false;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            if (!delete_dir_recursive($path)) return false;
            continue;
        }
        if (!@unlink($path)) return false;
    }
    return @rmdir($dir);
}

function run_python($args, $timeout = 120) {
    global $root, $python;
    $cmd = escapeshellcmd($python) . ' -m ehlib';
    foreach ($args as $a) {
        $cmd .= ' ' . escapeshellarg($a);
    }

    $descriptors = [
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open($cmd, $descriptors, $pipes, $root);

    if (!is_resource($proc)) {
        return ['ok' => false, 'error' => 'Failed to start process'];
    }

    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    $start = time();
    $done = false;
    $exit_code = -1;
    $stall_count = 0;
    $chunk_callback = isset($GLOBALS['RUN_PYTHON_CHUNK_HOOK']) && is_callable($GLOBALS['RUN_PYTHON_CHUNK_HOOK'])
        ? $GLOBALS['RUN_PYTHON_CHUNK_HOOK'] : null;

    while (!$done) {
        if (time() - $start > $timeout) {
            @proc_terminate($proc, 9);
            @fclose($pipes[1]);
            @fclose($pipes[2]);
            @proc_close($proc);
            return ['ok' => false, 'error' => 'Command timed out (' . $timeout . 's)'];
        }

        // 检测下载取消标记
        if (is_file($root . '/data/download_cancel.flag')) {
            @proc_terminate($proc, 15);
            usleep(100000);
            @proc_terminate($proc, 9);
            @fclose($pipes[1]);
            @fclose($pipes[2]);
            @proc_close($proc);
            @unlink($root . '/data/download_cancel.flag');
            return ['ok' => false, 'error' => 'Download cancelled by user'];
        }

        $r = [$pipes[1], $pipes[2]];
        $w = null;
        $e = null;
        $sel = @stream_select($r, $w, $e, 1);
        if ($sel !== false && $sel > 0) {
            $stall_count = 0;
            foreach ($r as $pipe) {
                $data = @fread($pipe, 4096);
                if ($data === false || $data === '') continue;
                if ($pipe === $pipes[1]) $stdout .= $data;
                else $stderr .= $data;
                if ($chunk_callback) {
                    try {
                        call_user_func($chunk_callback, [
                            'stream' => ($pipe === $pipes[1]) ? 'stdout' : 'stderr',
                            'chunk' => $data,
                            'stdout_so_far' => $stdout,
                            'stderr_so_far' => $stderr,
                        ]);
                    } catch (Throwable $_t) {
                    }
                }
            }
        } elseif ($sel === false) {
            $stall_count++;
        } else {
            $stall_count++;
        }

        $status = @proc_get_status($proc);
        $is_running = is_array($status) && !empty($status['running']);

        if (!$is_running) {
            $remaining1 = @stream_get_contents($pipes[1]);
            $remaining2 = @stream_get_contents($pipes[2]);
            $stdout .= ($remaining1 === false ? '' : $remaining1);
            $stderr .= ($remaining2 === false ? '' : $remaining2);
            $exit_code = is_array($status) ? ($status['exitcode'] ?? -1) : -1;
            $done = true;
            break;
        }

        if ($stall_count > 10) {
            $check1 = @feof($pipes[1]);
            $check2 = @feof($pipes[2]);
            if ($check1 && $check2) {
                $exit_code = is_array($status) ? ($status['exitcode'] ?? -1) : -1;
                $done = true;
                break;
            }
            $stall_count = 5;
        }
    }

    @fclose($pipes[1]);
    @fclose($pipes[2]);
    @proc_close($proc);

    return [
        'ok' => $exit_code === 0,
        'stdout' => trim($stdout),
        'stderr' => trim($stderr),
        'exit_code' => $exit_code,
    ];
}

function run_python_background($args, $pid_file = null) {
    return run_python_module_background('ehlib', $args, $pid_file);
}

function check_compression_python_runtime() {
    global $root, $python;
    $probe = <<<'PY'
import glob
import json
import os
import sys

matches = glob.glob(os.path.join(sys.prefix, "lib", "python*", "site-packages", "PIL", "_imaging*.so"))
target = matches[0] if matches else ""
bundled_matches = glob.glob(os.path.join(sys.prefix, "lib", "python*", "site-packages", "pillow.libs", "*"))
def inspect_path(path):
    try:
        st = os.stat(path)
        return {
            "path": path,
            "mode": oct(st.st_mode & 0o777),
            "uid": st.st_uid,
            "gid": st.st_gid,
            "readable": os.access(path, os.R_OK),
            "executable": os.access(path, os.X_OK),
        }
    except Exception as exc:
        return {"path": path, "stat_error": repr(exc)}

parents = []
cursor = os.path.dirname(target) if target else ""
while cursor and cursor.startswith(sys.prefix):
    parents.append(inspect_path(cursor))
    if cursor == sys.prefix:
        break
    cursor = os.path.dirname(cursor)

print("EH_RUNTIME=" + json.dumps({
    "executable": sys.executable,
    "prefix": sys.prefix,
    "cwd": os.getcwd(),
    "euid": os.geteuid(),
    "egid": os.getegid(),
    "groups": os.getgroups(),
    "ld_library_path": os.environ.get("LD_LIBRARY_PATH", ""),
    "imaging": inspect_path(target) if target else {"path": "", "stat_error": "not found"},
    "bundled_unreadable": [inspect_path(path) for path in bundled_matches if not os.access(path, os.R_OK)],
    "bundled_sample": [inspect_path(path) for path in bundled_matches[:3]],
    "parents": parents,
}, ensure_ascii=False))
from PIL import features
assert features.check("avif"), "Pillow AVIF encoder unavailable"
PY;
    $cmd = escapeshellarg($python) . ' -c ' . escapeshellarg($probe) . ' 2>&1';
    $output = [];
    $exit_code = -1;
    @exec($cmd, $output, $exit_code);
    if ($exit_code === 0) {
        return ['ok' => true, 'python' => $python];
    }
    $detail = trim(implode("\n", $output));
    $bundled_lib_missing = '';
    if (preg_match('/ImportError:\\s+([^:\\r\\n]+): cannot open shared object file: No such file or directory/i', $detail, $match)) {
        $bundled_lib_missing = basename(trim((string)$match[1]));
    }
    $bundled_lib_matches = $bundled_lib_missing === ''
        ? []
        : (glob($root . '/venv/lib/python*/site-packages/pillow.libs/' . $bundled_lib_missing) ?: []);
    if (!empty($bundled_lib_matches)) {
        $repair = 'cd ' . escapeshellarg($root)
            . ' && chmod a+r ./venv/lib/python3.12/site-packages/pillow.libs/*.so*';
        $reason = 'Pillow 随附动态库对网页后台不可读：' . $bundled_lib_missing;
    } elseif (stripos($detail, 'Permission denied') !== false && stripos($detail, '/PIL/') !== false) {
        $repair = '';
        $reason = '网页后台进程无法加载 Pillow 动态库（viz 用户可用，需核对服务账户或运行隔离）';
    } else {
        $repair = 'cd ' . escapeshellarg($root)
            . ' && ./venv/bin/python -m pip install --upgrade --force-reinstall '
            . escapeshellarg('Pillow>=10.0.0');
        $reason = 'Pillow 未安装或 AVIF 编码器不可用';
    }
    return [
        'ok' => false,
        'python' => $python,
        'detail' => $detail,
        'reason' => $reason,
        'repair_command' => $repair,
    ];
}

function run_python_module_background($module, $args, $pid_file = null) {
    global $root, $python;
    if (!preg_match('/^[A-Za-z0-9_.]+$/', (string)$module)) {
        throw new InvalidArgumentException('Invalid Python module');
    }
    $data_dir = $root . '/data';
    if (!is_dir($data_dir)) mkdir($data_dir, 0755, true);
    if ($pid_file === null) $pid_file = $data_dir . '/retry.pid';
    $tag = basename($pid_file, '.txt');

    $cmd_parts = [$python];
    $cmd_parts[] = '-m';
    $cmd_parts[] = $module;
    foreach ($args as $a) {
        $cmd_parts[] = $a;
    }
    $cmd_str = implode(' ', array_map('escapeshellarg', $cmd_parts));

    // Write a shell script
    $script_file = $data_dir . '/bg_' . $tag . '.sh';
    $log_file = $data_dir . '/bg_' . $tag . '.log';
    $script = '#!/bin/sh' . "\n"
        . 'export TZ=Asia/Tokyo' . "\n"
        . 'export PYTHONUNBUFFERED=1' . "\n"
        . 'echo $$ > ' . escapeshellarg($pid_file) . "\n"
        . 'cd ' . escapeshellarg($root) . "\n"
        . $cmd_str . ' >> ' . escapeshellarg($log_file) . ' 2>&1' . "\n"
        . 'rm -f ' . escapeshellarg($script_file) . "\n"
        . 'rm -f ' . escapeshellarg($pid_file) . "\n";
    file_put_contents($script_file, $script);
    chmod($script_file, 0755);

    exec('nohup ' . escapeshellarg($script_file) . ' > /dev/null 2>&1 &');

    usleep(500000);
    $pid = is_file($pid_file) ? trim(file_get_contents($pid_file)) : 'unknown';
    return $pid;
}

function is_process_running($pid) {
    $pid = (int)$pid;
    if ($pid <= 0) return false;
    if (DIRECTORY_SEPARATOR === '\\') {
        $out = [];
        exec('tasklist /FI "PID eq ' . $pid . '" /NH 2>nul', $out);
        foreach ($out as $line) {
            if (preg_match('/\\b' . preg_quote((string)$pid, '/') . '\\b/', (string)$line)) return true;
        }
        return false;
    }
    return is_dir('/proc/' . $pid);
}

function read_json_file_safe($path) {
    if (!is_file($path)) return null;
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') return null;
    $data = @json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function get_compression_batch_state() {
    global $root;
    $progressFile = $root . '/data/progress/compress_batch.json';
    $pidFile = $root . '/data/run_compress_batch.pid';
    $state = read_json_file_safe($progressFile);
    $pid = is_file($pidFile) ? trim((string)@file_get_contents($pidFile)) : '';
    $running = $pid !== '' && is_process_running($pid);
    if (!is_array($state)) {
        return $running ? ['status' => 'running', 'message' => '批量进程正在启动', 'running' => true] : null;
    }
    $state['running'] = $running;
    $state['pid'] = $pid;
    $currentId = (int)($state['current_gallery_id'] ?? 0);
    if ($currentId > 0) {
        $state['gallery_progress'] = read_json_file_safe(
            $root . '/data/progress/compress_' . $currentId . '.json'
        );
    }
    return $state;
}

function ensure_compression_columns_pdo($pdo) {
    $cols = [];
    foreach ($pdo->query('PRAGMA table_info(galleries)')->fetchAll() as $row) {
        $cols[(string)($row['name'] ?? '')] = true;
    }
    if (!isset($cols['compression_status'])) {
        $pdo->exec("ALTER TABLE galleries ADD COLUMN compression_status TEXT NOT NULL DEFAULT ''");
    }
    if (!isset($cols['compression_info'])) {
        $pdo->exec("ALTER TABLE galleries ADD COLUMN compression_info TEXT NOT NULL DEFAULT ''");
    }
    if (!isset($cols['compression_savings_pct'])) {
        $pdo->exec("ALTER TABLE galleries ADD COLUMN compression_savings_pct REAL DEFAULT NULL");
    }

    // 已结束记录不再保留编码参数和逐页详情；旧 JSON 只迁移整本压缩率。
    $legacyRows = $pdo->query(
        "SELECT id,compression_info FROM galleries
          WHERE compression_status IN ('applied','compressed','skipped')
            AND COALESCE(compression_info,'')<>''"
    )->fetchAll();
    if (!empty($legacyRows)) {
        $migrate = $pdo->prepare(
            "UPDATE galleries
                SET compression_savings_pct=COALESCE(compression_savings_pct,?), compression_info=''
              WHERE id=?"
        );
        foreach ($legacyRows as $legacyRow) {
            $legacyInfo = @json_decode((string)($legacyRow['compression_info'] ?? ''), true);
            $legacyPct = is_array($legacyInfo) && isset($legacyInfo['savings_pct_overall'])
                ? (float)$legacyInfo['savings_pct_overall'] : null;
            $migrate->execute([$legacyPct, (int)$legacyRow['id']]);
        }
    }
    $legacyStatus = $pdo->query(
        "SELECT 1 FROM galleries WHERE compression_status='compressed' LIMIT 1"
    )->fetchColumn();
    if ($legacyStatus !== false) {
        $pdo->exec("UPDATE galleries SET compression_status='applied' WHERE compression_status='compressed'");
    }
}

function is_crawl_worker_process($pid) {
    $pid = (int)$pid;
    if ($pid <= 0) return false;
    if (DIRECTORY_SEPARATOR === '\\') {
        $out = [];
        exec('tasklist /FI "PID eq ' . $pid . '" /NH 2>nul', $out);
        return count($out) > 1;
    }
    $proc_dir = '/proc/' . $pid;
    if (!is_dir($proc_dir)) return false;
    $cmdline = @file_get_contents($proc_dir . '/cmdline');
    if ($cmdline === false || $cmdline === '') return true;
    $cmdline = str_replace("\0", ' ', $cmdline);
    return strpos($cmdline, 'bg_crawl_worker_pid.sh') !== false
        || (strpos($cmdline, 'ehlib') !== false && strpos($cmdline, 'crawl-worker') !== false);
}

function crawl_worker_python_pids() {
    if (DIRECTORY_SEPARATOR === '\\') return [];
    $workers = [];
    foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $cmdline_path) {
        $cmdline = @file_get_contents($cmdline_path);
        if ($cmdline === false || $cmdline === '') continue;
        $cmdline = str_replace("\0", ' ', $cmdline);
        if (strpos($cmdline, 'ehlib') === false || strpos($cmdline, 'crawl-worker') === false) {
            continue;
        }
        $pid = (int)basename(dirname($cmdline_path));
        if ($pid > 0) $workers[] = $pid;
    }
    return array_values(array_unique($workers));
}

function signal_process_safe($pid, $signal) {
    $pid = (int)$pid;
    $signal = (int)$signal;
    if ($pid <= 0 || $signal <= 0) return false;
    if (function_exists('posix_kill')) return @posix_kill($pid, $signal);
    if (DIRECTORY_SEPARATOR === '\\') {
        @exec('taskkill /F /PID ' . $pid . ' 2>nul', $out, $code);
    } else {
        @exec('kill -' . $signal . ' ' . $pid . ' 2>/dev/null', $out, $code);
    }
    return $code === 0;
}

function run_python_locked($args, $timeout = 120, $chunk_callback = null) {
    global $root;
    $data_dir = $root . '/data';
    if (!is_dir($data_dir)) mkdir($data_dir, 0755, true);
    $lock_path = $data_dir . '/download.lock';
    $lock = @fopen($lock_path, 'c');
    if (!$lock) {
        return [
            'ok' => false,
            'error' => 'Failed to open download lock',
            'stdout' => '',
            'stderr' => '',
            'exit_code' => 75,
        ];
    }
    if (!@flock($lock, LOCK_EX | LOCK_NB)) {
        @fclose($lock);
        return [
            'ok' => false,
            'error' => 'Another download task is already running',
            'stdout' => '',
            'stderr' => 'Another download task is already running',
            'exit_code' => 75,
        ];
    }
    try {
        if (is_callable($chunk_callback)) {
            $prev_hook = isset($GLOBALS['RUN_PYTHON_CHUNK_HOOK']) && is_callable($GLOBALS['RUN_PYTHON_CHUNK_HOOK']) ? $GLOBALS['RUN_PYTHON_CHUNK_HOOK'] : null;
            $GLOBALS['RUN_PYTHON_CHUNK_HOOK'] = $chunk_callback;
            try {
                return run_python($args, $timeout);
            } finally {
                if ($prev_hook !== null) {
                    $GLOBALS['RUN_PYTHON_CHUNK_HOOK'] = $prev_hook;
                } else {
                    unset($GLOBALS['RUN_PYTHON_CHUNK_HOOK']);
                }
            }
        }
        return run_python($args, $timeout);
    } finally {
        @flock($lock, LOCK_UN);
        @fclose($lock);
    }
}

function _t_split_aliases($name) {
    $s = (string)$name;
    if ($s === '') return [];
    $parts = preg_split('/\s*\|\s*/', $s);
    if (!is_array($parts)) return [$s];
    $out = [];
    foreach ($parts as $p) {
        $p = trim((string)$p);
        if ($p !== '') $out[] = $p;
    }
    if (!$out) return [$s];
    return $out;
}
function _t_lookup_ns(&$ns_map, $lookup_ns, $name) {
    if (!isset($ns_map[$lookup_ns])) return null;
    $m = $ns_map[$lookup_ns];
    $nm = (string)$name;
    if (isset($m[strtolower($nm)])) return $m[strtolower($nm)];
    // 多 alias 轮询： 'kazuto kirigaya | kirito' 逐个查
    $aliases = _t_split_aliases($nm);
    foreach ($aliases as $a) {
        if (isset($m[strtolower((string)$a)])) return $m[strtolower((string)$a)];
    }
    return null;
}
function &_t_get_translation_static() {
    static $loaded = false;
    static $ns_map = [];
    static $ns_alias = ['category' => 'reclass'];
    if (!$loaded) {
        $loaded = true;
        global $root;
        $db_path = $root . '/data/eh_tag_translation.json';
        if (is_file($db_path)) {
            $raw = @json_decode((string)@file_get_contents($db_path), true);
            $entries = is_array($raw) && isset($raw['data']) && is_array($raw['data']) ? $raw['data'] : $raw;
            if (is_array($entries)) {
                foreach ($entries as $entry) {
                    $ns_name = $entry['namespace'] ?? '';
                    $ns_data = $entry['data'] ?? null;
                    if (!$ns_name || !is_array($ns_data)) continue;
                    $tag_map = [];
                    foreach ($ns_data as $tag_key => $tag_val) {
                        if (is_array($tag_val) && !empty($tag_val['name'])) {
                            $tag_map[strtolower((string)$tag_key)] = (string)$tag_val['name'];
                            // 对翻译 DB 自身 tag_key 若带 | 也同步拆各别名单独存，命中率更高
                            foreach (_t_split_aliases((string)$tag_key) as $alias_key) {
                                $ak = strtolower((string)$alias_key);
                                if (!isset($tag_map[$ak])) {
                                    $tag_map[$ak] = (string)$tag_val['name'];
                                }
                            }
                        }
                    }
                    $ns_map[$ns_name] = $tag_map;
                }
            }
        }
    }
    $bundle = ['loaded' => &$loaded, 'ns_map' => &$ns_map, 'ns_alias' => &$ns_alias];
    return $bundle;
}
// 翻译表已物化到 SQLite（tag_translation，43011 行）：单次查询 ~0.05ms，
// 取代每次请求 json_decode 4MB + 43011 次别名预处理（实测 500-600ms）。
function _t_db_ready() {
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $pdo = _pdo();
        $ready = ($pdo->query("SELECT 1 FROM tag_translation LIMIT 1")->fetchColumn() !== false);
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

function _t_lookup_db($ns, $name) {
    static $stmt = null;
    static $memo = [];
    $alias = ['category' => 'reclass'];
    $lookup_ns = $alias[$ns] ?? $ns;
    $name = (string)$name;
    if ($name === '') return null;
    $memo_key = $lookup_ns . "\0" . strtolower(trim($name));
    if (array_key_exists($memo_key, $memo)) return $memo[$memo_key];
    try {
        if ($stmt === null) {
            $pdo = _pdo();
            $stmt = $pdo->prepare("SELECT name FROM tag_translation WHERE namespace=? AND tag_key=? LIMIT 1");
        }
        $key = strtolower(trim($name));
        if ($key !== '') {
            $stmt->execute([$lookup_ns, $key]);
            $v = $stmt->fetchColumn();
            if ($v !== false && $v !== null && $v !== '') return $memo[$memo_key] = (string)$v;
            // reclass 在翻译表里是 artistcg / gamecg 这种去空格写法
            if ($lookup_ns === 'reclass') {
                $compact = str_replace(' ', '', $key);
                if ($compact !== $key) {
                    $stmt->execute([$lookup_ns, $compact]);
                    $v = $stmt->fetchColumn();
                    if ($v !== false && $v !== null && $v !== '') return $memo[$memo_key] = (string)$v;
                }
            }
        }
        foreach (_t_split_aliases($name) as $a) {
            $ak = strtolower(trim((string)$a));
            if ($ak === '' || $ak === $key) continue;
            $stmt->execute([$lookup_ns, $ak]);
            $v = $stmt->fetchColumn();
            if ($v !== false && $v !== null && $v !== '') return $memo[$memo_key] = (string)$v;
        }
    } catch (Throwable $e) {
        return $memo[$memo_key] = null;
    }
    return $memo[$memo_key] = null;
}

function _t_translate_single($ns, $name, $extra_aliases = null) {
    if (_t_db_ready()) {
        $cn = _t_lookup_db($ns, $name);
        if ($cn !== null && $cn !== '') return $cn;
        if (is_array($extra_aliases)) {
            foreach ($extra_aliases as $a) {
                $cn = _t_lookup_db($ns, (string)$a);
                if ($cn !== null && $cn !== '') return $cn;
            }
        }
        return null;
    }
    $bundle = &_t_get_translation_static();
    $ns_map = &$bundle['ns_map'];
    $ns_alias = &$bundle['ns_alias'];
    $lookup_ns = $ns_alias[$ns] ?? $ns;
    $cn = _t_lookup_ns($ns_map, $lookup_ns, $name);
    if ($cn !== null && $cn !== '') return $cn;
    if (is_array($extra_aliases)) {
        foreach ($extra_aliases as $a) {
            $cn = _t_lookup_ns($ns_map, $lookup_ns, (string)$a);
            if ($cn !== null && $cn !== '') return $cn;
        }
    }
    return null;
}
function _t_translate_tags_json($tags_json_str, $tags_cn_json_str = '') {
    // 输入：两列都是 JSON 数组字符串，元素形如 {type,name,match_keys?,name_cn?}
    // 逻辑：优先用 $tags_cn_json_str；若它缺 name_cn 则用 $tags_json_str 的 (type,name+match_keys) 通过 EhTagTranslation 补 name_cn
    $tags_json_str = (string)$tags_json_str;
    $tags_cn_json_str = (string)$tags_cn_json_str;
    $use_tags = ($tags_cn_json_str !== '' && $tags_cn_json_str !== '[]') ? $tags_cn_json_str : $tags_json_str;
    if ($use_tags === '' || $use_tags === '[]') return '';
    $arr = @json_decode($use_tags, true);
    if (!is_array($arr)) return $use_tags;
    // 快速扫描：全部 tag 已有 name_cn → 直接返回（不触发翻译 DB 加载，保住响应预算）
    $need_lookup = false;
    foreach ($arr as $t) {
        if (!is_array($t)) continue;
        $existing_cn = isset($t['name_cn']) ? trim((string)$t['name_cn']) : '';
        if ($existing_cn === '') { $need_lookup = true; break; }
    }
    if (!$need_lookup) {
        return ($tags_cn_json_str !== '' && $tags_cn_json_str !== '[]') ? $tags_cn_json_str : json_encode($arr, JSON_UNESCAPED_UNICODE);
    }
    // 存在缺失 → 加载翻译 DB 逐 tag 补缺（保留已有 name_cn，只补缺失的）
    $changed = false;
    foreach ($arr as $i => $t) {
        if (!is_array($t)) continue;
        $existing_cn = isset($t['name_cn']) ? trim((string)$t['name_cn']) : '';
        if ($existing_cn !== '') continue;
        $ns = isset($t['type']) ? (string)$t['type'] : '';
        $name = isset($t['name']) ? (string)$t['name'] : '';
        if ($ns === '' || $name === '') continue;
        $extra = [];
        if (isset($t['match_keys']) && is_array($t['match_keys'])) {
            foreach ($t['match_keys'] as $mk) {
                if (is_string($mk) && $mk !== '') $extra[] = $mk;
            }
        }
        // 对 name 本身先拆 |，得到的 alias 作为候选；再拼 match_keys
        $name_aliases = _t_split_aliases($name);
        $all_extra = array_values(array_unique(array_merge($name_aliases, $extra)));
        $cn = _t_translate_single($ns, $name, $all_extra);
        if ($cn !== null && $cn !== '') {
            $arr[$i]['name_cn'] = $cn;
            $changed = true;
        }
    }
    if (!$changed) return ($tags_cn_json_str !== '' && $tags_cn_json_str !== '[]') ? $tags_cn_json_str : json_encode($arr, JSON_UNESCAPED_UNICODE);
    return json_encode($arr, JSON_UNESCAPED_UNICODE);
}
function _t_translate_flat_tag_rows($flat_rows) {
    // 给 get_gallery_detail 用：直接从 tags JOIN gallery_tags 得到 PDO rows，元素 shape [type, name]（纯键值对），返回时每一项加 name_cn 键
    if (!is_array($flat_rows)) return $flat_rows;
    $out = [];
    foreach ($flat_rows as $r) {
        if (!is_array($r)) { $out[] = $r; continue; }
        $ns = isset($r['type']) ? (string)$r['type'] : '';
        $name = isset($r['name']) ? (string)$r['name'] : '';
        if ($ns === '' || $name === '') { $out[] = $r; continue; }
        $aliases = _t_split_aliases($name);
        $cn = _t_translate_single($ns, $name, $aliases);
        if ($cn !== null && $cn !== '') {
            $r['name_cn'] = $cn;
        }
        $out[] = $r;
    }
    return $out;
}
function translate_search_preset_name($query) {
    $query = trim((string)$query);
    if ($query === '') return '';
    $bundle = &_t_get_translation_static();
    $ns_map = &$bundle['ns_map'];
    $ns_alias = &$bundle['ns_alias'];
    $ns_display = [
        'artist' => '作者',
        'character' => '角色',
        'cosplayer' => 'Coser',
        'female' => '女性',
        'group' => '社团',
        'language' => '语言',
        'male' => '男性',
        'mixed' => '混合',
        'other' => '其他',
        'parody' => '原作',
        'reclass' => '分类',
        'category' => '分类',
    ];

    return preg_replace_callback('/(?<!\S)(-?)([a-zA-Z_]+):(?:"([^"]+)"|(\S+))/', function ($m) use (&$ns_map, &$ns_alias, &$ns_display) {
        $ns = $m[2];
        $raw_name = $m[3] !== '' ? $m[3] : $m[4];
        $name = substr($raw_name, -1) === '$' ? substr($raw_name, 0, -1) : $raw_name;
        $lookup_ns = $ns_alias[$ns] ?? $ns;
        $translated = _t_lookup_ns($ns_map, $lookup_ns, $name);
        $label = $ns_display[$ns] ?? ($ns_display[$lookup_ns] ?? $ns);
        if (!$translated && $label === $ns) {
            return $m[0];
        }
        return $m[1] . $label . ':' . ($translated ?: $name);
    }, $query);
}

function read_config() {
    global $root;
    $path = $root . '/config.yaml';
    if (!is_file($path)) return [];
    
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $config = [];
    $current_section = '';
    $current_sub = '';
    $stack = [&$config];
    
    foreach ($lines as $line) {
        if (preg_match('/^(\s*)([\w-]+):\s*(.*)$/', $line, $m)) {
            $indent = strlen($m[1]);
            $key = $m[2];
            $value = trim($m[3]);
            
            while (count($stack) - 1 > $indent / 2) {
                array_pop($stack);
            }
            
            $target = &$stack[count($stack) - 1];
            
            if ($value === '') {
                $target[$key] = [];
                $stack[] = &$target[$key];
            } else {
                $value = trim($value, '"\'');
                if ($value === 'true') $value = true;
                elseif ($value === 'false') $value = false;
                elseif (is_numeric($value)) $value = $value + 0;
                $target[$key] = $value;
            }
            unset($target);
        }
    }
    return $config;
}

/**
 * 还原 get_config 脱敏后的 cookie 掩码（2026-11-27）。
 * - 收到的值 === '__SET__' → 用磁盘上的原值；磁盘上也没有该键则整条丢弃（避免把字面量写进 config）
 * - 收到空串 → 视为「清空该字段」（用户明确删除）
 */
function restore_masked_secrets($data) {
    if (!is_array($data) || !isset($data['cookies']) || !is_array($data['cookies'])) return $data;
    $current = read_config();
    $curCookies = (isset($current['cookies']) && is_array($current['cookies'])) ? $current['cookies'] : [];
    foreach ($data['cookies'] as $site => $kv) {
        if (!is_array($kv)) continue;
        foreach ($kv as $k => $v) {
            if ($v !== '__SET__') continue;
            if (isset($curCookies[$site][$k]) && $curCookies[$site][$k] !== '') {
                $data['cookies'][$site][$k] = $curCookies[$site][$k];
            } else {
                unset($data['cookies'][$site][$k]);
            }
        }
    }
    return $data;
}

function write_config($data) {
    global $root;
    $path = $root . '/config.yaml';
    
    function array_to_yaml($data, $indent = 0, $parents = []) {
        $out = '';
        $prefix = str_repeat('  ', $indent);
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                if (empty($value)) {
                    $out .= $prefix . $key . ": {}\n";
                } else {
                    $out .= $prefix . $key . ":\n";
                    $out .= array_to_yaml($value, $indent + 1, array_merge($parents, [(string)$key]));
                }
            } elseif (is_bool($value)) {
                $out .= $prefix . $key . ': ' . ($value ? 'true' : 'false') . "\n";
            } elseif (is_numeric($value) && !in_array('cookies', $parents, true)) {
                $out .= $prefix . $key . ': ' . $value . "\n";
            } else {
                $out .= $prefix . $key . ': "' . str_replace('"', '\"', $value) . "\"\n";
            }
        }
        return $out;
    }
    
    $yaml = array_to_yaml($data);
    $dir = dirname($path);
    if (file_exists($path)) {
        if (!is_writable($path)) {
            throw new RuntimeException('Config file is not writable: ' . $path);
        }
    } elseif (!is_dir($dir) || !is_writable($dir)) {
        throw new RuntimeException('Config directory is not writable: ' . $dir);
    }
    $written = @file_put_contents($path, $yaml, LOCK_EX);
    if ($written === false) {
        $error = error_get_last();
        $message = $error['message'] ?? 'unknown error';
        throw new RuntimeException('Failed to write config file: ' . $message);
    }
    return true;
}

// ——— 工具：递归目录大小，带毫秒级超时，超时就返回目前累加值避免 408
function _dir_total_bytes($dir, $timeout_ms = 3000) {
    if (!$dir || !is_dir($dir)) return 0;
    $start = microtime(true);
    $total = 0;
    try {
        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS | RecursiveDirectoryIterator::CURRENT_AS_FILEINFO | FilesystemIterator::UNIX_PATHS),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );
        foreach ($iter as $f) {
            try {
                if ($f->isFile()) $total += (int)$f->getSize();
            } catch (Throwable $eI) { /* open_basedir / permission skip */ }
            if ((microtime(true) - $start) * 1000 > $timeout_ms) break;
        }
    } catch (Throwable $e) { return (int)$total; }
    return (int)$total;
}

// ——— SQLite 连接通用初始化：读优化 PRAGMA + search_cache 复合索引幂等创建（缓存吞吐 1 万→100 万行都能稳在 <150ms）
// ————— 黑名单命中物化表 —————
// cache_search 需要在 SQL 里排除 tag_blacklist 命中的行。直接用 LIKE '%x%' 无法走索引，
// 1.45 万行下 COUNT 要 2.3s（实测）；改成把命中行物化成黑名单表 + NOT EXISTS，
// COUNT 降到 ~28ms、深页 ~35ms。规则或数据量变化时重建（一次约 0.5s）。
function _bl_like_conditions($bl_rows) {
    $conds = [];
    foreach ($bl_rows as $bl) {
        $tv = trim($bl['tag_value'] ?? '');
        if ($tv === '') continue;
        $tt = trim($bl['tag_type'] ?? '');
        $like = "'%" . str_replace("'", "''", $tv) . "%'";
        if ($tt === '' || $tt === '*') {
            $conds[] = "(artist LIKE $like OR tags LIKE $like OR tags_cn LIKE $like)";
        } elseif ($tt === 'artist' || $tt === 'group' || $tt === 'author') {
            $conds[] = "(artist LIKE $like)";
        } else {
            $conds[] = "(tags LIKE $like OR tags_cn LIKE $like)";
        }
    }
    return implode(' OR ', $conds);
}

function _ensure_blacklist_hits($pdo, $bl_rows) {
    $fp = md5(json_encode($bl_rows));
    $meta = [];
    try { $meta = $pdo->query("SELECT k, v FROM blacklist_hits_meta")->fetchAll(PDO::FETCH_KEY_PAIR); } catch (Throwable $e) { $meta = []; }
    $cache_count = (int)$pdo->query("SELECT COUNT(*) FROM search_cache")->fetchColumn();
    $prev_count = isset($meta['cache_count']) ? (int)$meta['cache_count'] : -999999;
    // 规则变了 → 重建；新增/删除的缓存行超过阈值 → 重建（阈值避免爬取过程中每个请求都重建）
    $need = ((string)($meta['fp'] ?? '') !== $fp) || (abs($cache_count - $prev_count) > 100);
    if (!$need) return $fp;
    $pdo->exec("CREATE TABLE IF NOT EXISTS blacklist_hits (source TEXT NOT NULL, source_id TEXT NOT NULL, PRIMARY KEY (source, source_id))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS blacklist_hits_meta (k TEXT PRIMARY KEY, v TEXT)");
    $cond = _bl_like_conditions($bl_rows);
    $pdo->beginTransaction();
    try {
        $pdo->exec("DELETE FROM blacklist_hits");
        if ($cond !== '') {
            $pdo->exec("INSERT OR REPLACE INTO blacklist_hits (source, source_id) SELECT source, source_id FROM search_cache WHERE $cond");
        }
        $hits = (int)$pdo->query("SELECT COUNT(*) FROM blacklist_hits")->fetchColumn();
        $up = $pdo->prepare("INSERT OR REPLACE INTO blacklist_hits_meta (k, v) VALUES (?, ?)");
        $up->execute(['fp', $fp]);
        $up->execute(['cache_count', (string)$cache_count]);
        $up->execute(['hits', (string)$hits]);
        $up->execute(['built_at', date('c')]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
    }
    return $fp;
}

function _thumb_abs_path($thumb_path) {
    // thumb_path 可能是三种形态：NAS 绝对路径 /volume1/...、Windows 绝对路径（含 UNC）、
    // 以及 python 侧新写入的「相对项目根」路径 data/thumbs/...。相对路径按 $root 拼。
    global $root;
    $p = trim((string)$thumb_path);
    if ($p === '') return '';
    $is_abs = (strpos($p, '/') === 0)
        || (bool)preg_match('#^[A-Za-z]:[\\\\/]#', $p)
        || (strpos($p, '\\\\') === 0);
    if ($is_abs) return $p;
    return rtrim((string)$root, '/') . '/' . ltrim($p, '/');
}

function _open_sqlite($db_path) {
    $pdo = new PDO('sqlite:' . $db_path);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    // ——— 纯读场景安全的 6 条 PRAGMA 读优化（写请求也安全因为只有 crawl/download  worker 并发少，synchronous=NORMAL WAL 下仍安全，极端异常最多丢最后一次提交无数据损坏）
    $pdo->exec("PRAGMA busy_timeout = 8000");  // 写锁被占（例如同步/爬取进程正在写）时等待 8s 再报错，避免 UI 一点就 failed
    $pdo->exec("PRAGMA journal_mode = WAL");
    $pdo->exec("PRAGMA synchronous = NORMAL");   // FULL → NORMAL（WAL 下 ACID 仍满足；吞吐 +40%）
    $pdo->exec("PRAGMA cache_size = -16384");    // 页缓存 16MB（34.6MB DB 直接全装内存省 I/O）
    $pdo->exec("PRAGMA temp_store = MEMORY");    // ORDER BY / GROUP BY 临时表走内存，避免磁盘 TEMP B-TREE
    $pdo->exec("PRAGMA mmap_size = 268435456");  // 256MB mmap：读数据少 1 次 memcpy（纯 read 系统调用大幅减少）
    $pdo->exec("PRAGMA foreign_keys = OFF");
    // ——— 迁移守卫：用 user_version 保证 7 条复合索引 + 2 条数据修复 UPDATE 只跑 1 次，后续请求 0 成本（避免每次 cache_search 把读请求变写请求拖慢 4.7s）
    $SCHEMA_VER_TARGET = 3;
    $cur_ver = (int)$pdo->query("PRAGMA user_version")->fetchColumn();
    if ($cur_ver < $SCHEMA_VER_TARGET) {
        // ——— search_cache 专用 4 组复合索引（幂等 IF NOT EXISTS）：
        //     cache_search 典型路径 = source=? → category IN (..) → language IN (..) → ORDER BY uploaded_at DESC LIMIT N
        //     4 组覆盖搜索栏 4 种高频筛选组合，保证 ORDER BY 走 Index Ordered Scan 避免 USE TEMP B-TREE FOR ORDER BY
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sc_src_upd         ON search_cache (source,           uploaded_at DESC, crawled_at DESC)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sc_cat_upd         ON search_cache (category,         uploaded_at DESC, crawled_at DESC)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sc_lang_upd        ON search_cache (language,         uploaded_at DESC, crawled_at DESC)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sc_src_cat_lang_upd ON search_cache (source, category, language, uploaded_at DESC, crawled_at DESC)");
        // 高频 author/title 等值检索辅助（tags 是 JSON 大列 LIKE 本身不做索引靠全文/两阶段 LIKE 粗筛）
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sc_artist_upd      ON search_cache (artist, uploaded_at DESC)");
        // galleries 侧：downloaded_at 倒序浏览也是常见路径
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_gals_src_upd       ON galleries (source, downloaded_at DESC)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_gals_lang_cat_upd  ON galleries (language, category, downloaded_at DESC)");
        // 幂等修复旧数据：空 uploaded_at 统一写成 '0000-00-00'，保证 ORDER BY 直接走 uploaded_at 索引（不用包 COALESCE(NULLIF()) 让索引失效）
        $pdo->exec("UPDATE search_cache SET uploaded_at = '0000-00-00' WHERE uploaded_at IS NULL OR uploaded_at = ''");
        $pdo->exec("UPDATE galleries    SET uploaded_at = '0000-00-00' WHERE uploaded_at IS NULL OR uploaded_at = ''");
        if ($cur_ver < 2) {
            // ——— V2：galleries 唯一化 + UNIQUE 守卫 —————————————————————————————
            // 1. galleries 历史上 save_gallery() 有竞态时同一 (source,source_id) 可能插入 2+ 行，
            //    会把 cache_search 的 LEFT JOIN 1 行放大为 N 行（"Amateur Coloring Practice" 重复出现 2 次就是此根因）。
            //    先去重：每组保留最小 id，把其余 DELETE；再建立 UNIQUE 索引从数据层杜绝未来复发。
            $dups = $pdo->query("SELECT source, source_id, MIN(id) AS keep_id FROM galleries GROUP BY source, source_id HAVING COUNT(*)>1")->fetchAll();
            foreach ($dups as $d) {
                $stmt = $pdo->prepare("DELETE FROM galleries WHERE source=? AND source_id=? AND id>?");
                $stmt->execute([$d['source'], $d['source_id'], (int)$d['keep_id']]);
                $stmt2 = $pdo->prepare("DELETE FROM gallery_tags WHERE gallery_id NOT IN (SELECT id FROM galleries)");
                $stmt2->execute();
            }
            $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS ux_gals_src_sid ON galleries (source, source_id)");
            // 2. search_cache 同理：(source, source_id) 必须唯一，避免爬取去重失败时产生重复（虽然此表没有 JOIN 放大自己，但翻页时同一卡片会在两页都出现）。
            $sc_dups = $pdo->query("SELECT source, source_id FROM search_cache GROUP BY source, source_id HAVING COUNT(*)>1")->fetchAll();
            if (!empty($sc_dups)) {
                // 用隐式 rowid 去重保留最小 rowid 那一行（SQLite 每个表必有 rowid）
                foreach ($sc_dups as $d) {
                    $stmt = $pdo->prepare("DELETE FROM search_cache WHERE rowid NOT IN (SELECT MIN(rowid) FROM search_cache WHERE source=? AND source_id=?) AND source=? AND source_id=?");
                    $stmt->execute([$d['source'], $d['source_id'], $d['source'], $d['source_id']]);
                }
            }
            $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS ux_sc_src_sid ON search_cache (source, source_id)");
        }
        if ($cur_ver < 3) {
            // ——— V3：精确排除表（O(1) PK 查/删，SQL WHERE 走 NOT IN 前置索引排除，根除模糊黑名单每页 REGEXP 300ms+）
            //   excluded_sids        = 单本精确排除（(source, source_id) PK）
            //   excluded_participants = artist/group 精确排除（(kind, name) PK）
            $pdo->exec("CREATE TABLE IF NOT EXISTS excluded_sids (
                source     TEXT NOT NULL,
                source_id  TEXT NOT NULL,
                reason     TEXT DEFAULT '',
                created_at TEXT DEFAULT (datetime('now','localtime')),
                PRIMARY KEY (source, source_id)
            )");
            $pdo->exec("CREATE TABLE IF NOT EXISTS excluded_participants (
                kind       TEXT NOT NULL,        -- 'artist' | 'group'
                name       TEXT NOT NULL,
                reason     TEXT DEFAULT '',
                created_at TEXT DEFAULT (datetime('now','localtime')),
                PRIMARY KEY (kind, name)
            )");
            // 把既存 tag_blacklist 里 artist/group 精确类一次性同步到 excluded_participants（避免新表刚建好但旧条目不生效）
            $pdo->exec("INSERT OR IGNORE INTO excluded_participants (kind, name, reason)
                        SELECT 'artist', tag_value, 'migrated from tag_blacklist (v3)'
                        FROM tag_blacklist WHERE tag_type IN ('artist','group','author','*') AND tag_value!=''");
        }
        $pdo->exec("PRAGMA user_version = $SCHEMA_VER_TARGET");
    }
    return $pdo;
}

// --- Route actions ---
require_once __DIR__ . '/compression_apply_lib.php';

try {
    // 全局 PDO：所有 sqlite 连接统一走 _open_sqlite（PRAGMA + 索引初始化）
    function _pdo($path = null) {
        global $root;
        static $last_path = null, $last_pdo = null;
        if ($path === null) $path = $root . '/data/ehlib.db';
        if ($last_pdo && $last_path === $path) return $last_pdo;
        $last_path = $path;
        $last_pdo = _open_sqlite($path);
        return $last_pdo;
    }

    switch ($action) {
        // ——— 调试用：触发一次 _open_sqlite() 以便 SCHEMA v2 去重迁移立刻生效（下次访问缓存页也会自动触发，这里提供一个显式的 HTTP 入口）
        case 'db_migrate_v2':
            try {
                $pdo = _pdo();
                $cur_ver = (int)$pdo->query("PRAGMA user_version")->fetchColumn();
                $g_dup = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT 1 FROM galleries GROUP BY source,source_id HAVING COUNT(*)>1)")->fetchColumn();
                $sc_dup = (int)$pdo->query("SELECT COUNT(*) FROM (SELECT 1 FROM search_cache GROUP BY source,source_id HAVING COUNT(*)>1)")->fetchColumn();
                $g_total = (int)$pdo->query("SELECT COUNT(*) FROM galleries")->fetchColumn();
                $sc_total = (int)$pdo->query("SELECT COUNT(*) FROM search_cache")->fetchColumn();
                // 列出 galleries 所有 (source,source_id) 重复组的 前 20 组，方便核对
                $dup_list = $pdo->query("SELECT source, source_id, COUNT(*) AS c, MIN(id) AS keep_id FROM galleries GROUP BY source,source_id HAVING COUNT(*)>1 ORDER BY c DESC LIMIT 20")->fetchAll();
                json_exit([
                    'user_version_before' => $cur_ver,
                    'galleries_dup_groups' => $g_dup,
                    'search_cache_dup_groups' => $sc_dup,
                    'galleries_total' => $g_total,
                    'search_cache_total' => $sc_total,
                    'sample_dup_groups' => $dup_list,
                    'note' => '下次 GET cache_search 时将自动触发 SCHEMA v2 去重迁移（DELETE 重复 (src,sid)+UNIQUE 索引），本接口只读当前状态不执行任何修改。'
                ]);
            } catch (Throwable $e) { error_exit($e->getMessage()); }
            break;

        case 'get_config':
            $config = read_config();
            // 2026-11-27：cookie 脱敏。本 action 无鉴权，原先直接回明文凭据 ——
            // 即便 Web 根封住了，任意内网主机一次 GET 就能拿走 exhentai/nhentai 的登录凭据。
            // 有值的字段统一回 __SET__，前端显示为「已保存 / 留空不变」，save_config 时由
            // restore_masked_secrets() 还原为磁盘上的真值。
            if (isset($config['cookies']) && is_array($config['cookies'])) {
                foreach ($config['cookies'] as $__site => $__kv) {
                    if (!is_array($__kv)) continue;
                    foreach ($__kv as $__k => $__v) {
                        // 任何非空标量都脱敏（ipb_member_id 在 config 里是数字，不能只判 is_string）
                        if ($__v !== '' && $__v !== null && is_scalar($__v)) {
                            $config['cookies'][$__site][$__k] = '__SET__';
                        }
                    }
                }
                unset($__site, $__kv, $__k, $__v);
            }
            json_exit(['config' => $config]);
            break;

        case 'save_config':
            $data = json_decode(file_get_contents('php://input'), true);
            if (!$data) error_exit('Invalid JSON body');
            // get_config 回的是 __SET__ 掩码，这里换回磁盘上的真值（2026-11-27）
            $data = restore_masked_secrets($data);
            write_config($data);
            json_exit(['message' => 'Configuration saved']);
            break;

        case 'get_galleries':
            $source = $_GET['source'] ?? '';
            $tag_name = $_GET['tag'] ?? '';
            $tags_raw = $_GET['tags'] ?? '';
            $tag_mode = $_GET['tag_mode'] ?? 'any';
            $artist = $_GET['artist'] ?? '';
            $language = $_GET['language'] ?? '';
            $per_page = max(1, min(200, (int)($_GET['per_page'] ?? 30)));
            $page = max(1, (int)($_GET['page'] ?? 1));
            $offset = ($page - 1) * $per_page;
            $tag_names = [];
            if ($tags_raw !== '') {
                foreach (explode(',', $tags_raw) as $tag) {
                    $tag = trim($tag);
                    if ($tag !== '') $tag_names[] = $tag;
                }
            }
            // 兼容：单 tag=xxx 参数里用 , ; ， & 分隔时视为多 tag AND（自动把 tag_mode 强制 all）
            if ($tag_name !== '') {
                $parts = _split_and_tokens($tag_name);
                if (count($parts) > 1) {
                    $tag_names = array_merge($tag_names, $parts);
                    if (!isset($_GET['tag_mode'])) $tag_mode = 'all'; // 仅在用户没显式传 tag_mode 时强制
                } else {
                    $tag_names[] = $tag_name;
                }
            }
            $tag_names = array_values(array_unique(array_filter($tag_names, function($x){ return $x !== ''; })));
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                ensure_compression_columns_pdo($pdo);
                $pdo->sqliteCreateFunction('regexp', function ($pattern, $subject) {
                    if ($pattern === null || $pattern === '') return 0;
                    $p = @preg_match('/' . str_replace('/', '\\/', (string)$pattern) . '/ui' , (string)$subject);
                    return $p === 1 ? 1 : 0;
                }, 2);

                // ————— tag_blacklist：下载图库浏览(get_galleries)不生效（用户不会下载被排除对象，且 REGEXP 入 SQL 拖慢），此处仅建表空占位保持一致性
                $pdo->exec("CREATE TABLE IF NOT EXISTS tag_blacklist (id INTEGER PRIMARY KEY AUTOINCREMENT, tag_type TEXT NOT NULL DEFAULT '', tag_value TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT '', UNIQUE(tag_type, tag_value))");

                $params = [];
                $has_tags = !empty($tag_names);
                $from = $has_tags ? 'galleries g' : 'galleries';
                $joins = '';
                $prefix = $has_tags ? 'g.' : '';
                $where = 'WHERE 1=1';

                if ($has_tags) {
                    $joins = ' JOIN gallery_tags gt ON g.id = gt.gallery_id JOIN tags t ON gt.tag_id = t.id';
                    $likes = [];
                    foreach ($tag_names as $tag) {
                        $pattern = _strict_token_safe($tag);
                        if ($pattern !== '') {
                            $likes[] = _sql_regexp('t.name', $pattern, $params);
                        }
                    }
                    $likes = array_filter($likes, function($x){ return $x !== ''; });
                    $where = empty($likes) ? 'WHERE 1=1' : ('WHERE (' . implode(' OR ', $likes) . ')');
                }
                if ($source) { $where .= ' AND ' . $prefix . 'source=?'; $params[] = $source; }
                if ($artist) {
                    // galleries 的 artist 列支持多作者 AND（, ; ， & 分隔）→ 用 AND-lookahead 合并为单 REGEXP
                    $artist_tokens = _split_and_tokens($artist);
                    $token_pats = [];
                    foreach ($artist_tokens as $a_tok) {
                        $p = _pattern_artist_col($a_tok);
                        if ($p !== '') $token_pats[] = $p;
                    }
                    if (!empty($token_pats)) {
                        $merged = _merge_and_patterns($token_pats);
                        if ($merged !== '') {
                            $where .= ' AND ' . _sql_regexp($prefix . 'artist', $merged, $params);
                        }
                    }
                }
                if ($language) {
                    $langs = array_filter(array_map('trim', explode(',', $language)));
                    if (!empty($langs)) {
                        $placeholders = implode(',', array_fill(0, count($langs), '?'));
                        $where .= ' AND ' . $prefix . 'language IN (' . $placeholders . ')';
                        foreach ($langs as $l) $params[] = $l;
                    }
                }

                $group_having = '';
                if ($has_tags && $tag_mode === 'all') {
                    $group_having = ' GROUP BY g.id HAVING COUNT(DISTINCT t.id) = ' . count($tag_names);
                }

                // Count query
                if ($has_tags && $tag_mode === 'all') {
                    $count_query = "SELECT COUNT(*) FROM (SELECT g.id FROM $from $joins $where $group_having) AS cnt";
                } elseif ($has_tags) {
                    $count_query = "SELECT COUNT(DISTINCT g.id) FROM $from $joins $where";
                } else {
                    $count_query = "SELECT COUNT(*) FROM $from $where";
                }
                $count_stmt = $pdo->prepare($count_query);
                $count_stmt->execute($params);
                $total = (int)$count_stmt->fetchColumn();

                // Data query with limit/offset
                $select_cols = $has_tags ? 'DISTINCT g.*' : '*';
                $order_col = $prefix . 'uploaded_at';
                $order_id_col = $prefix . 'source_id';
                $data_query = "SELECT $select_cols FROM $from $joins $where $group_having ORDER BY $order_col DESC, CAST(SUBSTR($order_id_col || '/', 1, INSTR($order_id_col || '/', '/') - 1) AS INTEGER) DESC LIMIT $per_page OFFSET $offset";
                $stmt = $pdo->prepare($data_query);
                $stmt->execute($params);
                $rows = $stmt->fetchAll();
                $galleries = [];
                foreach ($rows as $row) {
                    $total_pages = (int)($row['total_pages'] ?? 0);
                    $downloaded_pages = count_downloaded_pages($row['local_path'] ?? '');
                    $is_complete = (int)($row['is_complete'] ?? 0) === 1;
                    $compression_info = @json_decode((string)($row['compression_info'] ?? ''), true);
                    if (!is_array($compression_info)) $compression_info = [];
                    $galleries[] = [
                        'id' => (int)($row['id'] ?? 0),
                        'source' => $row['source'] ?? '',
                        'source_id' => $row['source_id'] ?? '',
                        'title' => $row['title'] ?? '',
                        'title_jp' => $row['title_jp'] ?? '',
                        'language' => $row['language'] ?? '',
                        'category' => $row['category'] ?? '',
                        'file_size' => (int)($row['file_size'] ?? 0),
                        'compression_status' => $row['compression_status'] ?? '',
                        'compression_savings_pct' => isset($row['compression_savings_pct'])
                            ? (float)$row['compression_savings_pct']
                            : (isset($compression_info['savings_pct_overall'])
                                ? (float)$compression_info['savings_pct_overall'] : null),
                        'compression_used_count' => (int)($compression_info['used_candidate_count']
                            ?? ($compression_info['used_avif_count'] ?? ($compression_info['used_webp_count'] ?? 0))),
                        'pages' => $total_pages,
                        'total_pages' => $total_pages,
                        'downloaded_pages' => $downloaded_pages,
                        'is_complete' => $is_complete,
                        'downloaded_at' => $row['downloaded_at'] ?? '',
                        'uploaded_at' => $row['uploaded_at'] ?? '',
                        'cover_url' => public_cover_url(
                            $row['local_path'] ?? '',
                            $row['source'] ?? '',
                            $row['source_id'] ?? ''
                        ),
                    ];
                }
                json_exit(['galleries' => $galleries, 'total' => $total, 'page' => $page, 'per_page' => $per_page]);
            } catch (Throwable $e) {
                error_exit($e->getMessage());
            }
            break;
        case 'get_gallery_detail':
            $source = $_GET['source'] ?? '';
            $source_id = $_GET['source_id'] ?? '';
            if (!$source || !$source_id) error_exit('source and source_id required');
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                $stmt = $pdo->prepare('SELECT id, title, title_jp, artist, group_name, language, category, total_pages, uploaded_at, file_size, local_path, downloaded_at, tags, tags_cn FROM galleries WHERE source=? AND source_id=?');
                $stmt->execute([$source, $source_id]);
                $gallery = $stmt->fetch();
                if (!$gallery) error_exit('Gallery not found');
                $stmt2 = $pdo->prepare(
                    'SELECT t.type, t.name, COALESCE(t.match_keys,\'\') AS match_keys FROM tags t
                     JOIN gallery_tags gt ON t.id = gt.tag_id
                     JOIN galleries g ON gt.gallery_id = g.id
                     WHERE g.source=? AND g.source_id=?
                     ORDER BY t.type, t.name'
                );
                $stmt2->execute([$source, $source_id]);
                $tags = $stmt2->fetchAll();
                // 兜底 1：优先用 galleries.tags_cn JSON 列（Python 已 translate_tags 写好）
                $final_tags = '';
                $gallery_tags_cn = isset($gallery['tags_cn']) ? (string)$gallery['tags_cn'] : '';
                $gallery_tags_raw = isset($gallery['tags']) ? (string)$gallery['tags'] : '';
                if ($gallery_tags_cn !== '' || $gallery_tags_raw !== '') {
                    $final_tags = _t_translate_tags_json($gallery_tags_raw, $gallery_tags_cn);
                }
                if ($final_tags !== '') {
                    $gallery['tags'] = @json_decode($final_tags, true) ?: [];
                } else {
                    // 兜底 2：galleries 表没存 tags JSON → 用 join 的 flat rows + 对 name 拆 | 查翻译
                    $translated_rows = [];
                    foreach ($tags as $r) {
                        if (!is_array($r)) { $translated_rows[] = $r; continue; }
                        $ns = isset($r['type']) ? (string)$r['type'] : '';
                        $name = isset($r['name']) ? (string)$r['name'] : '';
                        if ($ns === '' || $name === '') { $translated_rows[] = $r; continue; }
                        $aliases = _t_split_aliases($name);
                        $extra = [];
                        if (!empty($r['match_keys'])) {
                            $parsed_mk = @json_decode((string)$r['match_keys'], true);
                            if (is_array($parsed_mk)) {
                                foreach ($parsed_mk as $mk) {
                                    if (is_string($mk) && $mk !== '') $extra[] = $mk;
                                }
                            }
                        }
                        $all_extra = array_values(array_unique(array_merge($aliases, $extra)));
                        $cn = _t_translate_single($ns, $name, $all_extra);
                        if ($cn !== null && $cn !== '') {
                            $r['name_cn'] = $cn;
                        }
                        $translated_rows[] = $r;
                    }
                    $gallery['tags'] = $translated_rows;
                }
                json_exit(['gallery' => $gallery]);
            } catch (Throwable $e) {
                error_exit($e->getMessage());
            }
            break;

        case 'refresh_metadata':
            $source = $_POST['source'] ?? '';
            $source_id = $_POST['source_id'] ?? '';
            if (!$source || !$source_id) error_exit('source and source_id required');
            $args = ['refresh-metadata', $source, $source_id];
            $result = run_python($args, 120);
            $ok = $result['ok'] || (strpos($result['stdout'] . $result['stderr'], 'Metadata refreshed:') !== false);
            json_exit([
                'output' => $result['stdout'] ?: $result['stderr'],
                'exit_code' => $result['exit_code'],
            ], $ok);
            break;

        case 'delete_cache':
            $source = $_POST['source'] ?? $_GET['source'] ?? '';
            $source_id = $_POST['source_id'] ?? $_GET['source_id'] ?? '';
            if (!$source || !$source_id) error_exit('source and source_id required');
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                $stmt = $pdo->prepare('DELETE FROM search_cache WHERE source=? AND source_id=?');
                $stmt->execute([$source, $source_id]);
                $deleted = $stmt->rowCount();
                _total_cache_purge($root);
                json_exit(['message' => 'Deleted ' . $deleted . ' cache record(s)']);
            } catch (Throwable $e) {
                error_exit($e->getMessage());
            }
            break;

        case 'batch_delete_cache':
            $ids_raw = $_POST['ids'] ?? $_GET['ids'] ?? '';
            if (!$ids_raw) error_exit('ids required');
            $ids = json_decode($ids_raw, true);
            if (!is_array($ids) || empty($ids)) error_exit('ids must be a non-empty array');
            $source = 'exhentai';
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                $pdo->exec("PRAGMA synchronous=OFF");
                $count = 0;
                $stmt = $pdo->prepare('DELETE FROM search_cache WHERE source=? AND source_id=?');
                foreach ($ids as $sid) {
                    $stmt->execute([$source, $sid]);
                    $count += $stmt->rowCount();
                }
                _total_cache_purge($root);
                json_exit(['message' => 'Deleted ' . $count . ' records', 'deleted' => $count]);
            } catch (Throwable $e) {
                error_exit($e->getMessage());
            }
            break;

        case 'delete_gallery':
            $source = $_POST['source'] ?? $_GET['source'] ?? '';
            $source_id = $_POST['source_id'] ?? $_GET['source_id'] ?? '';
            if (!$source || !$source_id) error_exit('source and source_id required');
            // 2026-11-27：这两个值直接参与路径拼接（$download_base/$source/$source_id），
            // 必须限定为单段目录名：首字符不能是点（挡掉 "." / ".." / 隐藏名），后续仅允许安全字符。
            if (!preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.\-]*$/', $source)
                || !preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.\-]*$/', $source_id)) {
                error_exit('source / source_id 含非法字符');
            }
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                $pdo->exec('PRAGMA foreign_keys = ON');

                $stmt = $pdo->prepare('SELECT id, title, local_path FROM galleries WHERE source=? AND source_id=?');
                $stmt->execute([$source, $source_id]);
                $gallery = $stmt->fetch();
                if (!$gallery) error_exit('Gallery not found');

                // 2026-11-27：沙箱边界固定为 <项目根>/downloads，不再跟随可被改写的 config['download']['path']
                $download_base = download_sandbox_root();
                $local_path = trim((string)($gallery['local_path'] ?? ''));
                $target_dir = '';
                if ($local_path !== '') {
                    $normalized_local = normalize_path($local_path);
                    if (is_path_within($normalized_local, $download_base)) {
                        $target_dir = $normalized_local;
                    }
                }
                if ($target_dir === '' || !file_exists($target_dir)) {
                    // 尝试通过 source/source_id 推导实际路径（处理路径格式不一致的情况）
                    $expected_subdir = str_replace('/', '_', $source_id);
                    $candidate = $download_base . DIRECTORY_SEPARATOR . $source . DIRECTORY_SEPARATOR . $expected_subdir;
                    $normalized_candidate = normalize_path($candidate);
                    if (is_path_within($normalized_candidate, $download_base) && file_exists($normalized_candidate)) {
                        $target_dir = $normalized_candidate;
                        // 更新 DB 中的 local_path 为正确路径
                        $pdo->prepare('UPDATE galleries SET local_path=? WHERE id=?')->execute([$normalized_candidate, $gallery['id']]);
                    }
                }
                if ($target_dir !== '') {
                    if (!delete_dir_recursive($target_dir)) {
                        error_exit('Failed to delete local gallery directory');
                    }
                }

                $stmt = $pdo->prepare('DELETE FROM galleries WHERE id=?');
                $stmt->execute([$gallery['id']]);
                if ($stmt->rowCount() < 1) {
                    error_exit('Failed to delete gallery record');
                }

                json_exit([
                    'message' => 'Gallery deleted',
                    'deleted' => [
                        'source' => $source,
                        'source_id' => $source_id,
                        'title' => $gallery['title'] ?? '',
                    ],
                ]);
            } catch (Throwable $e) {
                error_exit($e->getMessage());
            }
            break;

        case 'get_download_progress':
            $progress_dir = $root . '/data/progress';
            if (!is_dir($progress_dir)) {
                json_exit(['tasks' => []]);
                break;
            }
            $files = glob($progress_dir . '/*.json');
            $tasks = [];
            $now = time();
            foreach ($files as $f) {
                $content = @file_get_contents($f);
                if ($content === false) continue;
                $data = @json_decode($content, true);
                if (!is_array($data)) continue;
                $mtime = $data['updated_at'] ?? 0;
                $age = $now - $mtime;
                $source = $data['source'] ?? '';
                $stale = ($source === 'crawl') ? 7200 : 300;
                if ($age > $stale) {
                    @unlink($f);
                    continue;
                }
                $tasks[] = $data;
            }
            usort($tasks, function ($a, $b) {
                $cmp = strcmp($a['source'] ?? '', $b['source'] ?? '');
                if ($cmp !== 0) return $cmp;
                return strcmp($a['source_id'] ?? '', $b['source_id'] ?? '');
            });
            json_exit(['tasks' => $tasks]);
            break;

        case 'get_image_list':
            $source = $_GET['source'] ?? '';
            $source_id = $_GET['source_id'] ?? '';
            if (!$source || !$source_id) error_exit('source and source_id required');
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                $stmt = $pdo->prepare('SELECT total_pages, local_path FROM galleries WHERE source=? AND source_id=?');
                $stmt->execute([$source, $source_id]);
                $row = $stmt->fetch();
                if (!$row || empty($row['local_path'])) error_exit('Gallery not found');
                $local_path = normalize_path($row['local_path']);
                $download_base = resolve_download_path();
                if (!is_dir($local_path) || !is_path_within($local_path, $download_base)) {
                    $sourceDir = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)$source);
                    $sourceIdDir = str_replace('/', '_', (string)$source_id);
                    $candidate = normalize_path($download_base . DIRECTORY_SEPARATOR . $sourceDir . DIRECTORY_SEPARATOR . $sourceIdDir);
                    if (is_dir($candidate) && is_path_within($candidate, $download_base)) $local_path = $candidate;
                }
                if (!is_path_within($local_path, $download_base)) error_exit('Path outside download directory');
                $total_pages = (int)$row['total_pages'];
                $images = [];
                for ($i = 1; $i <= $total_pages; $i++) {
                    $found = false;
                    foreach (['avif', 'webp', 'jpg', 'jpeg', 'png', 'gif'] as $ext) {
                        $candidate = $local_path . DIRECTORY_SEPARATOR . sprintf('%03d', $i) . '.' . $ext;
                        if (is_file($candidate)) {
                            $images[] = [
                                'page' => $i,
                                'file' => sprintf('%03d', $i) . '.' . $ext,
                                'url' => $ext === 'avif'
                                    ? gallery_image_api_url($source, $source_id, $i)
                                    : public_image_url_from_path($candidate),
                            ];
                            $found = true;
                            break;
                        }
                    }
                    if (!$found) {
                        foreach (['avif', 'webp', 'jpg', 'jpeg', 'png', 'gif'] as $ext) {
                            $candidate = $local_path . DIRECTORY_SEPARATOR . $i . '.' . $ext;
                            if (is_file($candidate)) {
                                $images[] = [
                                    'page' => $i,
                                    'file' => $i . '.' . $ext,
                                    'url' => $ext === 'avif'
                                        ? gallery_image_api_url($source, $source_id, $i)
                                        : public_image_url_from_path($candidate),
                                ];
                                $found = true;
                                break;
                            }
                        }
                    }
                    if (!$found) {
                        $images[] = ['page' => $i, 'file' => ''];
                    }
                }
                json_exit([
                    'source' => $source,
                    'source_id' => $source_id,
                    'total_pages' => $total_pages,
                    'images' => $images,
                ]);
            } catch (Throwable $e) {
                error_exit($e->getMessage());
            }
            break;

        case 'serve_cache_thumb':
            $source = $_GET['source'] ?? 'exhentai';
            $source_id = $_GET['source_id'] ?? '';
            if (!$source_id) error_exit('source_id required');
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                $stmt = $pdo->prepare('SELECT thumb_path FROM search_cache WHERE source=? AND source_id=?');
                $stmt->execute([$source, $source_id]);
                $row = $stmt->fetch();
                if (!$row || empty($row['thumb_path'])) error_exit('Thumb not found');
                $thumb_path = _thumb_abs_path((string)$row['thumb_path']);
                // ——— 安全：防止 DB 里被注入 .. / \ / Windows 绝对路径穿越
                //     1. realpath 解析后必须以真实的 data_dir 根开头
                //     2. 扩展名白名单 jpg/jpeg/png/gif/webp/avif 只允许图片
                $data_dir = realpath($root . '/data') ?: $root . '/data';
                $rp = @realpath($thumb_path);
                if ($rp === false) error_exit('Thumb file not found');
                $norm_data = rtrim(str_replace('\\', '/', $data_dir), '/');
                $norm_rp   = rtrim(str_replace('\\', '/', $rp), '/');
                if (strpos($norm_rp, $norm_data . '/') !== 0 && $norm_rp !== $norm_data) {
                    error_exit('Invalid thumb path (outside data dir)');
                }
                if (!is_file($rp)) error_exit('Thumb file not found');
                $ext = strtolower(pathinfo($rp, PATHINFO_EXTENSION));
                $mime = ['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif','webp'=>'image/webp','avif'=>'image/avif'];
                if (!isset($mime[$ext])) error_exit('Invalid thumb extension');
                header('Content-Type: ' . $mime[$ext]);
                header('Cache-Control: max-age=86400');
                readfile($rp);
                exit;
            } catch (Throwable $e) {
                error_exit($e->getMessage());
            }
            break;

        case 'serve_image':
            $source = $_GET['source'] ?? '';
            $source_id = $_GET['source_id'] ?? '';
            $page = $_GET['page'] ?? '';
            if ($source === '' || $source_id === '' || $page === '') error_exit('source, source_id and page required');
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                $stmt = $pdo->prepare('SELECT local_path FROM galleries WHERE source=? AND source_id=?');
                $stmt->execute([$source, $source_id]);
                $row = $stmt->fetch();
                if (!$row || empty($row['local_path'])) error_exit('Gallery not found');
                $local_path = normalize_path($row['local_path']);
                $download_base = resolve_download_path();
                if (!is_dir($local_path) || !is_path_within($local_path, $download_base)) {
                    $sourceDir = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)$source);
                    $sourceIdDir = str_replace('/', '_', (string)$source_id);
                    $candidate = normalize_path($download_base . DIRECTORY_SEPARATOR . $sourceDir . DIRECTORY_SEPARATOR . $sourceIdDir);
                    if (is_dir($candidate) && is_path_within($candidate, $download_base)) $local_path = $candidate;
                }
                if (!is_path_within($local_path, $download_base)) error_exit('Path outside download directory');
                $img_path = find_gallery_image_path($local_path, $page);
                if (!$img_path || !is_file($img_path)) error_exit('Image file not found');
                $rp = @realpath($img_path);
                if ($rp === false) error_exit('Image file not found');
                $norm_base = rtrim(str_replace('\\', '/', normalize_path($download_base)), '/');
                $norm_rp   = rtrim(str_replace('\\', '/', $rp), '/');
                if (strpos($norm_rp, $norm_base . '/') !== 0 && $norm_rp !== $norm_base) {
                    error_exit('Invalid image path (outside download dir)');
                }
                $ext = strtolower(pathinfo($rp, PATHINFO_EXTENSION));
                $mime = ['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif','webp'=>'image/webp','avif'=>'image/avif'];
                if (!isset($mime[$ext])) error_exit('Invalid image extension');
                header('Content-Type: ' . $mime[$ext]);
                header('Cache-Control: max-age=86400');
                readfile($rp);
                exit;
            } catch (Throwable $e) {
                error_exit($e->getMessage());
            }
            break;

        case 'recover_orphans':
            $source = $_POST['source'] ?? '';
            $args = ['recover-orphans'];
            if ($source) { $args[] = '--source'; $args[] = $source; }
            $result = run_python($args, 300);
            $ok = $result['ok'] || (strpos($result['stdout'] . $result['stderr'], 'Recovery complete') !== false);
            json_exit([
                'output' => $result['stdout'] ?: $result['stderr'],
                'exit_code' => $result['exit_code'],
            ], $ok);
            break;

        case 'download':
            $source = $_POST['source'] ?? '';
            $id = $_POST['id'] ?? '';
            $url = $_POST['url'] ?? '';
            $gid = $_POST['gid'] ?? '';
            $token = $_POST['token'] ?? '';
            $force = !empty($_POST['force']);

            if ($url) {
                $args = ['download', '--url', $url];
            } elseif ($id && $source) {
                $args = ['download', $source, '--id', $id];
            } elseif ($gid && $token) {
                $args = ['download', '--gid', $gid, '--token', $token];
            } else {
                error_exit('Provide --url, --id+source, or --gid+--token');
            }
            if ($force) $args[] = '--force';
            $result = run_python_locked($args, 7200);
            json_exit([
                'output' => $result['stdout'] ?: $result['stderr'],
                'exit_code' => $result['exit_code'],
            ], $result['ok']);
            break;

        case 'batch_download':
            $urls_raw = file_get_contents('php://input');
            $lines = array_filter(explode("\n", str_replace("\r\n", "\n", $urls_raw)));
            $tmpfile = $root . '/data/batch_' . time() . '.txt';
            if (!is_dir($root . '/data')) mkdir($root . '/data', 0755, true);
            file_put_contents($tmpfile, implode("\n", $lines));
            $args = ['batch', '--file', $tmpfile];
            $force = !empty($_POST['force']);
            if ($force) $args[] = '--force';
            $result = run_python_locked($args, 21600);
            @unlink($tmpfile);
            json_exit([
                'output' => $result['stdout'] ?: $result['stderr'],
                'exit_code' => $result['exit_code'],
            ], $result['ok']);
            break;

        case 'stop_download':
            $cancel_file = $root . '/data/download_cancel.flag';
            file_put_contents($cancel_file, '1');
            // 清理所有下载相关的进度文件
            $progress_dir = $root . '/data/progress';
            foreach (glob($progress_dir . '/*.json') as $f) {
                $content = @file_get_contents($f);
                $data = @json_decode($content, true);
                if (is_array($data) && isset($data['status']) && $data['status'] === 'downloading') {
                    @unlink($f);
                }
            }
            json_exit(['message' => '下载任务已终止'], true);
            break;

        case 'sync_favorite_authors':
            $favcats_raw = trim((string)($_POST['favcats'] ?? '0,1,9'));
            $pages_per_cat = max(0, (int)($_POST['pages_per_cat'] ?? 0));
            $max_detail = max(0, (int)($_POST['max_detail'] ?? 0));
            $dry_run = !empty($_POST['dry_run']);
            $no_upsert_name = !empty($_POST['no_upsert_name']);
            $force_metadata = !empty($_POST['force_metadata']);

            $favcats = [];
            if ($favcats_raw !== '') {
                foreach (explode(',', $favcats_raw) as $c) {
                    $c = (int)trim($c);
                    if ($c >= 0 && $c <= 9) $favcats[] = $c;
                }
            }
            $favcats = array_values(array_unique($favcats));
            if (empty($favcats)) $favcats = [0, 1, 9];

            $args = ['sync-exhentai-favorite-authors'];
            $args[] = '--favcats';
            $args[] = implode(',', $favcats);
            if ($pages_per_cat > 0) { $args[] = '--pages-per-cat'; $args[] = (string)$pages_per_cat; }
            if ($max_detail > 0) { $args[] = '--max-detail'; $args[] = (string)$max_detail; }
            if ($dry_run) $args[] = '--dry-run';
            if ($no_upsert_name) $args[] = '--no-upsert-name';
            if ($force_metadata) $args[] = '--force-metadata';

            $timeout = 3600;
            $snapshot_path = $root . '/data/sync_fav_snapshot.json';
            $stream = !empty($_POST['stream']);
            $chunk_hook = null;
            if ($stream) {
                @file_put_contents($snapshot_path, json_encode([
                    'started_at' => date('c'),
                    'stage' => 'starting',
                    'last_line' => null,
                    'log_lines' => [],
                    'events' => [],
                    'finished' => false,
                ], JSON_UNESCAPED_UNICODE));
                $chunk_hook = function ($info) use ($snapshot_path) {
                    $chunk = isset($info['chunk']) ? (string)$info['chunk'] : '';
                    if ($chunk === '') return;
                    $snap = @json_decode(@file_get_contents($snapshot_path), true);
                    if (!is_array($snap)) $snap = ['log_lines' => [], 'events' => [], 'stage' => 'running'];
                    if (!isset($snap['log_lines']) || !is_array($snap['log_lines'])) $snap['log_lines'] = [];
                    if (!isset($snap['events']) || !is_array($snap['events'])) $snap['events'] = [];
                    $buf = isset($snap['_buf']) ? (string)$snap['_buf'] : '';
                    $buf .= $chunk;
                    $parts = explode("\n", str_replace("\r\n", "\n", $buf));
                    $buf = (string)array_pop($parts);
                    foreach ($parts as $ln) {
                        $ln = rtrim($ln, "\r");
                        if ($ln === '') continue;
                        $snap['last_line'] = $ln;
                        $first = substr($ln, 0, 1);
                        if ($first === '{') {
                            $decoded = @json_decode($ln, true);
                            if (is_array($decoded) && isset($decoded['__kind'])) {
                                $snap['events'][] = $decoded;
                                if (count($snap['events']) > 400) {
                                    $snap['events'] = array_slice($snap['events'], -300);
                                }
                                if (isset($decoded['stage'])) $snap['stage'] = (string)$decoded['stage'];
                            }
                        }
                        $snap['log_lines'][] = $ln;
                        if (count($snap['log_lines']) > 500) {
                            $snap['log_lines'] = array_slice($snap['log_lines'], -400);
                        }
                    }
                    $snap['_buf'] = $buf;
                    @file_put_contents($snapshot_path, json_encode($snap, JSON_UNESCAPED_UNICODE));
                };
            }
            try {
                $result = $chunk_hook ? run_python_locked($args, $timeout, $chunk_hook) : run_python_locked($args, $timeout);
            } finally {
                if ($stream && is_file($snapshot_path)) {
                    $snap = @json_decode(@file_get_contents($snapshot_path), true);
                    if (!is_array($snap)) $snap = [];
                    $snap['finished'] = true;
                    $snap['finished_at'] = date('c');
                    @file_put_contents($snapshot_path, json_encode($snap, JSON_UNESCAPED_UNICODE));
                }
            }
            $stdout = (string)($result['stdout'] ?? '');
            $stderr = (string)($result['stderr'] ?? '');
            $combined = trim($stdout) !== '' ? $stdout : $stderr;
            $summary = null;
            if (trim($stdout) !== '') {
                $buf = '';
                $depth = 0;
                $inStr = false;
                $esc = false;
                $lines = explode("\n", str_replace("\r\n", "\n", $stdout));
                for ($i = count($lines) - 1; $i >= 0; $i--) {
                    $rawLine = $lines[$i];
                    for ($j = strlen($rawLine) - 1; $j >= 0; $j--) {
                        $ch = $rawLine[$j];
                        if ($esc) { $buf = $ch . $buf; $esc = false; continue; }
                        if ($ch === '\\') { $buf = $ch . $buf; $esc = true; continue; }
                        if ($inStr) { if ($ch === '"') $inStr = false; $buf = $ch . $buf; continue; }
                        if ($ch === '"') { $inStr = true; $buf = $ch . $buf; continue; }
                        if ($ch === '{' || $ch === '[') { $depth++; $buf = $ch . $buf; }
                        elseif ($ch === '}' || $ch === ']') { $depth--; $buf = $ch . $buf; }
                        else { $buf = $ch . $buf; }
                        if ($depth === 0 && ($ch === '{' || $ch === ']')) {
                            $decoded = @json_decode(trim($buf), true);
                            if (is_array($decoded) && empty($decoded['__kind'])) { $summary = $decoded; break 2; }
                            $buf = '';
                        }
                    }
                }
                if ($summary === null) {
                    for ($i = count($lines) - 1; $i >= 0; $i--) {
                        $line = trim($lines[$i]);
                        if ($line === '') continue;
                        $first = substr($line, 0, 1);
                        if ($first === '{' || $first === '[') {
                            $decoded = @json_decode($line, true);
                            if (is_array($decoded) && empty($decoded['__kind'])) { $summary = $decoded; break; }
                        }
                    }
                }
                if ($summary === null) {
                    $cleaned = preg_replace('/^__EVT__.*$/m', '', $stdout);
                    $cleaned = trim((string)$cleaned);
                    if ($cleaned !== '') {
                        $decoded = @json_decode($cleaned, true);
                        if (is_array($decoded) && empty($decoded['__kind'])) { $summary = $decoded; }
                    }
                }
            }
            $ok = !empty($result['ok']);
            $resp = [
                'ok' => $ok,
                'output' => $combined,
                'exit_code' => $result['exit_code'] ?? -1,
                'summary' => $summary,
            ];
            if (!$ok && !empty($result['error'])) $resp['error'] = $result['error'];
            json_exit($resp, $ok);
            break;

        case 'get_sync_fav_progress':
            $snapshot_path = $root . '/data/sync_fav_snapshot.json';
            $snap = is_file($snapshot_path) ? @json_decode(@file_get_contents($snapshot_path), true) : null;
            json_exit([
                'ok' => true,
                'snapshot' => is_array($snap) ? $snap : null,
                'exists' => is_file($snapshot_path),
            ], true);
            break;

        case 'clear_sync_fav_progress':
            $snapshot_path = $root . '/data/sync_fav_snapshot.json';
            if (is_file($snapshot_path)) @unlink($snapshot_path);
            json_exit(['ok' => true], true);
            break;

        case 'cache_search':
            $source = $_GET['source'] ?? 'exhentai';
            $artist = $_GET['artist'] ?? '';
            $title = $_GET['title'] ?? '';
            $category = $_GET['category'] ?? '';
            $categories_raw = $_GET['categories'] ?? '';
            $page = max(1, (int)($_GET['page'] ?? 1));
            $per_page = max(1, min(200, (int)($_GET['per_page'] ?? 25)));
            $offset = ($page - 1) * $per_page;
            $categories = [];
            if ($categories_raw !== '') {
                foreach (explode(',', $categories_raw) as $c) {
                    $c = trim($c);
                    if ($c !== '') $categories[] = $c;
                }
            }
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);

                // ————— 加载 tag_blacklist：(type, value) 命中任意即被排除（通过物化表 blacklist_hits 在 SQL 层 NOT EXISTS 排除）
                try {
                    $bl_rows = $pdo->query("SELECT DISTINCT tag_type, tag_value FROM tag_blacklist")->fetchAll();
                } catch (Throwable $e) {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS tag_blacklist (id INTEGER PRIMARY KEY AUTOINCREMENT, tag_type TEXT NOT NULL DEFAULT '', tag_value TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT '', UNIQUE(tag_type, tag_value))");
                    $bl_rows = [];
                }

                // Map old scope names to new ones (B.W.C.)
                $search_fields_raw = $_GET['search_fields'] ?? 'all';
                if ($search_fields_raw !== 'all') {
                    $old = array_map('trim', explode(',', $search_fields_raw));
                    $scope_list = [];
                    foreach ($old as $s) {
                        if ($s === 'title') $scope_list[] = 'title';
                        elseif ($s === 'artist') $scope_list[] = 'author';   // BWC: old 'artist' scope = new 'author' scope
                        elseif ($s === 'tags') { $scope_list[] = 'tags'; $scope_list[] = 'tags_cn'; }
                        elseif ($s === 'tags_cn' || $s === 'author') $scope_list[] = $s;
                    }
                    $scope_list = array_values(array_unique($scope_list));
                } else {
                    $scope_list = ['title','author','tags','tags_cn'];
                }

                $kw_like_tokens = [];
                if ($artist !== '') {
                    foreach (_split_and_tokens($artist) as $tok) $kw_like_tokens[] = [$tok, ['author']];
                }
                if ($title !== '') {
                    foreach (_split_and_tokens($title) as $tok) $kw_like_tokens[] = [$tok, $scope_list];
                }
                $has_keyword_cond = !empty($kw_like_tokens);

                $params = [];
                $where = ' WHERE 1=1';
                // ————— 阶段 0：精确排除（O(1) NOT IN 走 Index）
                $ex_sid_count = (int)$pdo->query("SELECT COUNT(*) FROM excluded_sids")->fetchColumn();
                if ($ex_sid_count > 0) {
                    $where .= " AND (sc.source, sc.source_id) NOT IN (SELECT source, source_id FROM excluded_sids)";
                }
                // ————— 黑名单用物化表排除：COUNT 与分页同源，且能走索引。
                if (!empty($bl_rows)) {
                    _ensure_blacklist_hits($pdo, $bl_rows);
                    $where .= " AND NOT EXISTS (SELECT 1 FROM blacklist_hits b WHERE b.source=sc.source AND b.source_id=sc.source_id)";
                }
                $ex_part_count = (int)$pdo->query("SELECT COUNT(*) FROM excluded_participants")->fetchColumn();
                if ($ex_part_count > 0) {
                    $where .= " AND sc.artist NOT IN (SELECT name FROM excluded_participants WHERE kind='artist')";
                    $where .= " AND (sc.group_name IS NULL OR sc.group_name='' OR sc.group_name NOT IN (SELECT name FROM excluded_participants WHERE kind='group'))";
                }
                if ($source !== '') { $where .= ' AND sc.source=?'; $params[] = $source; }

                // ————— 目标语种白名单（2026-11-22 用户定：方针 2「默认排除」）—————
                // english / spanish / korean / thai 等其他语种不在下载范围内：数据保留在库里，
                // 但不进列表（77 条，约占 0.4%）；语言为空的记录照常保留。
                // 用 COALESCE 单列 IN 而不是 OR 链：OR 会让 SQLite 走 MULTI-INDEX OR，ORDER BY 无法命中
                // idx_sc_order 索引（实测 @offset0 21.5ms → 0.2ms，@offset9000 101ms → 27ms）。两处必须成对。
                $target_langs = ['japanese', 'chinese', 'speechless', 'text cleaned'];
                $where .= ' AND COALESCE(sc.language, \'\') IN (\'\', '
                    . implode(',', array_fill(0, count($target_langs), '?')) . ')';
                foreach ($target_langs as $tl) { $params[] = $tl; }

                if ($category) { $where .= ' AND sc.category=?'; $params[] = $category; }
                if (!empty($categories)) {
                    $where .= ' AND sc.category IN (' . implode(',', array_fill(0, count($categories), '?')) . ')';
                    $params = array_merge($params, $categories);
                }
                $cache_lang = $_GET['language'] ?? '';
                if ($cache_lang) {
                    $langs = array_filter(array_map('trim', explode(',', $cache_lang)));
                    if (!empty($langs)) {
                        $placeholders = implode(',', array_fill(0, count($langs), '?'));
                        $where .= ' AND sc.language IN (' . $placeholders . ')';
                        foreach ($langs as $l) $params[] = $l;
                    }
                }

                // ——————— 纯 SQL 关键词/作者匹配（带 ESCAPE '\' 与 scope 区分，直接由 SQL COUNT + LIMIT/OFFSET 完成分页） ———————
                if ($has_keyword_cond) {
                    $like_token_groups = [];
                    $escapeLike = function ($s) {
                        return strtr((string)$s, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
                    };
                    // JSON 结构固定字段名/type 名：若搜索词恰为其子串，在 tags_cn 上附加 json_each 值核验避免误命中 JSON 键名
                    $json_schema_noise = '"id": null, "type": "language|parody|character|group|artist|female|male|mixed|other|category|reclass|cosplayer|temp|location", "name": "", "match_keys": [], "name_cn": ""';
                    foreach ($kw_like_tokens as [$tok, $t_scopes]) {
                        $tok_str = (string)$tok;
                        $variants = [$tok_str];
                        // 含 _ 的词同时支持字面量 \_ 与空格分隔变体（兼容 sakida_saki -> sakida saki 及真实含 _ 的 yashiro_sousaku）
                        if (strpos($tok_str, '_') !== false) {
                            $sp_variant = trim((string)preg_replace('/_+/', ' ', $tok_str));
                            if ($sp_variant !== '' && $sp_variant !== $tok_str) {
                                $variants[] = $sp_variant;
                            }
                        }
                        $t_set = array_flip($t_scopes);
                        $tok_likes = [];
                        foreach ($variants as $v) {
                            $needle_like = '%' . $escapeLike($v) . '%';
                            $is_noise = (stripos($json_schema_noise, $v) !== false);
                            if (isset($t_set['title'])) {
                                $tok_likes[] = "sc.title LIKE ? ESCAPE '\\'";
                                $tok_likes[] = "sc.title_jp LIKE ? ESCAPE '\\'";
                                $params[] = $needle_like;
                                $params[] = $needle_like;
                            }
                            if (isset($t_set['author'])) {
                                $tok_likes[] = "sc.artist LIKE ? ESCAPE '\\'";
                                $tok_likes[] = "sc.group_name LIKE ? ESCAPE '\\'";
                                $params[] = $needle_like;
                                $params[] = $needle_like;
                                if (!isset($t_set['tags']) && !isset($t_set['tags_cn'])) {
                                    // 单独 author scope：除 artist/group_name 列外，也在 tags_cn 的 artist/group 条目中匹配（覆盖合本第 2+ 画师与作者中日文译名）
                                    $tok_likes[] = "(sc.tags_cn LIKE ? ESCAPE '\\' AND EXISTS (SELECT 1 FROM json_each(sc.tags_cn) j WHERE json_extract(j.value, '$.type') IN ('artist','group') AND (json_extract(j.value, '$.name') LIKE ? ESCAPE '\\' OR json_extract(j.value, '$.name_cn') LIKE ? ESCAPE '\\')))";
                                    $params[] = $needle_like;
                                    $params[] = $needle_like;
                                    $params[] = $needle_like;
                                }
                            }
                            if (isset($t_set['tags'])) {
                                // sc.tags_cn 100% 包含 sc.tags 的全部英文 name 与中文 name_cn，单扫 tags_cn 省去重复扫 tags 大列
                                if ($is_noise) {
                                    $tok_likes[] = "(sc.tags_cn LIKE ? ESCAPE '\\' AND EXISTS (SELECT 1 FROM json_each(sc.tags_cn) j WHERE json_extract(j.value, '$.name') LIKE ? ESCAPE '\\' OR json_extract(j.value, '$.name_cn') LIKE ? ESCAPE '\\'))";
                                    $params[] = $needle_like;
                                    $params[] = $needle_like;
                                    $params[] = $needle_like;
                                } else {
                                    $tok_likes[] = "sc.tags_cn LIKE ? ESCAPE '\\'";
                                    $params[] = $needle_like;
                                }
                            } elseif (isset($t_set['tags_cn'])) {
                                // 仅中文标签 scope
                                if (_has_ascii($v) || $is_noise) {
                                    $tok_likes[] = "(sc.tags_cn LIKE ? ESCAPE '\\' AND EXISTS (SELECT 1 FROM json_each(sc.tags_cn) j WHERE json_extract(j.value, '$.name_cn') LIKE ? ESCAPE '\\'))";
                                    $params[] = $needle_like;
                                    $params[] = $needle_like;
                                } else {
                                    $tok_likes[] = "sc.tags_cn LIKE ? ESCAPE '\\'";
                                    $params[] = $needle_like;
                                }
                            }
                        }
                        if (!empty($tok_likes)) {
                            $like_token_groups[] = '(' . implode(' OR ', $tok_likes) . ')';
                        }
                    }
                    if (!empty($like_token_groups)) {
                        $where .= ' AND (' . implode(' AND ', $like_token_groups) . ')';
                    }
                }

                if ($has_keyword_cond) {
                    // 有关键词：单遍扫描（内层只缓存 8 字节 rowid 与 COUNT(*) OVER()，外层按主键 rowid 直取当前页 30 行的完整列与 is_local）
                    $data_query = "SELECT sc.*, sub._total_count,
                                          CASE WHEN EXISTS (SELECT 1 FROM galleries g WHERE g.source=sc.source AND g.source_id=sc.source_id) THEN 1 ELSE 0 END as is_local
                                   FROM (
                                       SELECT sc.rowid AS _rid, COUNT(*) OVER() AS _total_count
                                       FROM search_cache sc
                                       $where
                                       ORDER BY sc.uploaded_at DESC, sc.crawled_at DESC, sc.source DESC, sc.source_id DESC
                                       LIMIT $per_page OFFSET $offset
                                   ) sub
                                   JOIN search_cache sc ON sc.rowid = sub._rid";
                    $stmt = $pdo->prepare($data_query);
                    $stmt->execute($params);
                    $rows = $stmt->fetchAll();
                    if (!empty($rows)) {
                        $total = (int)$rows[0]['_total_count'];
                    } elseif ($offset === 0) {
                        $total = 0;
                    } else {
                        // 仅当翻到越界页（offset > 0 且当前页无数据）时才回退单独查一次 COUNT(*)
                        $count_stmt = $pdo->prepare("SELECT COUNT(*) FROM search_cache sc $where");
                        $count_stmt->execute($params);
                        $total = (int)$count_stmt->fetchColumn();
                    }
                } else {
                    // 无关键词：走复合索引有序扫描。COUNT 按条件指纹缓存 300s（爬取/删除会主动 purge）
                    $count_query = "SELECT COUNT(*) FROM search_cache sc $where";
                    $ckey = md5($where . '|' . json_encode($params));
                    $cached_total = _total_cache_get($root, $ckey);
                    if ($cached_total !== null) {
                        $total = $cached_total;
                    } else {
                        $count_stmt = $pdo->prepare($count_query);
                        $count_stmt->execute($params);
                        $total = (int)$count_stmt->fetchColumn();
                        _total_cache_set($root, $ckey, $total);
                    }
                    $data_query = "SELECT sc.*, CASE WHEN EXISTS (SELECT 1 FROM galleries g WHERE g.source=sc.source AND g.source_id=sc.source_id) THEN 1 ELSE 0 END as is_local FROM search_cache sc $where ORDER BY sc.uploaded_at DESC, sc.crawled_at DESC, sc.source DESC, sc.source_id DESC LIMIT $per_page OFFSET $offset";
                    $stmt = $pdo->prepare($data_query);
                    $stmt->execute($params);
                    $rows = $stmt->fetchAll();
                }
                $results = [];
                $seen_keys = [];
                // ——— seen_keys 兜底判重 + 缺失补足机制（仅当本批实际因重复丢弃了行且数据库后面还有剩余行时才补拉）
                $need_more = true;
                $extra_probe_pages = 0;
                $extra_rows_from_sql = null;
                $extra_rows_cursor = 0;
                $rows_original = $rows;
                while ($need_more && $extra_probe_pages < 10) {
                    if ($extra_probe_pages === 0) {
                        $iterate_rows = $rows_original;
                    } else {
                        if ($extra_rows_from_sql === null) {
                            $extra_offset = ($offset + $per_page) + ($extra_probe_pages - 1) * ($per_page * 2);
                            if ($extra_offset >= $total) break;
                            $extra_limit = $per_page * 2;
                            $_extra_sql = "SELECT sc.*, CASE WHEN EXISTS (SELECT 1 FROM galleries g WHERE g.source=sc.source AND g.source_id=sc.source_id) THEN 1 ELSE 0 END as is_local FROM search_cache sc $where ORDER BY sc.uploaded_at DESC, sc.crawled_at DESC, sc.source DESC, sc.source_id DESC LIMIT $extra_limit OFFSET $extra_offset";
                            $_stmt_e = $pdo->prepare($_extra_sql);
                            $_stmt_e->execute($params);
                            $extra_rows_from_sql = $_stmt_e->fetchAll();
                            $extra_rows_cursor = 0;
                            if (empty($extra_rows_from_sql)) break;
                        }
                        $iterate_rows = array_slice($extra_rows_from_sql, $extra_rows_cursor);
                    }
                    foreach ($iterate_rows as $row) {
                        $source_id = $row['source_id'] ?? '';
                        $src = $row['source'] ?? $source;
                        $k = $src . '::' . $source_id;
                        if (isset($seen_keys[$k])) {
                            if ($extra_probe_pages > 0) $extra_rows_cursor++;
                            continue;
                        }
                        $seen_keys[$k] = true;
                        if ($extra_probe_pages > 0) $extra_rows_cursor++;
                        $thumb_url = '';
                        $thumb_path = _thumb_abs_path($row['thumb_path'] ?? '');
                        if ($thumb_path && is_file($thumb_path)) {
                            $thumb_url = 'api.php?action=serve_cache_thumb&source=' . urlencode($source) . '&source_id=' . urlencode($source_id);
                        }
                        // 列表不返回 tags / tags_cn：占响应体积约 75%（实测 134782 B → 15389 B），
                        // 而列表卡片一个字段都不用；详情弹窗改为按需调 action=cache_detail 单条取。
                        $results[] = [
                            'source'      => $src,
                            'source_id'   => $source_id,
                            'title'       => $row['title'] ?? '',
                            'title_jp'    => $row['title_jp'] ?? '',
                            'category'    => $row['category'] ?? '',
                            'language'    => $row['language'] ?? '',
                            'group_name'  => $row['group_name'] ?? '',
                            'total_pages' => (int)($row['total_pages'] ?? 0),
                            'artist'      => $row['artist'] ?? '',
                            'uploaded_at' => $row['uploaded_at'] ?? '',
                            'is_local'    => (int)($row['is_local'] ?? 0) === 1,
                            'thumb_url'   => $thumb_url,
                            'searched_at' => $row['searched_at'] ?? '',
                        ];
                        if (count($results) >= $per_page) { $need_more = false; break; }
                    }
                    if (count($results) >= $per_page) break;
                    // 若首批 SQL 返回行数本就少于 per_page 或已达 total 末尾，说明数据库后面已无更多匹配行，无需补拉
                    if ($extra_probe_pages === 0 && (count($rows_original) < $per_page || ($offset + count($rows_original) >= $total))) break;
                    // 当前批次没攒够一页 → 进入下一轮补拉
                    $extra_probe_pages++;
                    if ($extra_probe_pages > 0) {
                        // SQL 已补拉的这一批已经遍历完 → 清空让下一轮再 OFFSET 继续
                        if ($extra_rows_from_sql !== null && $extra_rows_cursor >= count($extra_rows_from_sql)) {
                            $extra_rows_from_sql = null;
                        }
                    }
                }
                json_exit(['results' => $results, 'total' => $total, 'page' => $page, 'per_page' => $per_page]);
            } catch (Throwable $e) {
                error_exit($e->getMessage());
            }
            break;

        // 单条缓存详情：列表接口已不返回 tags/tags_cn，详情弹窗按需取这一条
        case 'cache_detail':
            $source = $_GET['source'] ?? 'exhentai';
            $source_id = $_GET['source_id'] ?? '';
            if ($source_id === '') error_exit('source_id required');
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                $stmt = $pdo->prepare(
                    'SELECT source, source_id, title, title_jp, category, language, group_name, artist,
                            total_pages, uploaded_at, tags, tags_cn, thumb_path, searched_at
                     FROM search_cache WHERE source=? AND source_id=?'
                );
                $stmt->execute([$source, $source_id]);
                $row = $stmt->fetch();
                if (!$row) error_exit('缓存中找不到该条目');
                $raw_tags = (string)($row['tags'] ?? '');
                $raw_tags_cn = (string)($row['tags_cn'] ?? '');
                // 逐 tag 兜底翻译：_t_translate_tags_json 内部对已有 name_cn 的 tag 短路跳过
                $final_tags_cn = $raw_tags_cn;
                if ($raw_tags !== '') {
                    $final_tags_cn = _t_translate_tags_json($raw_tags, $raw_tags_cn);
                    if ($final_tags_cn === '') $final_tags_cn = $raw_tags_cn;
                }
                $thumb_url = '';
                $thumb_path = _thumb_abs_path($row['thumb_path'] ?? '');
                if ($thumb_path && is_file($thumb_path)) {
                    $thumb_url = 'api.php?action=serve_cache_thumb&source=' . urlencode($source) . '&source_id=' . urlencode($source_id);
                }
                $gs = $pdo->prepare('SELECT 1 FROM galleries WHERE source=? AND source_id=? LIMIT 1');
                $gs->execute([$source, $source_id]);
                $is_local = (bool)$gs->fetchColumn();
                json_exit(['gallery' => [
                    'source'      => $row['source'] ?? $source,
                    'source_id'   => $row['source_id'] ?? $source_id,
                    'title'       => $row['title'] ?? '',
                    'title_jp'    => $row['title_jp'] ?? '',
                    'category'    => $row['category'] ?? '',
                    'language'    => $row['language'] ?? '',
                    'group_name'  => $row['group_name'] ?? '',
                    'artist'      => $row['artist'] ?? '',
                    'total_pages' => (int)($row['total_pages'] ?? 0),
                    'uploaded_at' => $row['uploaded_at'] ?? '',
                    'tags'        => $raw_tags,
                    'tags_cn'     => $final_tags_cn,
                    'is_local'    => $is_local,
                    'thumb_url'   => $thumb_url,
                    'searched_at' => $row['searched_at'] ?? '',
                ]]);
            } catch (Throwable $e) { error_exit($e->getMessage()); }
            break;

        case 'cache_artists':
            $source = $_GET['source'] ?? 'exhentai';
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_COLUMN);
                $stmt = $pdo->prepare("SELECT DISTINCT artist FROM search_cache WHERE source=? AND artist!='' ORDER BY artist");
                $stmt->execute([$source]);
                $artists = $stmt->fetchAll();
                json_exit(['artists' => $artists]);
            } catch (Throwable $e) {
                error_exit($e->getMessage());
            }
            break;

        case 'translate_tag':
            $ns = $_GET['ns'] ?? ($_GET['type'] ?? '');
            $name = $_GET['name'] ?? '';
            $ns = trim((string)$ns);
            $name = trim((string)$name);
            $out = ['name' => $name, 'ns' => $ns, 'name_cn' => null, 'aliases' => _t_split_aliases($name)];
            if ($ns !== '' && $name !== '') {
                $cn = _t_translate_single($ns, $name, _t_split_aliases($name));
                if ($cn !== null && $cn !== '') $out['name_cn'] = $cn;
            }
            json_exit($out);
            break;

        case 'cache_categories':
            $source = $_GET['source'] ?? 'exhentai';
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_COLUMN);
                $stmt = $pdo->prepare("SELECT DISTINCT category FROM search_cache WHERE source=? AND category!='' ORDER BY category");
                $stmt->execute([$source]);
                $categories = $stmt->fetchAll();
                json_exit(['categories' => $categories]);
            } catch (Throwable $e) {
                error_exit($e->getMessage());
            }
            break;

        case 'cache_languages':
            $source = $_GET['source'] ?? 'exhentai';
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_COLUMN);
                $stmt = $pdo->prepare("SELECT DISTINCT language FROM search_cache WHERE source=? AND language!='' ORDER BY language");
                $stmt->execute([$source]);
                $languages = $stmt->fetchAll();
                json_exit(['languages' => $languages]);
            } catch (Throwable $e) {
                error_exit($e->getMessage());
            }
            break;

        case 'crawl':
            $source = $_POST['source'] ?? 'exhentai';
            $query = trim($_POST['query'] ?? '');
            $force = !empty($_POST['force']);
            $categories = $_POST['categories'] ?? '';
            $languages = $_POST['languages'] ?? '';
            if (!$query) error_exit('Query required');
            $cat_map = ['Misc'=>1,'Doujinshi'=>2,'Manga'=>4,'Artist CG'=>8,'Game CG'=>16,'Image Set'=>32,'Cosplay'=>64,'Asian Porn'=>128,'Non-H'=>256,'Western'=>512];
            $category_values = [];
            if ($categories === 'all') {
                $category_values[] = array_sum(array_values($cat_map));
            } elseif ($categories !== '') {
                foreach (explode(',', $categories) as $category) {
                    $category = trim($category);
                    if (isset($cat_map[$category])) $category_values[] = $cat_map[$category];
                }
            }
            try {
                $pdo = _pdo();
                $pdo->exec("CREATE TABLE IF NOT EXISTS crawl_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, source TEXT NOT NULL DEFAULT 'exhentai', query TEXT NOT NULL, categories TEXT DEFAULT '', languages TEXT DEFAULT '', force_crawl INTEGER DEFAULT 0, status TEXT NOT NULL DEFAULT 'pending', error TEXT DEFAULT '', created_at TEXT NOT NULL DEFAULT '', started_at TEXT DEFAULT '', finished_at TEXT DEFAULT '')");
                $stmt = $pdo->prepare("INSERT INTO crawl_jobs (source,query,categories,languages,force_crawl,status,created_at) VALUES (?,?,?,?,?,'pending',datetime('now','localtime'))");
                $stmt->execute([$source, $query, implode(',', $category_values), $languages, $force ? 1 : 0]);
                $job_id = (int)$pdo->lastInsertId();
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM crawl_jobs WHERE status='pending' AND id<=?");
                $stmt->execute([$job_id]);
                $position = (int)$stmt->fetchColumn();
                $worker_pid_file = $root . '/data/crawl_worker_pid.txt';
                $worker_running = false;
                if (is_file($worker_pid_file)) {
                    $worker_pid = trim((string)file_get_contents($worker_pid_file));
                    $worker_running = is_crawl_worker_process($worker_pid);
                }
                if (!$worker_running) {
                    @unlink($worker_pid_file);
                    run_python_background(['crawl-worker'], $worker_pid_file);
                }
                json_exit(['message' => '爬取任务已加入队列', 'job_id' => $job_id, 'position' => $position]);
            } catch (Throwable $e) { error_exit($e->getMessage()); }
            break;

        case 'crawl_queue':
            try {
                $pdo = _pdo();
                $pdo->exec("CREATE TABLE IF NOT EXISTS crawl_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, source TEXT NOT NULL DEFAULT 'exhentai', query TEXT NOT NULL, categories TEXT DEFAULT '', languages TEXT DEFAULT '', force_crawl INTEGER DEFAULT 0, status TEXT NOT NULL DEFAULT 'pending', error TEXT DEFAULT '', created_at TEXT NOT NULL DEFAULT '', started_at TEXT DEFAULT '', finished_at TEXT DEFAULT '')");
                $jobs = $pdo->query("SELECT * FROM crawl_jobs WHERE status IN ('pending','running','cancel_requested') ORDER BY id")->fetchAll();
                json_exit(['jobs' => $jobs]);
            } catch (Throwable $e) { error_exit($e->getMessage()); }
            break;

        case 'crawl_worker_runtime_status':
            json_exit([
                'python_workers' => crawl_worker_python_pids(),
                'pid_file' => is_file($root . '/data/crawl_worker_pid.txt')
                    ? trim((string)@file_get_contents($root . '/data/crawl_worker_pid.txt'))
                    : '',
            ]);
            break;

        case 'stop_crawl_worker':
            $python_workers = crawl_worker_python_pids();
            $target_python_pid = (int)($_POST['python_pid'] ?? $_GET['python_pid'] ?? 0);
            if ($target_python_pid <= 0) {
                if (count($python_workers) > 1) {
                    error_exit('检测到多个 crawl-worker，必须指定明确 PID');
                }
                $target_python_pid = $python_workers[0] ?? 0;
            }
            if ($target_python_pid <= 0) {
                @unlink($root . '/data/crawl_worker_pid.txt');
                json_exit(['message' => 'Crawl worker 已退出', 'stopped' => false]);
            }
            if (!in_array($target_python_pid, $python_workers, true)) {
                error_exit('指定 PID 不是正在运行的 crawl-worker');
            }
            signal_process_safe($target_python_pid, 15);
            for ($i = 0; $i < 30 && is_process_running($target_python_pid); $i++) {
                usleep(100000);
            }
            if (is_process_running($target_python_pid)
                && in_array($target_python_pid, crawl_worker_python_pids(), true)) {
                signal_process_safe($target_python_pid, 9);
                usleep(200000);
            }
            $still_running = is_process_running($target_python_pid)
                && in_array($target_python_pid, crawl_worker_python_pids(), true);
            if (!$still_running) {
                @unlink($root . '/data/crawl_worker_pid.txt');
                @unlink($root . '/data/bg_crawl_worker_pid.sh');
                compression_cleanup_idle_lock_file($root . '/data/crawl-worker.lock');
            }
            json_exit([
                'message' => $still_running ? 'Crawl worker 终止失败' : 'Crawl worker 已退出',
                'stopped' => !$still_running,
                'python_pid' => $target_python_pid,
            ], !$still_running);
            break;

        case 'crawl_history':
            try {
                $page = max(1, (int)($_GET['page'] ?? $_POST['page'] ?? 1));
                $per_page = max(10, min(100, (int)($_GET['per_page'] ?? $_POST['per_page'] ?? 50)));
                $offset = ($page - 1) * $per_page;
                $pdo = _pdo();
                $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
                $pdo->exec("CREATE TABLE IF NOT EXISTS crawl_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, source TEXT NOT NULL DEFAULT 'exhentai', query TEXT NOT NULL, categories TEXT DEFAULT '', languages TEXT DEFAULT '', force_crawl INTEGER DEFAULT 0, status TEXT NOT NULL DEFAULT 'pending', error TEXT DEFAULT '', created_at TEXT NOT NULL DEFAULT '', started_at TEXT DEFAULT '', finished_at TEXT DEFAULT '')");
                $pdo->exec("CREATE TABLE IF NOT EXISTS refresh_targets (id INTEGER PRIMARY KEY AUTOINCREMENT, preset_id INTEGER UNIQUE, name TEXT NOT NULL, query TEXT NOT NULL, categories TEXT DEFAULT '', languages TEXT DEFAULT '', force_crawl INTEGER DEFAULT 0, completed_at TEXT NOT NULL DEFAULT '', enabled INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL DEFAULT '')");
                $columns = $pdo->query("PRAGMA table_info(crawl_jobs)")->fetchAll();
                $has_refresh_target_id = false;
                foreach ($columns as $column) {
                    if (($column['name'] ?? '') === 'refresh_target_id') $has_refresh_target_id = true;
                }
                if (!$has_refresh_target_id) $pdo->exec("ALTER TABLE crawl_jobs ADD COLUMN refresh_target_id INTEGER DEFAULT NULL");
                $total = (int)$pdo->query("SELECT COUNT(*) FROM crawl_jobs WHERE status IN ('completed','failed','cancelled')")->fetchColumn();
                $stmt = $pdo->prepare(
                    "SELECT j.*,rt.name AS refresh_target_name
                     FROM crawl_jobs j
                     LEFT JOIN refresh_targets rt ON rt.id=j.refresh_target_id
                     WHERE j.status IN ('completed','failed','cancelled')
                     ORDER BY COALESCE(NULLIF(j.finished_at,''),j.created_at) DESC,j.id DESC
                     LIMIT :limit OFFSET :offset"
                );
                $stmt->bindValue(':limit', $per_page, PDO::PARAM_INT);
                $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
                $stmt->execute();
                json_exit(['jobs' => $stmt->fetchAll(), 'page' => $page, 'per_page' => $per_page, 'total' => $total]);
            } catch (Throwable $e) { error_exit($e->getMessage()); }
            break;

        case 'clear_crawl_history':
            $scope = $_POST['scope'] ?? $_GET['scope'] ?? '';
            if (!in_array($scope, ['failed', 'all'], true)) error_exit('Invalid history scope');
            try {
                $pdo = _pdo();
                // 先把 search_cache 里指向待删 job 的引用置 NULL。
                // 否则删掉 job 行后，search_cache.origin_job_id 会变成悬空引用
                //（这批记录 register_completed_refresh_target 永远 JOIN 不上），
                // 历史上 1–2052 号 job 被整批清理时就留下过 12,315 条孤儿。
                $pending_status = $scope === 'failed'
                    ? "'failed','cancelled'"
                    : "'completed','failed','cancelled'";
                $pdo->beginTransaction();
                try {
                    $detach = $pdo->prepare(
                        "UPDATE search_cache SET origin_job_id=NULL
                         WHERE origin_job_id IS NOT NULL AND origin_job_id<>0
                           AND origin_job_id IN (SELECT id FROM crawl_jobs WHERE status IN ($pending_status))"
                    );
                    $detach->execute();
                    $detached = $detach->rowCount();

                    $stmt = $pdo->prepare("DELETE FROM crawl_jobs WHERE status IN ($pending_status)");
                    $stmt->execute();
                    $deleted = $stmt->rowCount();
                    $pdo->commit();
                } catch (Throwable $e) {
                    $pdo->rollBack();
                    throw $e;
                }
                json_exit([
                    'message' => '已清理 ' . $deleted . ' 条爬取历史，解除 ' . $detached . ' 条缓存引用',
                    'deleted' => $deleted,
                    'detached' => $detached,
                ]);
            } catch (Throwable $e) { error_exit($e->getMessage()); }
            break;

        case 'translate_search_preset_name':
            $query = trim($_POST['query'] ?? $_GET['query'] ?? '');
            json_exit(['name' => $query === '' ? '' : translate_search_preset_name($query)]);
            break;

        case 'stop_crawl':
            $job_id = (int)($_POST['job_id'] ?? $_GET['job_id'] ?? 0);
            if (!$job_id) error_exit('job_id required');
            try {
                $pdo = _pdo();
                $stmt = $pdo->prepare('SELECT id,source,status FROM crawl_jobs WHERE id=?');
                $stmt->execute([$job_id]);
                $job = $stmt->fetch();
                if (!$job) error_exit('Queue job not found');
                if ($job['status'] === 'pending') {
                    $pdo->prepare("UPDATE crawl_jobs SET status='cancelled',finished_at=datetime('now','localtime') WHERE id=? AND status='pending'")->execute([$job_id]);
                } elseif ($job['status'] === 'running') {
                    $pdo->prepare("UPDATE crawl_jobs SET status='cancel_requested' WHERE id=? AND status='running'")->execute([$job_id]);
                    file_put_contents($root . '/data/crawl_cancel_' . $job['source'] . '.flag', '1');
                }
                json_exit(['message' => '任务停止请求已提交', 'job_id' => $job_id]);
            } catch (Throwable $e) { error_exit($e->getMessage()); }
            break;

        case 'start_verify':
            $source = $_POST['source'] ?? $_GET['source'] ?? 'exhentai';
            $data_dir = $root . '/data';
            $pid_file = $data_dir . '/verify_pid_' . $source . '.txt';

            if (is_file($pid_file)) {
                $old_pid = trim(file_get_contents($pid_file));
                if ($old_pid && DIRECTORY_SEPARATOR !== '\\' && is_dir('/proc/' . $old_pid)) {
                    json_exit(['output' => '校对任务已在后台运行 (PID: ' . $old_pid . ')'], true);
                    break;
                }
            }

            $args = ['verify', $source];
            $pid = run_python_background($args, $pid_file);
            json_exit(['output' => '校对任务已在后台启动 (PID: ' . $pid . ')'], true);
            break;

        case 'stop_verify':
            $source = $_POST['source'] ?? $_GET['source'] ?? 'exhentai';
            $cancel_file = $root . '/data/verify_cancel_' . $source . '.flag';
            $pid_file = $root . '/data/verify_pid_' . $source . '.txt';
            file_put_contents($cancel_file, '1');
            if (is_file($pid_file)) {
                $pid = trim(file_get_contents($pid_file));
                if ($pid) {
                    if (DIRECTORY_SEPARATOR === '\\') {
                        exec('taskkill /F /PID ' . (int)$pid . ' 2>nul');
                    } else {
                        exec('kill -9 ' . (int)$pid . ' 2>/dev/null');
                    }
                }
                @unlink($pid_file);
            }
            foreach (glob($root . '/data/progress/verify__verify_' . $source . '*.json') as $f) {
                @unlink($f);
            }
            @unlink($cancel_file);
            @unlink($root . '/data/verify_checkpoint_' . $source . '.json');
            json_exit(['message' => '校对任务已终止'], true);
            break;

        case 'verify_status':
            $source = $_GET['source'] ?? $_POST['source'] ?? 'exhentai';
            $progress_dir = $root . '/data/progress';
            foreach (glob($progress_dir . '/verify__verify_' . $source . '*.json') as $f) {
                $content = @file_get_contents($f);
                if ($content === false) continue;
                $data = @json_decode($content, true);
                if (!is_array($data)) continue;
                json_exit(['running' => true, 'progress' => $data]);
                break 2;
            }
            json_exit(['running' => false]);
            break;

        case 'retry':
            $skip = !empty($_POST['skip_existing']);
            $data_dir = $root . '/data';
            $pid_file = $data_dir . '/retry.pid';

            // Check if a background retry is already running
            if (is_file($pid_file)) {
                $old_pid = trim(file_get_contents($pid_file));
                if ($old_pid && is_dir('/proc/' . $old_pid)) {
                    json_exit(['output' => '重试任务已在后台运行 (PID: ' . $old_pid . ')'], true);
                    break;
                }
            }

            $args = ['retry'];
            if ($skip) $args[] = '--skip-existing';
            $pid = run_python_background($args);
            json_exit(['output' => '重试任务已在后台启动 (PID: ' . $pid . ')'], true);
            break;

        case 'retry_status':
            $pid_file = $root . '/data/retry.pid';
            if (!is_file($pid_file)) {
                json_exit(['running' => false]);
                break;
            }
            $pid = trim(file_get_contents($pid_file));
            $running = $pid && is_dir('/proc/' . $pid);
            if (!$running) {
                @unlink($pid_file);
                // Clean up stale progress files
                foreach (glob($root . '/data/*.progress') as $f) {
                    if (time() - filemtime($f) > 3600) @unlink($f);
                }
            }
            json_exit(['running' => $running]);
            break;

        case 'export':
            $ts = date('Ymd_His');
            $output = $root . "/data/export_$ts.json";
            $zip_file = $root . "/data/export_$ts.zip";
            if (!is_dir($root . '/data')) mkdir($root . '/data', 0755, true);
            $args = ['export-package', '--output', $output, '--zip', $zip_file];
            $result = run_python($args);
            if ($result['ok'] && is_file($zip_file)) {
                json_exit(['file' => "data/export_$ts.zip", 'download_url' => "data/export_$ts.zip"]);
            }
            json_exit([
                'output' => $result['stdout'] ?: $result['stderr'],
            ], $result['ok']);
            break;

        case 'get_stats':
            $config = read_config();
            $db_path = $root . '/data/ehlib.db';
            $db_exists = is_file($db_path);
            $count = 0;
            $search_cache_count = 0;
            $db_size = 0;
            $thumbs_size = 0;
            $downloads_size = 0;
            if ($db_exists) {
                try {
                    $pdo = _pdo($db_path);
                    $stmt = $pdo->query('SELECT COUNT(*) as cnt FROM galleries');
                    $row = $stmt->fetch();
                    $count = (int)($row['cnt'] ?? 0);
                    try {
                        $stmt2 = $pdo->query('SELECT COUNT(*) as cnt FROM search_cache');
                        $row2 = $stmt2->fetch();
                        $search_cache_count = (int)($row2['cnt'] ?? 0);
                    } catch (Throwable $eSC) { $search_cache_count = 0; }
                    try {
                        $stmt3 = $pdo->query('SELECT COALESCE(SUM(file_size),0) as sz FROM galleries WHERE file_size IS NOT NULL AND file_size > 0');
                        $row3 = $stmt3->fetch();
                        $downloads_size = (int)($row3['sz'] ?? 0);
                    } catch (Throwable $eDS) { $downloads_size = 0; }
                } catch (Throwable $e) {}
                $db_size = @filesize($db_path);
                foreach (['-wal', '-shm', '-journal'] as $suf) {
                    $extra = $db_path . $suf;
                    if (is_file($extra)) $db_size += @filesize($extra);
                }
            }
            // 封面目录大小（$root/data/thumbs 递归，3s 超时
            $thumbs_dir = $root . '/data/thumbs';
            if (is_dir($thumbs_dir)) {
                $thumbs_size = (int)_dir_total_bytes($thumbs_dir, 3000);
            }
            // 若 galleries SUM(file_size)=0 或 不可靠 -> fallback 扫描下载目录
            if ($downloads_size <= 0) {
                $dl_dir = $config['download']['path'] ?? ($root . '/downloads');
                if ($dl_dir && strpos($dl_dir, '/') !== 0 && strpos($dl_dir, ':') === false && strpos($dl_dir, '\\\\') !== 0) {
                    $dl_dir = $root . '/' . ltrim(str_replace('\\', '/', $dl_dir), '/');
                }
                if (is_dir($dl_dir)) $downloads_size = (int)_dir_total_bytes($dl_dir, 4000);
            }
            json_exit([
                'db_exists'          => $db_exists,
                'gallery_count'      => $count,
                'search_cache_count' => $search_cache_count,
                'db_size'            => $db_size,
                'thumbs_size'        => $thumbs_size,
                'downloads_size'     => $downloads_size,
                'config_file'        => is_file($root . '/config.yaml'),
                'venv_exists'        => is_dir($root . '/venv'),
                'download_path'      => $config['download']['path'] ?? './downloads',
            ]);
            break;

        case 'refresh_targets':
            try {
                $pdo = _pdo();
                $pdo->exec("CREATE TABLE IF NOT EXISTS refresh_targets (id INTEGER PRIMARY KEY AUTOINCREMENT, preset_id INTEGER UNIQUE, name TEXT NOT NULL, query TEXT NOT NULL, categories TEXT DEFAULT '', languages TEXT DEFAULT '', force_crawl INTEGER DEFAULT 0, completed_at TEXT NOT NULL DEFAULT '', enabled INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL DEFAULT '')");
                try { $pdo->exec("ALTER TABLE refresh_targets ADD COLUMN origin_kind TEXT DEFAULT ''"); } catch (Throwable $eA) {}
                try { $pdo->exec("ALTER TABLE refresh_targets ADD COLUMN origin_artist TEXT DEFAULT ''"); } catch (Throwable $eB) {}
                try { $pdo->exec("ALTER TABLE refresh_targets ADD COLUMN origin_favcats TEXT DEFAULT ''"); } catch (Throwable $eC) {}

                $page = max(1, (int)($_GET['page'] ?? 1));
                $per_page = (int)($_GET['per_page'] ?? 50);
                if ($per_page <= 0) $per_page = 50;
                if ($per_page > 500) $per_page = 500;
                $offset = ($page - 1) * $per_page;

                $total_row = $pdo->query("SELECT COUNT(*) AS c FROM refresh_targets")->fetch(PDO::FETCH_ASSOC);
                $total = (int)($total_row['c'] ?? 0);
                $total_pages = (int)ceil($total / $per_page);

                $stmt = $pdo->prepare("SELECT id,preset_id,name,query,categories,languages,force_crawl,completed_at,enabled,origin_kind,origin_artist,origin_favcats FROM refresh_targets ORDER BY CASE WHEN COALESCE(completed_at,'')='' THEN replace(created_at,'T',' ') ELSE replace(completed_at,'T',' ') END DESC,id DESC LIMIT ? OFFSET ?");
                $stmt->bindValue(1, $per_page, PDO::PARAM_INT);
                $stmt->bindValue(2, $offset, PDO::PARAM_INT);
                $stmt->execute();
                $targets = $stmt->fetchAll();

                $ns_alias = ['category' => 'reclass'];
                $trans_ns_map = null;
                $trans_loaded = false;
                function _ensure_translation(&$root, &$ns_alias, &$trans_ns_map, &$trans_loaded) {
                    if ($trans_loaded) return;
                    $trans_loaded = true;
                    $trans_ns_map = [];
                    $db_path = $root . '/data/eh_tag_translation.json';
                    if (!is_file($db_path)) return;
                    $raw = @json_decode((string)@file_get_contents($db_path), true);
                    $entries = is_array($raw) && isset($raw['data']) && is_array($raw['data']) ? $raw['data'] : $raw;
                    if (!is_array($entries)) return;
                    foreach ($entries as $entry) {
                        $ns_name = $entry['namespace'] ?? '';
                        $ns_data = $entry['data'] ?? null;
                        if (!$ns_name || !is_array($ns_data)) continue;
                        $tag_map = [];
                        foreach ($ns_data as $tag_key => $tag_val) {
                            if (is_array($tag_val) && !empty($tag_val['name'])) {
                                $tag_map[strtolower((string)$tag_key)] = (string)$tag_val['name'];
                                foreach (_t_split_aliases((string)$tag_key) as $alias_key) {
                                    $ak = strtolower((string)$alias_key);
                                    if (!isset($tag_map[$ak])) {
                                        $tag_map[$ak] = (string)$tag_val['name'];
                                    }
                                }
                            }
                        }
                        $trans_ns_map[$ns_name] = $tag_map;
                    }
                }
                function _translate_ns_name(&$root, &$ns_alias, &$trans_ns_map, &$trans_loaded, $ns, $name_raw) {
                    _ensure_translation($root, $ns_alias, $trans_ns_map, $trans_loaded);
                    if (!$trans_ns_map || $name_raw === null || $name_raw === '') return null;
                    $name = (string)$name_raw;
                    if (substr($name, -1) === '$') $name = substr($name, 0, -1);
                    $lookup_ns = $ns_alias[$ns] ?? $ns;
                    $ns_map = $trans_ns_map[$lookup_ns] ?? null;
                    if (!$ns_map) return null;
                    $lc = strtolower($name);
                    if (isset($ns_map[$lc])) return $ns_map[$lc];
                    foreach (_t_split_aliases($name) as $a) {
                        $alc = strtolower((string)$a);
                        if (isset($ns_map[$alc])) return $ns_map[$alc];
                    }
                    return null;
                }

                $QUERY_TOKEN_RE = '/(?<!\S)(-?)([a-zA-Z_]+):(?:"([^"]+)"|(\S+))/';
                $NS_DISPLAY = [
                    'artist' => '作者', 'character' => '角色', 'cosplayer' => 'Coser',
                    'female' => '女性', 'group' => '社团', 'language' => '语言',
                    'male' => '男性', 'mixed' => '混合', 'other' => '其他',
                    'parody' => '原作', 'reclass' => '分类', 'category' => '分类',
                ];
                foreach ($targets as &$t) {
                    $query_label = null;
                    if (!empty($t['query'])) {
                        $query_label = preg_replace_callback($QUERY_TOKEN_RE, function ($m) use (&$root, &$ns_alias, &$trans_ns_map, &$trans_loaded, &$NS_DISPLAY) {
                            $neg = $m[1];
                            $ns = $m[2];
                            $raw_name = $m[3] !== '' ? $m[3] : $m[4];
                            $name = substr($raw_name, -1) === '$' ? substr($raw_name, 0, -1) : $raw_name;
                            $lookup_ns = $ns_alias[$ns] ?? $ns;
                            $translated = _translate_ns_name($root, $ns_alias, $trans_ns_map, $trans_loaded, $ns, $name);
                            $label = $NS_DISPLAY[$ns] ?? ($NS_DISPLAY[$lookup_ns] ?? $ns);
                            $any = $translated !== null || $label !== $ns;
                            if (!$any) return $m[0];
                            return $neg . $label . ':' . ($translated ?? $name);
                        }, $t['query']);
                    }
                    $t['query_label'] = $query_label !== null ? (string)$query_label : '';
                    if (!empty($t['origin_kind']) && $t['origin_kind'] === 'favorite_artist' && !empty($t['origin_artist'])) {
                        $cn = _translate_ns_name($root, $ns_alias, $trans_ns_map, $trans_loaded, 'artist', $t['origin_artist']);
                        $t['origin_artist_cn'] = $cn !== null ? (string)$cn : '';
                        if (empty($t['query_label'])) {
                            $label = $cn !== null ? ('作者:' . $cn) : ('作者:' . $t['origin_artist']);
                            $t['query_label'] = $label;
                        }
                    } else {
                        $t['origin_artist_cn'] = '';
                    }
                    if (empty($t['name']) && !empty($t['query_label'])) {
                        $t['name'] = $t['query_label'];
                    }
                }
                unset($t);

                json_exit([
                    'targets' => $targets,
                    'page' => $page,
                    'per_page' => $per_page,
                    'total' => $total,
                    'total_pages' => $total_pages,
                ]);
            } catch (Throwable $e) { error_exit($e->getMessage()); }
            break;

        // ————— 手动加入 / 移除定期刷新对象（关注对象）—————
        // 一行一个检索条件：artist:yaminabe$ / artist:"iruma kamiri$" / group:xxx / 裸名字（按作者处理）
        // 规范化成 exhentai 的 <ns>:"<key>$" 形式后再落库，和「从远程收藏同步作者」写入的对象完全同构。
        case 'add_refresh_targets':
            $raw = (string)($_POST['tags'] ?? ($_POST['query'] ?? ''));
            if (trim($raw) === '') error_exit('请输入要添加的作者或检索条件');
            $def_categories = 'Doujinshi,Manga,Artist CG,Game CG,Image Set';
            $def_languages = 'japanese,chinese,speechless,text cleaned';
            $new_categories = trim((string)($_POST['categories'] ?? ''));
            $new_languages = trim((string)($_POST['languages'] ?? ''));
            if ($new_categories === '') $new_categories = $def_categories;
            if ($new_languages === '') $new_languages = $def_languages;
            $enabled = array_key_exists('enabled', $_POST) ? (!empty($_POST['enabled']) ? 1 : 0) : 1;

            $RT_NS = ['artist', 'group', 'parody', 'character', 'female', 'male', 'mixed', 'other', 'language', 'reclass', 'category', 'cosplayer'];
            $RT_NS_DISPLAY = [
                'artist' => '作者', 'group' => '社团', 'parody' => '原作', 'character' => '角色',
                'female' => '女性', 'male' => '男性', 'mixed' => '混合', 'other' => '其他',
                'language' => '语言', 'reclass' => '分类', 'category' => '分类', 'cosplayer' => 'Coser',
            ];

            if (!function_exists('_rt_normalize_key')) {
                // 把库里已有的各种写法（artist:"x$" / artist:x$ / 别名 a | b / 下划线）压成比较键
                function _rt_normalize_key($query, $origin_artist = '') {
                    $s = trim((string)$query);
                    if ($s !== '' && preg_match('/^(-?)([a-zA-Z_]+)\s*:\s*(.+)$/', $s, $m)) {
                        $neg = $m[1];
                        $ns = strtolower($m[2]);
                        $val = trim($m[3], " \t\"'");
                        if ($ns === 'category') $ns = 'reclass';
                    } elseif ($s !== '') {
                        $neg = '';
                        $ns = 'artist';
                        $val = trim($s, " \t\"'");
                    } else {
                        $neg = '';
                        $ns = 'artist';
                        $val = trim((string)$origin_artist, " \t\"'");
                    }
                    while (substr($val, -1) === '$') $val = substr($val, 0, -1);
                    if (strpos($val, '|') !== false) $val = trim(explode('|', $val, 2)[0]);
                    $val = trim(preg_replace('/\s+/u', ' ', $val));
                    if ($val === '') return '';
                    return $neg . $ns . '|' . strtolower($val);
                }
            }

            $parsed = [];
            $invalid = [];
            foreach (preg_split('/\r\n|\r|\n/', $raw) as $one_line) {
                $line = trim((string)$one_line);
                if ($line === '' || $line[0] === '#' || strpos($line, '//') === 0) continue;
                $neg = '';
                if ($line[0] === '-') { $neg = '-'; $line = trim(substr($line, 1)); }
                if ($line === '') { $invalid[] = trim((string)$one_line); continue; }
                $ns = 'artist';
                $value = $line;
                if (preg_match('/^([a-zA-Z_]{2,20})\s*:(.*)$/', $line, $mm) && in_array(strtolower($mm[1]), $RT_NS, true)) {
                    $ns = strtolower($mm[1]);
                    $value = trim($mm[2]);
                }
                if ($ns === 'category') $ns = 'reclass';
                // 先去掉结尾的 $（exhentai 精确匹配符），再剥包裹的引号，最后压空格
                $value = trim($value);
                while (substr($value, -1) === '$') $value = substr($value, 0, -1);
                $value = trim(trim($value), " \t\"'");
                if (strpos($value, '|') !== false) $value = trim(explode('|', $value, 2)[0]);
                $value = trim(preg_replace('/\s+/u', ' ', $value));
                if ($value === '' || strlen($value) > 400) { $invalid[] = trim((string)$one_line); continue; }
                $query = $neg . $ns . ':"' . $value . '$"';
                $display = ($RT_NS_DISPLAY[$ns] ?? $ns) . ':' . $value;
                if ($neg !== '') $display = '排除 ' . $display;
                $parsed[$neg . $ns . '|' . strtolower($value)] = [
                    'query' => $query, 'ns' => $ns, 'value' => $value, 'neg' => $neg, 'display' => $display,
                ];
            }
            if (empty($parsed)) error_exit('没有解析出有效的检索条件' . (empty($invalid) ? '' : '（' . implode('、', array_slice($invalid, 0, 3)) . '）'));

            try {
                $pdo = _pdo();
                $pdo->exec("CREATE TABLE IF NOT EXISTS refresh_targets (id INTEGER PRIMARY KEY AUTOINCREMENT, preset_id INTEGER UNIQUE, name TEXT NOT NULL, query TEXT NOT NULL, categories TEXT DEFAULT '', languages TEXT DEFAULT '', force_crawl INTEGER DEFAULT 0, completed_at TEXT NOT NULL DEFAULT '', enabled INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL DEFAULT '')");
                try { $pdo->exec("ALTER TABLE refresh_targets ADD COLUMN origin_kind TEXT DEFAULT ''"); } catch (Throwable $eA) {}
                try { $pdo->exec("ALTER TABLE refresh_targets ADD COLUMN origin_artist TEXT DEFAULT ''"); } catch (Throwable $eB) {}
                try { $pdo->exec("ALTER TABLE refresh_targets ADD COLUMN origin_favcats TEXT DEFAULT ''"); } catch (Throwable $eC) {}

                $existing = [];
                foreach ($pdo->query("SELECT id,query,origin_artist,origin_kind FROM refresh_targets")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $k = _rt_normalize_key((string)($row['query'] ?? ''), (string)($row['origin_artist'] ?? ''));
                    if ($k !== '' && !isset($existing[$k])) $existing[$k] = (int)$row['id'];
                }

                $ins = $pdo->prepare(
                    "INSERT INTO refresh_targets
                     (preset_id, name, query, categories, languages, force_crawl, completed_at, enabled, created_at, origin_kind, origin_artist, origin_favcats)
                     VALUES (NULL, ?, ?, ?, ?, 0, '', ?, ?, 'manual_tag', ?, '')"
                );
                $upd_fill = $pdo->prepare(
                    "UPDATE refresh_targets SET
                       categories=CASE WHEN COALESCE(categories,'')='' THEN ? ELSE categories END,
                       languages=CASE WHEN COALESCE(languages,'')='' THEN ? ELSE languages END,
                       origin_kind=CASE WHEN COALESCE(origin_kind,'')='' THEN 'manual_tag' ELSE origin_kind END,
                       origin_artist=CASE WHEN COALESCE(origin_artist,'')='' THEN ? ELSE origin_artist END
                     WHERE id=?"
                );

                $created = 0; $updated = 0; $unchanged = 0;
                $items = [];
                $now = date('Y-m-d H:i:s');
                $pdo->beginTransaction();
                foreach ($parsed as $key => $p) {
                    $artist_field = ($p['neg'] === '' && $p['ns'] === 'artist') ? $p['value'] : '';
                    if (isset($existing[$key])) {
                        $id = $existing[$key];
                        $cur = $pdo->prepare("SELECT id,enabled,categories,languages,origin_kind,origin_artist FROM refresh_targets WHERE id=?");
                        $cur->execute([$id]);
                        $row = $cur->fetch(PDO::FETCH_ASSOC);
                        $changed = false;
                        if ($row) {
                            // 仅补空字段，不覆盖用户已有设置（含 enabled 开关：已存在对象保持原状）
                            $fill = ($row['categories'] ?? '') === ''
                                || ($row['languages'] ?? '') === ''
                                || ($row['origin_kind'] ?? '') === ''
                                || ($row['origin_artist'] ?? '') === '';
                            if ($fill) {
                                $upd_fill->execute([$new_categories, $new_languages, $artist_field, $id]);
                                $changed = true;
                            }
                        }
                        if ($changed) $updated++; else $unchanged++;
                        $items[] = ['query' => $p['query'], 'name' => $p['display'], 'result' => $changed ? 'updated' : 'unchanged', 'id' => $id];
                    } else {
                        $ins->execute([$p['display'], $p['query'], $new_categories, $new_languages, $enabled, $now, $artist_field]);
                        $new_id = (int)$pdo->lastInsertId();
                        $existing[$key] = $new_id;
                        $created++;
                        $items[] = ['query' => $p['query'], 'name' => $p['display'], 'result' => 'created', 'id' => $new_id];
                    }
                }
                $pdo->commit();

                json_exit([
                    'message' => '已加入 ' . count($parsed) . ' 个对象：新建 ' . $created . '，更新 ' . $updated . '，无变化 ' . $unchanged,
                    'created' => $created,
                    'updated' => $updated,
                    'unchanged' => $unchanged,
                    'invalid' => $invalid,
                    'items' => $items,
                ]);
            } catch (Throwable $e) { error_exit($e->getMessage()); }
            break;

        case 'delete_refresh_target':
            $id = (int)($_POST['id'] ?? ($_GET['id'] ?? 0));
            if ($id <= 0) error_exit('id required');
            try {
                $pdo = _pdo();
                $stmt = $pdo->prepare('DELETE FROM refresh_targets WHERE id=?');
                $stmt->execute([$id]);
                if ($stmt->rowCount() < 1) error_exit('刷新对象不存在或已删除');
                json_exit(['message' => '已移除该刷新对象']);
            } catch (Throwable $e) { error_exit($e->getMessage()); }
            break;

        case 'toggle_refresh_target':
            $id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
            $enabled = !empty($_POST['enabled']) ? 1 : 0;
            if (!$id) error_exit('id required');
            try {
                $pdo = _pdo();
                $stmt = $pdo->prepare('UPDATE refresh_targets SET enabled=? WHERE id=?');
                $stmt->execute([$enabled, $id]);
                if ($stmt->rowCount() < 1) error_exit('Refresh target not found or unchanged');
                json_exit(['message' => $enabled ? '已开启定期刷新' : '已关闭定期刷新']);
            } catch (Throwable $e) { error_exit($e->getMessage()); }
            break;

        case 'parse_cookie_string':
            $cookie_string = $_POST['cookie_string'] ?? $_GET['cookie_string'] ?? '';
            if (!$cookie_string) error_exit('cookie_string required');
            $pairs = explode(';', $cookie_string);
            $result = [];
            foreach ($pairs as $pair) {
                $pair = trim($pair);
                if (strpos($pair, '=') === false) continue;
                [$key, $value] = explode('=', $pair, 2);
                $result[trim($key)] = trim($value);
            }
            $known = ['ipb_member_id', 'ipb_pass_hash', 'cf_clearance', 'sk', 'star', 'hath_perks', 'igneous'];
            $extracted = [];
            foreach ($known as $k) {
                if (isset($result[$k]) && $result[$k] !== '') {
                    $extracted[$k] = $result[$k];
                }
            }
            json_exit(['parsed' => $extracted, 'all' => $result]);
            break;

        // ————— 排除标签黑名单（tag_blacklist 表：tag_type + tag_value 联合唯一）—————
        case 'list_blacklist_tags':
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) json_exit(['tags' => []]);
            try {
                $pdo = _pdo($db_path);
                $pdo->exec("CREATE TABLE IF NOT EXISTS tag_blacklist (id INTEGER PRIMARY KEY AUTOINCREMENT, tag_type TEXT NOT NULL DEFAULT '', tag_value TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT '', UNIQUE(tag_type, tag_value))");
                $stmt = $pdo->query("SELECT id, tag_type, tag_value, created_at FROM tag_blacklist ORDER BY tag_type, tag_value");
                $tags = $stmt ? $stmt->fetchAll() : [];
                json_exit(['tags' => $tags]);
            } catch (Throwable $e) { error_exit($e->getMessage()); }
            break;

        case 'add_blacklist_tag':
            $tag_type = trim($_POST['tag_type'] ?? ($_GET['tag_type'] ?? ''));
            $tag_value = trim($_POST['tag_value'] ?? ($_GET['tag_value'] ?? ''));
            if ($tag_value === '') error_exit('tag_value 不能为空');
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                $pdo->exec("CREATE TABLE IF NOT EXISTS tag_blacklist (id INTEGER PRIMARY KEY AUTOINCREMENT, tag_type TEXT NOT NULL DEFAULT '', tag_value TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT '', UNIQUE(tag_type, tag_value))");
                $stmt = $pdo->prepare("INSERT OR IGNORE INTO tag_blacklist (tag_type, tag_value, created_at) VALUES (?, ?, datetime('now','localtime'))");
                $stmt->execute([$tag_type, $tag_value]);
                // ——— 精确类（artist/group/author/*）同步写入 excluded_participants，保证翻页 O(1) NOT IN 立刻生效
                if ($tag_type === '' || $tag_type === '*' || $tag_type === 'artist' || $tag_type === 'author') {
                    $s = $pdo->prepare("INSERT OR IGNORE INTO excluded_participants (kind, name, reason) VALUES ('artist', ?, 'added via tag_blacklist')");
                    $s->execute([$tag_value]);
                } elseif ($tag_type === 'group') {
                    $s = $pdo->prepare("INSERT OR IGNORE INTO excluded_participants (kind, name, reason) VALUES ('group', ?, 'added via tag_blacklist')");
                    $s->execute([$tag_value]);
                }
                _total_cache_purge($root);
                json_exit(['message' => '已加入排除黑名单（精确类已同步到 O(1) 排除表）']);
            } catch (Throwable $e) { error_exit($e->getMessage()); }
            break;

        case 'delete_blacklist_tag':
            $id = (int)($_POST['id'] ?? ($_GET['id'] ?? 0));
            if ($id <= 0) error_exit('id 非法');
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                // 先取出被删条目的 tag_type/tag_value，同步清理 excluded_participants 里的对应记录
                $stmt = $pdo->prepare("SELECT tag_type, tag_value FROM tag_blacklist WHERE id=?");
                $stmt->execute([$id]);
                $row = $stmt->fetch();
                $stmt2 = $pdo->prepare("DELETE FROM tag_blacklist WHERE id=?");
                $stmt2->execute([$id]);
                if ($stmt2->rowCount() < 1) error_exit('黑名单条目不存在');
                if ($row) {
                    $tt = trim($row['tag_type'] ?? '');
                    $tv = trim($row['tag_value'] ?? '');
                    if ($tv !== '') {
                        if ($tt === '' || $tt === '*' || $tt === 'artist' || $tt === 'author') {
                            $pdo->prepare("DELETE FROM excluded_participants WHERE kind='artist' AND name=?")->execute([$tv]);
                        } elseif ($tt === 'group') {
                            $pdo->prepare("DELETE FROM excluded_participants WHERE kind='group' AND name=?")->execute([$tv]);
                        }
                    }
                }
                _total_cache_purge($root);
                json_exit(['message' => '已移除']);
            } catch (Throwable $e) { error_exit($e->getMessage()); }
            break;

        // ————— 精确排除表的直接管理接口（O(1) 加/删）—————
        case 'add_excluded_sid':
            $source = trim($_POST['source'] ?? ($_GET['source'] ?? 'exhentai'));
            $source_id = trim($_POST['source_id'] ?? ($_GET['source_id'] ?? ''));
            $reason = trim($_POST['reason'] ?? ($_GET['reason'] ?? 'manual'));
            if ($source_id === '') error_exit('source_id 不能为空');
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                $stmt = $pdo->prepare("INSERT OR IGNORE INTO excluded_sids (source, source_id, reason) VALUES (?,?,?)");
                $stmt->execute([$source, $source_id, $reason]);
                // 顺带清掉本地 galleries 记录（根除"删了又从本地出来"循环）
                $pdo->prepare("DELETE FROM galleries WHERE source=? AND source_id=?")->execute([$source, $source_id]);
                json_exit(['ok' => true, 'message' => '已加入单本排除']);
            } catch (Throwable $e) { error_exit($e->getMessage()); }
            break;

        case 'remove_excluded_sid':
            $source = trim($_POST['source'] ?? ($_GET['source'] ?? 'exhentai'));
            $source_id = trim($_POST['source_id'] ?? ($_GET['source_id'] ?? ''));
            if ($source_id === '') error_exit('source_id 不能为空');
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                $stmt = $pdo->prepare("DELETE FROM excluded_sids WHERE source=? AND source_id=?");
                $stmt->execute([$source, $source_id]);
                json_exit(['ok' => true, 'removed' => $stmt->rowCount()]);
            } catch (Throwable $e) { error_exit($e->getMessage()); }
            break;

        case 'list_excluded_sids':
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) json_exit(['rows' => []]);
            try {
                $pdo = _pdo($db_path);
                $limit = max(1, min(200, (int)($_GET['limit'] ?? 100)));
                $rows = $pdo->query("SELECT source, source_id, reason, created_at FROM excluded_sids ORDER BY created_at DESC LIMIT $limit")->fetchAll();
                $cnt  = (int)$pdo->query("SELECT COUNT(*) FROM excluded_sids")->fetchColumn();
                $p_cnt = (int)$pdo->query("SELECT COUNT(*) FROM excluded_participants")->fetchColumn();
                json_exit(['rows' => $rows, 'total_excluded_sids' => $cnt, 'total_excluded_participants' => $p_cnt]);
            } catch (Throwable $e) { error_exit($e->getMessage()); }
            break;

        case 'save_search_preset':
            $name = trim($_POST['name'] ?? '');
            $keyword = trim($_POST['keyword'] ?? '');
            $categories_raw = $_POST['categories'] ?? '';
            $languages_raw = $_POST['languages'] ?? '';
            $force = !empty($_POST['force']);
            if (!$name) error_exit('名称不能为空');
            if ($keyword !== '' && ($name === $keyword || $name === '未命名')) {
                $name = translate_search_preset_name($keyword);
            }
            $categories = '';
            if ($categories_raw !== '') {
                $parsed = json_decode($categories_raw, true);
                if (is_array($parsed)) {
                    $categories = implode(',', $parsed);
                } else {
                    $categories = $categories_raw;
                }
            }
            $languages = '';
            if ($languages_raw !== '') {
                $parsed = json_decode($languages_raw, true);
                if (is_array($parsed)) {
                    $languages = implode(',', $parsed);
                } else {
                    $languages = $languages_raw;
                }
            }
            $db_path = $root . '/data/ehlib.db';
            try {
                $pdo = _pdo($db_path);
                $pdo->exec("CREATE TABLE IF NOT EXISTS search_presets (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL UNIQUE,
                    keyword TEXT DEFAULT '',
                    categories TEXT DEFAULT '',
                    languages TEXT DEFAULT NULL,
                    force_crawl INTEGER DEFAULT 0,
                    created_at TEXT NOT NULL DEFAULT ''
                )");
                try { $pdo->exec("ALTER TABLE search_presets ADD COLUMN languages TEXT DEFAULT NULL"); } catch (Throwable $e) {}
                $stmt = $pdo->prepare('INSERT OR REPLACE INTO search_presets (name, keyword, categories, languages, force_crawl, created_at) VALUES (?, ?, ?, ?, ?, datetime(\'now\', \'localtime\'))');
                $stmt->execute([$name, $keyword, $categories, $languages, $force ? 1 : 0]);
                json_exit(['message' => '已保存']);
            } catch (Throwable $e) {
                error_exit($e->getMessage());
            }
            break;

        case 'list_search_presets':
            $db_path = $root . '/data/ehlib.db';
            try {
                $pdo = _pdo($db_path);
                try { $pdo->exec("ALTER TABLE search_presets ADD COLUMN languages TEXT DEFAULT NULL"); } catch (Throwable $e) {}
                $stmt = $pdo->query("SELECT id, name, keyword, categories, languages, force_crawl, created_at FROM search_presets ORDER BY created_at DESC");
                $presets = $stmt->fetchAll();
                json_exit(['presets' => $presets]);
            } catch (Throwable $e) {
                error_exit($e->getMessage());
            }
            break;

        case 'delete_search_preset':
            $id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
            if (!$id) error_exit('id required');
            $db_path = $root . '/data/ehlib.db';
            try {
                $pdo = _pdo($db_path);
                $stmt = $pdo->prepare('DELETE FROM search_presets WHERE id=?');
                $stmt->execute([$id]);
                json_exit(['message' => '已删除']);
            } catch (Throwable $e) {
                error_exit($e->getMessage());
            }
            break;

        case 'clear_log':
            $data_dir = $root . '/data';
            // check for running tasks
            $running_tasks = [];
            $pid_patterns = ['*_pid_*.txt', '*.pid'];
            foreach ($pid_patterns as $pp) {
                foreach (glob($data_dir . '/' . $pp) as $f) {
                    $pid = trim(@file_get_contents($f));
                    if (!$pid) continue;
                    $task = basename($f);
                    if (DIRECTORY_SEPARATOR === '\\') {
                        $out = [];
                        exec('tasklist /FI "PID eq ' . (int)$pid . '" /NH 2>nul', $out);
                        if (count($out) > 1) $running_tasks[] = $task;
                    } else {
                        if (is_dir('/proc/' . $pid)) $running_tasks[] = $task;
                    }
                }
            }
            if (!empty($running_tasks)) {
                json_exit(['error' => '有任务正在运行，无法清理: ' . implode(', ', $running_tasks)], false);
                break;
            }
            // 清理普通工作文件（保留 ehlib.db、thumbs/ 与漫画数据）。
            $cleared = 0;
            $warnings = [];
            $patterns = ['bg_*.log', 'bg_*.sh', '*.pid', '*_pid_*.txt', '*.flag', '*_progress_*.json', 'progress/*.json', 'verify_*.json', 'crawl_*.json', 'retry_*.json'];
            foreach ($patterns as $pattern) {
                foreach (glob($data_dir . '/' . $pattern) as $f) {
                    if (is_file($f) && @unlink($f)) $cleared++;
                }
            }

            // 旧数据库备份已不再参与恢复流程，清理入口负责一并回收。
            $db_backup_dir = $data_dir . '/_db_backup';
            if (is_dir($db_backup_dir)) {
                if (compression_remove_dir_recursive($db_backup_dir)) {
                    $cleared++;
                } else {
                    $warnings[] = '_db_backup 删除失败';
                }
            }

            // crawl/download 锁是常驻占位文件；只有确认锁空闲后才能删除。
            $busy_locks = [];
            foreach (['crawl.lock', 'crawl-worker.lock', 'download.lock'] as $lock_name) {
                $lock_result = compression_cleanup_idle_lock_file($data_dir . '/' . $lock_name);
                if ($lock_result === 'removed') {
                    $cleared++;
                } elseif ($lock_result === 'busy') {
                    $busy_locks[] = $lock_name;
                } elseif ($lock_result === 'error') {
                    $warnings[] = $lock_name . ' 删除失败';
                }
            }

            $message = "已清理 $cleared 个工作文件";
            if ($busy_locks) $message .= '；已跳过正在使用的锁：' . implode(', ', $busy_locks);
            if ($warnings) $message .= '；' . implode('，', $warnings);
            json_exit([
                'message' => $message,
                'cleared' => $cleared,
                'busy_locks' => $busy_locks,
                'warnings' => $warnings,
            ]);
            break;

        case 'list_cached':
            $source = $_POST['source'] ?? $_GET['source'] ?? 'exhentai';
            $q = $_POST['q'] ?? $_GET['q'] ?? '';
            $db_path = $root . '/data/ehlib.db';
            try {
                $pdo = _pdo($db_path);
                if ($q !== '') {
                    $like = '%' . $q . '%';
                    $stmt = $pdo->prepare("SELECT source_id, COALESCE(NULLIF(title,''), NULLIF(title_jp,'')) AS title, artist FROM search_cache WHERE source=? AND (title LIKE ? OR title_jp LIKE ? OR artist LIKE ? OR source_id LIKE ?) ORDER BY uploaded_at DESC, source_id DESC LIMIT 50");
                    $stmt->execute([$source, $like, $like, $like, $like]);
                } else {
                    $stmt = $pdo->prepare("SELECT source_id, COALESCE(NULLIF(title,''), NULLIF(title_jp,'')) AS title, artist FROM search_cache WHERE source=? ORDER BY uploaded_at DESC, source_id DESC LIMIT 200");
                    $stmt->execute([$source]);
                }
                json_exit(['galleries' => $stmt->fetchAll()]);
            } catch (Throwable $e) {
                error_exit($e->getMessage());
            }
            break;

        case 'verify_single':
            $source = $_POST['source'] ?? 'exhentai';
            $sid = $_POST['source_id'] ?? '';
            if (!$sid) error_exit('source_id required');
            $result = run_python(['verify-single', $source, $sid], 60);
            $result_file = $root . '/data/verify_single_result.json';
            if (is_file($result_file)) {
                $data = json_decode(file_get_contents($result_file), true);
                @unlink($result_file);
                json_exit($data ?: ['error' => 'parse failed']);
            } else {
                json_exit([
                    'error' => ($result['stderr'] ?: $result['stdout'] ?: 'unknown error'),
                    'exit_code' => $result['exit_code'] ?? -1,
                ], false);
            }
            break;

        // ─── Compression maintenance page ───
        case 'list_compression_galleries':
            $q = trim((string)($_GET['q'] ?? $_POST['q'] ?? ''));
            if (strlen($q) > 120) $q = substr($q, 0, 120);
            $statusFilter = (string)($_GET['status'] ?? $_POST['status'] ?? 'all');
            $allowedStatuses = ['all', 'queued', 'compressing', 'user_review_required', 'failed'];
            if (!in_array($statusFilter, $allowedStatuses, true)) $statusFilter = 'all';
            $page = max(1, (int)($_GET['page'] ?? $_POST['page'] ?? 1));
            $perPage = max(10, min(100, (int)($_GET['per_page'] ?? $_POST['per_page'] ?? 30)));
            $offset = ($page - 1) * $perPage;
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                ensure_compression_columns_pdo($pdo);
                $where = " WHERE is_complete=1 AND COALESCE(local_path,'')<>''";
                $params = [];
                if ($q !== '') {
                    if (ctype_digit($q)) {
                        $where .= ' AND id=?';
                        $params = [(int)$q];
                    } else {
                        $where .= " AND (title LIKE ? OR title_jp LIKE ? OR artist LIKE ? OR source_id LIKE ?)";
                        $like = '%' . $q . '%';
                        $params = [$like, $like, $like, $like];
                    }
                }
                if ($statusFilter === 'all') {
                    $where .= " AND compression_status IN ('queued','compressing','user_review_required','failed')";
                } else {
                    $where .= ' AND compression_status=?';
                    $params[] = $statusFilter;
                }

                $countStmt = $pdo->prepare('SELECT COUNT(*) FROM galleries' . $where);
                $countStmt->execute($params);
                $total = (int)$countStmt->fetchColumn();
                $stmt = $pdo->prepare(
                    "SELECT id,source,source_id,title,title_jp,artist,total_pages,file_size,compression_status,compression_info,updated_at
                       FROM galleries" . $where . "
                      ORDER BY CASE WHEN compression_status IN ('queued','compressing') THEN 0 ELSE 1 END,
                               updated_at DESC,id DESC
                      LIMIT " . $perPage . ' OFFSET ' . $offset
                );
                $stmt->execute($params);
                $items = [];
                foreach ($stmt->fetchAll() as $row) {
                    $info = @json_decode((string)($row['compression_info'] ?? ''), true);
                    if (!is_array($info)) $info = [];
                    $gid = (int)$row['id'];
                    $progressFile = $root . '/data/progress/compress_' . $gid . '.json';
                    $progress = read_json_file_safe($progressFile);
                    $pidFile = $root . '/data/run_compress_' . $gid . '.pid';
                    $pid = is_file($pidFile) ? trim((string)@file_get_contents($pidFile)) : '';
                    $pidRunning = ($pid !== '' && is_process_running($pid));
                    $progressStatus = (string)($progress['status'] ?? '');
                    $progressUpdated = strtotime((string)($progress['updated_at'] ?? ''));
                    $progressFresh = $progressUpdated !== false && (time() - $progressUpdated) < 120;
                    $items[] = [
                        'id' => $gid,
                        'source' => (string)($row['source'] ?? ''),
                        'source_id' => (string)($row['source_id'] ?? ''),
                        'title' => (string)($row['title'] ?? ''),
                        'title_jp' => (string)($row['title_jp'] ?? ''),
                        'artist' => (string)($row['artist'] ?? ''),
                        'total_pages' => (int)($row['total_pages'] ?? 0),
                        'file_size' => (int)($row['file_size'] ?? 0),
                        'compression_status' => (string)($row['compression_status'] ?? ''),
                        'updated_at' => (string)($row['updated_at'] ?? ''),
                        'used_candidate_count' => (int)($info['used_candidate_count']
                            ?? ($info['used_avif_count'] ?? ($info['used_webp_count'] ?? 0))),
                        'failed_pages_count' => (int)($info['failed_pages_count'] ?? 0),
                        'orig_bytes_total' => (int)($info['orig_bytes_total'] ?? 0),
                        'candidate_bytes_total' => (int)($info['candidate_bytes_total']
                            ?? ($info['avif_bytes_total'] ?? ($info['webp_bytes_total'] ?? 0))),
                        'savings_pct_overall' => isset($info['savings_pct_overall'])
                            ? (float)$info['savings_pct_overall'] : null,
                        'quality' => isset($info['quality']) ? (int)$info['quality'] : null,
                        'speed' => isset($info['speed']) ? (int)$info['speed']
                            : (isset($info['method']) ? (int)$info['method'] : null),
                        'target_format' => (string)($info['target_format']
                            ?? (isset($info['used_webp_count']) ? 'WEBP' : '')),
                        'min_savings_percent' => isset($info['min_savings_percent']) ? (float)$info['min_savings_percent'] : null,
                        'force_candidates' => !empty($info['force_candidates']),
                        'progress' => $progress,
                        'running' => $pidRunning || ($progressFresh && in_array($progressStatus, ['queued', 'running'], true)),
                    ];
                }

                $activeTasks = [];
                $activeRows = $pdo->query("SELECT id,title,title_jp,total_pages,compression_status FROM galleries WHERE compression_status IN ('queued','compressing') ORDER BY updated_at DESC,id DESC")->fetchAll();
                foreach ($activeRows as $activeRow) {
                    $gid = (int)$activeRow['id'];
                    $progress = read_json_file_safe($root . '/data/progress/compress_' . $gid . '.json');
                    $pidFile = $root . '/data/run_compress_' . $gid . '.pid';
                    $pid = is_file($pidFile) ? trim((string)@file_get_contents($pidFile)) : '';
                    $progressStatus = (string)($progress['status'] ?? '');
                    $progressUpdated = strtotime((string)($progress['updated_at'] ?? ''));
                    $running = ($pid !== '' && is_process_running($pid)) || (
                        $progressUpdated !== false
                        && (time() - $progressUpdated) < 120
                        && in_array($progressStatus, ['queued', 'running'], true)
                    );
                    if (!$running) continue;
                    $activeTasks[] = [
                        'id' => $gid,
                        'title' => (string)($activeRow['title'] ?? ''),
                        'title_jp' => (string)($activeRow['title_jp'] ?? ''),
                        'total_pages' => (int)($activeRow['total_pages'] ?? 0),
                        'compression_status' => (string)($activeRow['compression_status'] ?? ''),
                        'progress' => $progress,
                        'running' => true,
                    ];
                }

                $counts = ['total' => 0, 'not_started' => 0, 'queued' => 0, 'compressing' => 0, 'user_review_required' => 0, 'failed' => 0, 'applied' => 0, 'skipped' => 0];
                foreach ($pdo->query("SELECT COALESCE(NULLIF(compression_status,''),'not_started') AS status_key,COUNT(*) AS n FROM galleries WHERE is_complete=1 AND COALESCE(local_path,'')<>'' GROUP BY status_key")->fetchAll() as $countRow) {
                    $key = (string)$countRow['status_key'];
                    if (array_key_exists($key, $counts)) $counts[$key] = (int)$countRow['n'];
                    $counts['total'] += (int)$countRow['n'];
                }
                json_exit([
                    'items' => $items,
                    'active_tasks' => $activeTasks,
                    'batch_task' => get_compression_batch_state(),
                    'counts' => $counts,
                    'total' => $total,
                    'page' => $page,
                    'per_page' => $perPage,
                ]);
            } catch (Throwable $e) {
                json_exit(['ok' => false, 'error' => '加载压缩维护列表异常: ' . $e->getMessage()], false);
            }
            break;

        case 'start_compression_batch':
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            $claimedIds = [];
            try {
                $pdo = _pdo($db_path);
                ensure_compression_columns_pdo($pdo);
                $batchState = get_compression_batch_state();
                if (is_array($batchState) && !empty($batchState['running'])) {
                    json_exit(['ok' => false, 'error' => '批量压缩任务已在运行'], false);
                }

                // 上一个批量进程若异常退出，只释放它尚未开始的 queued 项。
                if (is_array($batchState) && in_array((string)($batchState['status'] ?? ''), ['queued', 'running'], true)) {
                    $resetStmt = $pdo->prepare("UPDATE galleries SET compression_status='',updated_at=? WHERE id=? AND compression_status='queued'");
                    foreach (($batchState['gallery_ids'] ?? []) as $staleId) {
                        $staleId = (int)$staleId;
                        if ($staleId <= 0) continue;
                        $singlePidFile = $root . '/data/run_compress_' . $staleId . '.pid';
                        $singlePid = is_file($singlePidFile) ? trim((string)@file_get_contents($singlePidFile)) : '';
                        if ($singlePid !== '' && is_process_running($singlePid)) continue;
                        $singleProgress = read_json_file_safe($root . '/data/progress/compress_' . $staleId . '.json');
                        $singleStatus = (string)($singleProgress['status'] ?? '');
                        $singleUpdated = strtotime((string)($singleProgress['updated_at'] ?? '')) ?: 0;
                        if (in_array($singleStatus, ['queued', 'running'], true)
                            && $singleUpdated > 0 && (time() - $singleUpdated) <= 120) continue;
                        $resetStmt->execute([gmdate('c'), $staleId]);
                    }
                }
                @unlink($root . '/data/run_compress_batch.pid');

                $busyCount = (int)$pdo->query("SELECT COUNT(*) FROM galleries WHERE compression_status IN ('queued','compressing')")->fetchColumn();
                if ($busyCount > 0) {
                    json_exit(['ok' => false, 'error' => '仍有单本压缩任务排队或运行，请等待完成后再启动批量任务'], false);
                }

                $rows = $pdo->query(
                    "SELECT id,title,title_jp,total_pages FROM galleries
                      WHERE is_complete=1 AND COALESCE(local_path,'')<>''
                        AND COALESCE(compression_status,'')=''
                      ORDER BY id"
                )->fetchAll();
                if (!$rows) {
                    json_exit(['message' => '当前没有未压缩漫画', 'count' => 0], true);
                }

                $runtime = check_compression_python_runtime();
                if (empty($runtime['ok'])) {
                    json_exit([
                        'ok' => false,
                        'error' => 'NAS 压缩环境不可用：' . $runtime['reason']
                            . (empty($runtime['repair_command']) ? '' : '。请执行：' . $runtime['repair_command']),
                    ], false);
                }

                $pdo->beginTransaction();
                $claimStmt = $pdo->prepare(
                    "UPDATE galleries SET compression_status='queued',updated_at=?
                      WHERE id=? AND COALESCE(compression_status,'')=''"
                );
                foreach ($rows as $row) {
                    $galleryId = (int)$row['id'];
                    $claimStmt->execute([gmdate('c'), $galleryId]);
                    if ($claimStmt->rowCount() === 1) $claimedIds[] = $galleryId;
                }
                $pdo->commit();
                if (!$claimedIds) {
                    json_exit(['ok' => false, 'error' => '未能锁定任何未压缩漫画，请刷新后重试'], false);
                }

                $progressDir = $root . '/data/progress';
                if (!is_dir($progressDir)) @mkdir($progressDir, 0755, true);
                foreach ($claimedIds as $galleryId) {
                    @unlink($progressDir . '/compress_' . $galleryId . '.json');
                }
                $progressFile = $progressDir . '/compress_batch.json';
                $queued = [
                    'status' => 'queued',
                    'message' => '批量任务已排队，等待 Python 进程启动',
                    'gallery_ids' => $claimedIds,
                    'total_galleries' => count($claimedIds),
                    'current_gallery_index' => 0,
                    'current_gallery_id' => null,
                    'finished_count' => 0,
                    'review_count' => 0,
                    'skipped_count' => 0,
                    'failed_count' => 0,
                    'updated_at' => gmdate('c'),
                ];
                if (file_put_contents($progressFile, json_encode($queued, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX) === false) {
                    throw new RuntimeException('无法写入批量进度文件');
                }

                $args = [
                    '--gallery-ids', implode(',', $claimedIds),
                    '--work-root', resolve_compress_work_path(),
                    '--progress-file', $progressFile,
                    '--db-path', $db_path,
                    '--quality', '65',
                    '--speed', '5',
                    '--min-savings', '5',
                ];
                $pid = run_python_module_background(
                    'ehlib.cmd_compress_batch',
                    $args,
                    $root . '/data/run_compress_batch.pid'
                );
                json_exit([
                    'pid' => $pid,
                    'count' => count($claimedIds),
                    'message' => '已启动 ' . count($claimedIds) . ' 本未压缩漫画的批量任务',
                    'batch_task' => $queued,
                ], true);
            } catch (Throwable $e) {
                if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
                if (isset($pdo) && $claimedIds) {
                    $resetStmt = $pdo->prepare("UPDATE galleries SET compression_status='',updated_at=? WHERE id=? AND compression_status='queued'");
                    foreach ($claimedIds as $galleryId) $resetStmt->execute([gmdate('c'), $galleryId]);
                }
                @unlink($root . '/data/run_compress_batch.pid');
                if (isset($progressFile)) {
                    @file_put_contents($progressFile, json_encode([
                        'status' => 'failed',
                        'message' => '启动批量压缩异常: ' . $e->getMessage(),
                        'gallery_ids' => $claimedIds,
                        'total_galleries' => count($claimedIds),
                        'finished_count' => 0,
                        'review_count' => 0,
                        'skipped_count' => 0,
                        'failed_count' => 0,
                        'updated_at' => gmdate('c'),
                    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
                }
                json_exit(['ok' => false, 'error' => '启动批量压缩异常: ' . $e->getMessage()], false);
            }
            break;

        case 'start_compression_task':
            $galleryIdRaw = $_POST['gallery_id'] ?? '';
            if ($galleryIdRaw === '' || !ctype_digit((string)$galleryIdRaw) || (int)$galleryIdRaw <= 0) {
                json_exit(['ok' => false, 'error' => 'gallery_id 必须是正整数'], false);
            }
            $galleryId = (int)$galleryIdRaw;
            $quality = filter_var($_POST['quality'] ?? 65, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
            $speed = filter_var($_POST['speed'] ?? ($_POST['method'] ?? 5), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 10]]);
            $minSavingsRaw = $_POST['min_savings'] ?? 5;
            $minSavings = is_numeric($minSavingsRaw) ? (float)$minSavingsRaw : -1;
            if ($quality === false || $speed === false || $minSavings < 0 || $minSavings > 100) {
                json_exit(['ok' => false, 'error' => '参数范围无效：quality 1..100，speed 0..10，min_savings 0..100'], false);
            }
            $forceCandidates = in_array(strtolower((string)($_POST['force_candidates'] ?? '0')), ['1', 'true', 'yes', 'on'], true);
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                ensure_compression_columns_pdo($pdo);
                $batchState = get_compression_batch_state();
                if (is_array($batchState) && !empty($batchState['running'])) {
                    json_exit(['ok' => false, 'error' => '批量压缩正在运行，不能同时启动单本压缩'], false);
                }
                $stmt = $pdo->prepare('SELECT id,title,total_pages,is_complete,local_path,compression_status FROM galleries WHERE id=?');
                $stmt->execute([$galleryId]);
                $gallery = $stmt->fetch();
                if (!$gallery) json_exit(['ok' => false, 'error' => '找不到画廊 id=' . $galleryId], false);
                if ((int)($gallery['is_complete'] ?? 0) !== 1 || trim((string)($gallery['local_path'] ?? '')) === '') {
                    json_exit(['ok' => false, 'error' => '该画廊尚未完整下载，不能压缩'], false);
                }
                $runtime = check_compression_python_runtime();
                if (empty($runtime['ok'])) {
                    json_exit([
                        'ok' => false,
                        'error' => 'NAS 压缩环境不可用：' . $runtime['reason']
                            . (empty($runtime['repair_command']) ? '' : '。请执行：' . $runtime['repair_command']),
                        'python' => $runtime['python'],
                        'runtime_detail' => $runtime['detail'],
                    ], false);
                }
                $pidFile = $root . '/data/run_compress_' . $galleryId . '.pid';
                if (is_file($pidFile)) {
                    $oldPid = trim((string)@file_get_contents($pidFile));
                    if ($oldPid !== '' && is_process_running($oldPid)) {
                        json_exit(['ok' => false, 'error' => '该画廊压缩任务已在运行 (PID: ' . $oldPid . ')'], false);
                    }
                    @unlink($pidFile);
                }
                $progressDir = $root . '/data/progress';
                if (!is_dir($progressDir)) @mkdir($progressDir, 0755, true);
                $progressFile = $progressDir . '/compress_' . $galleryId . '.json';
                $existingProgress = read_json_file_safe($progressFile);
                $existingProgressStatus = (string)($existingProgress['status'] ?? '');
                $existingProgressAt = strtotime((string)($existingProgress['updated_at'] ?? '')) ?: 0;
                $hasFreshProgress = in_array($existingProgressStatus, ['queued', 'running'], true)
                    && $existingProgressAt > 0
                    && (time() - $existingProgressAt) <= 120;
                if (in_array((string)($gallery['compression_status'] ?? ''), ['queued', 'compressing'], true) && $hasFreshProgress) {
                    json_exit(['ok' => false, 'error' => '该画廊已有 queued/compressing 任务，请稍后刷新'], false);
                }

                $queued = [
                    'gallery_id' => $galleryId,
                    'status' => 'queued',
                    'message' => '任务已排队，等待 Python 进程启动',
                    'current' => 0,
                    'total' => (int)($gallery['total_pages'] ?? 0),
                    'updated_at' => gmdate('c'),
                ];
                if (file_put_contents($progressFile, json_encode($queued, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX) === false) {
                    throw new RuntimeException('无法写入任务进度文件');
                }
                $pdo->prepare("UPDATE galleries SET compression_status='queued',updated_at=? WHERE id=?")
                    ->execute([gmdate('c'), $galleryId]);

                $args = [
                    '--gallery-id', (string)$galleryId,
                    '--work-root', resolve_compress_work_path(),
                    '--progress-file', $progressFile,
                    '--force',
                ];
                if ((int)$quality !== 65) { $args[] = '--quality'; $args[] = (string)$quality; }
                if ((int)$speed !== 5) { $args[] = '--speed'; $args[] = (string)$speed; }
                if ((float)$minSavings !== 5.0) { $args[] = '--min-savings'; $args[] = (string)$minSavings; }
                if ($forceCandidates) $args[] = '--force-candidates';
                $pid = run_python_module_background('ehlib.cmd_compress', $args, $pidFile);
                json_exit([
                    'gallery_id' => $galleryId,
                    'pid' => $pid,
                    'message' => '压缩任务已启动',
                    'progress' => $queued,
                ], true);
            } catch (Throwable $e) {
                if (isset($pdo) && isset($galleryId)) {
                    try {
                        $pdo->prepare("UPDATE galleries SET compression_status='failed',updated_at=? WHERE id=?")
                            ->execute([gmdate('c'), $galleryId]);
                    } catch (Throwable $_ignored) {}
                }
                json_exit(['ok' => false, 'error' => '启动压缩任务异常: ' . $e->getMessage()], false);
            }
            break;

        // ─── Compress Compare Phase 2B actions ───
        case 'get_compress_review_one':
            $gallery_id = $_POST['gallery_id'] ?? ($_GET['gallery_id'] ?? '');
            if ($gallery_id === '' || $gallery_id === null) error_exit('gallery_id required');
            $gallery_id = (int)$gallery_id;
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                // 1. 取 gallery 基本行（compression_status 在内）
                $stmt = $pdo->prepare(
                    "SELECT id, source, source_id, title, title_jp, artist, language, category, total_pages,
                            uploaded_at, file_size, local_path, compression_status, compression_info
                     FROM galleries WHERE id=?"
                );
                $stmt->execute([$gallery_id]);
                $g = $stmt->fetch();
                if (!$g) {
                    json_exit(['ok' => false, 'error' => '找不到画廊 id=' . $gallery_id], false);
                }
                $infoTxt = (string)($g['compression_info'] ?? '');
                $info = null;
                if ($infoTxt !== '') {
                    $info = @json_decode($infoTxt, true);
                    if (!is_array($info)) $info = null;
                }
                if ($info === null) {
                    json_exit(['ok' => false, 'error' => '这本漫画尚未生成压缩候选，请先跑 Phase 1 CLI。'], false);
                }
                $downloadBase = resolve_download_path();
                $galleryLocalPath = normalize_path($g['local_path'] ?? '');
                if ($galleryLocalPath === '' || !is_dir($galleryLocalPath) || !is_path_within($galleryLocalPath, $downloadBase)) {
                    $sourceDir = preg_replace('/[^A-Za-z0-9._-]/', '_', (string)($g['source'] ?? ''));
                    $sourceIdDir = str_replace('/', '_', (string)($g['source_id'] ?? ''));
                    $candidate = normalize_path($downloadBase . DIRECTORY_SEPARATOR . $sourceDir . DIRECTORY_SEPARATOR . $sourceIdDir);
                    if (is_dir($candidate) && is_path_within($candidate, $downloadBase)) $galleryLocalPath = $candidate;
                }
                // 2. work_dir 存在性 + 读权限校验（serve 接口会再做）
                $workDir = resolve_compress_info_work_dir($info['work_dir'] ?? '');
                $compressRoot = resolve_compress_work_path();
                $workDirServed = (
                    $workDir !== ''
                    && is_path_within($workDir, $compressRoot)
                    && is_dir($workDir)
                    && is_readable($workDir)
                );
                // 3. 取原图像素尺寸（让前端 meta 行能显示 w×h；读不到也不致命，返回 []）
                $pageSizes = [];
                $pages = $info['pages'] ?? [];
                if (is_array($pages) && !empty($pages)) {
                    // 优先用 compression_info.pages[].width/height（Phase 1 CLI 已填）
                    $missing = false;
                    foreach ($pages as $p) {
                        $w = $p['width'] ?? null; $h = $p['height'] ?? null;
                        if ($w === null || $h === null) { $missing = true; break; }
                    }
                    if (!$missing) {
                        foreach ($pages as $idx => $p) {
                            $pageIdx = isset($p['page_index']) ? (int)$p['page_index'] : $idx;
                            $pageSizes[] = [
                                'page_idx' => $pageIdx,
                                'name' => (string)($p['name'] ?? ''),
                                'w' => (int)$p['width'],
                                'h' => (int)$p['height']
                            ];
                        }
                    } else {
                        // 兜底：逐个找原图本地文件读 getimagesize
                        $localPath = $galleryLocalPath;
                        if ($localPath !== '' && is_dir($localPath) && is_path_within($localPath, $downloadBase)) {
                            foreach ($pages as $idx => $p) {
                                $pageIdx = isset($p['page_index']) ? (int)$p['page_index'] : $idx;
                                $pageNo = $pageIdx + 1;
                                $imgPath = find_gallery_image_path($localPath, $pageNo);
                                if ($imgPath && is_file($imgPath)) {
                                    $rp = realpath($imgPath);
                                    if ($rp !== false && is_path_within($rp, $downloadBase)) {
                                        $wh = @getimagesize($rp);
                                        if (is_array($wh) && count($wh) >= 2) {
                                            $pageSizes[] = [
                                                'page_idx' => $pageIdx,
                                                'name' => (string)($p['name'] ?? basename($imgPath)),
                                                'w' => (int)$wh[0],
                                                'h' => (int)$wh[1]
                                            ];
                                            continue;
                                        }
                                    }
                                }
                                $pageSizes[] = [
                                    'page_idx' => $pageIdx,
                                    'name' => (string)($p['name'] ?? ''),
                                    'w' => null,
                                    'h' => null
                                ];
                            }
                        }
                    }
                }
                $galleries_out = [
                    'id' => (int)$g['id'],
                    'source' => (string)($g['source'] ?? ''),
                    'source_id' => (string)($g['source_id'] ?? ''),
                    'title' => (string)($g['title'] ?? ''),
                    'title_jp' => (string)($g['title_jp'] ?? ''),
                    'artist' => (string)($g['artist'] ?? ''),
                    'language' => (string)($g['language'] ?? ''),
                    'category' => (string)($g['category'] ?? ''),
                    'total_pages' => (int)($g['total_pages'] ?? 0),
                    'uploaded_at' => (string)($g['uploaded_at'] ?? ''),
                    'file_size' => (int)($g['file_size'] ?? 0),
                    'local_path' => (string)$galleryLocalPath,
                    'compression_status' => (string)($g['compression_status'] ?? ''),
                ];
                json_exit([
                    'ok' => true,
                    'gallery' => $galleries_out,
                    'info' => $info,
                    'page_sizes' => $pageSizes,
                    'work_dir_served' => $workDirServed,
                ], true);
            } catch (Throwable $e) {
                json_exit(['ok' => false, 'error' => '加载压缩审核信息异常: ' . $e->getMessage()], false);
            }
            break;

        case 'serve_compress_work_image':
            // 注意：安全模型与 serve_image 相同，但是沙箱根是 compress_work 目录，不再是 downloads
            $gallery_id = $_GET['gallery_id'] ?? '';
            $file_req = $_GET['file'] ?? '';
            if ($gallery_id === '' || $file_req === '') error_exit('gallery_id and file required');
            $gallery_id = (int)$gallery_id;
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                $stmt = $pdo->prepare("SELECT compression_info FROM galleries WHERE id=?");
                $stmt->execute([$gallery_id]);
                $row = $stmt->fetchColumn();
                if ($row === false || $row === null || $row === '') error_exit('未找到该 gallery 或尚未生成压缩候选');
                $info = @json_decode((string)$row, true);
                if (!is_array($info) || !isset($info['work_dir'])) error_exit('压缩信息不完整（缺 work_dir）');
                $workDirRaw = (string)$info['work_dir'];
                $workDir = resolve_compress_info_work_dir($workDirRaw);
                if ($workDir === '' || !is_dir($workDir)) error_exit('work_dir 不存在: ' . basename($workDirRaw));
                // 沙箱根与 Phase 1 CLI 的默认 work root 保持一致。
                $compressRoot = resolve_compress_work_path();
                if (!is_dir($compressRoot)) error_exit('compress_work 根目录不存在');
                if (!is_path_within($workDir, $compressRoot)) error_exit('Path outside compress_work directory');
                // 必须原样就是 basename；不能悄悄把 ../../001.avif 降级为 001.avif。
                $fileName = basename($file_req);
                if ($fileName === '' || $fileName !== $file_req) error_exit('Invalid file name');
                // 新候选为 AVIF；保留 WebP 以便查看尚未处理的旧审核记录。
                $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
                $allowedExts = ['avif', 'webp'];
                if (!in_array($ext, $allowedExts, true)) error_exit('Invalid image extension');
                $target = $workDir . DIRECTORY_SEPARATOR . $fileName;
                $rp = realpath($target);
                if ($rp === false || !is_file($rp)) error_exit('候选文件不存在');
                if (!is_path_within($rp, $workDir)) error_exit('Path outside work directory');
                // MIME + 输出
                $mime = ['avif' => 'image/avif', 'webp' => 'image/webp'];
                header('Content-Type: ' . $mime[$ext]);
                header('Cache-Control: private, max-age=3600');
                header('Content-Length: ' . (int)@filesize($rp));
                readfile($rp);
                exit;
            } catch (Throwable $e) {
                error_exit($e->getMessage());
            }
            break;

        case 'approve_compress_whole':
            $gallery_id = $_POST['gallery_id'] ?? '';
            if ($gallery_id === '') json_exit(['ok' => false, 'error' => 'gallery_id required'], false);
            $gallery_id = (int)$gallery_id;
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                ensure_compression_columns_pdo($pdo);
                $result = apply_compression_candidates_pdo($pdo, $gallery_id);
                if (empty($_POST['defer_cleanup'])) {
                    $result['artifact_cleanup'] = compression_cleanup_artifacts_pdo($pdo);
                }
                json_exit(array_merge(['ok' => true], $result), true);
            } catch (Throwable $e) {
                json_exit(['ok' => false, 'error' => '批准并应用异常: ' . $e->getMessage()], false);
            }
            break;

        case 'cleanup_compression_artifacts':
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                ensure_compression_columns_pdo($pdo);
                $cleanup = compression_cleanup_artifacts_pdo($pdo);
                json_exit(array_merge(['ok' => true], $cleanup), true);
            } catch (Throwable $e) {
                json_exit(['ok' => false, 'error' => '清理压缩工作文件异常: ' . $e->getMessage()], false);
            }
            break;

        case 'compress_thumbs_sample':
            $limit = max(1, min(20, (int)($_POST['limit'] ?? $_GET['limit'] ?? 5)));
            $timeout = max(120, $limit * 15);
            $result = run_python_locked(
                ['compress-thumbs', '--limit', (string)$limit],
                $timeout
            );
            foreach (['crawl.lock', 'crawl-worker.lock', 'download.lock'] as $lock_name) {
                compression_cleanup_idle_lock_file($root . '/data/' . $lock_name);
            }
            if (empty($result['ok'])) {
                json_exit([
                    'error' => '封面 AVIF 试跑失败',
                    'stdout' => $result['stdout'] ?? '',
                    'stderr' => $result['stderr'] ?? '',
                    'exit_code' => $result['exit_code'] ?? -1,
                ], false);
            }
            $summary = null;
            $lines = preg_split('/\r?\n/', trim((string)($result['stdout'] ?? ''))) ?: [];
            for ($i = count($lines) - 1; $i >= 0; $i--) {
                $decoded = @json_decode($lines[$i], true);
                if (is_array($decoded)) {
                    $summary = $decoded;
                    break;
                }
            }
            if (!is_array($summary)) {
                json_exit(['error' => '封面压缩结果格式错误', 'stdout' => $result['stdout'] ?? ''], false);
            }
            json_exit(['summary' => $summary]);
            break;

        case 'rerun_compress_default':
            $gallery_id = $_POST['gallery_id'] ?? '';
            if ($gallery_id === '') json_exit(['ok' => false, 'error' => 'gallery_id required'], false);
            $gallery_id = (int)$gallery_id;
            $db_path = $root . '/data/ehlib.db';
            if (!is_file($db_path)) error_exit('Database not found');
            try {
                $pdo = _pdo($db_path);
                $batchState = get_compression_batch_state();
                if (is_array($batchState) && !empty($batchState['running'])) {
                    json_exit(['ok' => false, 'error' => '批量压缩正在运行，不能同时启动重做任务'], false);
                }
                $stmt = $pdo->prepare("SELECT compression_status FROM galleries WHERE id=?");
                $stmt->execute([$gallery_id]);
                $currentStatus = $stmt->fetchColumn();
                if ($currentStatus === false) {
                    json_exit(['ok' => false, 'error' => '找不到画廊 id=' . $gallery_id], false);
                }
                if (!in_array((string)$currentStatus, ['user_review_required', 'failed'], true)) {
                    json_exit(['ok' => false, 'error' => '当前状态不允许重做: ' . (string)$currentStatus], false);
                }
                // 标记 queued（CLI force 可抢锁）；compression_info 保留到新结果覆盖。
                $pdo->prepare("UPDATE galleries SET compression_status='queued', updated_at=? WHERE id=?")
                    ->execute([gmdate('c'), $gallery_id]);
                $progressDir = $root . '/data/progress';
                if (!is_dir($progressDir)) @mkdir($progressDir, 0755, true);
                $progressFile = $progressDir . '/compress_' . $gallery_id . '.json';
                file_put_contents($progressFile, json_encode([
                    'gallery_id' => $gallery_id,
                    'status' => 'queued',
                    'message' => '重做任务已排队',
                    'current' => 0,
                    'total' => 0,
                    'updated_at' => gmdate('c'),
                ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
                // 后台启动 CLI： python -m ehlib.cmd_compress --gallery-id <id> --force
                // 和 verify/start_verify 一样走 run_python_background（避免 HTTP 同步等待）
                $args = [
                    '--gallery-id', (string)$gallery_id,
                    '--work-root', resolve_compress_work_path(),
                    '--progress-file', $progressFile,
                    '--force'
                ];
                $pid_file = $root . '/data/run_compress_' . $gallery_id . '.pid';
                $pid = run_python_module_background('ehlib.cmd_compress', $args, $pid_file);
                json_exit([
                    'pid' => $pid,
                    'message' => '重做已启动，完成后自动刷新卡片',
                ], true);
            } catch (Throwable $e) {
                json_exit(['ok' => false, 'error' => '启动重跑异常: ' . $e->getMessage()], false);
            }
            break;

        default:
            error_exit('Unknown action: ' . $action);
    }
} catch (Throwable $e) {
    error_exit($e->getMessage());
}
