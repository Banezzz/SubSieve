<?php
require_once __DIR__ . '/config.php';

// ── Session cookie 加固（后台经 Cloudflare Tunnel 公开暴露后的纵深防御）──
// HttpOnly   防 JS 读取会话（XSS 窃取）
// SameSite=Lax  防 CSRF
// Secure     仅在 HTTPS 前端(CF)下启用；经 X-Forwarded-Proto 判断，
//            这样 localhost/SSH 的 HTTP 直连仍可用（源站 127.0.0.1 可信）
session_set_cookie_params([
    'lifetime' => SESSION_LIFETIME,
    'path'     => '/',
    'httponly' => true,
    'secure'   => (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
    'samesite' => 'Lax',
]);
session_start();

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$uri = '/' . ltrim($uri, '/');

// ── Secret path 校验 ─────────────────────────────────────────
// 若配置了 ADMIN_SECRET_PATH，所有请求必须以 /SECRET 开头
// 不匹配的请求直接 444 断连，不给任何提示
if (ADMIN_SECRET_PATH !== '') {
    $prefix = '/' . ADMIN_SECRET_PATH;
    if ($uri !== $prefix && !str_starts_with($uri, $prefix . '/')) {
        http_response_code(444);
        exit;
    }
    // 剥离前缀，后续逻辑正常处理 /、/logout、/api/xxx.php
    $uri = substr($uri, strlen($prefix)) ?: '/';
}

// ── API 路由：直接 include 对应的 PHP 文件 ───────────────────
// 修复：secret path 模式下 apiFetch 会带上前缀，nginx 转发到 index.php
// 这里在剥离前缀后，将 /api/xxx.php 请求路由到实际文件
if (str_starts_with($uri, '/api/')) {
    $apiFile = realpath(__DIR__ . $uri);
    $apiDir  = realpath(__DIR__ . '/api');
    if ($apiFile && $apiDir && str_starts_with($apiFile, $apiDir . DIRECTORY_SEPARATOR)) {
        require $apiFile;
    } else {
        http_response_code(404);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Not found']);
    }
    exit;
}

// 退出（仅接受 POST，防止跨站 <img>/<link> 触发 GET 登出）
if ($uri === '/logout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION = [];
    session_destroy();
    $base = ADMIN_SECRET_PATH !== '' ? '/' . ADMIN_SECRET_PATH . '/' : '/';
    header('Location: ' . $base);
    exit;
}

// 处理登录 POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($uri === '/' || $uri === '/index.php')) {
    $user = trim($_POST['username'] ?? '');
    $pass = $_POST['password'] ?? '';
    $base = ADMIN_SECRET_PATH !== '' ? '/' . ADMIN_SECRET_PATH . '/' : '/';

    $rateFile = '/tmp/subsieve_login_' . hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'local'));
    $attempts = [];
    if (is_file($rateFile)) {
        $rawAttempts = json_decode((string)@file_get_contents($rateFile), true);
        if (is_array($rawAttempts)) {
            $cutoff = time() - 300;
            $attempts = array_values(array_filter($rawAttempts, fn($t) => is_int($t) && $t > $cutoff));
        }
    }
    if (count($attempts) >= 8) {
        $_SESSION['login_error'] = '登录失败次数过多，请 5 分钟后再试';
        header('Location: ' . $base);
        exit;
    }

    if ($user === ADMIN_USER && verify_admin_password($pass)) {
        @unlink($rateFile);
        session_regenerate_id(true);
        $_SESSION['auth'] = true;
        $_SESSION['ts']   = time();
        header('Location: ' . $base);
    } else {
        $attempts[] = time();
        @file_put_contents($rateFile, json_encode($attempts), LOCK_EX);
        $_SESSION['login_error'] = '用户名或密码错误';
        header('Location: ' . $base);
    }
    exit;
}

// Session 超时检查
if (isset($_SESSION['auth']) && (time() - ($_SESSION['ts'] ?? 0)) > SESSION_LIFETIME) {
    session_destroy();
    session_start();
}

// 刷新 session 时间戳
if (isset($_SESSION['auth'])) {
    $_SESSION['ts'] = time();
    require __DIR__ . '/views/dashboard.php';
} else {
    require __DIR__ . '/views/login.php';
}
