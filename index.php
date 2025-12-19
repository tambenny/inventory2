<?php
// inventory/index.php

require __DIR__ . '/config/config.php';
define('APP_INIT', true);

$section = g('section', 'dashboard'); 
$sub     = g('sub', '');

// Public sections that *don't* require login:
$publicSections = ['auth']; // login page

if (!is_logged_in() && !in_array($section, $publicSections, true)) {
    // Not logged in – force to login
    redirect('index.php?section=auth');
    exit;
}

// If logged in but no permission for this section (except auth)
if (is_logged_in() && $section !== 'auth' && !user_can_access_route($section, $sub)) {
    // If user can access the section but not this sub, silently send them to their first allowed sub.
    if (function_exists('user_can_access_any') && user_can_access_any($section)) {
        $firstSub = function_exists('user_first_sub_for_section') ? user_first_sub_for_section($section) : '';
        $redir = 'index.php?section=' . urlencode($section);
        if ($firstSub !== '') {
            $redir .= '&sub=' . urlencode($firstSub);
        }
        redirect($redir);
        exit;
    }

    $_SESSION['flash'] = [
        'type' => 'error',
        'msg'  => 'You do not have access to this department.'
    ];
    [$redirSection, $redirSub] = user_first_allowed_route();
    $redir = 'index.php?section=' . urlencode($redirSection);
    if ($redirSub !== '') {
        $redir .= '&sub=' . urlencode($redirSub);
    }
    redirect($redir);
    exit;
}

if ($section === 'auth' && $sub === 'logout') {
    require __DIR__ . '/modules/auth/logout.php';
    exit;
}
$SELF = basename($_SERVER['PHP_SELF']);

// -----------------------------------------------------------------------------
// EARLY HANDLING FOR INVENTORY MOVEMENTS AJAX onhand (MUST run before layout)
// -----------------------------------------------------------------------------
if ($section === 'inventory' && $sub === 'movements') {
    $action = g('action', 'list');

    if ($action === 'onhand') {
        require __DIR__ . '/modules/inventory/inventory.php';
        exit; // ensures pure JSON (no HTML)
    }
}

if ($section === 'inventory' && $sub === 'pending_storage') {
    require __DIR__ . '/modules/inventory/pending_storage.php';
    exit;
}

if ($section === 'inventory' && $sub === 'pending_storage_allocate') {
    require __DIR__ . '/modules/inventory/pending_storage_allocate.php';
    exit;
}

// Early handling for Sales invoice exports (IIF)
if ($section === 'sales' && $sub === 'handling' && g('export', '') === 'iif') {
    require __DIR__ . '/modules/sales/export_iif.php';
    exit;
}

// -----------------------------------------------------------------------------
// EARLY HANDLING FOR SUPPLIERS / PO live endpoints
// -----------------------------------------------------------------------------
if ($section === 'procurement' && $sub === 'suppliers') {
    $action = g('action', 'list');

    if ($action === 'live' || $_SERVER['REQUEST_METHOD'] === 'POST') {
        require __DIR__ . '/modules/procurement/suppliers.php';
        exit;
    }
}
if ($section === 'procurement' && $sub === 'purchase_orders') {
    $action = g('action', 'list');

    if ($action === 'live' || $_SERVER['REQUEST_METHOD'] === 'POST') {
        require __DIR__ . '/modules/procurement/purchase_orders.php';
        exit;
    }
}

// -----------------------------------------------------------------------------
// NOW SAFE TO SEND HTML
// -----------------------------------------------------------------------------
require __DIR__ . '/layout/header.php';
require __DIR__ . '/layout/navbar.php';

// -----------------------------------------------------------------------------
// ROUTER
// -----------------------------------------------------------------------------

switch ($section) {

    case 'inventory':
        if ($sub === 'movements') {
            require __DIR__ . '/modules/inventory/inventory.php';
        } else {
            require __DIR__ . '/modules/inventory/relocations.php';
        }
        break;

    case 'procurement':
        if ($sub === 'suppliers') {
            require __DIR__ . '/modules/procurement/suppliers.php';
        } elseif ($sub === 'items') {
            require __DIR__ . '/modules/procurement/items.php';
        } elseif ($sub === 'receiving') {
            require __DIR__ . '/modules/procurement/receiving.php';
        } elseif ($sub === 'purchase_orders') {
            require __DIR__ . '/modules/procurement/purchase_orders.php';
        } else {
            echo "<p>Procurement module</p>";
        }
        break;

    case 'sales':
        if ($sub === 'handling') {
            require __DIR__ . '/modules/sales/handling.php';
        } else {
            echo "<h1>Sales</h1>";
        }
        break;

    case 'auth':
        if ($sub === 'logout') {
            require __DIR__ . '/modules/auth/logout.php';
        } else {
            require __DIR__ . '/modules/auth/login.php';
        }
        break;

    case 'admin':
        if ($sub === 'users' || $sub === '') {
            require __DIR__ . '/modules/admin/users.php';
        } else {
            echo "<h1>Admin</h1>";
        }
        break;
    default:
        echo "<h1>Dashboard</h1>";
        break;
}

require __DIR__ . '/layout/footer.php';
