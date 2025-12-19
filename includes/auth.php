<?php
// includes/auth.php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * TEMP: until you build real login + roles,
 * we just give the current session full access.
 */
if (!isset($_SESSION['user_id'])) {
    $_SESSION['user_id'] = 1; // fake user
}
if (empty($_SESSION['permissions'])) {
    // 'admin.all' bypasses all checks
    $_SESSION['permissions'] = ['admin.all'];
}

function current_user_permissions(): array {
    return $_SESSION['permissions'] ?? [];
}

function user_has_permission(string $perm): bool {
    $perms = current_user_permissions();
    if (in_array('admin.all', $perms, true)) {
        return true;
    }
    return in_array($perm, $perms, true);
}

function require_permission(string $perm): void {
    if (!user_has_permission($perm)) {
        http_response_code(403);
        echo "<div class='p-4 text-red-600'>Access denied: " . htmlspecialchars($perm) . "</div>";
        exit;
    }
}
