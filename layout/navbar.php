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

// Pending Storage badge count: PO_RECEIPT lines with no location
$pendingStorageCount = 0;
if (isset($pdo) && $pdo instanceof PDO) {
    try {
        $sql = "SELECT COUNT(*) AS cnt
                FROM inventory_transactions
                WHERE location_id IS NULL
                  AND transaction_type = 'PO_RECEIPT'
                  AND quantity > 0";
        $st  = $pdo->query($sql);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $pendingStorageCount = (int)($row['cnt'] ?? 0);
    } catch (Exception $e) {
        $pendingStorageCount = 0; // fail silent for navbar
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
          <div class="text-xs text-slate-500 -mt-0.5">Inventory System</div>
        </div>
      </div>

      <!-- Desktop top nav -->
      <div class="hidden md:flex items-center gap-2">
        <nav class="flex items-center gap-1">
          <a href="?section=dashboard"
             class="<?= nav_active($section, 'dashboard') ?>">
            <i data-lucide="layout-dashboard"></i>
            <span>Overview</span>
          </a>

          <?php if (is_logged_in() && user_can_access_any('inventory')): ?>
            <?php $invSub = function_exists('user_first_sub_for_section') ? user_first_sub_for_section('inventory') : ''; ?>
            <a href="?section=inventory<?= $invSub ? '&sub=' . urlencode($invSub) : '' ?>"
               class="<?= nav_active($section, 'inventory', 'w-full btn-ghost') ?>">
              <i data-lucide="boxes"></i><span>Inventory</span>
            </a>
          <?php endif; ?>

          <?php if (is_logged_in() && user_can_access_any('procurement')): ?>
            <?php $procSub = function_exists('user_first_sub_for_section') ? user_first_sub_for_section('procurement') : ''; ?>
            <a href="?section=procurement<?= $procSub ? '&sub=' . urlencode($procSub) : '' ?>"
               class="<?= nav_active($section, 'procurement', 'w-full btn-ghost') ?>">
              <i data-lucide="hand-coins"></i><span>Procurement</span>
            </a>
          <?php endif; ?>

          <?php if (is_logged_in() && user_can_access_any('production')): ?>
            <?php $prodSub = function_exists('user_first_sub_for_section') ? user_first_sub_for_section('production') : ''; ?>
            <a href="?section=production<?= $prodSub ? '&sub=' . urlencode($prodSub) : '' ?>"
               class="<?= nav_active($section, 'production', 'w-full btn-ghost') ?>">
              <i data-lucide="factory"></i><span>Production</span>
            </a>
          <?php endif; ?>

          <?php if (is_logged_in() && user_can_access_any('sales')): ?>
            <?php $salesSub = function_exists('user_first_sub_for_section') ? user_first_sub_for_section('sales') : ''; ?>
            <a href="?section=sales<?= $salesSub ? '&sub=' . urlencode($salesSub) : '' ?>"
               class="<?= nav_active($section, 'sales', 'w-full btn-ghost') ?>">
              <i data-lucide="chart-no-axes-combined"></i><span>Sales</span>
            </a>
          <?php endif; ?>

          <?php if (is_logged_in() && user_can_access_any('logistics')): ?>
            <?php $logSub = function_exists('user_first_sub_for_section') ? user_first_sub_for_section('logistics') : ''; ?>
            <a href="?section=logistics<?= $logSub ? '&sub=' . urlencode($logSub) : '' ?>"
               class="<?= nav_active($section, 'logistics', 'w-full btn-ghost') ?>">
              <i data-lucide="truck"></i><span>Logistics</span>
            </a>
          <?php endif; ?>

          <?php if (is_logged_in() && user_can_access_any('accounting')): ?>
            <?php $acctSub = function_exists('user_first_sub_for_section') ? user_first_sub_for_section('accounting') : ''; ?>
            <a href="?section=accounting<?= $acctSub ? '&sub=' . urlencode($acctSub) : '' ?>"
               class="<?= nav_active($section, 'accounting', 'w-full btn-ghost') ?>">
              <i data-lucide="banknote"></i><span>Accounting</span>
            </a>
          <?php endif; ?>

          <?php if (is_logged_in() && user_can_access_any('admin')): ?>
            <?php $admSub = function_exists('user_first_sub_for_section') ? user_first_sub_for_section('admin') : ''; ?>
            <a href="?section=admin<?= $admSub ? '&sub=' . urlencode($admSub) : '' ?>"
               class="<?= nav_active($section, 'admin', 'w-full btn-ghost') ?>">
              <i data-lucide="shield-check"></i><span>Admin</span>
            </a>
          <?php endif; ?>
        </nav>

        <?php if (($pendingStorageCount ?? 0) > 0 && is_logged_in() && user_can_access_any('inventory')): ?>
          <a href="?section=inventory&sub=pending_storage"
             class="inline-flex items-center gap-1 rounded-full bg-amber-50 border border-amber-200 px-3 py-1 text-[11px] text-amber-800">
            <i data-lucide="warehouse" class="w-3 h-3"></i>
            <span>Pending Storage (<?= (int)$pendingStorageCount ?>)</span>
          </a>
        <?php endif; ?>

        <?php $user = function_exists('current_user') ? current_user() : null; ?>
        <div class="flex items-center gap-3">
          <?php if ($user): ?>
            <span class="text-sm text-slate-600">
              <?= htmlspecialchars($user['full_name'] ?? $user['username'] ?? 'User', ENT_QUOTES, 'UTF-8') ?>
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

      <!-- Mobile right (user/login) -->
      <div class="md:hidden">
        <?php $user = function_exists('current_user') ? current_user() : null; ?>
        <?php if ($user): ?>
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

      <a href="?section=dashboard"
         class="<?= nav_active($section, 'dashboard', 'w-full btn-ghost') ?>">
        <i data-lucide="layout-dashboard"></i><span>Overview</span>
      </a>

      <?php if (is_logged_in() && user_can_access_any('inventory')): ?>
        <?php $invSub = function_exists('user_first_sub_for_section') ? user_first_sub_for_section('inventory') : ''; ?>
        <a href="?section=inventory<?= $invSub ? '&sub=' . urlencode($invSub) : '' ?>"
           class="<?= nav_active($section, 'inventory', 'w-full btn-ghost') ?>">
          <i data-lucide="boxes"></i><span>Inventory</span>
        </a>

        <?php if (($pendingStorageCount ?? 0) > 0): ?>
          <a href="?section=inventory&sub=pending_storage"
             class="inline-flex items-center justify-between w-full rounded-xl bg-amber-50 border border-amber-200 px-3 py-2 text-[12px] text-amber-900">
            <span class="inline-flex items-center gap-2">
              <i data-lucide="warehouse" class="w-4 h-4"></i>
              Pending Storage
            </span>
            <span class="inline-flex items-center justify-center min-w-[1.5rem] h-6 text-[0.7rem] font-semibold bg-amber-500 text-white rounded-full">
              <?= (int)$pendingStorageCount ?>
            </span>
          </a>
        <?php endif; ?>
      <?php endif; ?>

      <?php if (is_logged_in() && user_can_access_any('procurement')): ?>
        <?php $procSub = function_exists('user_first_sub_for_section') ? user_first_sub_for_section('procurement') : ''; ?>
        <a href="?section=procurement<?= $procSub ? '&sub=' . urlencode($procSub) : '' ?>"
           class="<?= nav_active($section, 'procurement', 'w-full btn-ghost') ?>">
          <i data-lucide="shopping-cart"></i><span>Procurement</span>
        </a>
      <?php endif; ?>

      <?php if (is_logged_in() && user_can_access_any('production')): ?>
        <?php $prodSub = function_exists('user_first_sub_for_section') ? user_first_sub_for_section('production') : ''; ?>
        <a href="?section=production<?= $prodSub ? '&sub=' . urlencode($prodSub) : '' ?>"
           class="<?= nav_active($section, 'production', 'w-full btn-ghost') ?>">
          <i data-lucide="factory"></i><span>Production</span>
        </a>
      <?php endif; ?>

      <?php if (is_logged_in() && user_can_access_any('sales')): ?>
        <?php $salesSub = function_exists('user_first_sub_for_section') ? user_first_sub_for_section('sales') : ''; ?>
        <a href="?section=sales<?= $salesSub ? '&sub=' . urlencode($salesSub) : '' ?>"
           class="<?= nav_active($section, 'sales', 'w-full btn-ghost') ?>">
          <i data-lucide="chart-no-axes-combined"></i><span>Sales</span>
        </a>
      <?php endif; ?>

      <?php if (is_logged_in() && user_can_access_any('logistics')): ?>
        <?php $logSub = function_exists('user_first_sub_for_section') ? user_first_sub_for_section('logistics') : ''; ?>
        <a href="?section=logistics<?= $logSub ? '&sub=' . urlencode($logSub) : '' ?>"
           class="<?= nav_active($section, 'logistics', 'w-full btn-ghost') ?>">
          <i data-lucide="truck"></i><span>Logistics</span>
        </a>
      <?php endif; ?>

      <?php if (is_logged_in() && user_can_access_any('accounting')): ?>
        <?php $acctSub = function_exists('user_first_sub_for_section') ? user_first_sub_for_section('accounting') : ''; ?>
        <a href="?section=accounting<?= $acctSub ? '&sub=' . urlencode($acctSub) : '' ?>"
           class="<?= nav_active($section, 'accounting', 'w-full btn-ghost') ?>">
          <i data-lucide="file-text"></i><span>Accounting</span>
        </a>
      <?php endif; ?>

      <?php if (is_logged_in() && user_can_access_any('admin')): ?>
        <?php $admSub = function_exists('user_first_sub_for_section') ? user_first_sub_for_section('admin') : ''; ?>
        <a href="?section=admin<?= $admSub ? '&sub=' . urlencode($admSub) : '' ?>"
           class="<?= nav_active($section, 'admin', 'w-full btn-ghost') ?>">
          <i data-lucide="shield-check"></i><span>Admin</span>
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
        <?php if (user_can_access_route('procurement', 'suppliers')): ?>
          <a href="?section=procurement&sub=suppliers"
             class="<?= subnav_active($sub, 'suppliers') ?>">
            <i data-lucide="building-2"></i> <span>Suppliers</span>
          </a>
        <?php endif; ?>
        <?php if (user_can_access_route('procurement', 'items')): ?>
          <a href="?section=procurement&sub=items"
             class="<?= subnav_active($sub, 'items') ?>">
            <i data-lucide="package-search"></i> <span>Items</span>
          </a>
        <?php endif; ?>
        <?php if (user_can_access_route('procurement', 'purchase_orders')): ?>
          <a href="?section=procurement&sub=purchase_orders"
             class="<?= subnav_active($sub, 'purchase_orders') ?>">
            <i data-lucide="file-text"></i> <span>Purchase Orders</span>
          </a>
        <?php endif; ?>
        <?php if (user_can_access_route('procurement', 'receiving')): ?>
          <a href="?section=procurement&sub=receiving"
             class="<?= subnav_active($sub, 'receiving') ?>">
            <i data-lucide="scan-line"></i> <span>Receiving</span>
          </a>
        <?php endif; ?>
        <?php if (user_can_access_route('procurement', 'reports')): ?>
          <a href="?section=procurement&sub=reports"
             class="<?= subnav_active($sub, 'reports') ?>">
            <i data-lucide="chart-bar"></i> <span>Reports</span>
          </a>
        <?php endif; ?>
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

        <a href="?section=inventory&sub=relocations"
           class="<?= subnav_active($sub, 'relocations') ?>">
          <i data-lucide="arrow-left-right"></i> <span>Relocations</span>
        </a>

        <a href="?section=inventory&sub=pending_storage"
           class="<?= subnav_active($sub, 'pending_storage') ?>">
          <i data-lucide="warehouse"></i> <span>Pending Storage</span>
          <?php if ($pendingStorageCount > 0): ?>
            <span class="ml-1 inline-flex items-center justify-center min-w-[1.5rem] h-5 text-[0.65rem] font-semibold bg-amber-500 text-white rounded-full">
              <?= (int)$pendingStorageCount ?>
            </span>
          <?php endif; ?>
        </a>

        <a href="?section=inventory&sub=reports"
           class="<?= subnav_active($sub, 'reports') ?>">
          <i data-lucide="chart-pie"></i> <span>Inventory Reports</span>
        </a>
      </div>
    </div>
  </div>
<?php elseif ($section === 'sales' && user_can_access_any('sales')): ?>
  <!-- Sub nav bar (Sales) -->
  <div class="border-b border-slate-200 bg-white/80 backdrop-blur">
    <div class="max-w-7xl mx-auto px-4 md:px-6 py-3">
      <div class="sub-nav">
        <?php if (user_can_access_route('sales', 'handling')): ?>
          <a href="?section=sales&sub=handling"
             class="<?= subnav_active($sub, 'handling') ?>">
            <i data-lucide="hand-coins"></i> <span>Handling</span>
          </a>
        <?php endif; ?>
      </div>
    </div>
  </div>
<?php elseif ($section === 'admin' && user_can_access_any('admin')): ?>
  <!-- Sub nav bar (Admin) -->
  <div class="border-b border-slate-200 bg-white/80 backdrop-blur">
    <div class="max-w-7xl mx-auto px-4 md:px-6 py-3">
      <div class="sub-nav">
        <?php if (user_can_access_route('admin', 'users')): ?>
          <a href="?section=admin&sub=users"
             class="<?= subnav_active($sub, 'users') ?>">
            <i data-lucide="users"></i> <span>Users</span>
          </a>
        <?php endif; ?>
      </div>
    </div>
  </div>
<?php endif; ?>

<script>
(function(){
  const btn = document.getElementById('menuToggle');
  const drawer = document.getElementById('mobileDrawer');
  if (!btn || !drawer) return;

  btn.addEventListener('click', function(){
    drawer.classList.toggle('hidden');
  });
})();
</script>
