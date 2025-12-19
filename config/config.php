<?php
// inventory/config/config.php

// Ensure session is started only once
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// ---- DB CONFIG (adjust to your own values) ----
$DB_HOST    = getenv('DB_HOST') ?: '127.0.0.1';
$DB_NAME    = getenv('DB_NAME') ?: 'inventory';
$DB_USER    = getenv('DB_USER') ?: 'benny_ls';
$DB_PASS    = getenv('DB_PASS') ?: 'Ben@ls123';
$DB_CHARSET = 'utf8mb4';

// ---- CSRF TOKEN ----
// Simple session-based CSRF token used by forms.
// Normalize to a single token value but support both 'csrf' and 'csrf_token'.
if (!empty($_SESSION['csrf_token']) && empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = $_SESSION['csrf_token'];
}
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$CSRF = $_SESSION['csrf'];
// Keep both names in sync in case some modules use csrf_token
$_SESSION['csrf_token'] = $_SESSION['csrf'];

/**
 * CSRF validation helper.
 * Checks POST requests for a valid CSRF token in $_POST['csrf'] or $_POST['csrf_token'].
 */
if (!function_exists('check_csrf')) {
    function check_csrf(): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            return;
        }
        $token = $_POST['csrf'] ?? ($_POST['csrf_token'] ?? '');
        $sessionToken = $_SESSION['csrf'] ?? ($_SESSION['csrf_token'] ?? '');
        if (empty($token) || empty($sessionToken) || !hash_equals($sessionToken, $token)) {
            http_response_code(400);
            die('Invalid CSRF token');
        }
    }
}


// ------------------
// Basic helper functions
// ------------------

/**
 * Get a value from $_GET with default.
 */
function g(string $key, $default = null) {
    return $_GET[$key] ?? $default;
}

/**
 * Get a value from $_POST with default.
 */
function p(string $key, $default = null) {
    return $_POST[$key] ?? $default;
}


/**
 * Normalize various checkbox / truthy form values into 0 or 1.
 */
if (!function_exists('bool01')) {
    function bool01($value): int
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_numeric($value)) {
            return ((int)$value) ? 1 : 0;
        }
        if (is_string($value)) {
            $v = strtolower(trim($value));
            return in_array($v, ['1', 'true', 'on', 'yes', 'y'], true) ? 1 : 0;
        }
        return 0;
    }
}

/**
 * Normalize supplier status to one of the canonical values.
 * Allowed: active, inactive, pending, suspended.
 * Defaults to 'inactive' if unknown.
 */
if (!function_exists('norm_status')) {
    function norm_status(string $status): string
    {
        $v = strtolower(trim($status));
        $allowed = ['active', 'inactive', 'pending', 'suspended'];
        if (in_array($v, $allowed, true)) {
            return $v;
        }
        return 'inactive';
    }
}


/**
 * Simple redirect helper.
 */
/**
 * Simple redirect helper (safe even if headers already sent).
 */
function redirect(string $url): void {
    // If headers are not sent yet, use normal HTTP redirect
    if (!headers_sent()) {
        header("Location: " . $url);
        exit;
    }

    // Fallback: client-side redirect if output already started
    $escaped = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
    echo '<script>window.location.href = ' . json_encode($url) . ';</script>';
    echo '<noscript><meta http-equiv="refresh" content="0;url=' . $escaped . '"></noscript>';
    exit;
}


// ------------------
// Auth helper functions
// ------------------

/**
 * Return the currently logged-in user array from session, or null.
 */
function current_user(): ?array {
    return $_SESSION['user'] ?? null;
}

/**
 * Whether any user is logged in.
 */
function is_logged_in(): bool {
    return isset($_SESSION['user_id']);
}

/**
 * Convert allowed_sections string ("dashboard,inventory") to array once.
 */
function get_allowed_sections_for_user(?array $user = null): array {
    if ($user === null) {
        $user = current_user();
    }
    if (!$user) {
        return [];
    }

    if (!isset($user['allowed_sections'])) {
        // If not present, treat as full access (you can change this behaviour)
        return ['dashboard', 'procurement', 'inventory', 'production', 'sales', 'logistics', 'accounting', 'admin'];
    }

    if (is_array($user['allowed_sections'])) {
        $list = $user['allowed_sections'];
    } else {
        $list = array_filter(array_map('trim', explode(',', $user['allowed_sections'])));
    }

    // Always include dashboard so users have a landing page.
    if (!in_array('dashboard', $list, true)) {
        $list[] = 'dashboard';
    }

    return $list;
}

/**
 * Check if current user can access a given section (department).
 */
function user_can_access_section(string $section): bool {
    $user = current_user();
    if (!$user) {
        return false;
    }

    $allowed = get_allowed_sections_for_user($user);
    return in_array($section, $allowed, true);
}

/**
 * Check if current user can access a specific section/subroute.
 * Supports allowed_sections values like:
 *   "procurement"                       -> full module
 *   "procurement:suppliers"             -> specific sub
 *   "procurement:suppliers,procurement:items,sales:handling" -> multiple subs
 *   "sales:*"                           -> all subs under sales
 */
function user_can_access_route(string $section, string $sub = ''): bool {
    $user = current_user();
    if (!$user) {
        return false;
    }

    // Normalize allowed sections using the same helper that appends dashboard.
    $tokens = get_allowed_sections_for_user($user);

    // Normalize to lowercase for comparison.
    $section = strtolower($section);
    $sub = strtolower($sub);

    foreach ($tokens as $token) {
        $t = strtolower(trim((string)$token));
        if ($t === '' || $t === '*') {
            return true;
        }

        if (strpos($t, ':') !== false) {
            [$secTok, $subTok] = explode(':', $t, 2);
            $secTok = trim($secTok);
            $subTok = trim($subTok);

            if ($secTok !== $section) {
                continue;
            }
            if ($subTok === '*' || $subTok === '' || $subTok === $sub) {
                return true;
            }
            continue;
        }

        // Token without colon: matches entire section.
        if ($t === $section) {
            return true;
        }
    }

    return false;
}

/**
 * Check if current user can access any subroute under a section.
 */
function user_can_access_any(string $section): bool {
    $user = current_user();
    if (!$user) return false;

    if (!isset($user['allowed_sections'])) {
        return true; // full access default
    }

    $raw = get_allowed_sections_for_user($user);
    $section = strtolower($section);

    foreach ($raw as $token) {
        $t = strtolower(trim((string)$token));
        if ($t === '' || $t === 'dashboard') continue;
        if ($t === '*' || $t === $section) return true;
        if (strpos($t, ':') !== false) {
            [$secTok, ] = explode(':', $t, 2);
            if (trim($secTok) === $section) return true;
        }
    }
    return false;
}

/**
 * Return the first allowed sub within a section, or '' if none/whole-section allowed.
 */
function user_first_sub_for_section(string $section): string {
    $user = current_user();
    if (!$user) return '';
    $raw = get_allowed_sections_for_user($user);
    $section = strtolower($section);
    foreach ($raw as $token) {
        $t = strtolower(trim((string)$token));
        if ($t === '' || $t === 'dashboard' || $t === '*') continue;
        if ($t === $section) return ''; // whole section allowed
        if (strpos($t, ':') !== false) {
            [$secTok, $subTok] = explode(':', $t, 2);
            if (trim($secTok) === $section) return trim($subTok);
        }
    }
    return '';
}

/**
 * Get the first allowed route (section, sub) for the current user.
 */
function user_first_allowed_route(): array {
    $user = current_user();
    if (!$user) return ['dashboard', ''];

    $raw = get_allowed_sections_for_user($user);
    if (empty($raw)) return ['dashboard', ''];

    foreach ($raw as $token) {
        $t = strtolower(trim((string)$token));
        if ($t === '') continue;
        if ($t === 'dashboard') return ['dashboard', ''];
        if (strpos($t, ':') !== false) {
            [$sec, $sub] = explode(':', $t, 2);
            $sec = trim($sec);
            $sub = trim($sub);
            return [$sec ?: 'dashboard', $sub ?: ''];
        }
        return [$t, ''];
    }
    return ['dashboard', ''];
}

// ------------------
// DB CONNECTION
// ------------------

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
