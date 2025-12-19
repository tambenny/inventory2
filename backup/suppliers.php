<?php
@session_start();

// ---------- CONFIG: update these for your environment ----------
$DB_HOST = getenv('DB_HOST') ?: '127.0.0.1';
$DB_NAME = getenv('DB_NAME') ?: 'laravel';
$DB_USER = getenv('DB_USER') ?: 'root';
$DB_PASS = getenv('DB_PASS') ?: '';
$DB_CHARSET = 'utf8mb4';

// OPTIONAL: show your username in the header if logged in
$user_name = $_SESSION['user_name'] ?? null;

// ---------- CSRF ----------
if (empty($_SESSION['csrf'])) {
  $_SESSION['csrf'] = bin2hex(random_bytes(16));
}
$CSRF = $_SESSION['csrf'];
function check_csrf() {
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf']) || $_POST['csrf'] !== ($_SESSION['csrf'] ?? '')) {
      http_response_code(400);
      exit('Invalid CSRF token.');
    }
  }
}

// ---------- DB CONNECT ----------
$dsn = "mysql:host=$DB_HOST;dbname=$DB_NAME;charset=$DB_CHARSET";
$options = [
  PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
  PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  PDO::ATTR_EMULATE_PREPARES => false,
];
try {
  $pdo = new PDO($dsn, $DB_USER, $DB_PASS, $options);
} catch (Throwable $e) {
  http_response_code(500);
  echo "<h2 style='font-family:system-ui'>DB connection failed.</h2><pre>".htmlspecialchars($e->getMessage())."</pre>";
  exit;
}

// ---------- TABLE (ensure exists) ----------
// You can comment this block out after the first run if you prefer manual migrations.
try {
  $pdo->exec("CREATE TABLE IF NOT EXISTS suppliers (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    contact_person VARCHAR(255) NULL,
    phone VARCHAR(50) NULL,
    email VARCHAR(255) NULL,
    address VARCHAR(255) NULL,
    city VARCHAR(100) NULL,
    province VARCHAR(100) NULL,
    postal_code VARCHAR(20) NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    notes TEXT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_name (name),
    INDEX idx_email (email),
    INDEX idx_status (status)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
} catch (Throwable $e) {
  // ignore if lack of permission to create; page may still work if table exists
}

// ---------- HELPERS ----------
function value($arr, $key, $default = '') { return isset($arr[$key]) ? trim((string)$arr[$key]) : $default; }
function clean_phone($s){ return preg_replace('/[^0-9+()-\s]/','', $s); }
function redirect($url){ header("Location: $url"); exit; }

$action = $_GET['action'] ?? 'list';
$flash  = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);

// ---------- CREATE / UPDATE / DELETE ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  if ($action === 'create' || $action === 'edit') {
    $id = (int)($_POST['id'] ?? 0);
    $name = value($_POST,'name');
    $contact_person = value($_POST,'contact_person');
    $phone = clean_phone(value($_POST,'phone'));
    $email = value($_POST,'email');
    $address = value($_POST,'address');
    $city = value($_POST,'city');
    $province = value($_POST,'province');
    $postal_code = value($_POST,'postal_code');
    $status = value($_POST,'status','active') === 'inactive' ? 'inactive' : 'active';
    $notes = value($_POST,'notes');

    // Basic validation
    $errors = [];
    if ($name === '') $errors[] = 'Name is required';
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Email is invalid';
    if (!in_array($status, ['active','inactive'], true)) $errors[] = 'Status invalid';

    if ($errors) {
      $_SESSION['flash'] = ['type'=>'error','msg'=>implode('<br>', $errors)];
      if ($action === 'edit') redirect('suppliers.php?action=edit&id='.$id);
      redirect('suppliers.php?action=create');
    }

    if ($action === 'create') {
      $stmt = $pdo->prepare("INSERT INTO suppliers (name,contact_person,phone,email,address,city,province,postal_code,status,notes)
                             VALUES (?,?,?,?,?,?,?,?,?,?)");
      $stmt->execute([$name,$contact_person,$phone,$email,$address,$city,$province,$postal_code,$status,$notes]);
      $_SESSION['flash'] = ['type'=>'ok','msg'=>'Supplier created'];
      redirect('suppliers.php');
    } else {
      $stmt = $pdo->prepare("UPDATE suppliers SET
          name=?, contact_person=?, phone=?, email=?, address=?, city=?, province=?, postal_code=?, status=?, notes=?
        WHERE id=?");
      $stmt->execute([$name,$contact_person,$phone,$email,$address,$city,$province,$postal_code,$status,$notes,$id]);
      $_SESSION['flash'] = ['type'=>'ok','msg'=>'Supplier updated'];
      redirect('suppliers.php');
    }
  }

  if ($action === 'delete') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id > 0) {
      $pdo->prepare("DELETE FROM suppliers WHERE id=?")->execute([$id]);
      $_SESSION['flash'] = ['type'=>'ok','msg'=>'Supplier deleted'];
    }
    redirect('suppliers.php');
  }
}

// ---------- FETCH DATA FOR LIST / EDIT ----------
$editSupplier = null;
if ($action === 'edit') {
  $id = (int)($_GET['id'] ?? 0);
  $stmt = $pdo->prepare("SELECT * FROM suppliers WHERE id=?");
  $stmt->execute([$id]);
  $editSupplier = $stmt->fetch() ?: null;
  if (!$editSupplier) { $_SESSION['flash'] = ['type'=>'error','msg'=>'Supplier not found']; redirect('suppliers.php'); }
}

// Filters for list
$search = trim((string)($_GET['q'] ?? ''));
$statusFilter = $_GET['status'] ?? '';
$perPage = max(5, (int)($_GET['pp'] ?? 10));
$page = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page-1)*$perPage;

$where = [];
$params = [];
if ($search !== '') {
  $where[] = "(name LIKE ? OR email LIKE ? OR phone LIKE ?)";
  $like = '%'.$search.'%';
  $params[] = $like; $params[] = $like; $params[] = $like;
}
if (in_array($statusFilter, ['active','inactive'], true)) {
  $where[] = "status = ?"; $params[] = $statusFilter;
}
$whereSql = $where ? ('WHERE '.implode(' AND ', $where)) : '';

// Count
$stmt = $pdo->prepare("SELECT COUNT(*) AS c FROM suppliers $whereSql");
$stmt->execute($params);
$total = (int)$stmt->fetchColumn();

// List rows
$stmt = $pdo->prepare("SELECT * FROM suppliers $whereSql ORDER BY name ASC LIMIT $perPage OFFSET $offset");
$stmt->execute($params);
$rows = $stmt->fetchAll();

// Derived counts for header tiles
$activeSuppliersCount = (int)$pdo->query("SELECT COUNT(*) FROM suppliers WHERE status='active'")->fetchColumn();
$pendingSuppliersCount = (int)$pdo->query("SELECT COUNT(*) FROM suppliers WHERE status='inactive'")->fetchColumn();

?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Lafayette Inventory — Suppliers</title>
  <!-- Tailwind (CDN) -->
  <script src="https://cdn.tailwindcss.com"></script>
  <!-- Lucide icons (CDN) -->
  <script src="https://unpkg.com/lucide@0.475.0/dist/umd/lucide.js"></script>
  <style>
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
    .badge{display:inline-flex;align-items:center;gap:.25rem;border-radius:9999px;padding:.25rem .5rem;font-size:.75rem}
    .badge-green{background:#dcfce7;color:#166534}
    .badge-amber{background:#fef3c7;color:#92400e}
    .input{width:100%;border:1px solid #cbd5e1;border-radius:.75rem;padding:.5rem .75rem;background:#fff}
    .btn{display:inline-flex;align-items:center;gap:.5rem;border-radius:.75rem;padding:.5rem .75rem;font-weight:600;border:1px solid #cbd5e1}
    .btn:hover{background:#e2e8f0}
    .btn-primary{background:#0f172a;color:#fff;border-color:#0f172a}
    .btn-primary:hover{opacity:.9}
    .btn-danger{background:#dc2626;color:#fff;border-color:#dc2626}
    .btn-danger:hover{opacity:.9}
  </style>
</head>
<body class="bg-slate-50 text-slate-800 dark:bg-slate-950 dark:text-slate-100 min-h-screen">
  <div class="min-h-screen flex flex-col">
    <!-- Header -->
    <header class="sticky top-0 z-50 glass border-b border-slate-200 dark:border-slate-800">
      <div class="max-w-7xl mx-auto px-4 md:px-6">
        <div class="h-16 flex items-center justify-between gap-4">
          <div class="flex items-center gap-3">
            <div class="h-9 w-9 rounded-xl gradient-bar"></div>
            <div>
              <div class="text-lg font-bold">Lafayette Sweets</div>
              <div class="text-xs text-slate-500 -mt-0.5">Supplier Management</div>
            </div>
          </div>
          <nav class="hidden md:flex items-center gap-1">
            <a href="/home_original_style.php" class="dept-btn"><i data-lucide="layout-dashboard"></i><span>Overview</span></a>
            <a href="/items.php" class="dept-btn"><i data-lucide="boxes"></i><span>Inventory</span></a>
            <a href="/po.php" class="dept-btn active"><i data-lucide="shopping-cart"></i><span>Procurement</span></a>
            <a href="/production.php" class="dept-btn"><i data-lucide="factory"></i><span>Production</span></a>
            <a href="/logistics.php" class="dept-btn"><i data-lucide="truck"></i><span>Logistics</span></a>
            <a href="/accounting.php" class="dept-btn"><i data-lucide="file-text"></i><span>Accounting</span></a>
            <a href="/help.php" class="dept-btn"><i data-lucide="life-buoy"></i><span>Help</span></a>
          </nav>
          <div class="flex items-center gap-2">
            <?php if (!empty($user_name)): ?>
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
        <!-- Mobile -->
        <nav id="mobileMenu" class="md:hidden hidden pb-3">
          <a href="/home_original_style.php" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Overview</a>
          <a href="/items.php" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Inventory</a>
          <a href="/po.php" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Procurement</a>
          <a href="/production.php" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Production</a>
          <a href="/logistics.php" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Logistics</a>
          <a href="/accounting.php" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Accounting</a>
          <a href="/help.php" class="block px-3 py-2 rounded-xl font-medium hover:bg-slate-100 dark:hover:bg-slate-800">Help</a>
        </nav>
      </div>
    </header>

    <!-- Sub nav -->
    <div class="border-b border-slate-200 dark:border-slate-800 bg-white/80 dark:bg-slate-950/70 glass">
      <div class="max-w-7xl mx-auto px-4 md:px-6 py-3">
        <div class="sub-nav">
          <a href="/items.php" class="sub-nav-btn"><i data-lucide="package"></i> <span>Items</span></a>
          <a href="/suppliers.php" class="sub-nav-btn active"><i data-lucide="truck"></i> <span>Suppliers</span></a>
          <a href="/po.php" class="sub-nav-btn"><i data-lucide="file-text"></i> <span>Purchase Orders</span></a>
          <a href="/batches.php" class="sub-nav-btn"><i data-lucide="flask-conical"></i> <span>Batches</span></a>
          <a href="/receiving.php" class="sub-nav-btn"><i data-lucide="scan-line"></i> <span>Receiving</span></a>
          <a href="/reports.php" class="sub-nav-btn"><i data-lucide="chart-bar"></i> <span>Reports</span></a>
        </div>
      </div>
    </div>

    <!-- Content -->
    <main class="flex-1">
      <section class="max-w-7xl mx-auto px-4 md:px-6 py-6">
        <!-- Flash -->
        <?php if ($flash): ?>
          <div class="mb-4 card p-4 <?= $flash['type']==='ok' ? 'border-l-4 border-green-500' : 'border-l-4 border-rose-500' ?>">
            <div class="flex items-center gap-2">
              <i data-lucide="<?= $flash['type']==='ok' ? 'check-circle' : 'alert-triangle' ?>"></i>
              <div class="font-semibold"><?= $flash['type']==='ok' ? 'Success' : 'Error' ?></div>
            </div>
            <div class="mt-1 text-sm opacity-80"><?= $flash['msg'] ?></div>
          </div>
        <?php endif; ?>

        <!-- Metrics -->
        <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-4 mb-6">
          <div class="card p-4">
            <div class="flex items-center gap-3">
              <div class="h-10 w-10 rounded-lg bg-green-100 flex items-center justify-center">
                <i data-lucide="check-circle" class="h-5 w-5 text-green-600"></i>
              </div>
              <div>
                <div class="text-sm text-slate-500">Active Suppliers</div>
                <div class="text-2xl font-bold"><?= number_format($activeSuppliersCount) ?></div>
              </div>
            </div>
          </div>
          <div class="card p-4">
            <div class="flex items-center gap-3">
              <div class="h-10 w-10 rounded-lg bg-amber-100 flex items-center justify-center">
                <i data-lucide="clock" class="h-5 w-5 text-amber-600"></i>
              </div>
              <div>
                <div class="text-sm text-slate-500">Inactive Suppliers</div>
                <div class="text-2xl font-bold"><?= number_format($pendingSuppliersCount) ?></div>
              </div>
            </div>
          </div>
          <div class="card p-4">
            <div class="flex items-center gap-3">
              <div class="h-10 w-10 rounded-lg bg-blue-100 flex items-center justify-center">
                <i data-lucide="file-text" class="h-5 w-5 text-blue-600"></i>
              </div>
              <div>
                <div class="text-sm text-slate-500">Total</div>
                <div class="text-2xl font-bold"><?= number_format($activeSuppliersCount + $pendingSuppliersCount) ?></div>
              </div>
            </div>
          </div>
        </div>

        <!-- Toolbar -->
        <div class="card p-4 mb-6">
          <form class="grid md:grid-cols-4 gap-3" method="get" action="suppliers.php">
            <input type="hidden" name="action" value="list">
            <div class="md:col-span-2">
              <input class="input" type="text" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search name, email, phone">
            </div>
            <div>
              <select class="input" name="status">
                <option value="">All Status</option>
                <option value="active" <?= $statusFilter==='active'?'selected':'' ?>>Active</option>
                <option value="inactive" <?= $statusFilter==='inactive'?'selected':'' ?>>Inactive</option>
              </select>
            </div>
            <div class="flex gap-2">
              <button class="btn" type="submit"><i data-lucide="search"></i> Filter</button>
              <a class="btn" href="suppliers.php"><i data-lucide="x"></i> Clear</a>
              <a class="btn btn-primary ml-auto" href="suppliers.php?action=create"><i data-lucide="user-plus"></i> New Supplier</a>
            </div>
          </form>
        </div>

        <!-- List / Table -->
        <?php if ($action === 'list'): ?>
          <div class="card p-0 overflow-x-auto">
            <table class="min-w-full">
              <thead class="table-head">
                <tr>
                  <th class="text-left p-3">Name</th>
                  <th class="text-left p-3">Contact</th>
                  <th class="text-left p-3">Phone</th>
                  <th class="text-left p-3">Email</th>
                  <th class="text-left p-3">City</th>
                  <th class="text-center p-3">Status</th>
                  <th class="text-right p-3">Actions</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($rows as $r): ?>
                  <tr class="border-b last:border-0 hover:bg-slate-50">
                    <td class="p-3 font-medium"><?= htmlspecialchars($r['name']) ?></td>
                    <td class="p-3"><?= htmlspecialchars($r['contact_person'] ?: '-') ?></td>
                    <td class="p-3"><?= htmlspecialchars($r['phone'] ?: '-') ?></td>
                    <td class="p-3"><?= htmlspecialchars($r['email'] ?: '-') ?></td>
                    <td class="p-3"><?= htmlspecialchars($r['city'] ?: '-') ?></td>
                    <td class="p-3 text-center">
                      <?php if ($r['status']==='active'): ?>
                        <span class="badge badge-green"><i data-lucide="check"></i> Active</span>
                      <?php else: ?>
                        <span class="badge badge-amber"><i data-lucide="pause"></i> Inactive</span>
                      <?php endif; ?>
                    </td>
                    <td class="p-3 text-right">
                      <a class="btn" href="suppliers.php?action=edit&id=<?= (int)$r['id'] ?>"><i data-lucide="pencil"></i> Edit</a>
                      <form class="inline" method="post" action="suppliers.php?action=delete" onsubmit="return confirm('Delete this supplier?')">
                        <input type="hidden" name="csrf" value="<?= $CSRF ?>">
                        <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                        <button class="btn btn-danger" type="submit"><i data-lucide="trash-2"></i> Delete</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
                <?php if (!$rows): ?>
                  <tr><td colspan="7" class="p-6 text-center text-slate-500">No suppliers found.</td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>

          <!-- Pagination -->
          <?php
            $pages = max(1, (int)ceil($total / $perPage));
            if ($pages > 1):
          ?>
          <div class="mt-4 flex items-center justify-between text-sm">
            <div>Showing <?= count($rows) ?> of <?= number_format($total) ?></div>
            <div class="flex gap-2">
              <?php for ($i=1; $i <= $pages; $i++): 
                $qs = $_GET; $qs['page']=$i; $url='?'.http_build_query($qs);
              ?>
                <a class="btn <?= $i===$page?'dept-btn active':'' ?>" href="<?= $url ?>"><?= $i ?></a>
              <?php endfor; ?>
            </div>
          </div>
          <?php endif; ?>

        <?php endif; ?>

        <!-- Create / Edit form -->
        <?php if ($action === 'create' || $action === 'edit'): 
          $s = $editSupplier ?? ['id'=>0,'name'=>'','contact_person'=>'','phone'=>'','email'=>'','address'=>'','city'=>'','province'=>'','postal_code'=>'','status'=>'active','notes'=>''];
        ?>
          <div class="card p-6 max-w-3xl">
            <form method="post" action="suppliers.php?action=<?= $action ?>">
              <input type="hidden" name="csrf" value="<?= $CSRF ?>">
              <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">

              <div class="grid md:grid-cols-2 gap-4">
                <div>
                  <label class="block text-sm mb-1">Supplier Name<span class="text-rose-600">*</span></label>
                  <input name="name" class="input" required value="<?= htmlspecialchars($s['name']) ?>"/>
                </div>
                <div>
                  <label class="block text-sm mb-1">Contact Person</label>
                  <input name="contact_person" class="input" value="<?= htmlspecialchars($s['contact_person']) ?>"/>
                </div>
                <div>
                  <label class="block text-sm mb-1">Phone</label>
                  <input name="phone" class="input" value="<?= htmlspecialchars($s['phone']) ?>"/>
                </div>
                <div>
                  <label class="block text-sm mb-1">Email</label>
                  <input name="email" type="email" class="input" value="<?= htmlspecialchars($s['email']) ?>"/>
                </div>
                <div class="md:col-span-2">
                  <label class="block text-sm mb-1">Address</label>
                  <input name="address" class="input" value="<?= htmlspecialchars($s['address']) ?>"/>
                </div>
                <div>
                  <label class="block text-sm mb-1">City</label>
                  <input name="city" class="input" value="<?= htmlspecialchars($s['city']) ?>"/>
                </div>
                <div>
                  <label class="block text-sm mb-1">Province/State</label>
                  <input name="province" class="input" value="<?= htmlspecialchars($s['province']) ?>"/>
                </div>
                <div>
                  <label class="block text-sm mb-1">Postal Code</label>
                  <input name="postal_code" class="input" value="<?= htmlspecialchars($s['postal_code']) ?>"/>
                </div>
                <div>
                  <label class="block text-sm mb-1">Status</label>
                  <select name="status" class="input">
                    <option value="active" <?= $s['status']==='active'?'selected':'' ?>>Active</option>
                    <option value="inactive" <?= $s['status']==='inactive'?'selected':'' ?>>Inactive</option>
                  </select>
                </div>
                <div class="md:col-span-2">
                  <label class="block text-sm mb-1">Notes</label>
                  <textarea name="notes" rows="3" class="input"><?= htmlspecialchars($s['notes']) ?></textarea>
                </div>
              </div>

              <div class="mt-4 flex items-center justify-between">
                <a class="btn" href="suppliers.php"><i data-lucide="chevron-left"></i> Back</a>
                <div class="flex gap-2">
                  <?php if ($action==='edit'): ?>
                    <form method="post" action="suppliers.php?action=delete" onsubmit="return confirm('Delete this supplier?')">
                      <input type="hidden" name="csrf" value="<?= $CSRF ?>">
                      <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                      <button class="btn btn-danger" type="submit"><i data-lucide="trash-2"></i> Delete</button>
                    </form>
                  <?php endif; ?>
                  <button class="btn btn-primary" type="submit">
                    <i data-lucide="save"></i> <?= $action==='edit'?'Update Supplier':'Create Supplier' ?>
                  </button>
                </div>
              </div>
            </form>
          </div>
        <?php endif; ?>
      </section>
    </main>

    <!-- Footer -->
    <footer class="border-t border-slate-200 dark:border-slate-800">
      <div class="max-w-7xl mx-auto px-4 md:px-6 py-8 text-sm opacity-70">
        © <?= date('Y') ?> Lafayette Sweets — All rights reserved.
      </div>
    </footer>
  </div>

  <script>
    document.getElementById('menuBtn')?.addEventListener('click', () => {
      document.getElementById('mobileMenu')?.classList.toggle('hidden');
    });
    window.addEventListener('load', () => { if (window.lucide) lucide.createIcons(); });
  </script>
</body>
</html>
