<?php
@session_start();

// ---- CONFIG (adjust if needed) ----
$DB_HOST = getenv('DB_HOST') ?: '127.0.0.1';
$DB_NAME = getenv('DB_NAME') ?: 'Laravel';
$DB_USER = getenv('DB_USER') ?: 'benny_ls';
$DB_PASS = getenv('DB_PASS') ?: 'Ben@ls123';
$DB_CHARSET = 'utf8mb4';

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

function g($key,$default=''){ return isset($_GET[$key]) ? trim((string)$_GET[$key]) : $default; }
function p($key,$default=''){ return isset($_POST[$key]) ? trim((string)$_POST[$key]) : $default; }
function redirect($url){ header("Location: $url"); exit; }
function bool01($v){ return ($v==='1' || $v==1 || $v==='on' || $v==='true') ? 1 : 0; }

$action = g('action','list');
$flash  = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);

// ---------- SUPPLIER CRUD ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();

  // Create/Update Supplier
  if ($action==='create' || $action==='edit') {
    $supplier_id = (int)($_POST['supplier_id'] ?? 0);
    $fields = [
      'supplier_code'     => p('supplier_code'),
      'company_name'      => p('company_name'),
      'contact_person_id' => p('contact_person_id') !== '' ? (int)p('contact_person_id') : null,
      'main_phone'        => p('main_phone'),
      'website'           => p('website'),
      'fax'               => p('fax'),
      'main_email'        => p('main_email'),
      'category'          => p('category'),
      'status'            => p('status') ?: 'active',
      'rating'            => p('rating') !== '' ? (float)p('rating') : null,
      'credit_limit'      => p('credit_limit') !== '' ? (float)p('credit_limit') : null,
      'payment_terms'     => p('payment_terms'),
      'description'       => p('description'),
      'is_prefered'       => bool01(p('is_prefered')),
      'address_line1'     => p('address_line1'),
      'address_line2'     => p('address_line2'),
      'city'              => p('city'),
      'province'          => p('province'),
      'country'           => p('country'),
      'postal_code'       => p('postal_code'),
    ];

    $errors = [];
    if ($fields['company_name'] === '') $errors[] = 'Company name is required';
    if ($fields['main_email'] && !filter_var($fields['main_email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Invalid main email';
    if (!in_array($fields['status'], ['active','inactive','pending','suspended'], true)) $fields['status'] = 'active';

    if ($errors){
      $_SESSION['flash'] = ['type'=>'error','msg'=>implode('<br>', $errors)];
      $back = $action==='edit' ? ('suppliers_with_staff.php?action=edit&id='.$supplier_id) : 'suppliers_with_staff.php?action=create';
      redirect($back);
    }

    $cols = array_keys($fields);
    $quotedCols = array_map(fn($c)=>'`'.str_replace('`','``',$c).'`',$cols);

    if ($action==='create') {
      $placeholders = implode(',', array_fill(0, count($cols), '?'));
      $sql = "INSERT INTO `suppliers` (".implode(',', $quotedCols).",`created_at`,`updated_at`) VALUES ($placeholders,NOW(),NOW())";
      $stmt = $pdo->prepare($sql);
      $stmt->execute(array_values($fields));
      $_SESSION['flash'] = ['type'=>'ok','msg'=>'Supplier created'];
      redirect('suppliers_with_staff.php');
    } else {
      $set = implode(',', array_map(fn($c)=>'`'.str_replace('`','``',$c).'`=?',$cols));
      $sql = "UPDATE `suppliers` SET $set, `updated_at`=NOW() WHERE `supplier_id`=?";
      $stmt = $pdo->prepare($sql);
      $vals = array_values($fields); $vals[] = (int)$supplier_id;
      $stmt->execute($vals);
      $_SESSION['flash'] = ['type'=>'ok','msg'=>'Supplier updated'];
      redirect('suppliers_with_staff.php?action=edit&id='.$supplier_id);
    }
  }

  // Delete Supplier (hard delete; change to soft if you want)
  if ($action==='delete') {
    $supplier_id = (int)($_POST['supplier_id'] ?? 0);
    if ($supplier_id>0){
      $pdo->prepare("DELETE FROM `suppliers` WHERE `supplier_id`=?")->execute([$supplier_id]);
      // Also clean up contacts
      $pdo->prepare("DELETE FROM `supplier_staff` WHERE `supplier_id`=?")->execute([$supplier_id]);
      $_SESSION['flash'] = ['type'=>'ok','msg'=>'Supplier deleted'];
    }
    redirect('suppliers_with_staff.php');
  }

  // ---------- STAFF (CONTACTS) SUB-CRUD ----------
  if ($action==='create_staff' || $action==='edit_staff') {
    $supplier_id = (int)p('supplier_id');
    $contact_person_id = (int)p('contact_person_id'); // for edit
    $fields = [
      'supplier_id' => $supplier_id,
      'first_name'  => p('first_name'),
      'last_name'   => p('last_name'),
      'office_phone'=> p('office_phone'),
      'mobile'      => p('mobile'),
      'email'       => p('email'),
      'job_title'   => p('job_title'),
      'department'  => p('department'),
      'is_primary'  => bool01(p('is_primary')),
    ];
    // Basic validation
    $errors = [];
    if ($fields['email'] && !filter_var($fields['email'], FILTER_VALIDATE_EMAIL)) $errors[]='Invalid contact email';
    if ($errors){
      $_SESSION['flash']=['type'=>'error','msg'=>implode('<br>',$errors)];
      redirect('suppliers_with_staff.php?action=edit&id='.$supplier_id);
    }

    // if setting is_primary, unset others for this supplier
    if (!empty($fields['is_primary'])){
      $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=0 WHERE `supplier_id`=?")->execute([$supplier_id]);
    }

    if ($action==='create_staff') {
      $sql = "INSERT INTO `supplier_staff`
              (`supplier_id`,`first_name`,`last_name`,`office_phone`,`mobile`,`email`,`job_title`,`department`,`is_primary`,`created_at`,`updated_at`)
              VALUES (?,?,?,?,?,?,?,?,?,NOW(),NOW())";
      $pdo->prepare($sql)->execute([
        $fields['supplier_id'],$fields['first_name'],$fields['last_name'],$fields['office_phone'],$fields['mobile'],$fields['email'],$fields['job_title'],$fields['department'],$fields['is_primary']
      ]);

      // If marked primary, update supplier.contact_person_id
      if (!empty($fields['is_primary'])){
        $newId = (int)$pdo->lastInsertId();
        $pdo->prepare("UPDATE `suppliers` SET `contact_person_id`=?, `updated_at`=NOW() WHERE `supplier_id`=?")->execute([$newId,$supplier_id]);
      }

      $_SESSION['flash']=['type'=>'ok','msg'=>'Contact added'];
      redirect('suppliers_with_staff.php?action=edit&id='.$supplier_id);
    } else {
      $sql = "UPDATE `supplier_staff`
              SET `first_name`=?,`last_name`=?,`office_phone`=?,`mobile`=?,`email`=?,`job_title`=?,`department`=?,`is_primary`=?,`updated_at`=NOW()
              WHERE `contact_person_id`=? AND `supplier_id`=?";
      $pdo->prepare($sql)->execute([
        $fields['first_name'],$fields['last_name'],$fields['office_phone'],$fields['mobile'],$fields['email'],$fields['job_title'],$fields['department'],$fields['is_primary'],
        $contact_person_id,$supplier_id
      ]);

      if (!empty($fields['is_primary'])){
        $pdo->prepare("UPDATE `suppliers` SET `contact_person_id`=?, `updated_at`=NOW() WHERE `supplier_id`=?")->execute([$contact_person_id,$supplier_id]);
      }
      $_SESSION['flash']=['type'=>'ok','msg'=>'Contact updated'];
      redirect('suppliers_with_staff.php?action=edit&id='.$supplier_id);
    }
  }

  if ($action==='delete_staff') {
    $supplier_id = (int)p('supplier_id');
    $contact_person_id = (int)p('contact_person_id');
    $pdo->prepare("DELETE FROM `supplier_staff` WHERE `contact_person_id`=? AND `supplier_id`=?")->execute([$contact_person_id,$supplier_id]);
    $_SESSION['flash']=['type'=>'ok','msg'=>'Contact deleted'];
    redirect('suppliers_with_staff.php?action=edit&id='.$supplier_id);
  }
}

// Fetch edit row if needed
$editRow = null;
if ($action==='edit') {
  $id = (int)g('id',0);
  $stmt = $pdo->prepare("SELECT * FROM `suppliers` WHERE `supplier_id`=?");
  $stmt->execute([$id]);
  $editRow = $stmt->fetch() ?: null;
  if (!$editRow){
    $_SESSION['flash']=['type'=>'error','msg'=>'Supplier not found'];
    redirect('suppliers_with_staff.php');
  }
}

// Listing filters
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

// Simple counters
$activeCount   = (int)$pdo->query("SELECT COUNT(*) FROM `suppliers` WHERE `status`='active'")->fetchColumn();
$inactiveCount = (int)$pdo->query("SELECT COUNT(*) FROM `suppliers` WHERE `status`='inactive'")->fetchColumn();
$totalCount    = (int)$pdo->query("SELECT COUNT(*) FROM `suppliers`")->fetchColumn();

// List
$stmt = $pdo->prepare("SELECT * FROM `suppliers` $whereSql ORDER BY `company_name` ASC LIMIT $perPage OFFSET $offset");
$stmt->execute($params);
$rows = $stmt->fetchAll();
$stmt = $pdo->prepare("SELECT COUNT(*) FROM `suppliers` $whereSql");
$stmt->execute($params);
$totalFiltered = (int)$stmt->fetchColumn();

// Contacts for edit view
$contacts = [];
if ($action==='edit' && $editRow){
  $st = $pdo->prepare("SELECT * FROM `supplier_staff` WHERE `supplier_id`=? ORDER BY `is_primary` DESC, `first_name` ASC");
  $st->execute([(int)$editRow['supplier_id']]);
  $contacts = $st->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Lafayette Inventory — Suppliers & Contacts</title>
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

    .sub-nav{display:flex;gap:.25rem;flex-wrap:wrap}
.sub-nav-btn{
  padding:.25rem .5rem;      /* smaller padding */
  border-radius:.5rem;       /* slightly tighter corners */
  border:1px solid rgba(148,163,184,.35);
  font-weight:600;
  font-size:.85rem;          /* smaller text */
  line-height:1.1;
}
.sub-nav-btn:hover{background:#e2e8f0}
.btn-sm { padding:.25rem .5rem; font-size:.85rem; border-radius:.5rem }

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
            <a href="#" class="dept-btn"><i data-lucide="layout-dashboard"></i><span>Overview</span></a>
            <a href="#" class="dept-btn"><i data-lucide="boxes"></i><span>Inventory</span></a>
            <a href="#" class="dept-btn"><i data-lucide="shopping-cart"></i><span>Procurement</span></a>
            <a href="#" class="dept-btn"><i data-lucide="factory"></i><span>Production</span></a>
            <a href="#" class="dept-btn"><i data-lucide="truck"></i><span>Logistics</span></a>
            <a href="#" class="dept-btn"><i data-lucide="file-text"></i><span>Accounting</span></a>
          </nav>
        </div>
      </div>
    </header>

    <div class="border-b border-slate-200 bg-white/80 backdrop-blur">
      <div class="max-w-7xl mx-auto px-4 md:px-6 py-3">
        <div class="sub-nav">
          <a href="#" class="sub-nav-btn"><i data-lucide="package"></i> <span>Items</span></a>
          <a href="suppliers_with_staff.php" class="sub-nav-btn" style="background:#2563eb;color:#fff"><i data-lucide="truck"></i> <span>Suppliers</span></a>
          <a href="#" class="sub-nav-btn"><i data-lucide="file-text"></i> <span>Purchase Orders</span></a>
          <a href="#" class="sub-nav-btn"><i data-lucide="scan-line"></i> <span>Receiving</span></a>
          <a href="#" class="sub-nav-btn"><i data-lucide="chart-bar"></i> <span>Reports</span></a>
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

        <?php if ($action === 'list'): ?>
          <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-4 mb-6">
            <div class="card p-4"><div class="text-sm text-slate-500">Active Suppliers</div><div class="mt-1 text-2xl font-bold"><?= number_format($activeCount) ?></div></div>
            <div class="card p-4"><div class="text-sm text-slate-500">Inactive Suppliers</div><div class="mt-1 text-2xl font-bold"><?= number_format($inactiveCount) ?></div></div>
            <div class="card p-4"><div class="text-sm text-slate-500">Total</div><div class="mt-1 text-2xl font-bold"><?= number_format($totalCount) ?></div></div>
          </div>

          <div class="card p-4 mb-6">
            <form class="grid md:grid-cols-4 gap-3" method="get" action="suppliers_with_staff.php">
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
                <a class="btn" href="suppliers_with_staff.php"><i data-lucide="x"></i> Clear</a>
                <a class="btn btn-primary ml-auto" href="suppliers_with_staff.php?action=create"><i data-lucide="user-plus"></i> New Supplier</a>
              </div>
            </form>
          </div>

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
                    <?php if (!empty($r['is_prefered'])): ?>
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
                    <a class="btn" href="suppliers_with_staff.php?action=edit&id=<?= (int)$r['supplier_id'] ?>"><i data-lucide="pencil"></i> Edit</a>
                    <form class="inline" method="post" action="suppliers_with_staff.php?action=delete" onsubmit="return confirm('Delete this supplier and contacts?')">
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
            'description'      => '',
            'is_prefered'      => 0,
            'address_line1'    => '',
            'address_line2'    => '',
            'city'             => '',
            'province'         => '',
            'country'          => '',
            'postal_code'      => ''
          ];
        ?>
        <div class="card p-6">
          <form method="post" action="suppliers_with_staff.php?action=<?= $action ?>">
            <input type="hidden" name="csrf" value="<?= $CSRF ?>">
            <input type="hidden" name="supplier_id" value="<?= (int)$s['supplier_id'] ?>">

            <h2 class="text-lg font-semibold mb-4"><?= $action==='edit' ? 'Edit Supplier' : 'New Supplier' ?></h2>

            <div class="grid md:grid-cols-3 gap-4">
              <div><label class="block text-sm mb-1">Supplier Code</label><input class="input" name="supplier_code" value="<?= htmlspecialchars($s['supplier_code']) ?>"></div>
              <div class="md:col-span-2"><label class="block text-sm mb-1">Company Name <span class="text-rose-600">*</span></label><input class="input" name="company_name" required value="<?= htmlspecialchars($s['company_name']) ?>"></div>

              <div><label class="block text-sm mb-1">Contact Person ID</label><input class="input" name="contact_person_id" value="<?= htmlspecialchars((string)$s['contact_person_id']) ?>"></div>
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
              <div class="md:col-span-2"><label class="block text-sm mb-1">Description</label><input class="input" name="description" value="<?= htmlspecialchars($s['description']) ?>"></div>

              <div class="flex items-center gap-2"><input type="checkbox" id="is_prefered" name="is_prefered" <?= !empty($s['is_prefered']) ? 'checked' : '' ?>><label for="is_prefered">Preferred Supplier</label></div>

              <div class="md:col-span-2"><label class="block text-sm mb-1">Address Line 1</label><input class="input" name="address_line1" value="<?= htmlspecialchars($s['address_line1']) ?>"></div>
              <div class="md:col-span-2"><label class="block text-sm mb-1">Address Line 2</label><input class="input" name="address_line2" value="<?= htmlspecialchars($s['address_line2']) ?>"></div>

              <div><label class="block text-sm mb-1">City</label><input class="input" name="city" value="<?= htmlspecialchars($s['city']) ?>"></div>
              <div><label class="block text-sm mb-1">Province/State</label><input class="input" name="province" value="<?= htmlspecialchars($s['province']) ?>"></div>
              <div><label class="block text-sm mb-1">Country</label><input class="input" name="country" value="<?= htmlspecialchars($s['country']) ?>"></div>
              <div><label class="block text-sm mb-1">Postal Code</label><input class="input" name="postal_code" value="<?= htmlspecialchars($s['postal_code']) ?>"></div>
            </div>

            <div class="mt-4 flex items-center justify-between">
              <a class="btn" href="suppliers_with_staff.php"><i data-lucide="chevron-left"></i> Back</a>
              <div class="flex gap-2">
                <?php if ($action==='edit'): ?>
                  <form method="post" action="suppliers_with_staff.php?action=delete" onsubmit="return confirm('Delete this supplier and contacts?')" class="inline">
                    <input type="hidden" name="csrf" value="<?= $CSRF ?>">
                    <input type="hidden" name="supplier_id" value="<?= (int)$s['supplier_id'] ?>">
                    <button class="btn btn-danger" type="submit"><i data-lucide="trash-2"></i> Delete Supplier</button>
                  </form>
                <?php endif; ?>
                <button class="btn btn-primary" type="submit"><i data-lucide="save"></i> <?= $action==='edit'?'Update Supplier':'Create Supplier' ?></button>
              </div>
            </div>
          </form>
        </div>

        <?php if ($action==='edit'): ?>
        <!-- Contacts sub-section -->
        <div class="card p-6 mt-6">
          <div class="flex items-center justify-between mb-4">
            <h3 class="text-lg font-semibold">Contacts</h3>
          </div>

          <div class="overflow-x-auto -mx-4 md:mx-0">
            <table class="min-w-[900px] w-full">
              <thead class="table-head">
                <tr>
                  <th class="text-left p-3">Primary</th>
                  <th class="text-left p-3">Name</th>
                  <th class="text-left p-3">Job Title</th>
                  <th class="text-left p-3">Department</th>
                  <th class="text-left p-3">Email</th>
                  <th class="text-left p-3">Mobile</th>
                  <th class="text-left p-3">Office Phone</th>
                  <th class="text-right p-3">Actions</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach($contacts as $c): ?>
                <tr class="border-b last:border-0 hover:bg-slate-50">
                  <td class="p-3"><?= !empty($c['is_primary']) ? '✔' : '' ?></td>
                  <td class="p-3"><?= htmlspecialchars(trim(($c['first_name']??'').' '.($c['last_name']??''))) ?></td>
                  <td class="p-3"><?= htmlspecialchars($c['job_title']??'') ?></td>
                  <td class="p-3"><?= htmlspecialchars($c['department']??'') ?></td>
                  <td class="p-3"><?= htmlspecialchars($c['email']??'') ?></td>
                  <td class="p-3"><?= htmlspecialchars($c['mobile']??'') ?></td>
                  <td class="p-3"><?= htmlspecialchars($c['office_phone']??'') ?></td>
                  <td class="p-3 text-right">
                    <!-- Inline edit form trigger via details/summary for simplicity -->
                    <details class="inline-block">
                      <summary class="btn">Edit</summary>
                      <form method="post" action="suppliers_with_staff.php?action=edit_staff" class="mt-2 p-3 border rounded-lg bg-white shadow">
                        <input type="hidden" name="csrf" value="<?= $CSRF ?>">
                        <input type="hidden" name="supplier_id" value="<?= (int)$s['supplier_id'] ?>">
                        <input type="hidden" name="contact_person_id" value="<?= (int)$c['contact_person_id'] ?>">

                        <div class="grid md:grid-cols-3 gap-2">
                          <input class="input" name="first_name" placeholder="First name" value="<?= htmlspecialchars($c['first_name']) ?>">
                          <input class="input" name="last_name" placeholder="Last name" value="<?= htmlspecialchars($c['last_name']) ?>">
                          <input class="input" name="job_title" placeholder="Job title" value="<?= htmlspecialchars($c['job_title']) ?>">
                          <input class="input" name="department" placeholder="Department" value="<?= htmlspecialchars($c['department']) ?>">
                          <input class="input" type="email" name="email" placeholder="Email" value="<?= htmlspecialchars($c['email']) ?>">
                          <input class="input" name="mobile" placeholder="Mobile" value="<?= htmlspecialchars($c['mobile']) ?>">
                          <input class="input" name="office_phone" placeholder="Office phone" value="<?= htmlspecialchars($c['office_phone']) ?>">
                          <label class="inline-flex items-center gap-2 mt-2"><input type="checkbox" name="is_primary" <?= !empty($c['is_primary'])?'checked':'' ?>> Primary</label>
                        </div>
                        <div class="mt-2 text-right">
                          <button class="btn btn-primary" type="submit"><i data-lucide="save"></i> Save</button>
                        </div>
                      </form>
                    </details>

                    <form class="inline" method="post" action="suppliers_with_staff.php?action=delete_staff" onsubmit="return confirm('Delete this contact?')">
                      <input type="hidden" name="csrf" value="<?= $CSRF ?>">
                      <input type="hidden" name="supplier_id" value="<?= (int)$s['supplier_id'] ?>">
                      <input type="hidden" name="contact_person_id" value="<?= (int)$c['contact_person_id'] ?>">
                      <button class="btn btn-danger" type="submit"><i data-lucide="trash-2"></i> Delete</button>
                    </form>
                  </td>
                </tr>
                <?php endforeach; ?>
                <?php if (!$contacts): ?>
                <tr><td colspan="8" class="p-6 text-center text-slate-500">No contacts yet.</td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>

          <div class="mt-6 border-t pt-4">
            <h4 class="font-semibold mb-3">Add Contact</h4>
            <form method="post" action="suppliers_with_staff.php?action=create_staff" class="grid md:grid-cols-4 gap-3">
              <input type="hidden" name="csrf" value="<?= $CSRF ?>">
              <input type="hidden" name="supplier_id" value="<?= (int)$s['supplier_id'] ?>">

              <input class="input" name="first_name" placeholder="First name">
              <input class="input" name="last_name" placeholder="Last name">
              <input class="input" name="job_title" placeholder="Job title">
              <input class="input" name="department" placeholder="Department">
              <input class="input" type="email" name="email" placeholder="Email">
              <input class="input" name="mobile" placeholder="Mobile">
              <input class="input" name="office_phone" placeholder="Office phone">
              <label class="inline-flex items-center gap-2"><input type="checkbox" name="is_primary"> Primary contact</label>

              <div class="md:col-span-4 text-right">
                <button class="btn btn-primary" type="submit"><i data-lucide="user-plus"></i> Add Contact</button>
              </div>
            </form>
          </div>
        </div>
        <?php endif; ?>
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
