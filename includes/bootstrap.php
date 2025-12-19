<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// CSRF token (copied from your file)
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$CSRF = $_SESSION['csrf'];

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/auth.php';

function check_csrf() {
    global $CSRF;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $token = $_POST['csrf'] ?? '';
        if (!hash_equals($CSRF, $token)) {
            http_response_code(400);
            die('Invalid CSRF token');
        }
    }
}
