<?php
@session_start();
$user_name = $_SESSION['user_name'] ?? null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Lafayette Inventory — Dashboard</title>
  <!-- Tailwind (CDN) -->
  <script src="https://cdn.tailwindcss.com"></script>
  <!-- Lucide icons (CDN) -->
  <script src="https://unpkg.com/lucide@0.475.0/dist/umd/lucide.js"></script>
  <style>
    /* --- Pro UI look (mirrors your original) --- */
    .glass{backdrop-filter:blur(10px);background:rgba(255,255,255,.7)}
    .dark .glass{background:rgba(2,6,23,.65)}
    .gradient-bar{background:linear-gradient(135deg,#3b82f6,#06b6d4);box-shadow:0 8px 20px rgba(2,6,23,.15)}
    .card{background:#fff;border-radius:1rem;box-shadow:0 12px 24px rgba(2,6,23,.06),0 2px 8px rgba(2,6,23,.08)}
    .dark .card{background:#0b1220;box-shadow:0 12px 24px rgba(0,0,0,.4),0 2px 8px rgba(0,0,0,.3)}
    .dept-btn{display:flex;align-items:center;gap:.5rem;padding:.5rem .75rem;border-radius:.75rem;font-weight:600}
    .dept-btn:hover{background:#e2e8f0}
    .dark .dept-btn:hover{background:rgba(255,255,255,.06)}
    .dept-btn.active{background:#2563eb;color:#fff}
    .sub-nav{display:flex;gap:.5rem;flex-wrap:wrap}
    .sub-nav-btn{padding:.5rem .75rem;border-radius:.75rem;border:1px solid rgba(148,163,184,.35);font-weight:600}
    .sub-nav-btn:hover{background:#e2e8f0}
    .sub-nav-btn.active{background:#2563eb;color:#fff}
    .table-head th{font-size:.75rem;font-weight:700;letter-spacing:.02em;color:#64748b}
  </style>
</head>
<body class="bg-slate-50 text-slate-800 dark:bg-slate-950 dark:text-slate-100 min-h-screen">
  <div id="app" class="min-h-screen flex flex-col">
    <!-- Top App Bar / Department Menu -->
    <header class="sticky top-0 z-50 glass border-b border-slate-200 dark:border-slate-800">
      <div class="max-w-7xl mx-auto px-4 md:px-6">
        <div class="h-16 flex items-center justify-between gap-4">
          <div class="flex items-center gap-3">
            <div class="h-9 w-9 rounded-xl gradient-bar"></div>
            <div>
              <div class="text-lg font-bold">Lafayette Sweets</div>
              <div class="text-xs text-slate-500 -mt-0.5">Dashboard</div>
            </div>
          </div>
          <nav class="hidden md:flex items-center gap-1">
            <a href="#" class="dept-btn active"><i data-lucide="layout-dashboard"></i><span>Overview</span></a>
            <a href="/items.php" class="dept-btn"><i data-lucide="boxes"></i><span>Inventory</span></a>
            <a href="/po.php" class="dept-btn"><i data-lucide="shopping-cart"></i><span>Procurement</span></a>
            <a href="/production.php" class="dept-btn"><i data-lucide="factory"></i><span>Production</span></a>
            <a href="/logistics.php" class="dept-btn"><i data-lucide="truck"></i><span>Logistics</span></a>
            <a href="/accounting.php" class="dept-btn"><i data-lucide="file-text"></i><span>Accounting</span></a>
            <a href="/help.php" class="dept-btn"><i data-lucide="life-buoy"></i><span>Help</span></a>
          </nav>
          <div class="flex items-center gap-2">
            <?php if ($user_name): ?>
              <span class="hidden sm:inline text-sm opacity-80">Hi, <strong><?= htmlspecialchars($user_name) ?></strong></span>
              <a class="dept-btn" href="/logout.php"><i data-lucide="log-out"></i><span>Logout</span></a>
            <?php else: ?>
              <a class="dept-btn" href="/login.php"><i data-lucide="log-in"></i><span>Login</span></a>
            <?php endif; ?>
            <button id="menuBtn" class="md:hidden inline-flex items-center justify-center rounded-xl border border-slate-200 dark:border-slate-700 p-2">
              <i data-lucide="menu" class="h-5 w-5"></i>
            </button>
          </div>
        </div>
        <!-- Mobile menu -->
        <nav id="mobileMenu" class="md:hidden hidden pb-3">
          <a href="#" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Overview</a>
          <a href="/items.php" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Inventory</a>
          <a href="/po.php" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Procurement</a>
          <a href="/production.php" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Production</a>
          <a href="/logistics.php" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Logistics</a>
          <a href="/accounting.php" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Accounting</a>
          <a href="/help.php" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Help</a>
          <?php if ($user_name): ?>
            <a href="/logout.php" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Logout</a>
          <?php else: ?>
            <a href="/login.php" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Login</a>
          <?php endif; ?>
        </nav>
      </div>
    </header>

    <!-- Sub Navigation (mirrors original tabs) -->
    <div class="border-b border-slate-200 dark:border-slate-800 bg-white/80 dark:bg-slate-950/70 glass">
      <div class="max-w-7xl mx-auto px-4 md:px-6 py-3">
        <div class="sub-nav">
          <a href="/items.php" class="sub-nav-btn"><i data-lucide="package"></i> <span>Items</span></a>
          <a href="/suppliers.php" class="sub-nav-btn"><i data-lucide="truck"></i> <span>Suppliers</span></a>
          <a href="/po.php" class="sub-nav-btn"><i data-lucide="file-text"></i> <span>Purchase Orders</span></a>
          <a href="/batches.php" class="sub-nav-btn"><i data-lucide="flask-conical"></i> <span>Batches</span></a>
          <a href="/receiving.php" class="sub-nav-btn"><i data-lucide="scan-line"></i> <span>Receiving</span></a>
          <a href="/reports.php" class="sub-nav-btn"><i data-lucide="chart-bar"></i> <span>Reports</span></a>
        </div>
      </div>
    </div>

    <!-- Metrics row: Active / Lot / Expire (same visual language) -->
    <main class="flex-1">
      <section class="max-w-7xl mx-auto px-4 md:px-6 py-6">
        <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-4">
          <div class="card p-4">
            <div class="flex items-center gap-3">
              <div class="h-10 w-10 rounded-lg bg-green-100 flex items-center justify-center">
                <i data-lucide="check-circle" class="h-5 w-5 text-green-600"></i>
              </div>
              <div>
                <div class="text-sm text-slate-500">Active Items</div>
                <div class="text-2xl font-bold">1,284</div>
              </div>
            </div>
          </div>
          <div class="card p-4">
            <div class="flex items-center gap-3">
              <div class="h-10 w-10 rounded-lg bg-amber-100 flex items-center justify-center">
                <i data-lucide="layers" class="h-5 w-5 text-amber-600"></i>
              </div>
              <div>
                <div class="text-sm text-slate-500">Lot Tracking</div>
                <div class="text-2xl font-bold">Enabled</div>
              </div>
            </div>
          </div>
          <div class="card p-4">
            <div class="flex items-center gap-3">
              <div class="h-10 w-10 rounded-lg bg-rose-100 flex items-center justify-center">
                <i data-lucide="calendar-x" class="h-5 w-5 text-rose-600"></i>
              </div>
              <div>
                <div class="text-sm text-slate-500">Expiry Alerts</div>
                <div class="text-2xl font-bold">8 items</div>
              </div>
            </div>
          </div>
        </div>
        <p class="mt-2 text-xs text-slate-500">* Replace the numbers with live PHP queries when ready.</p>
      </section>

      <!-- Two-column layout: Quick Actions + Recent Activity -->
      <section class="max-w-7xl mx-auto px-4 md:px-6 pb-10">
        <div class="grid lg:grid-cols-3 gap-6">
          <div class="lg:col-span-2 space-y-6">
            <div class="card p-5">
              <div class="flex items-center justify-between">
                <h2 class="text-lg font-semibold">Quick Actions</h2>
                <a href="/help.php" class="text-sm opacity-70 hover:opacity-100 inline-flex items-center gap-1"><i data-lucide="life-buoy" class="h-4 w-4"></i> Help</a>
              </div>
              <div class="mt-4 grid sm:grid-cols-2 gap-3">
                <a href="/items_new.php" class="sub-nav-btn flex items-center justify-center"><i data-lucide="plus"></i> <span>Add Item</span></a>
                <a href="/supplier_new.php" class="sub-nav-btn flex items-center justify-center"><i data-lucide="user-plus"></i> <span>Add Supplier</span></a>
                <a href="/po_new.php" class="sub-nav-btn flex items-center justify-center"><i data-lucide="file-plus-2"></i> <span>New PO</span></a>
                <a href="/scanner.php" class="sub-nav-btn flex items-center justify-center"><i data-lucide="scan-line"></i> <span>Start Scanner</span></a>
              </div>
            </div>
            <div class="card p-5">
              <h2 class="text-lg font-semibold mb-3">Announcements</h2>
              <ul class="space-y-3 text-sm">
                <li class="flex items-center gap-2"><i data-lucide="megaphone" class="h-4 w-4 opacity-70"></i><span>Welcome to the new dashboard. Sections match the original UI.</span></li>
                <li class="flex items-center gap-2"><i data-lucide="shield-check" class="h-4 w-4 opacity-70"></i><span>Tip: keep your session secure when using scanner on mobile.</span></li>
              </ul>
            </div>
          </div>
          <div class="space-y-6">
            <div class="card p-5">
              <h2 class="text-lg font-semibold">Recent Activity</h2>
              <ol class="mt-3 space-y-3 text-sm">
                <li class="flex items-center gap-2"><i data-lucide="package-check" class="h-4 w-4 opacity-70"></i> Updated item <b>CHS‑001</b></li>
                <li class="flex items-center gap-2"><i data-lucide="truck" class="h-4 w-4 opacity-70"></i> Supplier <b>Acme Foods</b> approved</li>
                <li class="flex items-center gap-2"><i data-lucide="file-text" class="h-4 w-4 opacity-70"></i> PO <b>#PO‑1024</b> created</li>
              </ol>
            </div>
            <div class="card p-5">
              <h2 class="text-lg font-semibold">System</h2>
              <div class="mt-3 text-sm space-y-1">
                <div>Theme: <span id="themeLabel" class="font-semibold">Auto</span></div>
                <div>Version: <span class="opacity-70">1.0</span></div>
              </div>
            </div>
          </div>
        </div>
      </section>
    </main>

    <!-- Footer -->
    <footer class="border-t border-slate-200 dark:border-slate-800">
      <div class="max-w-7xl mx-auto px-4 md:px-6 py-8 text-sm opacity-70">
        © <?php echo date('Y'); ?> Lafayette Sweets — All rights reserved.
      </div>
    </footer>
  </div>

  <script>
    // Mobile menu
    document.getElementById('menuBtn').addEventListener('click', () => {
      const m = document.getElementById('mobileMenu');
      m.classList.toggle('hidden');
    });
    // Icons
    window.addEventListener('load', () => { if (window.lucide) lucide.createIcons(); });
  </script>
</body>
</html>
