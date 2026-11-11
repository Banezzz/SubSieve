<?php
// API authentication & CSRF guard — included at the top of every API endpoint.
error_reporting(0);
ini_set('display_errors', '0');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once dirname(__DIR__) . '/config.php';

if (empty($_SESSION['auth']) || (time() - ($_SESSION['ts'] ?? 0)) > SESSION_LIFETIME) {
    $_SESSION = [];
    session_destroy();
    json_out(['ok' => false, 'error' => 'Unauthorized'], 401);
}

// State-changing requests must carry X-Requested-With: XMLHttpRequest (sent by apiFetch)
// so cross-origin form/navigation requests cannot trigger CSRF mutations.
$reqMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($reqMethod !== 'GET' && $reqMethod !== 'HEAD') {
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'XMLHttpRequest') {
        json_out(['ok' => false, 'error' => 'CSRF check failed'], 403);
    }
}

$_SESSION['ts'] = time();
