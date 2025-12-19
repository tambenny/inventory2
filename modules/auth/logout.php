<?php
// modules/auth/logout.php
$_SESSION = [];
session_destroy();
redirect('index.php?section=auth'); // back to login
exit;
