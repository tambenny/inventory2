<?php
// inventory/index.php

require __DIR__ . '/config/config.php';
$section = g('section', 'dashboard');
$sub     = g('sub', '');
$SELF    = basename($_SERVER['PHP_SELF']);

// --- EARLY HANDLING for Suppliers & Items (no HTML yet) ---
if ($section === 'procurement') {

    // Suppliers: live JSON + any POST
    if ($sub === 'suppliers') {
        $action = g('action', 'list');

        if ($action === 'live' || $_SERVER['REQUEST_METHOD'] === 'POST') {
            require __DIR__ . '/modules/procurement/suppliers.php';
            exit;
        }
    }

    // Items: live JSON + any POST
    if ($sub === 'items') {
        $action = g('action', 'list');

        if ($action === 'live' || $_SERVER['REQUEST_METHOD'] === 'POST') {
            require __DIR__ . '/modules/procurement/items.php';
            exit;
        }
    }
}

// Now it's safe to send HTML
require __DIR__ . '/layout/header.php';
require __DIR__ . '/layout/navbar.php';


?>

<main class="flex-1">
<?php
// Simple router for content area
switch ($section) {
    case 'procurement':
        switch ($sub) {
            case 'items':
                require __DIR__ . '/modules/procurement/items.php';
                break;

            case 'suppliers':
                // Normal GET page load for Suppliers UI
                require __DIR__ . '/modules/procurement/suppliers.php';
                break;

            case 'po':
            case 'receiving':
            case 'reports':
                ?>
                <section class="max-w-7xl mx-auto px-4 md:px-6 py-6">
                  <div class="card p-6">
                    <h1 class="text-xl font-semibold mb-2">
                      Procurement — <?= htmlspecialchars(ucfirst($sub), ENT_QUOTES, 'UTF-8') ?>
                    </h1>
                    <p class="text-slate-600 text-sm">
                      This area is reserved for the <strong><?= htmlspecialchars($sub, ENT_QUOTES, 'UTF-8') ?></strong> module.
                      You can implement it later.
                    </p>
                  </div>
                </section>
                <?php
                break;

            default:
                ?>
                <section class="max-w-7xl mx-auto px-4 md:px-6 py-6">
                  <div class="card p-6">
                    <h1 class="text-xl font-semibold mb-2">Procurement Dashboard</h1>
                    <p class="text-slate-600 text-sm">
                      Choose a sub-module above: Items, Suppliers, Purchase Orders, Receiving, or Reports.
                    </p>
                  </div>
                </section>
                <?php
        }
        break;

    case 'inventory':
        ?>
        <section class="max-w-7xl mx-auto px-4 md:px-6 py-6">
          <div class="card p-6">
            <h1 class="text-xl font-semibold mb-2">Inventory Dashboard</h1>
            <p class="text-slate-600 text-sm">
              Inventory overview / stock levels can go here later.
            </p>
          </div>
        </section>
        <?php
        break;

    case 'production':
    case 'logistics':
    case 'accounting':
        ?>
        <section class="max-w-7xl mx-auto px-4 md:px-6 py-6">
          <div class="card p-6">
            <h1 class="text-xl font-semibold mb-2">
              <?= htmlspecialchars(ucfirst($section), ENT_QUOTES, 'UTF-8') ?> Dashboard
            </h1>
            <p class="text-slate-600 text-sm">
              This is a placeholder for the <?= htmlspecialchars($section, ENT_QUOTES, 'UTF-8') ?> section.
            </p>
          </div>
        </section>
        <?php
        break;

    case 'dashboard':
    default:
        ?>
        <section class="max-w-7xl mx-auto px-4 md:px-6 py-6">
          <div class="card p-6">
            <h1 class="text-xl font-semibold mb-2">Lafayette Inventory — Overview</h1>
            <p class="text-slate-600 text-sm mb-4">
              This is the main dashboard. Use the navigation at the top to switch departments,
              and the sub-nav to switch Procurement functions.
            </p>
            <div class="grid gap-4 md:grid-cols-3 text-sm text-slate-600">
              <div class="card p-4">
                <div class="text-xs uppercase tracking-wide text-slate-400 mb-1">Procurement</div>
                <div class="font-semibold mb-1">Suppliers & Items</div>
                <p>Manage suppliers, items, and purchase orders.</p>
              </div>
              <div class="card p-4">
                <div class="text-xs uppercase tracking-wide text-slate-400 mb-1">Inventory</div>
                <div class="font-semibold mb-1">Stock & Movements</div>
                <p>Track on-hand quantity, lots, and expiry.</p>
              </div>
              <div class="card p-4">
                <div class="text-xs uppercase tracking-wide text-slate-400 mb-1">Production</div>
                <div class="font-semibold mb-1">Production Batches</div>
                <p>Plan and record production runs and yields.</p>
              </div>
            </div>
          </div>
        </section>
        <?php
        break;
}
?>
</main>

<?php
require __DIR__ . '/layout/footer.php';
