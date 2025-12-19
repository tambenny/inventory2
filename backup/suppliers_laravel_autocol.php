<?php
@session_start();

// ---- CONFIG ----
$DB_HOST = getenv('DB_HOST') ?: '127.0.0.1';
$DB_NAME = getenv('DB_NAME') ?: 'Laravel';
$DB_USER = getenv('DB_USER') ?: 'benny_ls';
$DB_PASS = getenv('DB_PASS') ?: 'Ben@ls123';
$DB_CHARSET = 'utf8mb4';

$user_name = $_SESSION['user_name'] ?? null;

if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
$CSRF = $_SESSION['csrf'];
function check_csrf(){
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf']) || $_POST['csrf'] !== ($_SESSION['csrf'] ?? '')) {
      http_response_code(400);
      exit('Invalid CSRF token.');
    }
  }
}

$dsn = "mysql:host=$DB_HOST;dbname=$DB_NAME;charset=$DB_CHARSET";
$options = [
  PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
  PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  PDO::ATTR_EMULATE_PREPARES => false,
];
try { $pdo = new PDO($dsn, $DB_USER, $DB_PASS, $options); }
catch(Throwable $e){
  http_response_code(500);
  echo "<h2 style='font-family:system-ui'>DB connection failed.</h2><pre>".htmlspecialchars($e->getMessage())."</pre>";
  exit;
}

// Figure out which columns actually exist in `suppliers`
$existingCols = [];
try {
  $colsStmt = $pdo->query("SHOW COLUMNS FROM `suppliers`");
  foreach ($colsStmt as $row) { $existingCols[$row['Field']] = true; }
} catch (Throwable $e) {
  $existingCols = [];
}

// column aliases to avoid reserved words / mismatches
$aliases = [
  'desc' => 'description',        // if your table uses `description` instead of `desc`
  'is_prefered' => 'is_preferred' // in case the column is spelled this way in DB
];

$action = $_GET['action'] ?? 'list';
$flash  = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);

function g($key,$default=''){ return isset($_GET[$key]) ? trim((string)$_GET[$key]) : $default; }
function p($key,$default=''){ return isset($_POST[$key]) ? trim((string)$_POST[$key]) : $default; }
function redirect($url){ header("Location: $url"); exit; }
function bool01($v){ return ($v==='1' || $v==1 || $v==='on' || $v==='true') ? 1 : 0; }

// Build field set from POST
function collectFields(){
  return [
    'supplier_code'     => p('supplier_code'),
    'company_name'      => p('company_name'),
    'contact_person_id' => p('contact_person_id'),
    'main_phone'        => p('main_phone'),
    'website'           => p('website'),
    'fax'               => p('fax'),
    'main_email'        => p('main_email'),
    'category'          => p('category'),
    'status'            => p('status') ?: 'active',
    'rating'            => p('rating') !== '' ? (float)p('rating') : null,
    'credit_limit'      => p('credit_limit') !== '' ? (float)p('credit_limit') : null,
    'payment_terms'     => p('payment_terms'),
    'desc'              => p('desc'), // may map to `description`
    'is_prefered'       => bool01(p('is_prefered')), // may map to `is_preferred`
    'address_line1'     => p('address_line1'),
    'address_line2'     => p('address_line2'),
    'city'              => p('city'),
    'province'          => p('province'),
    'country'           => p('country'),
    'postal_code'       => p('postal_code'),
  ];
}

// Filter/massage fields to only include columns that exist in DB, applying aliases
function adaptToDb($fields, $existingCols, $aliases){
  $out = [];
  foreach ($fields as $k => $v){
    if (isset($existingCols[$k])) {
      $out[$k] = $v;
      continue;
    }
    if (isset($aliases[$k]) && isset($existingCols[$aliases[$k]])) {
      $out[$aliases[$k]] = $v;
    }
  }
  return $out;
}

// Render helper: get value from either original or alias
function valOrAlias($arr, $key, $aliases){
  if (isset($arr[$key])) return $arr[$key];
  if (isset($aliases[$key]) && isset($arr[$aliases[$key]])) return $arr[$aliases[$key]];
  return '';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  if ($action === 'create' || $action === 'edit') {
    $supplier_id = (int)($_POST['supplier_id'] ?? 0);
    $fields = collectFields();

    $errors = [];
    if (($fields['company_name'] ?? '') === '') $errors[] = 'Company name is required';
    if (($fields['main_email'] ?? '') && !filter_var($fields['main_email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Invalid email address';
    if (!in_array(($fields['status'] ?? 'active'), ['active','inactive','pending','suspended'], true)) $fields['status'] = 'active';

    if ($errors){
      $_SESSION['flash'] = ['type'=>'error','msg'=>implode('<br>', $errors)];
      $back = $action==='edit' ? ('suppliers_laravel_autocol.php?action=edit&id='.$supplier_id) : 'suppliers_laravel_autocol.php?action=create';
      redirect($back);
    }

    // trim field-set to DB columns (map aliases where needed)
    $dbFields = adaptToDb($fields, $existingCols, $aliases);

    if ($action === 'create') {
      $cols = array_keys($dbFields);
      $quoted = array_map(function($c){ return '`'.str_replace('`','``',$c).'`'; }, $cols);
      $placeholders = implode(',', array_fill(0, count($cols), '?'));
      $sql = "INSERT INTO `suppliers` (".implode(',', $quoted).") VALUES ($placeholders)";
      $stmt = $pdo->prepare($sql);
      $stmt->execute(array_values($dbFields));
      $_SESSION['flash'] = ['type'=>'ok','msg'=>'Supplier created'];
      redirect('suppliers_laravel_autocol.php');
    } else {
      $cols = array_keys($dbFields);
      $assign = implode(',', array_map(function($c){ return '`'.str_replace('`','``',$c).'`=?'; }, $cols));
      $sql = "UPDATE `suppliers` SET $assign WHERE `supplier_id`=?";
      $stmt = $pdo->prepare($sql);
      $vals = array_values($dbFields); $vals[] = $supplier_id;
      $stmt->execute($vals);
      $_SESSION['flash'] = ['type'=>'ok','msg'=>'Supplier updated'];
      redirect('suppliers_laravel_autocol.php');
    }
  }

  if ($action === 'delete') {
    $supplier_id = (int)($_POST['supplier_id'] ?? 0);
    if ($supplier_id > 0) {
      $pdo->prepare("DELETE FROM `suppliers` WHERE `supplier_id`=?")->execute([$supplier_id]);
      $_SESSION['flash'] = ['type'=>'ok','msg'=>'Supplier deleted'];
    }
    redirect('suppliers_laravel_autocol.php');
  }
}

$editRow = null;
if ($action === 'edit') {
  $id = (int)($_GET['id'] ?? 0);
  $stmt = $pdo->prepare("SELECT * FROM `suppliers` WHERE `supplier_id`=?");
  $stmt->execute([$id]);
  $editRow = $stmt->fetch() ?: null;
  if (!$editRow){ $_SESSION['flash']=['type'=>'error','msg'=>'Supplier not found']; redirect('suppliers_laravel_autocol.php'); }
}

$search = g('q','');
$status = g('status','');
$perPage = max(5, (int)g('pp', 10));
$page = max(1, (int)g('page', 1));
$offset = ($page-1)*$perPage;
$where = []; $params = [];
if ($search!==''){
  $where[] = "(`company_name` LIKE ? OR `supplier_code` LIKE ? OR `main_email` LIKE ? OR `main_phone` LIKE ? OR `city` LIKE ?)";
  $like = '%'.$search.'%'; array_push($params,$like,$like,$like,$like,$like);
}
if ($status!==''){ $where[] = "`status` = ?"; $params[] = $status; }
$whereSql = $where ? ('WHERE '.implode(' AND ', $where)) : '';

$activeCount   = (int)$pdo->query("SELECT COUNT(*) FROM `suppliers` WHERE `status`='active'")->fetchColumn();
$inactiveCount = (int)$pdo->query("SELECT COUNT(*) FROM `suppliers` WHERE `status`='inactive'")->fetchColumn();
$totalCount    = (int)$pdo->query("SELECT COUNT(*) FROM `suppliers`")->fetchColumn();

$stmt = $pdo->prepare("SELECT * FROM `suppliers` $whereSql ORDER BY `company_name` ASC LIMIT $perPage OFFSET $offset");
$stmt->execute($params);
$rows = $stmt->fetchAll();
$stmt = $pdo->prepare("SELECT COUNT(*) FROM `suppliers` $whereSql");
$stmt->execute($params);
$totalFiltered = (int)$stmt->fetchColumn();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Lafayette Inventory — Suppliers (Auto Columns)</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <script src="https://unpkg.com/lucide@0.475.0/dist/umd/lucide.js"></script>
  <style>
    .glass{backdrop-filter:blur(10px);background:rgba(255,255,255,.7)}
    .gradient-bar{background:linear-gradient(135deg,#3b82f6,#06b6d4);box-shadow:0 8px 20px rgba(2,6,23,.15)}
    .card{background:#fff;border-radius:1rem;box-shadow:0 12px 24px rgba(2,6,23,.06),0 2px 8px rgba(2,6,23,.08)}
    .dept-btn{display:inline-flex;align-items:center;gap:.5rem;padding:.5rem .75rem;border-radius:.75rem;font-weight:600}
    .dept-btn:hover{background:#e2e8f0}
    .sub-nav{display:flex;gap:.5rem;flex-wrap:wrap}
    .sub-nav-btn{padding:.5rem .75rem;border-radius:.75rem;border:1px solid rgba(148,163,184,.35);font-weight:600}
    .sub-nav-btn:hover{background:#e2e8f0}
    .table-head th{font-size:.75rem;font-weight:700;letter-spacing:.02em;color:#64748b}
    .input{width:100%;border:1px solid #cbd5e1;border-radius:.75rem;padding:.5rem .75rem;background:#fff}
    .btn{display:inline-flex;align-items:center;gap:.5rem;border-radius:.75rem;padding:.5rem .75rem;font-weight:600;border:1px solid #cbd5e1;background:#fff}
    .btn:hover{background:#e2e8f0}
    .btn-primary{background:#0f172a;color:#fff;border-color:#0f172a}
    .btn-primary:hover{opacity:.9}
    .btn-danger{background:#dc2626;color:#fff;border-color:#dc2626}
    .btn-danger:hover{opacity:.9}
    .badge{display:inline-flex;align-items:center;gap:.25rem;border-radius:9999px;padding:.25rem .5rem;font-size:.75rem}
    .badge-green{background:#dcfce7;color:#166534}
    .badge-slate{background:#e2e8f0;color:#334155}
  </style>
</head>
<body class="bg-slate-50 min-h-screen">
  <div class="min-h-screen flex flex-col">
    <header class="sticky top-0 z-50 glass border-b border-slate-200">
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
            <a href="/po.php" class="dept-btn"><i data-lucide="shopping-cart"></i><span>Procurement</span></a>
            <a href="/production.php" class="dept-btn"><i data-lucide="factory"></i><span>Production</span></a>
            <a href="/logistics.php" class="dept-btn"><i data-lucide="truck"></i><span>Logistics</span></a>
            <a href="/accounting.php" class="dept-btn"><i data-lucide="file-text"></i><span>Accounting</span></a>
          </nav>
        </div>
      </div>
    </header>

    <div class="border-b border-slate-200 bg-white/80 backdrop-blur">
      <div class="max-w-7xl mx-auto px-4 md:px-6 py-3">
        <div class="sub-nav">
          <a href="/items.php" class="sub-nav-btn"><i data-lucide="package"></i> <span>Items</span></a>
          <a href="/suppliers_laravel_autocol.php" class="sub-nav-btn" style="background:#2563eb;color:#fff"><i data-lucide="truck"></i> <span>Suppliers</span></a>
          <a href="/po.php" class="sub-nav-btn"><i data-lucide="file-text"></i> <span>Purchase Orders</span></a>
          <a href="/receiving.php" class="sub-nav-btn"><i data-lucide="scan-line"></i> <span>Receiving</span></a>
          <a href="/reports.php" class="sub-nav-btn"><i data-lucide="chart-bar"></i> <span>Reports</span></a>
        </div>
      </div>
    </div>

    <main class="flex-1">
      <section class="max-w-7xl mx-auto px-4 md:px-6 py-6">

        <?php if ($flash): ?>
          <div class="mb-4 card p-4 <?= $flash['type']==='ok' ? 'border-l-4 border-green-500' : 'border-l-4 border-rose-500' ?>">
            <div class="flex items-center gap-2">
              <i data-lucide="<?= $flash['type']==='ok' ? 'check-circle' : 'alert-triangle' ?>"></i>
              <div class="font-semibold"><?= $flash['type']==='ok' ? 'Success' : 'Error' ?></div>
            </div>
            <div class="mt-1 text-sm opacity-80"><?= $flash['msg'] ?></div>
          </div>
        <?php endif; ?>

        <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-4 mb-6">
          <div class="card p-4"><div class="text-sm text-slate-500">Active Suppliers</div><div class="mt-1 text-2xl font-bold"><?= number_format($activeCount) ?></div></div>
          <div class="card p-4"><div class="text-sm text-slate-500">Inactive Suppliers</div><div class="mt-1 text-2xl font-bold"><?= number_format($inactiveCount) ?></div></div>
          <div class="card p-4"><div class="text-sm text-slate-500">Total</div><div class="mt-1 text-2xl font-bold"><?= number_format($totalCount) ?></div></div>
        </div>

        <div class="card p-4 mb-6">
          <form class="grid md:grid-cols-4 gap-3" method="get" action="suppliers_laravel_autocol.php">
            <input type="hidden" name="action" value="list">
            <div class="md:col-span-2"><input class="input" type="text" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search company, code, email, phone, city"></div>
            <div>
              <select class="input" name="status">
                <option value="">All Status</option>
                <option value="active"   <?= $status==='active'?'selected':'' ?>>Active</option>
                <option value="inactive" <?= $status==='inactive'?'selected':'' ?>>Inactive</option>
                <option value="pending"  <?= $status==='pending'?'selected':'' ?>>Pending</option>
                <option value="suspended"<?= $status==='suspended'?'selected':'' ?>>Suspended</option>
              </select>
            </div>
            <div class="flex gap-2">
              <button class="btn" type="submit"><i data-lucide="search"></i> Filter</button>
              <a class="btn" href="suppliers_laravel_autocol.php"><i data-lucide="x"></i> Clear</a>
              <a class="btn btn-primary ml-auto" href="suppliers_laravel_autocol.php?action=create"><i data-lucide="user-plus"></i> New Supplier</a>
            </div>
          </form>
        </div>

        <?php if ($action === 'list'): ?>
        <div class="card p-0 overflow-x-auto">
          <table class="min-w-[1100px] w-full">
            <thead class="table-head">
              <tr>
                <th class="text-left p-3">Code</th>
                <th class="text-left p-3">Company</th>
                <th class="text-left p-3">Email</th>
                <th class="text-left p-3">Phone</th>
                <th class="text-left p-3">City</th>
                <th class="text-center p-3">Preferred</th>
                <th class="text-center p-3">Status</th>
                <th class="text-right p-3">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach($rows as $r): ?>
              <tr class="border-b last:border-0 hover:bg-slate-50">
                <td class="p-3 font-mono"><?= htmlspecialchars($r['supplier_code'] ?: '-') ?></td>
                <td class="p-3 font-medium"><?= htmlspecialchars($r['company_name']) ?></td>
                <td class="p-3"><?= htmlspecialchars($r['main_email'] ?: '-') ?></td>
                <td class="p-3"><?= htmlspecialchars($r['main_phone'] ?: '-') ?></td>
                <td class="p-3"><?= htmlspecialchars($r['city'] ?: '-') ?></td>
                <td class="p-3 text-center">
                  <?php 
                    $pref = isset($r['is_prefered']) ? $r['is_prefered'] : (isset($r['is_preferred']) ? $r['is_preferred'] : 0);
                    if (!empty($pref)): ?>
                    <span class="badge badge-green"><i data-lucide="star"></i> Yes</span>
                  <?php else: ?>
                    <span class="badge badge-slate">No</span>
                  <?php endif; ?>
                </td>
                <td class="p-3 text-center">
                  <?php if (($r['status'] ?? 'active')==='active'): ?>
                    <span class="badge badge-green"><i data-lucide="check"></i> Active</span>
                  <?php else: ?>
                    <span class="badge badge-slate"><?= htmlspecialchars(ucfirst($r['status'] ?: 'inactive')) ?></span>
                  <?php endif; ?>
                </td>
                <td class="p-3 text-right">
                  <a class="btn" href="suppliers_laravel_autocol.php?action=edit&id=<?= (int)$r['supplier_id'] ?>"><i data-lucide="pencil"></i> Edit</a>
                  <form class="inline" method="post" action="suppliers_laravel_autocol.php?action=delete" onsubmit="return confirm('Delete this supplier?')">
                    <input type="hidden" name="csrf" value="<?= $CSRF ?>">
                    <input type="hidden" name="supplier_id" value="<?= (int)$r['supplier_id'] ?>">
                    <button class="btn btn-danger" type="submit"><i data-lucide="trash-2"></i> Delete</button>
                  </form>
                </td>
              </tr>
              <?php endforeach; ?>
              <?php if (!$rows): ?>
              <tr><td colspan="8" class="p-6 text-center text-slate-500">No suppliers found.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>

        <?php
        $pages = max(1, (int)ceil($totalFiltered / $perPage));
        if ($pages > 1):
        ?>
        <div class="mt-4 flex items-center justify-between text-sm">
          <div>Showing <?= count($rows) ?> of <?= number_format($totalFiltered) ?></div>
          <div class="flex gap-2">
            <?php for ($i=1; $i <= $pages; $i++):
              $qs = $_GET; $qs['page']=$i; $url='?'.http_build_query($qs);
            ?>
              <a class="btn <?= $i===$page?'btn-primary':'' ?>" href="<?= $url ?>"><?= $i ?></a>
            <?php endfor; ?>
          </div>
        </div>
        <?php endif; ?>
        <?php endif; ?>

        <?php if ($action==='create' || $action==='edit'):
          $s = $editRow ?? [
            'supplier_id'      => 0,
            'supplier_code'    => '',
            'company_name'     => '',
            'contact_person_id'=> '',
            'main_phone'       => '',
            'website'          => '',
            'fax'              => '',
            'main_email'       => '',
            'category'         => '',
            'status'           => 'active',
            'rating'           => '',
            'credit_limit'     => '',
            'payment_terms'    => '',
            'desc'             => '',
            'is_prefered'      => 0,
            'address_line1'    => '',
            'address_line2'    => '',
            'city'             => '',
            'province'         => '',
            'country'          => '',
            'postal_code'      => ''
          ];
          $descVal = htmlspecialchars(valOrAlias($s, 'desc', $aliases));
          $isPref  = valOrAlias($s, 'is_prefered', $aliases);
        ?>
        <div class="card p-6">
          <form method="post" action="suppliers_laravel_autocol.php?action=<?= $action ?>">
            <input type="hidden" name="csrf" value="<?= $CSRF ?>">
            <input type="hidden" name="supplier_id" value="<?= (int)$s['supplier_id'] ?>">

            <h2 class="text-lg font-semibold mb-4"><?= $action==='edit' ? 'Edit Supplier' : 'New Supplier' ?></h2>

            <div class="grid md:grid-cols-3 gap-4">
              <div><label class="block text-sm mb-1">Supplier Code</label><input class="input" name="supplier_code" value="<?= htmlspecialchars($s['supplier_code']) ?>"></div>
              <div class="md:col-span-2"><label class="block text-sm mb-1">Company Name <span class="text-rose-600">*</span></label><input class="input" name="company_name" required value="<?= htmlspecialchars($s['company_name']) ?>"></div>

              <div><label class="block text-sm mb-1">Contact Person ID</label><input class="input" name="contact_person_id" value="<?= htmlspecialchars($s['contact_person_id']) ?>"></div>
              <div><label class="block text-sm mb-1">Main Phone</label><input class="input" name="main_phone" value="<?= htmlspecialchars($s['main_phone']) ?>"></div>
              <div><label class="block text-sm mb-1">Main Email</label><input class="input" type="email" name="main_email" value="<?= htmlspecialchars($s['main_email']) ?>"></div>

              <div><label class="block text-sm mb-1">Website</label><input class="input" name="website" value="<?= htmlspecialchars($s['website']) ?>"></div>
              <div><label class="block text-sm mb-1">Fax</label><input class="input" name="fax" value="<?= htmlspecialchars($s['fax']) ?>"></div>
              <div><label class="block text-sm mb-1">Category</label><input class="input" name="category" value="<?= htmlspecialchars($s['category']) ?>"></div>

              <div><label class="block text-sm mb-1">Status</label>
                <select class="input" name="status">
                  <?php $opts=['active','inactive','pending','suspended']; foreach($opts as $opt): ?>
                  <option value="<?= $opt ?>" <?= ($s['status']??'')===$opt?'selected':'' ?>><?= ucfirst($opt) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div><label class="block text-sm mb-1">Rating</label><input class="input" type="number" step="0.1" name="rating" value="<?= htmlspecialchars((string)$s['rating']) ?>"></div>
              <div><label class="block text-sm mb-1">Credit Limit</label><input class="input" type="number" step="0.01" name="credit_limit" value="<?= htmlspecialchars((string)$s['credit_limit']) ?>"></div>

              <div><label class="block text-sm mb-1">Payment Terms</label><input class="input" name="payment_terms" value="<?= htmlspecialchars($s['payment_terms']) ?>"></div>
              <div class="md:col-span-2"><label class="block text-sm mb-1">Description</label><input class="input" name="desc" value="<?= $descVal ?>"></div>

              <div class="flex items-center gap-2"><input type="checkbox" id="is_prefered" name="is_prefered" <?= !empty($isPref) ? 'checked' : '' ?>><label for="is_prefered">Preferred Supplier</label></div>

              <div class="md:col-span-2"><label class="block text-sm mb-1">Address Line 1</label><input class="input" name="address_line1" value="<?= htmlspecialchars($s['address_line1']) ?>"></div>
              <div class="md:col-span-2"><label class="block text-sm mb-1">Address Line 2</label><input class="input" name="address_line2" value="<?= htmlspecialchars($s['address_line2']) ?>"></div>

              <div><label class="block text-sm mb-1">City</label><input class="input" name="city" value="<?= htmlspecialchars($s['city']) ?>"></div>
              <div><label class="block text-sm mb-1">Province/State</label><input class="input" name="province" value="<?= htmlspecialchars($s['province']) ?>"></div>
              <div><label class="block text-sm mb-1">Country</label><input class="input" name="country" value="<?= htmlspecialchars($s['country']) ?>"></div>
              <div><label class="block text-sm mb-1">Postal Code</label><input class="input" name="postal_code" value="<?= htmlspecialchars($s['postal_code']) ?>"></div>
            </div>

            <div class="mt-4 flex items-center justify-between">
              <a class="btn" href="suppliers_laravel_autocol.php"><i data-lucide="chevron-left"></i> Back</a>
              <div class="flex gap-2">
                <?php if ($action==='edit'): ?>
                  <form method="post" action="suppliers_laravel_autocol.php?action=delete" onsubmit="return confirm('Delete this supplier?')" class="inline">
                    <input type="hidden" name="csrf" value="<?= $CSRF ?>">
                    <input type="hidden" name="supplier_id" value="<?= (int)$s['supplier_id'] ?>">
                    <button class="btn btn-danger" type="submit"><i data-lucide="trash-2"></i> Delete</button>
                  </form>
                <?php endif; ?>
                <button class="btn btn-primary" type="submit"><i data-lucide="save"></i> <?= $action==='edit'?'Update Supplier':'Create Supplier' ?></button>
              </div>
            </div>
          </form>
        </div>
        <?php endif; ?>

      </section>
    </main>

    <footer class="border-t border-slate-200">
      <div class="max-w-7xl mx-auto px-4 md:px-6 py-8 text-sm text-slate-500">© <?= date('Y') ?> Lafayette Sweets</div>
    </footer>
  </div>

  <script>
    window.addEventListener('load', ()=>{ if (window.lucide) lucide.createIcons(); });
  </script>
</body>
</html>
