<?php
// =============================================================
// config.php — 从环境变量加载配置
// =============================================================

// 文件路径（共享 volume）— 先定义，以便读取 settings.json
define('LOG_FILE',          '/var/log/subscribe/access.log');
define('WHITELIST_IPS',     '/etc/nginx/subscribe/whitelist_ips.txt');
define('WHITELIST_CONF',    '/etc/nginx/subscribe/whitelist.conf');
define('BLACKLIST_JSON',    '/etc/nginx/subscribe/blacklist.json');
define('BLACKLIST_CONF',    '/etc/nginx/subscribe/blacklist.conf');
define('CLOUD_GEO_LOG',     '/var/log/subscribe/update_cloud_geo.log');
define('CLOUD_GEO_CONF',    '/etc/nginx/subscribe/cloud_geo.conf');
define('CF_RANGES_FILE',   '/etc/nginx/subscribe/cf_ranges.txt');
define('UA_BLACKLIST_JSON', '/etc/nginx/subscribe/ua_blacklist.json');
define('UA_CUSTOM_CONF',    '/etc/nginx/subscribe/ua_custom.conf');
define('UA_WHITELIST_JSON', '/etc/nginx/subscribe/ua_whitelist.json');
define('UA_WHITELIST_CONF',    '/etc/nginx/subscribe/ua_whitelist.conf');
define('TOKEN_BLACKLIST_JSON', '/etc/nginx/subscribe/token_blacklist.json');
define('TOKEN_BLACKLIST_CONF', '/etc/nginx/subscribe/token_blacklist.conf');
define('SETTINGS_JSON',     '/etc/nginx/subscribe/admin_settings.json');
define('PROTECT_CONF',      '/etc/nginx/subscribe/protect.conf');
define('DEPLOY_INFO_FILE',  '/var/log/subscribe/DEPLOY_INFO.txt');

// 读取持久化设置（覆盖环境变量）
$_sg = [];
if (file_exists(SETTINGS_JSON)) {
    $_d = json_decode(file_get_contents(SETTINGS_JSON), true);
    if (is_array($_d)) $_sg = $_d;
}

define('ADMIN_USER',        $_sg['admin_user']      ?? (getenv('ADMIN_USER')        ?: 'admin'));
define('ADMIN_PASS',        $_sg['admin_pass']      ?? (getenv('ADMIN_PASS')        ?: ''));
define('ADMIN_PASS_HASH',   $_sg['admin_pass_hash'] ?? '');
define('NGINX_RELOAD_SIGNAL',     '/etc/nginx/subscribe/.reload');
define('WHITELIST_RELOAD_SIGNAL', '/etc/nginx/subscribe/.reload_whitelist');
define('GATEWAY_PORT',      (int)(getenv('GATEWAY_PORT') ?: 443));
define('GATEWAY_PUBLIC_URL', rtrim((string)(getenv('GATEWAY_PUBLIC_URL') ?: ''), '/'));
define('SESSION_LIFETIME',  (int)(getenv('SESSION_LIFETIME') ?: 28800)); // 8小时
// 后台访问路径前缀，留空则不校验（例如 ef9d1566 → 必须访问 /ef9d1566 才能进入后台）
define('ADMIN_SECRET_PATH', trim(trim(getenv('ADMIN_SECRET_PATH') ?: ''), '/'));

// 界面显示设置
define('SITE_TITLE', $_sg['site_title'] ?? 'SubSieve');
define('PAGE_TITLE', $_sg['page_title'] ?? 'SubSieve Admin');

// ── 辅助函数 ──────────────────────────────────────────────────

function json_out(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function json_err(string $msg, int $code = 400): void {
    json_out(['ok' => false, 'error' => $msg], $code);
}

/**
 * Current subscribe path prefix (no trailing slash), from settings or protect.conf.
 * Xboard puts the user token in the path: {prefix}/{token}
 */
function subscribe_path_prefix(): string {
    static $path = null;
    if ($path !== null) {
        return $path;
    }
    $path = '';
    if (file_exists(SETTINGS_JSON)) {
        $s = json_decode((string)file_get_contents(SETTINGS_JSON), true);
        if (is_array($s) && !empty($s['subscribe_path'])) {
            $path = rtrim((string)$s['subscribe_path'], '/');
        }
    }
    if ($path === '' && file_exists(PROTECT_CONF)) {
        $pc = (string)file_get_contents(PROTECT_CONF);
        if (preg_match('/^location\s+\^~\s+(\S+)/m', $pc, $m)) {
            $path = rtrim($m[1], '/');
        }
    }
    return $path;
}

/**
 * Extract a subscribe token from an nginx request line.
 * Supports ?token= / &token= and Xboard path style {subscribe_path}/{token}.
 */
function extract_request_token(string $request): string {
    if (preg_match('/[?&]token=([^&\s"]+)/i', $request, $tm)) {
        return rawurldecode($tm[1]);
    }
    $uri = $request;
    if (preg_match('#^(?:GET|POST|HEAD|PUT|DELETE|OPTIONS)\s+(\S+)#i', $request, $m)) {
        $uri = $m[1];
    }
    $qpos = strpos($uri, '?');
    $path = $qpos === false ? $uri : substr($uri, 0, $qpos);
    $prefix = subscribe_path_prefix();
    if ($prefix !== '' && str_starts_with($path, $prefix . '/')) {
        $rest = substr($path, strlen($prefix) + 1);
        $tok = explode('&', explode('/', $rest, 2)[0], 2)[0];
        return rawurldecode($tok);
    }
    return '';
}

/**
 * 触发 gateway nginx reload
 * 向共享 volume 写入信号文件，gateway 的 watcher 检测后执行 nginx -s reload
 * 无需挂载 Docker socket，避免宿主机 root 权限暴露
 */
function nginx_reload(): bool {
    return file_put_contents(NGINX_RELOAD_SIGNAL, '1', LOCK_EX) !== false;
}

function whitelist_reload(): bool {
    return file_put_contents(WHITELIST_RELOAD_SIGNAL, '1', LOCK_EX) !== false;
}

// ── 写入 nginx 配置前的安全过滤 ────────────────────────────────
// 后台多处会把用户输入（路径、上游地址、UA、备注等）写入 nginx 配置文件，
// 若不过滤，换行 / 结构字符（{ } ; "）可篡改反代规则或注入指令。

/**
 * 校验将作为「结构性 token」直接拼入 nginx 配置的值（如订阅路径、上游地址、Host）。
 * 这些值未加引号写入配置，含换行或 nginx 结构字符（{ } ;）即可越权注入，故直接拒绝。
 * 校验不通过会输出 JSON 错误并终止请求。
 */
function safe_conf_value(string $s): string {
    $s = trim($s);
    if ($s === '' || preg_match('/[\x00-\x20\x7f;{}\r\n$"\'#\\\\]/', $s)) {
        json_err('包含非法字符（不允许空白、换行或 ; { } $ " \' # \\ 等字符）');
    }
    return $s;
}

/**
 * 清洗将写入 nginx 配置 / 数据文件的「备注」文本，使其只能作为单行普通注释存在：
 * 移除换行（避免越行注入指令）及 # ; { } 等结构 / 注释字符，多个连续字符压缩为单空格。
 */
function safe_comment(string $s): string {
    return trim(preg_replace('/[\r\n#;{}]+/', ' ', $s));
}

/**
 * 将用户输入的 UA 关键词转为 nginx map 的「字面量」匹配模式（配合 ~* 前缀）。
 * 1) preg_quote 中和全部正则元字符，避免 . * 等生效或被构造成 ReDoS；
 * 2) 再转义 nginx 双引号字符串层的 \ 与 "，避免提前闭合字符串注入配置。
 * 调用方需保证传入的 UA 不含换行（写入前已剔除）。
 */
function nginx_ua_pattern(string $ua): string {
    $p = preg_quote($ua, '~');
    return str_replace(['\\', '"'], ['\\\\', '\\"'], $p);
}

function is_valid_subscribe_token(string $token): bool {
    return preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $token) === 1;
}

function write_atomic_file(string $path, string $content, int $mode = 0666): bool {
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
        return false;
    }
    $tmp = $path . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $content, LOCK_EX) === false) {
        @unlink($tmp);
        return false;
    }
    @chmod($tmp, $mode);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function render_token_blacklist_conf(array $entries): string {
    $lines = [
        '# Generated by SubSieve admin — atomic write',
        'map $request_subscribe_token $is_blacklisted_token {',
        '    default 0;',
    ];
    $seen = [];
    foreach ($entries as $e) {
        if (!is_array($e)) continue;
        $tok = trim((string)($e['token'] ?? ''));
        if ($tok === '' || isset($seen[$tok]) || !is_valid_subscribe_token($tok)) {
            continue;
        }
        $seen[$tok] = true;
        $cmt = safe_comment((string)($e['comment'] ?? ''));
        $suffix = $cmt !== '' ? " # $cmt" : '';
        $lines[] = '    "' . $tok . '" 1;' . $suffix;
    }
    $lines[] = '}';
    return implode("\n", $lines) . "\n";
}

function sync_token_blacklist_conf(array $entries): bool {
    return write_atomic_file(TOKEN_BLACKLIST_CONF, render_token_blacklist_conf($entries), 0666);
}

function verify_admin_password(string $input): bool {
    if (ADMIN_PASS_HASH !== '') {
        return password_verify($input, ADMIN_PASS_HASH);
    }
    return ADMIN_PASS !== '' && hash_equals((string)ADMIN_PASS, $input);
}

/**
 * Resolve the real client IP for per-client login rate limiting.
 * Admin container only binds 127.0.0.1:64444 on host; when nginx realip has
 * already rewritten REMOTE_ADDR, REMOTE_ADDR is a public IP. When arriving from
 * local loopback / Docker bridge via cloudflared, trust validated CF-Connecting-IP.
 */
function client_ip(): string {
    $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    $cfIp   = trim((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
    if ($cfIp !== '' && filter_var($cfIp, FILTER_VALIDATE_IP)) {
        if ($remote === '' || !filter_var(
            $remote,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        )) {
            return $cfIp;
        }
    }
    if ($remote !== '' && filter_var($remote, FILTER_VALIDATE_IP)) {
        return $remote;
    }
    return 'local';
}

function is_valid_ip_or_cidr(string $value): bool {
    $value = trim($value);
    if ($value === '' || $value === '0.0.0.0/0' || $value === '::/0') {
        return false;
    }
    $addr = $value;
    $prefix = null;
    if (str_contains($value, '/')) {
        [$addr, $prefixStr] = explode('/', $value, 2);
        if (!preg_match('/^\d{1,3}$/', $prefixStr)) {
            return false;
        }
        $prefix = (int)$prefixStr;
    }
    if (filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return $prefix === null || ($prefix >= 0 && $prefix <= 32);
    }
    if (filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        return $prefix === null || ($prefix >= 0 && $prefix <= 128);
    }
    return false;
}

// ── V2B 数据库接口（预留，后续填充）─────────────────────────
// TODO: 连接 V2B MySQL 查询 token 对应用户信息
// function v2b_get_user_by_token(string $token): ?array { return null; }
