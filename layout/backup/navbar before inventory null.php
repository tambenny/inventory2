<?php
// inventory/layout/navbar.php

// Routing state (comes from index.php)
$section = $section ?? 'dashboard';   // top nav: dashboard, inventory, procurement, etc.
$sub     = $sub ?? '';                // sub nav under each section

function nav_active($current, $target, $baseClass = 'dept-btn') {
    return $current === $target ? "$baseClass dept-btn-active" : $baseClass;
}
function subnav_active($current, $target) {
    $cls = 'sub-nav-btn';
    return $current === $target ? "$cls sub-nav-btn-active" : $cls;
}
// Put-Away badge count: number of PO receipt transactions without a location
$putawayCount = 0;
if (isset($pdo) && $pdo instanceof PDO) {
    try {
        // Reuse your existing helper if available
        if (function_exists('rcv_get_po_receipt_trx_code')) {
            $trxCode = rcv_get_po_receipt_trx_code($pdo);
        } else {
            $trxCode = 'PO_RECEIPT'; // fallback if helper not loaded here
        }

        $sql = "SELECT COUNT(*) AS cnt
                FROM inventory_transactions
                WHERE source_document_type = 'PO'
                  AND transaction_type     = :trx_code
                  AND (location_id IS NULL OR location_id = 0)";
        $st  = $pdo->prepare($sql);
        $st->execute([':trx_code' => $trxCode]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $putawayCount = (int)($row['cnt'] ?? 0);
    } catch (Exception $e) {
        $putawayCount = 0; // fail silent for navbar
    }
}

?>
<header class="sticky top-0 z-50 glass border-b border-slate-200">
  <div class="max-w-7xl mx-auto px-4 md:px-6">
    <div class="h-16 flex items-center justify-between gap-2">
      <div class="flex items-center gap-3">
        <button class="btn btn-sm md:hidden" id="menuToggle" aria-label="Toggle Menu">
          <i data-lucide="menu"></i>
        </button>
        <div class="h-9 w-9 rounded-xl gradient-bar"></div>
        <div>
          <div class="text-lg font-bold">Lafayette Sweets</div>
          <div class="text-xs text-slate-500 -mt-0.5">
            Inventory System
          </div>
        </div>
      </div>

      <!-- Desktop top nav -->
      <nav class="hidden md:flex items-center gap-1">
        <a href="?section=dashboard"
           class="<?= nav_active($section, 'dashboard') ?>">
          <i data-lucide="layout-dashboard"></i>
          <span>Overview</span>
        </a>

        <?php if (is_logged_in() && user_can_access_section('inventory')): ?>
          <a href="?section=inventory"
            class="<?= nav_active($section, 'inventory', 'w-full btn-ghost') ?>">
            <i data-lucide="boxes"></i><span>Inventory</span>
          </a>
        <?php endif; ?>

        <?php if (is_logged_in() && user_can_access_section('procurement')): ?>
          <a href="?section=procurement&sub=suppliers"
            class="<?= nav_active($section, 'procurement', 'w-full btn-ghost') ?>">
            <i data-lucide="hand-coins"></i><span>Procurement</span>
          </a>
        <?php endif; ?>

        <?php if (is_logged_in() && user_can_access_section('production')): ?>
          <a href="?section=production"
            class="<?= nav_active($section, 'production', 'w-full btn-ghost') ?>">
            <i data-lucide="factory"></i><span>Production</span>
          </a>
        <?php endif; ?>

        <?php if (is_logged_in() && user_can_access_section('sales')): ?>
          <a href="?section=sales"
            class="<?= nav_active($section, 'sales', 'w-full btn-ghost') ?>">
            <i data-lucide="chart-no-axes-combined"></i><span>Sales</span>
          </a>
        <?php endif; ?>

        <?php if (is_logged_in() && user_can_access_section('logistics')): ?>
          <a href="?section=logistics"
            class="<?= nav_active($section, 'logistics', 'w-full btn-ghost') ?>">
            <i data-lucide="truck"></i><span>Logistics</span>
          </a>
        <?php endif; ?>

        <?php if (is_logged_in() && user_can_access_section('accounting')): ?>
          <a href="?section=accounting"
            class="<?= nav_active($section, 'accounting', 'w-full btn-ghost') ?>">
            <i data-lucide="banknote"></i><span>Accounting</span>
          </a>
        <?php endif; ?>

        <?php if (is_logged_in() && user_can_access_section('admin')): ?>
          <a href="?section=admin"
            class="<?= nav_active($section, 'admin', 'w-full btn-ghost') ?>">
            <i data-lucide="shield-check"></i><span>Admin</span>
          </a>
        <?php endif; ?>
              </nav>
                  <?php $user = current_user(); ?>
                  <div class="flex items-center gap-3">
                    <?php if ($user): ?>
                      <span class="text-sm text-slate-600">
                        <?= htmlspecialchars($user['full_name'] ?? $user['username']) ?>
                      </span>
                      <a href="?section=auth&sub=logout"
                        class="text-sm px-3 py-1 border rounded-lg hover:bg-slate-100">
                        Logout
                      </a>
                    <?php else: ?>
                      <a href="?section=auth"
                        class="text-sm px-3 py-1 border rounded-lg hover:bg-slate-100">
                        Login
                      </a>
                    <?php endif; ?>
                  </div>
            </div>
          </div>

  <!-- Mobile drawer -->
  <div id="mobileDrawer" class="hidden border-t border-slate-200 bg-white/95 backdrop-blur md:hidden">
    <div class="max-w-7xl mx-auto px-4 md:px-6 py-3 flex flex-col gap-2">
      <?php if (is_logged_in() && user_can_access_section('dashboard')): ?>
      <a href="?section=dashboard"
         class="<?= nav_active($section, 'dashboard', 'w-full btn-ghost') ?>">
        <i data-lucide="layout-dashboard"></i><span>Overview</span>
      </a>
       <?php endif; ?>
  <?php if (is_logged_in() && user_can_access_section('inventory')): ?>
      <a href="?section=inventory"
         class="<?= nav_active($section, 'inventory', 'w-full btn-ghost') ?>">
        <i data-lucide="boxes"></i><span>Inventory</span>
    s  </a>
     <?php endif; ?>
  <?php if (is_logged_in() && user_can_access_section('procurement')): ?>
      <a href="?section=procurement&sub=suppliers"
         class="<?= nav_active($section, 'procurement', 'w-full btn-ghost') ?>">
        <i data-lucide="shopping-cart"></i><span>Procurement</span>
      </a>
       <?php endif; ?>
  <?php if (is_logged_in() && user_can_access_section('production')): ?>
      <a href="?section=production"
         class="<?= nav_active($section, 'production', 'w-full btn-ghost') ?>">
        <i data-lucide="factory"></i><span>Production</span>
      </a>
       <?php endif; ?>
  <?php if (is_logged_in() && user_can_access_section('sales')): ?>
      <a href="?section=sales"
         class="<?= nav_active($section, 'sales', 'w-full btn-ghost') ?>">
        <i data-lucide="chart-no-axes-combined"></i><span>Sales</span>
      </a>
       <?php endif; ?>
  <?php if (is_logged_in() && user_can_access_section('logistics')): ?>
      <a href="?section=logistics"
         class="<?= nav_active($section, 'logistics', 'w-full btn-ghost') ?>">
        <i data-lucide="truck"></i><span>Logistics</span>
      </a>
       <?php endif; ?>
  <?php if (is_logged_in() && user_can_access_section('accounting')): ?>
      <a href="?section=accounting"
         class="<?= nav_active($section, 'accounting', 'w-full btn-ghost') ?>">
        <i data-lucide="file-text"></i><span>Accounting</span>
      </a>
 <?php endif; ?>
    </div>
  </div>
</header>

<?php
// ===== Sub navigation, depends on $section =====
?>

<?php if ($section === 'procurement'): ?>
  <!-- Sub nav bar (Procurement) -->
  <div class="border-b border-slate-200 bg-white/80 backdrop-blur">
    <div class="max-w-7xl mx-auto px-4 md:px-6 py-3">
      <div class="sub-nav">
        <a href="?section=procurement&sub=suppliers"
           class="<?= subnav_active($sub, 'suppliers') ?>">
          <i data-lucide="building-2"></i> <span>Suppliers</span>
        </a>
        <a href="?section=procurement&sub=items"
           class="<?= subnav_active($sub, 'items') ?>">
          <i data-lucide="package-search"></i> <span>Items</span>
        </a>
        <a href="?section=procurement&sub=purchase_orders"
           class="<?= subnav_active($sub, 'purchase_orders') ?>">
          <i data-lucide="file-text"></i> <span>Purchase Orders</span>
        </a>
        <a href="?section=procurement&sub=receiving"
           class="<?= subnav_active($sub, 'receiving') ?>">
          <i data-lucide="scan-line"></i> <span>Receiving</span>
        </a>
        <a href="?section=procurement&sub=reports"
           class="<?= subnav_active($sub, 'reports') ?>">
          <i data-lucide="chart-bar"></i> <span>Reports</span>
        </a>
      </div>
    </div>
  </div>

<?php elseif ($section === 'inventory'): ?>
  <!-- Sub nav bar (Inventory) -->
  <div class="border-b border-slate-200 bg-white/80 backdrop-blur">
    <div class="max-w-7xl mx-auto px-4 md:px-6 py-3">
      <div class="sub-nav">
        <a href="?section=inventory"
           class="<?= $sub === '' ? 'sub-nav-btn sub-nav-btn-active' : 'sub-nav-btn' ?>">
          <i data-lucide="activity"></i> <span>Stock Overview</span>
        </a>
        <a href="?section=inventory&sub=movements"
           class="<?= subnav_active($sub, 'movements') ?>">
          <i data-lucide="arrow-up-down"></i> <span>Movements</span>
        </a>
                <a href="?section=inventory&sub=putaway"
           class="<?= subnav_active($sub, 'putaway') ?>">
          <i data-lucide="warehouse"></i> <span>Put-Away Queue</span>
        </a>
        <a href="?section=inventory&sub=reports"
           class="<?= subnav_active($sub, 'reports') ?>">
          <i data-lucide="chart-pie"></i> <span>Inventory Reports</span>
        </a>
      </div>
    </div>
  </div>
<?php endif; ?>
