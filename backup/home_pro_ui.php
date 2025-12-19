<?php
@session_start();
$user_name = $_SESSION['user_name'] ?? null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Lafayette Inventory — Home (Pro UI)</title>

  <!-- Tailwind CSS (CDN) -->
  <script src="https://cdn.tailwindcss.com"></script>
  <!-- Lucide Icons (CDN) -->
  <script src="https://unpkg.com/lucide@0.475.0/dist/umd/lucide.js"></script>

  <meta name="description" content="Lafayette Sweets — Production & Inventory System" />
  <meta name="color-scheme" content="light dark" />

  <style>
    /* Keep the clean, glassy Pro UI feel */
    .glass { backdrop-filter: blur(10px); background: rgba(255,255,255,.65); }
    .dark .glass { background: rgba(2,6,23,.65); }
    .card { background:#fff; border-radius:1rem; box-shadow:0 12px 24px rgba(2,6,23,.06), 0 2px 8px rgba(2,6,23,.08); }
    .dark .card { background:#0b1220; box-shadow:0 12px 24px rgba(0,0,0,.4), 0 2px 8px rgba(0,0,0,.3); }
    .metric { border: 1px solid rgba(148,163,184,.25); }
    .nav-link { border-radius: 12px; padding: 8px 12px; }
    .nav-link.active, .nav-link:hover { background: rgba(15,23,42,.06); }
    .dark .nav-link.active, .dark .nav-link:hover { background: rgba(255,255,255,.06); }
  </style>
</head>
<body class="bg-slate-50 text-slate-800 dark:bg-slate-950 dark:text-slate-100">
  <!-- Top Bar / Navbar -->
  <header class="sticky top-0 z-50 border-b border-slate-200/60 dark:border-slate-800/60 bg-white/80 dark:bg-slate-950/70 glass">
    <div class="mx-auto max-w-7xl px-3 sm:px-6">
      <div class="flex h-16 items-center justify-between">
        <!-- Left: Brand -->
        <a href="#" class="flex items-center gap-2">
          <div class="h-9 w-9 rounded-2xl bg-gradient-to-br from-blue-500 to-cyan-400 shadow"></div>
          <div class="font-semibold text-lg tracking-wide">Lafayette Inventory</div>
        </a>

        <!-- Center: Nav (desktop) -->
        <nav class="hidden md:flex items-center gap-1">
          <a href="#" class="nav-link active">Home</a>
          <a href="#intro" class="nav-link">Introduction to company</a>
          <a href="#products" class="nav-link">Product</a>
          <a href="#faq" class="nav-link">FAQ</a>
          <a href="#contact" class="nav-link">Contact Us</a>
          <?php if ($user_name): ?>
            <a href="/logout.php" class="nav-link">Logout</a>
          <?php else: ?>
            <a href="/login.php" class="nav-link">Login</a>
          <?php endif; ?>
        </nav>

        <!-- Right: Actions -->
        <div class="flex items-center gap-2">
          <!-- Theme toggle -->
          <button id="themeToggle" class="inline-flex items-center gap-2 rounded-xl border border-slate-200 dark:border-slate-700 px-3 py-2 text-sm hover:bg-slate-100 dark:hover:bg-slate-800" title="Toggle theme">
            <i data-lucide="sun" class="h-4 w-4 hidden dark:inline"></i>
            <i data-lucide="moon" class="h-4 w-4 dark:hidden inline"></i>
            <span class="hidden sm:inline">Theme</span>
          </button>

          <!-- Mobile menu button -->
          <button id="menuBtn" class="md:hidden inline-flex items-center justify-center rounded-xl border border-slate-200 dark:border-slate-700 p-2">
            <i data-lucide="menu" class="h-5 w-5"></i>
          </button>
        </div>
      </div>

      <!-- Mobile menu -->
      <nav id="mobileMenu" class="md:hidden hidden pb-3">
        <a href="#" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Home</a>
        <a href="#intro" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Introduction to company</a>
        <a href="#products" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Product</a>
        <a href="#faq" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">FAQ</a>
        <a href="#contact" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Contact Us</a>
        <?php if ($user_name): ?>
          <a href="/logout.php" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Logout</a>
        <?php else: ?>
          <a href="/login.php" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Login</a>
        <?php endif; ?>
      </nav>
    </div>
  </header>

  <!-- Hero with the three status tiles (Active / Lot / Expire) -->
  <section class="relative overflow-hidden">
    <div class="absolute inset-0 -z-10">
      <div class="h-64 bg-gradient-to-br from-blue-500 via-cyan-400 to-emerald-300 opacity-90 dark:opacity-60"></div>
    </div>
    <div class="mx-auto max-w-7xl px-3 sm:px-6 pt-12 pb-20">
      <div class="grid md:grid-cols-2 gap-8 items-center">
        <div>
          <h1 class="text-4xl sm:text-5xl font-bold leading-tight text-white drop-shadow">Lafayette Inventory — Pro UI</h1>
          <p class="mt-4 text-white/90 text-lg max-w-2xl">Same clean top menu and status design you liked: Active, Lot, Expire — now in a stand‑alone PHP page you can modify.</p>
          <div class="mt-6 flex flex-wrap gap-3">
            <a href="/items.php" class="inline-flex items-center gap-2 rounded-2xl bg-white text-slate-900 px-5 py-3 font-semibold shadow hover:opacity-90">
              <i data-lucide="package" class="h-5 w-5"></i> Item Catalog
            </a>
            <a href="/suppliers.php" class="inline-flex items-center gap-2 rounded-2xl bg-slate-900 text-white px-5 py-3 font-semibold shadow hover:opacity-90">
              <i data-lucide="truck" class="h-5 w-5"></i> Suppliers
            </a>
            <a href="/scanner.php" class="inline-flex items-center gap-2 rounded-2xl bg-white/20 text-white ring-1 ring-white/40 px-5 py-3 font-semibold hover:bg-white/10">
              <i data-lucide="scan-line" class="h-5 w-5"></i> Scanner
            </a>
          </div>
        </div>
        <div class="grid sm:grid-cols-3 gap-3">
          <!-- Active -->
          <div class="card metric p-4">
            <div class="flex items-center gap-2">
              <i data-lucide="check-circle" class="h-5 w-5 opacity-80"></i>
              <div class="text-sm opacity-70">Active</div>
            </div>
            <div class="mt-2 text-2xl font-bold">1,284</div>
            <div class="text-xs opacity-60">Active items (placeholder)</div>
          </div>
          <!-- Lot -->
          <div class="card metric p-4">
            <div class="flex items-center gap-2">
              <i data-lucide="layers" class="h-5 w-5 opacity-80"></i>
              <div class="text-sm opacity-70">Lot</div>
            </div>
            <div class="mt-2 text-2xl font-bold">Enabled</div>
            <div class="text-xs opacity-60">Track lot as needed</div>
          </div>
          <!-- Expire -->
          <div class="card metric p-4">
            <div class="flex items-center gap-2">
              <i data-lucide="calendar-clock" class="h-5 w-5 opacity-80"></i>
              <div class="text-sm opacity-70">Expire</div>
            </div>
            <div class="mt-2 text-2xl font-bold">Monitored</div>
            <div class="text-xs opacity-60">Expiry-aware batches</div>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- Introduction -->
  <section id="intro" class="mx-auto max-w-7xl px-3 sm:px-6 py-12">
    <div class="grid md:grid-cols-2 gap-8 items-center">
      <div>
        <h2 class="text-2xl font-bold">Introduction to company</h2>
        <p class="mt-3 leading-relaxed opacity-90">
          This Pro UI homepage keeps your original layout: top navigation, polished cards, and simple sections.
          Replace placeholders with PHP to pull real metrics from MySQL/MariaDB.
        </p>
        <ul class="mt-4 space-y-2">
          <li class="flex items-start gap-3"><i data-lucide="check" class="h-5 w-5 mt-0.5"></i><span>Consistent navigation across modules.</span></li>
          <li class="flex items-start gap-3"><i data-lucide="check" class="h-5 w-5 mt-0.5"></i><span>Mobile-friendly with large touch targets.</span></li>
          <li class="flex items-start gap-3"><i data-lucide="check" class="h-5 w-5 mt-0.5"></i><span>Dark/light theme toggle built-in.</span></li>
        </ul>
      </div>
      <div class="card p-6">
        <h3 class="text-lg font-semibold">Quick Links</h3>
        <div class="mt-4 grid sm:grid-cols-2 gap-3">
          <a href="/items.php" class="rounded-xl border border-slate-200 dark:border-slate-700 p-4 hover:bg-slate-50 dark:hover:bg-slate-900 flex items-center gap-3">
            <i data-lucide="package" class="h-5 w-5"></i> Items
          </a>
          <a href="/suppliers.php" class="rounded-xl border border-slate-200 dark:border-slate-700 p-4 hover:bg-slate-50 dark:hover:bg-slate-900 flex items-center gap-3">
            <i data-lucide="truck" class="h-5 w-5"></i> Suppliers
          </a>
          <a href="/po.php" class="rounded-xl border border-slate-200 dark:border-slate-700 p-4 hover:bg-slate-50 dark:hover:bg-slate-900 flex items-center gap-3">
            <i data-lucide="file-text" class="h-5 w-5"></i> Purchase Orders
          </a>
          <a href="/production.php" class="rounded-xl border border-slate-200 dark:border-slate-700 p-4 hover:bg-slate-50 dark:hover:bg-slate-900 flex items-center gap-3">
            <i data-lucide="factory" class="h-5 w-5"></i> Production
          </a>
        </div>
      </div>
    </div>
  </section>

  <!-- Product -->
  <section id="products" class="mx-auto max-w-7xl px-3 sm:px-6 py-12">
    <h2 class="text-2xl font-bold">Product</h2>
    <p class="mt-2 opacity-90">Showcase your popular items or modules here. Replace with dynamic PHP later.</p>
    <div class="mt-6 grid sm:grid-cols-2 lg:grid-cols-3 gap-6">
      <div class="card p-5">
        <div class="flex items-center justify-between">
          <h3 class="font-semibold">Mini Cheese Cake</h3>
          <span class="text-xs opacity-70">#SKU-CHS-001</span>
        </div>
        <p class="mt-2 text-sm opacity-80">Creamy, individual-sized, scanner-ready labels available.</p>
        <div class="mt-4 flex justify-between items-center">
          <span class="text-lg font-bold">$3.50</span>
          <a href="/items.php?sku=CHS-001" class="inline-flex items-center gap-2 rounded-xl border border-slate-200 dark:border-slate-700 px-3 py-1.5 text-sm hover:bg-slate-100 dark:hover:bg-slate-800">
            <i data-lucide="arrow-right" class="h-4 w-4"></i> Details
          </a>
        </div>
      </div>

      <div class="card p-5">
        <div class="flex items-center justify-between">
          <h3 class="font-semibold">Matcha Lava Bun</h3>
          <span class="text-xs opacity-70">#SKU-MAT-008</span>
        </div>
        <p class="mt-2 text-sm opacity-80">Popular pick. Track batch + expiry if needed.</p>
        <div class="mt-4 flex justify-between items-center">
          <span class="text-lg font-bold">$2.80</span>
          <a href="/items.php?sku=MAT-008" class="inline-flex items-center gap-2 rounded-xl border border-slate-200 dark:border-slate-700 px-3 py-1.5 text-sm hover:bg-slate-100 dark:hover:bg-slate-800">
            <i data-lucide="arrow-right" class="h-4 w-4"></i> Details
          </a>
        </div>
      </div>

      <div class="card p-5">
        <div class="flex items-center justify-between">
          <h3 class="font-semibold">Mango Mousse Cake</h3>
          <span class="text-xs opacity-70">#SKU-MAN-021</span>
        </div>
        <p class="mt-2 text-sm opacity-80">Great for promotions and bundles.</p>
        <div class="mt-4 flex justify-between items-center">
          <span class="text-lg font-bold">$4.20</span>
          <a href="/items.php?sku=MAN-021" class="inline-flex items-center gap-2 rounded-xl border border-slate-200 dark:border-slate-700 px-3 py-1.5 text-sm hover:bg-slate-100 dark:hover:bg-slate-800">
            <i data-lucide="arrow-right" class="h-4 w-4"></i> Details
          </a>
        </div>
      </div>
    </div>
  </section>

  <!-- FAQ -->
  <section id="faq" class="mx-auto max-w-7xl px-3 sm:px-6 py-12">
    <h2 class="text-2xl font-bold">FAQ</h2>
    <div class="mt-4 space-y-4">
      <details class="card p-5">
        <summary class="cursor-pointer font-semibold">Can I plug this into my existing Laravel project?</summary>
        <p class="mt-2 opacity-90">Yes. Keep as a stand‑alone homepage or move sections into a Blade layout. Tailwind & Lucide are via CDN.</p>
      </details>
      <details class="card p-5">
        <summary class="cursor-pointer font-semibold">How do I connect to my database?</summary>
        <p class="mt-2 opacity-90">Replace placeholder numbers with PHP queries (PDO/Laravel DB). Example: counts for items, open POs, batches.</p>
      </details>
      <details class="card p-5">
        <summary class="cursor-pointer font-semibold">Where do I change the top menu?</summary>
        <p class="mt-2 opacity-90">Edit links in the header and in the #mobileMenu section for mobile.</p>
      </details>
    </div>
  </section>

  <!-- Contact -->
  <section id="contact" class="mx-auto max-w-7xl px-3 sm:px-6 py-12">
    <div class="card p-6">
      <h2 class="text-2xl font-bold">Contact Us</h2>
      <p class="mt-2 opacity-80">Have requests or need a new screen? Send details and we’ll shape it.</p>
      <form class="mt-4 grid sm:grid-cols-2 gap-4" action="/contact_submit.php" method="post">
        <div>
          <label class="block text-sm mb-1">Name</label>
          <input name="name" required class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 px-3 py-2" />
        </div>
        <div>
          <label class="block text-sm mb-1">Email</label>
          <input name="email" type="email" required class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 px-3 py-2" />
        </div>
        <div class="sm:col-span-2">
          <label class="block text-sm mb-1">Message</label>
          <textarea name="message" rows="4" class="w-full rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 px-3 py-2"></textarea>
        </div>
        <div class="sm:col-span-2 flex items-center justify-between">
          <div class="text-xs opacity-70">We won't share your info.</div>
          <button class="rounded-xl bg-slate-900 text-white dark:bg-white dark:text-slate-900 px-4 py-2 font-semibold hover:opacity-90" type="submit">Send</button>
        </div>
      </form>
    </div>
  </section>

  <!-- Footer -->
  <footer class="border-t border-slate-200/60 dark:border-slate-800/60">
    <div class="mx-auto max-w-7xl px-3 sm:px-6 py-8 text-sm opacity-70">
      © <?php echo date('Y'); ?> Lafayette Sweets — All rights reserved.
      <span class="opacity-50">·</span>
      <span class="opacity-70">v1.0 Stand‑alone</span>
    </div>
  </footer>

  <script>
    // Theme handling
    const root = document.documentElement;
    const saved = localStorage.getItem('theme');
    if (saved === 'dark') root.classList.add('dark');
    if (saved === 'light') root.classList.remove('dark');

    document.getElementById('themeToggle').addEventListener('click', () => {
      root.classList.toggle('dark');
      const isDark = root.classList.contains('dark');
      localStorage.setItem('theme', isDark ? 'dark' : 'light');
      if (window.lucide) lucide.createIcons();
    });

    // Mobile menu
    document.getElementById('menuBtn').addEventListener('click', () => {
      const m = document.getElementById('mobileMenu');
      m.classList.toggle('hidden');
    });

    // Icons
    window.addEventListener('load', () => {
      if (window.lucide) lucide.createIcons();
    });
  </script>
</body>
</html>
