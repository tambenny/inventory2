<?php
function h($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}
function p($key, $default = '') {
    return isset($_POST[$key]) ? trim((string)$_POST[$key]) : $default;
}
function redirect($url) {
    header("Location: $url");
    exit;
}
// your bool01(), norm_status(), etc. from the original file...
