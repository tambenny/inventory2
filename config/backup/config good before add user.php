<?php
// inventory/config/config.php

@session_start();

// ---- DB CONFIG (adjust to your own values) ----
$DB_HOST    = getenv('DB_HOST') ?: '127.0.0.1';
$DB_NAME    = getenv('DB_NAME') ?: 'inventory';
$DB_USER    = getenv('DB_USER') ?: 'benny_ls';
$DB_PASS    = getenv('DB_PASS') ?: 'Ben@ls123';
$DB_CHARSET = 'utf8mb4';

// ---- CSRF TOKEN ----
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$CSRF = $_SESSION['csrf'];

// ---- HELPER FUNCTIONS ----
function check_csrf(): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!isset($_POST['csrf']) || $_POST['csrf'] !== ($_SESSION['csrf'] ?? '')) {
            http_response_code(400);
            exit('Invalid CSRF token.');
        }
    }
}

function g(string $key, $default = '') {
    return isset($_GET[$key]) ? trim((string)$_GET[$key]) : $default;
}
function p(string $key, $default = '') {
    return isset($_POST[$key]) ? trim((string)$_POST[$key]) : $default;
}
function redirect(string $url): void {
    header("Location: $url");
    exit;
}
function bool01($v): int {
    $s = strtolower(trim((string)$v));
    return ($s === '1' || $s === 'true' || $s === 'yes' || $s === 'y' || $s === 'on' || $v == 1) ? 1 : 0;
}
function norm_status($v): string {
    $s = strtolower(trim((string)$v));
    if ($s === '1' || $s === 'active' || $s === 'a' || $s === 'true')   return 'active';
    if ($s === '0' || $s === 'inactive' || $s === 'i' || $s === 'false') return 'inactive';
    if ($s === 'pending' || $s === 'suspended') return $s;
    return 'inactive';
}

// ---- DB CONNECTION ----
$dsn = "mysql:host={$DB_HOST};dbname={$DB_NAME};charset={$DB_CHARSET}";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $DB_USER, $DB_PASS, $options);
} catch (Throwable $e) {
    http_response_code(500);
    echo "<h2 style='font-family:system-ui'>DB connection failed.</h2>";
    echo "<pre>" . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . "</pre>";
    exit;
}
