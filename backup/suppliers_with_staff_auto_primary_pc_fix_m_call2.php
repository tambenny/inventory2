<?php
@session_start();
$SELF = basename(__FILE__);

// ---- DB CONFIG (adjust if needed) ----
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
function g($key,$default=''){ return isset($_GET[$key]) ? trim((string)$_GET[$key]) : $default; }
function p($key,$default=''){ return isset($_POST[$key]) ? trim((string)$_POST[$key]) : $default; }
function redirect($url){ header("Location: $url"); exit; }
function bool01($v){ $s=strtolower(trim((string)$v)); return ($s==='1'||$s==='on'||$s==='true'||$s==='yes'||$s==='y'||$v==1) ? 1 : 0; }
function norm_status($v){
  $s = strtolower(trim((string)$v));
  if ($s==='1' || $s==='active' || $s==='a' || $s==='true') return 'active';
  if ($s==='0' || $s==='inactive' || $s==='i' || $s==='false') return 'inactive';
  if ($s==='pending' || $s==='suspended') return $s;
  return 'inactive';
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

$action = g('action','list');
$flash  = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);

// ---------- Live search JSON endpoint ----------
if ($action === 'live') {
  header('Content-Type: application/json; charset=utf-8');
  try {
    $q = g('q',''); $limit = max(1, min(10, (int)g('limit', 8)));
    if ($q==='') { echo json_encode(['items'=>[]]); exit; }
    $like = '%'.$q.'%';
    $sql = "SELECT supplier_id, supplier_code, company_name, main_email, main_phone, city, status, is_prefered
            FROM suppliers
            WHERE company_name LIKE ? OR supplier_code LIKE ? OR main_email LIKE ? OR main_phone LIKE ? OR city LIKE ?
            ORDER BY company_name ASC LIMIT $limit";
    $st = $pdo->prepare($sql);
    $st->execute([$like,$like,$like,$like,$like]);
    $items = $st->fetchAll();
    foreach($items as &$it){ $it['status'] = norm_status($it['status'] ?? 'inactive'); }
    unset($it);
    echo json_encode(['items'=>$items], JSON_UNESCAPED_UNICODE);
  } catch (Throwable $ex) {
    http_response_code(500);
    echo json_encode(['error'=>true, 'message'=>$ex->getMessage()]);
  }
  exit;
}

// ---------- SUPPLIER + STAFF CRUD ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();

  // create / edit supplier
  if ($action==='create' || $action==='edit') {
    $supplier_id = (int)($_POST['supplier_id'] ?? 0);
    $fields = [
      'supplier_code'     => p('supplier_code'),
      'company_name'      => p('company_name'),
      'contact_person_id' => p('contact_person_id')!=='' ? (int)p('contact_person_id') : null,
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
      $back = $action==='edit' ? ($SELF.'?action=edit&id='.$supplier_id) : ($SELF.'?action=create');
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
      redirect($SELF);
    } else {
      $set = implode(',', array_map(fn($c)=>'`'.str_replace('`','``',$c).'`=?',$cols));
      $sql = "UPDATE `suppliers` SET $set, `updated_at`=NOW() WHERE `supplier_id`=?";
      $stmt = $pdo->prepare($sql);
      $vals = array_values($fields); $vals[] = (int)$supplier_id;
      $stmt->execute($vals);

      // Sync staff primary flag to selected contact if provided
      if (!empty($fields['contact_person_id'])) {
        $pid = (int)$fields['contact_person_id'];
        $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=0 WHERE `supplier_id`=?")->execute([$supplier_id]);
        $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=1 WHERE `contact_person_id`=? AND `supplier_id`=?")->execute([$pid,$supplier_id]);
      }

      $_SESSION['flash'] = ['type'=>'ok','msg'=>'Supplier updated'];
      redirect($SELF.'?action=edit&id='.$supplier_id);
    }
  }

  if ($action==='delete') {
    $supplier_id = (int)($_POST['supplier_id'] ?? 0);
    if ($supplier_id>0){
      $pdo->prepare("DELETE FROM `suppliers` WHERE `supplier_id`=?")->execute([$supplier_id]);
      $pdo->prepare("DELETE FROM `supplier_staff` WHERE `supplier_id`=?")->execute([$supplier_id]);
      $_SESSION['flash'] = ['type'=>'ok','msg'=>'Supplier and contacts deleted'];
    }
    redirect($SELF);
  }

  // create/edit staff
  if ($action==='create_staff' || $action==='edit_staff') {
    $supplier_id = (int)p('supplier_id');
    $contact_person_id = (int)p('contact_person_id');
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
    $errors = [];
    if ($fields['email'] && !filter_var($fields['email'], FILTER_VALIDATE_EMAIL)) $errors[]='Invalid contact email';
    if ($errors){
      $_SESSION['flash']=['type'=>'error','msg'=>implode('<br>',$errors)];
      redirect($SELF.'?action=edit&id='.$supplier_id);
    }
    if ($action==='create_staff') {
      $sql = "INSERT INTO `supplier_staff`
              (`supplier_id`,`first_name`,`last_name`,`office_phone`,`mobile`,`email`,`job_title`,`department`,`is_primary`,`created_at`,`updated_at`)
              VALUES (?,?,?,?,?,?,?,?,?,NOW(),NOW())";
      $pdo->prepare($sql)->execute([
        $fields['supplier_id'],$fields['first_name'],$fields['last_name'],$fields['office_phone'],$fields['mobile'],$fields['email'],$fields['job_title'],$fields['department'],$fields['is_primary']
      ]);
      $newId = (int)$pdo->lastInsertId();
      if (!empty($fields['is_primary'])){
        $pdo->prepare("UPDATE `suppliers` SET `contact_person_id`=?, `updated_at`=NOW() WHERE `supplier_id`=?")->execute([$newId,$supplier_id]);
        $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=0 WHERE `supplier_id`=? AND `contact_person_id`<>?")->execute([$supplier_id,$newId]);
      } else {
        // If none primary exists yet, make this new contact the primary
        $q = $pdo->prepare("SELECT COUNT(*) FROM `supplier_staff` WHERE `supplier_id`=? AND `is_primary`=1");
        $q->execute([$supplier_id]);
        $cnt = (int)$q->fetchColumn();
        if ($cnt === 0) {
          $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=0 WHERE `supplier_id`=?")->execute([$supplier_id]);
          $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=1 WHERE `contact_person_id`=? AND `supplier_id`=?")->execute([$newId,$supplier_id]);
          $pdo->prepare("UPDATE `suppliers` SET `contact_person_id`=?, `updated_at`=NOW() WHERE `supplier_id`=?")->execute([$newId,$supplier_id]);
        }
      }
      $_SESSION['flash']=['type'=>'ok','msg'=>'Contact added'];
      redirect($SELF.'?action=edit&id='.$supplier_id);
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
        $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=0 WHERE `supplier_id`=? AND `contact_person_id`<>?")->execute([$supplier_id,$contact_person_id]);
      }
      $_SESSION['flash']=['type'=>'ok','msg'=>'Contact updated'];
      redirect($SELF.'?action=edit&id='.$supplier_id);
    }
  }

  if ($action==='delete_staff') {
    $supplier_id = (int)p('supplier_id');
    $contact_person_id = (int)p('contact_person_id');
    $pdo->prepare("DELETE FROM `supplier_staff` WHERE `contact_person_id`=? AND `supplier_id`=?")->execute([$contact_person_id,$supplier_id]);
    // After deletion, ensure we still have a primary
    $st = $pdo->prepare("SELECT `contact_person_id`, `is_primary` FROM `supplier_staff` WHERE `supplier_id`=? ORDER BY `is_primary` DESC, `first_name` ASC");
    $st->execute([$supplier_id]);
    $left = $st->fetchAll();
    $hasPrimary = false; foreach ($left as $cc){ if (!empty($cc['is_primary'])) { $hasPrimary = true; break; } }
    if (!$hasPrimary && count($left)>0) {
      $firstId = (int)$left[0]['contact_person_id'];
      $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=0 WHERE `supplier_id`=?")->execute([$supplier_id]);
      $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=1 WHERE `contact_person_id`=? AND `supplier_id`=?")->execute([$firstId, $supplier_id]);
      $pdo->prepare("UPDATE `suppliers` SET `contact_person_id`=?, `updated_at`=NOW() WHERE `supplier_id`=?")->execute([$firstId, $supplier_id]);
    } else if (count($left)===0) {
      // No contacts left; clear supplier.contact_person_id
      $pdo->prepare("UPDATE `suppliers` SET `contact_person_id`=NULL, `updated_at`=NOW() WHERE `supplier_id`=?")->execute([$supplier_id]);
    }
    $_SESSION['flash']=['type'=>'ok','msg'=>'Contact deleted'];
    redirect($SELF.'?action=edit&id='.$supplier_id);
  }
}

// Fetch edit supplier & contacts when needed
$editRow = null;
$contacts = [];
if ($action==='edit') {
  $id = (int)g('id',0);
  $stmt = $pdo->prepare("SELECT * FROM `suppliers` WHERE `supplier_id`=?");
  $stmt->execute([$id]);
  $editRow = $stmt->fetch() ?: null;
  if (!$editRow){
    $_SESSION['flash']=['type'=>'error','msg'=>'Supplier not found'];
    redirect($SELF);
  }
  $st = $pdo->prepare("SELECT * FROM `supplier_staff` WHERE `supplier_id`=? ORDER BY `is_primary` DESC, `first_name` ASC");
  $st->execute([(int)$editRow['supplier_id']]);
  $contacts = $st->fetchAll();

  // Ensure there is a primary contact: if none, promote the first one
  $hasPrimary = false;
  foreach ($contacts as $cc) { if (!empty($cc['is_primary'])) { $hasPrimary = true; break; } }
  if (!$hasPrimary && count($contacts) > 0) {
    $firstId = (int)$contacts[0]['contact_person_id'];
    $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=0 WHERE `supplier_id`=?")->execute([(int)$editRow['supplier_id']]);
    $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=1 WHERE `contact_person_id`=? AND `supplier_id`=?")->execute([$firstId, (int)$editRow['supplier_id']]);
    $pdo->prepare("UPDATE `suppliers` SET `contact_person_id`=?, `updated_at`=NOW() WHERE `supplier_id`=?")->execute([$firstId, (int)$editRow['supplier_id']]);
    // refresh contacts and editRow
    $st = $pdo->prepare("SELECT * FROM `supplier_staff` WHERE `supplier_id`=? ORDER BY `is_primary` DESC, `first_name` ASC");
    $st->execute([(int)$editRow['supplier_id']]);
    $contacts = $st->fetchAll();
    $editRow['contact_person_id'] = $firstId;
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
if ($status!==''){
  if ($status==='active'){
    $where[] = "(LOWER(`status`)='active' OR `status` IN ('1',1))";
  } elseif ($status==='inactive'){
    $where[] = "(LOWER(`status`)='inactive' OR `status` IN ('0',0))";
  } else {
    $where[] = "LOWER(`status`) = ?"; $params[] = strtolower($status);
  }
}
$whereSql = $where ? ('WHERE '.implode(' AND ', $where)) : '';

// Use LEFT JOIN to pull primary contact alongside suppliers for consistent columns
$sqlList = "SELECT s.*,
                   pc.first_name AS pc_first_name,
                   pc.last_name  AS pc_last_name,
                   pc.email      AS pc_email,
                   pc.mobile     AS pc_mobile,
                   pc.office_phone AS pc_office_phone
            FROM `suppliers` s
            LEFT JOIN `supplier_staff` pc
              ON pc.`supplier_id` = s.`supplier_id` AND pc.`is_primary`=1
            $whereSql
            ORDER BY s.`company_name` ASC
            LIMIT $perPage OFFSET $offset";
$stmt = $pdo->prepare($sqlList);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$stmtCnt = $pdo->prepare("SELECT COUNT(*) FROM `suppliers` s $whereSql");
$stmtCnt->execute($params);
$totalFiltered = (int)$stmtCnt->fetchColumn();
$pages = max(1, (int)ceil($totalFiltered / $perPage));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Lafayette Inventory — Suppliers</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <script src="https://unpkg.com/lucide@0.475.0/dist/umd/lucide.js"></script>
  <style>
    .glass{backdrop-filter:blur(10px);background:rgba(255,255,255,.7)}
    .gradient-bar{background:linear-gradient(135deg,#3b82f6,#06b6d4);box-shadow:0 8px 20px rgba(2,6,23,.15)}
    .card{background:#fff;border-radius:1rem;box-shadow:0 12px 24px rgba(2,6,23,.06),0 2px 8px rgba(2,6,23,.08)}
    .dept-btn{display:inline-flex;align-items:center;gap:.5rem;padding:.5rem .75rem;border-radius:.75rem;font-weight:600}
    .dept-btn:hover{background:#e2e8f0}
    .sub-nav{display:flex;gap:.25rem;flex-wrap:nowrap;overflow-x:auto;-webkit-overflow-scrolling:touch;scrollbar-width:thin}
    .sub-nav-btn{padding:.25rem .5rem;border-radius:.5rem;border:1px solid rgba(148,163,184,.35);font-weight:600;font-size:.85rem;line-height:1.1;white-space:nowrap}
    .sub-nav-btn:hover{background:#e2e8f0}
    .table-head th{font-size:.75rem;font-weight:700;letter-spacing:.02em;color:#64748b}
    .input{width:100%;border:1px solid #cbd5e1;border-radius:.75rem;padding:.5rem .75rem;background:#fff}
    .btn{display:inline-flex;align-items:center;gap:.4rem;border-radius:.65rem;padding:.45rem .7rem;font-weight:600;border:1px solid #cbd5e1;background:#fff}
    .btn:hover{background:#e2e8f0}
    .btn-primary{background:#0f172a;color:#fff;border-color:#0f172a}
    .btn-primary:hover{opacity:.9}
    .btn-danger{background:#fef2f2;color:#991b1b;border-color:#fecaca}
    .btn-danger:hover{background:#fee2e2;border-color:#fca5a5}
    .btn-sm{padding:.3rem .5rem;font-size:.85rem;border-radius:.5rem}
    .btn-xs{padding:.25rem .5rem;font-size:.8rem;border-radius:.45rem;line-height:1rem}
    .btn-xs i{width:16px;height:16px}
    .badge{display:inline-flex;align-items:center;gap:.25rem;border-radius:9999px;padding:.25rem .5rem;font-size:.75rem}
    .badge-green{background:#dcfce7;color:#166534}
    .badge-slate{background:#e2e8f0;color:#334155}
    .chip{display:inline-flex;align-items:center;gap:.35rem;border-radius:9999px;padding:.25rem .6rem;font-size:.75rem;font-weight:600;border:1px solid transparent}
    .chip-preferred{background:#fefce8;color:#92400e;border-color:#fde68a}
    .chip-muted{background:#f1f5f9;color:#475569;border-color:#e2e8f0}
    .suggest-drop{position:relative}
    .suggest-list{position:absolute;z-index:1000;left:0;right:0;top:100%;margin-top:.25rem;background:#fff;border:1px solid #e2e8f0;border-radius:.75rem;box-shadow:0 12px 24px rgba(2,6,23,.06),0 2px 8px rgba(2,6,23,.08);max-height:18rem;overflow:auto}
    .suggest-item{display:flex;align-items:center;justify-content:space-between;padding:.5rem .75rem;gap:.5rem;cursor:pointer}
    .suggest-item:hover,.suggest-item[aria-selected="true"]{background:#f1f5f9}
    .suggest-title{font-weight:600}
    .suggest-meta{font-size:.8rem;color:#64748b}
    .hl{background:#fff7ed;border-bottom:1px dashed #fdba74}
    @media (max-width: 480px){ .card{border-radius:.75rem} }
  </style>
</head>
<body class="bg-slate-50 min-h-screen">
  <div class="min-h-screen flex flex-col">
    <header class="sticky top-0 z-50 glass border-b border-slate-200">
      <div class="max-w-7xl mx-auto px-4 md:px-6">
        <div class="h-16 flex items-center justify-between gap-2">
          <div class="flex items-center gap-3">
            <button class="btn btn-sm" id="menuToggle" aria-label="Toggle Menu"><i data-lucide="menu"></i></button>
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
      <div id="mobileDrawer" class="hidden border-t border-slate-200 bg-white/95 backdrop-blur">
        <div class="max-w-7xl mx-auto px-4 md:px-6 py-3 flex flex-col gap-2">
          <a href="#" class="dept-btn"><i data-lucide="layout-dashboard"></i><span>Overview</span></a>
          <a href="#" class="dept-btn"><i data-lucide="boxes"></i><span>Inventory</span></a>
          <a href="#" class="dept-btn"><i data-lucide="shopping-cart"></i><span>Procurement</span></a>
          <a href="#" class="dept-btn"><i data-lucide="factory"></i><span>Production</span></a>
          <a href="#" class="dept-btn"><i data-lucide="truck"></i><span>Logistics</span></a>
          <a href="#" class="dept-btn"><i data-lucide="file-text"></i><span>Accounting</span></a>
        </div>
      </div>
    </header>

    <div class="border-b border-slate-200 bg-white/80 backdrop-blur">
      <div class="max-w-7xl mx_auto px-4 md:px-6 py-3">
        <div class="sub-nav">
          <a href="#" class="sub-nav-btn"><i data-lucide="package"></i> <span>Items</span></a>
          <a href="<?= htmlspecialchars($SELF) ?>" class="sub-nav-btn" style="background:#2563eb;color:#fff"><i data-lucide="truck"></i> <span>Suppliers</span></a>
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

        <!-- Filter bar with live search suggestions -->
        <div class="card p-4 mb-6">
          <form class="grid grid-cols-1 md:grid-cols-5 gap-3 items-start md:items-center" method="get" action="<?= $SELF ?>">
            <input type="hidden" name="action" value="list">
            <div class="md:col-span-2 suggest-drop">
              <input id="liveSearch" class="input w-full md:max-w-[420px]" type="text" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search company, code, email, phone, city" autocomplete="off">
              <div id="suggestBox" class="suggest-list hidden"></div>
            </div>
            <div class="md:col-span-1">
              <select class="input w-full" name="status">
                <option value="">All Status</option>
                <option value="active"   <?= $status==='active'?'selected':'' ?>>Active</option>
                <option value="inactive" <?= $status==='inactive'?'selected':'' ?>>Inactive</option>
                <option value="pending"  <?= $status==='pending'?'selected':'' ?>>Pending</option>
                <option value="suspended"<?= $status==='suspended'?'selected':'' ?>>Suspended</option>
              </select>
            </div>
            <div class="md:col-span-2 col-span-1 flex gap-2 flex-nowrap sm:items-center md:justify-end">
              <button class="btn btn-sm w-full sm:w-auto" type="submit"><i data-lucide="search"></i> Filter</button>
              <a class="btn btn-sm w_full sm:w-auto" href="<?= $SELF ?>"><i data-lucide="x"></i> Clear</a>
              <a class="btn btn-primary btn-sm w_full sm:w-auto md:ml-2" href="<?= $SELF ?>?action=create"><i data-lucide="user-plus"></i> New Supplier</a>
            </div>
          </form>
        </div>

        <?php if ($action === 'list'): ?>
        <div class="card p-0 overflow-x-auto">
          <table class="min-w-full w-full">
            <thead class="table-head">
              <tr>
                <th class="text-left p-3">Code</th>
                <th class="text-left p-3">Company</th>
                <th class="text-left p-3 hidden sm:table-cell">Primary Contact</th>
                <th class="text-left p-3 hidden sm:table-cell">Email</th>
                <th class="text-left p-3 hidden md:table-cell">Phone</th>
                <th class="text-left p-3 hidden lg:table-cell">City</th>
                <th class="text-center p-3 hidden lg:table-cell">Preferred</th>
                <th class="text-center p-3">Status</th>
                <th class="text-right p-3">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach($rows as $r): ?>
              <tr class="border-b last:border-0 hover:bg-slate-50">
                <td class="p-3 font-mono"><?= htmlspecialchars($r['supplier_code'] ?: '-') ?></td>
                <td class="p-3 font-medium">
                  <div><?= htmlspecialchars($r['company_name']) ?>
                  <?php if (bool01($r['is_prefered'] ?? 0)): ?>
                    <span class="chip chip-preferred lg:hidden ml-2"><i data-lucide="star"></i> Preferred</span>
                  <?php endif; ?>
                  </div>
                  <?php
@session_start();
$SELF = basename(__FILE__);

// ---- DB CONFIG (adjust if needed) ----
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
function g($key,$default=''){ return isset($_GET[$key]) ? trim((string)$_GET[$key]) : $default; }
function p($key,$default=''){ return isset($_POST[$key]) ? trim((string)$_POST[$key]) : $default; }
function redirect($url){ header("Location: $url"); exit; }
function bool01($v){ $s=strtolower(trim((string)$v)); return ($s==='1'||$s==='on'||$s==='true'||$s==='yes'||$s==='y'||$v==1) ? 1 : 0; }
function norm_status($v){
  $s = strtolower(trim((string)$v));
  if ($s==='1' || $s==='active' || $s==='a' || $s==='true') return 'active';
  if ($s==='0' || $s==='inactive' || $s==='i' || $s==='false') return 'inactive';
  if ($s==='pending' || $s==='suspended') return $s;
  return 'inactive';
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

$action = g('action','list');
$flash  = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);

// ---------- Live search JSON endpoint ----------
if ($action === 'live') {
  header('Content-Type: application/json; charset=utf-8');
  try {
    $q = g('q',''); $limit = max(1, min(10, (int)g('limit', 8)));
    if ($q==='') { echo json_encode(['items'=>[]]); exit; }
    $like = '%'.$q.'%';
    $sql = "SELECT supplier_id, supplier_code, company_name, main_email, main_phone, city, status, is_prefered
            FROM suppliers
            WHERE company_name LIKE ? OR supplier_code LIKE ? OR main_email LIKE ? OR main_phone LIKE ? OR city LIKE ?
            ORDER BY company_name ASC LIMIT $limit";
    $st = $pdo->prepare($sql);
    $st->execute([$like,$like,$like,$like,$like]);
    $items = $st->fetchAll();
    foreach($items as &$it){ $it['status'] = norm_status($it['status'] ?? 'inactive'); }
    unset($it);
    echo json_encode(['items'=>$items], JSON_UNESCAPED_UNICODE);
  } catch (Throwable $ex) {
    http_response_code(500);
    echo json_encode(['error'=>true, 'message'=>$ex->getMessage()]);
  }
  exit;
}

// ---------- SUPPLIER + STAFF CRUD ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();

  // create / edit supplier
  if ($action==='create' || $action==='edit') {
    $supplier_id = (int)($_POST['supplier_id'] ?? 0);
    $fields = [
      'supplier_code'     => p('supplier_code'),
      'company_name'      => p('company_name'),
      'contact_person_id' => p('contact_person_id')!=='' ? (int)p('contact_person_id') : null,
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
      $back = $action==='edit' ? ($SELF.'?action=edit&id='.$supplier_id) : ($SELF.'?action=create');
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
      redirect($SELF);
    } else {
      $set = implode(',', array_map(fn($c)=>'`'.str_replace('`','``',$c).'`=?',$cols));
      $sql = "UPDATE `suppliers` SET $set, `updated_at`=NOW() WHERE `supplier_id`=?";
      $stmt = $pdo->prepare($sql);
      $vals = array_values($fields); $vals[] = (int)$supplier_id;
      $stmt->execute($vals);

      // Sync staff primary flag to selected contact if provided
      if (!empty($fields['contact_person_id'])) {
        $pid = (int)$fields['contact_person_id'];
        $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=0 WHERE `supplier_id`=?")->execute([$supplier_id]);
        $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=1 WHERE `contact_person_id`=? AND `supplier_id`=?")->execute([$pid,$supplier_id]);
      }

      $_SESSION['flash'] = ['type'=>'ok','msg'=>'Supplier updated'];
      redirect($SELF.'?action=edit&id='.$supplier_id);
    }
  }

  if ($action==='delete') {
    $supplier_id = (int)($_POST['supplier_id'] ?? 0);
    if ($supplier_id>0){
      $pdo->prepare("DELETE FROM `suppliers` WHERE `supplier_id`=?")->execute([$supplier_id]);
      $pdo->prepare("DELETE FROM `supplier_staff` WHERE `supplier_id`=?")->execute([$supplier_id]);
      $_SESSION['flash'] = ['type'=>'ok','msg'=>'Supplier and contacts deleted'];
    }
    redirect($SELF);
  }

  // create/edit staff
  if ($action==='create_staff' || $action==='edit_staff') {
    $supplier_id = (int)p('supplier_id');
    $contact_person_id = (int)p('contact_person_id');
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
    $errors = [];
    if ($fields['email'] && !filter_var($fields['email'], FILTER_VALIDATE_EMAIL)) $errors[]='Invalid contact email';
    if ($errors){
      $_SESSION['flash']=['type'=>'error','msg'=>implode('<br>',$errors)];
      redirect($SELF.'?action=edit&id='.$supplier_id);
    }
    if ($action==='create_staff') {
      $sql = "INSERT INTO `supplier_staff`
              (`supplier_id`,`first_name`,`last_name`,`office_phone`,`mobile`,`email`,`job_title`,`department`,`is_primary`,`created_at`,`updated_at`)
              VALUES (?,?,?,?,?,?,?,?,?,NOW(),NOW())";
      $pdo->prepare($sql)->execute([
        $fields['supplier_id'],$fields['first_name'],$fields['last_name'],$fields['office_phone'],$fields['mobile'],$fields['email'],$fields['job_title'],$fields['department'],$fields['is_primary']
      ]);
      $newId = (int)$pdo->lastInsertId();
      if (!empty($fields['is_primary'])){
        $pdo->prepare("UPDATE `suppliers` SET `contact_person_id`=?, `updated_at`=NOW() WHERE `supplier_id`=?")->execute([$newId,$supplier_id]);
        $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=0 WHERE `supplier_id`=? AND `contact_person_id`<>?")->execute([$supplier_id,$newId]);
      } else {
        // If none primary exists yet, make this new contact the primary
        $q = $pdo->prepare("SELECT COUNT(*) FROM `supplier_staff` WHERE `supplier_id`=? AND `is_primary`=1");
        $q->execute([$supplier_id]);
        $cnt = (int)$q->fetchColumn();
        if ($cnt === 0) {
          $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=0 WHERE `supplier_id`=?")->execute([$supplier_id]);
          $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=1 WHERE `contact_person_id`=? AND `supplier_id`=?")->execute([$newId,$supplier_id]);
          $pdo->prepare("UPDATE `suppliers` SET `contact_person_id`=?, `updated_at`=NOW() WHERE `supplier_id`=?")->execute([$newId,$supplier_id]);
        }
      }
      $_SESSION['flash']=['type'=>'ok','msg'=>'Contact added'];
      redirect($SELF.'?action=edit&id='.$supplier_id);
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
        $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=0 WHERE `supplier_id`=? AND `contact_person_id`<>?")->execute([$supplier_id,$contact_person_id]);
      }
      $_SESSION['flash']=['type'=>'ok','msg'=>'Contact updated'];
      redirect($SELF.'?action=edit&id='.$supplier_id);
    }
  }

  if ($action==='delete_staff') {
    $supplier_id = (int)p('supplier_id');
    $contact_person_id = (int)p('contact_person_id');
    $pdo->prepare("DELETE FROM `supplier_staff` WHERE `contact_person_id`=? AND `supplier_id`=?")->execute([$contact_person_id,$supplier_id]);
    // After deletion, ensure we still have a primary
    $st = $pdo->prepare("SELECT `contact_person_id`, `is_primary` FROM `supplier_staff` WHERE `supplier_id`=? ORDER BY `is_primary` DESC, `first_name` ASC");
    $st->execute([$supplier_id]);
    $left = $st->fetchAll();
    $hasPrimary = false; foreach ($left as $cc){ if (!empty($cc['is_primary'])) { $hasPrimary = true; break; } }
    if (!$hasPrimary && count($left)>0) {
      $firstId = (int)$left[0]['contact_person_id'];
      $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=0 WHERE `supplier_id`=?")->execute([$supplier_id]);
      $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=1 WHERE `contact_person_id`=? AND `supplier_id`=?")->execute([$firstId, $supplier_id]);
      $pdo->prepare("UPDATE `suppliers` SET `contact_person_id`=?, `updated_at`=NOW() WHERE `supplier_id`=?")->execute([$firstId, $supplier_id]);
    } else if (count($left)===0) {
      // No contacts left; clear supplier.contact_person_id
      $pdo->prepare("UPDATE `suppliers` SET `contact_person_id`=NULL, `updated_at`=NOW() WHERE `supplier_id`=?")->execute([$supplier_id]);
    }
    $_SESSION['flash']=['type'=>'ok','msg'=>'Contact deleted'];
    redirect($SELF.'?action=edit&id='.$supplier_id);
  }
}

// Fetch edit supplier & contacts when needed
$editRow = null;
$contacts = [];
if ($action==='edit') {
  $id = (int)g('id',0);
  $stmt = $pdo->prepare("SELECT * FROM `suppliers` WHERE `supplier_id`=?");
  $stmt->execute([$id]);
  $editRow = $stmt->fetch() ?: null;
  if (!$editRow){
    $_SESSION['flash']=['type'=>'error','msg'=>'Supplier not found'];
    redirect($SELF);
  }
  $st = $pdo->prepare("SELECT * FROM `supplier_staff` WHERE `supplier_id`=? ORDER BY `is_primary` DESC, `first_name` ASC");
  $st->execute([(int)$editRow['supplier_id']]);
  $contacts = $st->fetchAll();

  // Ensure there is a primary contact: if none, promote the first one
  $hasPrimary = false;
  foreach ($contacts as $cc) { if (!empty($cc['is_primary'])) { $hasPrimary = true; break; } }
  if (!$hasPrimary && count($contacts) > 0) {
    $firstId = (int)$contacts[0]['contact_person_id'];
    $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=0 WHERE `supplier_id`=?")->execute([(int)$editRow['supplier_id']]);
    $pdo->prepare("UPDATE `supplier_staff` SET `is_primary`=1 WHERE `contact_person_id`=? AND `supplier_id`=?")->execute([$firstId, (int)$editRow['supplier_id']]);
    $pdo->prepare("UPDATE `suppliers` SET `contact_person_id`=?, `updated_at`=NOW() WHERE `supplier_id`=?")->execute([$firstId, (int)$editRow['supplier_id']]);
    // refresh contacts and editRow
    $st = $pdo->prepare("SELECT * FROM `supplier_staff` WHERE `supplier_id`=? ORDER BY `is_primary` DESC, `first_name` ASC");
    $st->execute([(int)$editRow['supplier_id']]);
    $contacts = $st->fetchAll();
    $editRow['contact_person_id'] = $firstId;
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
if ($status!==''){
  if ($status==='active'){
    $where[] = "(LOWER(`status`)='active' OR `status` IN ('1',1))";
  } elseif ($status==='inactive'){
    $where[] = "(LOWER(`status`)='inactive' OR `status` IN ('0',0))";
  } else {
    $where[] = "LOWER(`status`) = ?"; $params[] = strtolower($status);
  }
}
$whereSql = $where ? ('WHERE '.implode(' AND ', $where)) : '';

// Use LEFT JOIN to pull primary contact alongside suppliers for consistent columns
$sqlList = "SELECT s.*,
                   pc.first_name AS pc_first_name,
                   pc.last_name  AS pc_last_name,
                   pc.email      AS pc_email,
                   pc.mobile     AS pc_mobile,
                   pc.office_phone AS pc_office_phone
            FROM `suppliers` s
            LEFT JOIN `supplier_staff` pc
              ON pc.`supplier_id` = s.`supplier_id` AND pc.`is_primary`=1
            $whereSql
            ORDER BY s.`company_name` ASC
            LIMIT $perPage OFFSET $offset";
$stmt = $pdo->prepare($sqlList);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$stmtCnt = $pdo->prepare("SELECT COUNT(*) FROM `suppliers` s $whereSql");
$stmtCnt->execute($params);
$totalFiltered = (int)$stmtCnt->fetchColumn();
$pages = max(1, (int)ceil($totalFiltered / $perPage));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Lafayette Inventory — Suppliers</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <script src="https://unpkg.com/lucide@0.475.0/dist/umd/lucide.js"></script>
  <style>
    .glass{backdrop-filter:blur(10px);background:rgba(255,255,255,.7)}
    .gradient-bar{background:linear-gradient(135deg,#3b82f6,#06b6d4);box-shadow:0 8px 20px rgba(2,6,23,.15)}
    .card{background:#fff;border-radius:1rem;box-shadow:0 12px 24px rgba(2,6,23,.06),0 2px 8px rgba(2,6,23,.08)}
    .dept-btn{display:inline-flex;align-items:center;gap:.5rem;padding:.5rem .75rem;border-radius:.75rem;font-weight:600}
    .dept-btn:hover{background:#e2e8f0}
    .sub-nav{display:flex;gap:.25rem;flex-wrap:nowrap;overflow-x:auto;-webkit-overflow-scrolling:touch;scrollbar-width:thin}
    .sub-nav-btn{padding:.25rem .5rem;border-radius:.5rem;border:1px solid rgba(148,163,184,.35);font-weight:600;font-size:.85rem;line-height:1.1;white-space:nowrap}
    .sub-nav-btn:hover{background:#e2e8f0}
    .table-head th{font-size:.75rem;font-weight:700;letter-spacing:.02em;color:#64748b}
    .input{width:100%;border:1px solid #cbd5e1;border-radius:.75rem;padding:.5rem .75rem;background:#fff}
    .btn{display:inline-flex;align-items:center;gap:.4rem;border-radius:.65rem;padding:.45rem .7rem;font-weight:600;border:1px solid #cbd5e1;background:#fff}
    .btn:hover{background:#e2e8f0}
    .btn-primary{background:#0f172a;color:#fff;border-color:#0f172a}
    .btn-primary:hover{opacity:.9}
    .btn-danger{background:#fef2f2;color:#991b1b;border-color:#fecaca}
    .btn-danger:hover{background:#fee2e2;border-color:#fca5a5}
    .btn-sm{padding:.3rem .5rem;font-size:.85rem;border-radius:.5rem}
    .btn-xs{padding:.25rem .5rem;font-size:.8rem;border-radius:.45rem;line-height:1rem}
    .btn-xs i{width:16px;height:16px}
    .badge{display:inline-flex;align-items:center;gap:.25rem;border-radius:9999px;padding:.25rem .5rem;font-size:.75rem}
    .badge-green{background:#dcfce7;color:#166534}
    .badge-slate{background:#e2e8f0;color:#334155}
    .chip{display:inline-flex;align-items:center;gap:.35rem;border-radius:9999px;padding:.25rem .6rem;font-size:.75rem;font-weight:600;border:1px solid transparent}
    .chip-preferred{background:#fefce8;color:#92400e;border-color:#fde68a}
    .chip-muted{background:#f1f5f9;color:#475569;border-color:#e2e8f0}
    .suggest-drop{position:relative}
    .suggest-list{position:absolute;z-index:1000;left:0;right:0;top:100%;margin-top:.25rem;background:#fff;border:1px solid #e2e8f0;border-radius:.75rem;box-shadow:0 12px 24px rgba(2,6,23,.06),0 2px 8px rgba(2,6,23,.08);max-height:18rem;overflow:auto}
    .suggest-item{display:flex;align-items:center;justify-content:space-between;padding:.5rem .75rem;gap:.5rem;cursor:pointer}
    .suggest-item:hover,.suggest-item[aria-selected="true"]{background:#f1f5f9}
    .suggest-title{font-weight:600}
    .suggest-meta{font-size:.8rem;color:#64748b}
    .hl{background:#fff7ed;border-bottom:1px dashed #fdba74}
    @media (max-width: 480px){ .card{border-radius:.75rem} }
  </style>
</head>
<body class="bg-slate-50 min-h-screen">
  <div class="min-h-screen flex flex-col">
    <header class="sticky top-0 z-50 glass border-b border-slate-200">
      <div class="max-w-7xl mx-auto px-4 md:px-6">
        <div class="h-16 flex items-center justify-between gap-2">
          <div class="flex items-center gap-3">
            <button class="btn btn-sm" id="menuToggle" aria-label="Toggle Menu"><i data-lucide="menu"></i></button>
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
      <div id="mobileDrawer" class="hidden border-t border-slate-200 bg-white/95 backdrop-blur">
        <div class="max-w-7xl mx-auto px-4 md:px-6 py-3 flex flex-col gap-2">
          <a href="#" class="dept-btn"><i data-lucide="layout-dashboard"></i><span>Overview</span></a>
          <a href="#" class="dept-btn"><i data-lucide="boxes"></i><span>Inventory</span></a>
          <a href="#" class="dept-btn"><i data-lucide="shopping-cart"></i><span>Procurement</span></a>
          <a href="#" class="dept-btn"><i data-lucide="factory"></i><span>Production</span></a>
          <a href="#" class="dept-btn"><i data-lucide="truck"></i><span>Logistics</span></a>
          <a href="#" class="dept-btn"><i data-lucide="file-text"></i><span>Accounting</span></a>
        </div>
      </div>
    </header>

    <div class="border-b border-slate-200 bg-white/80 backdrop-blur">
      <div class="max-w-7xl mx_auto px-4 md:px-6 py-3">
        <div class="sub-nav">
          <a href="#" class="sub-nav-btn"><i data-lucide="package"></i> <span>Items</span></a>
          <a href="<?= htmlspecialchars($SELF) ?>" class="sub-nav-btn" style="background:#2563eb;color:#fff"><i data-lucide="truck"></i> <span>Suppliers</span></a>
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

        <!-- Filter bar with live search suggestions -->
        <div class="card p-4 mb-6">
          <form class="grid grid-cols-1 md:grid-cols-5 gap-3 items-start md:items-center" method="get" action="<?= $SELF ?>">
            <input type="hidden" name="action" value="list">
            <div class="md:col-span-2 suggest-drop">
              <input id="liveSearch" class="input w-full md:max-w-[420px]" type="text" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search company, code, email, phone, city" autocomplete="off">
              <div id="suggestBox" class="suggest-list hidden"></div>
            </div>
            <div class="md:col-span-1">
              <select class="input w-full" name="status">
                <option value="">All Status</option>
                <option value="active"   <?= $status==='active'?'selected':'' ?>>Active</option>
                <option value="inactive" <?= $status==='inactive'?'selected':'' ?>>Inactive</option>
                <option value="pending"  <?= $status==='pending'?'selected':'' ?>>Pending</option>
                <option value="suspended"<?= $status==='suspended'?'selected':'' ?>>Suspended</option>
              </select>
            </div>
            <div class="md:col-span-2 col-span-1 flex gap-2 flex-nowrap sm:items-center md:justify-end">
              <button class="btn btn-sm w-full sm:w-auto" type="submit"><i data-lucide="search"></i> Filter</button>
              <a class="btn btn-sm w_full sm:w-auto" href="<?= $SELF ?>"><i data-lucide="x"></i> Clear</a>
              <a class="btn btn-primary btn-sm w_full sm:w-auto md:ml-2" href="<?= $SELF ?>?action=create"><i data-lucide="user-plus"></i> New Supplier</a>
            </div>
          </form>
        </div>

        <?php if ($action === 'list'): ?>
        <div class="card p-0 overflow-x-auto">
          <table class="min-w-full w-full">
            <thead class="table-head">
              <tr>
                <th class="text-left p-3">Code</th>
                <th class="text-left p-3">Company</th>
                <th class="text-left p-3 hidden sm:table-cell">Primary Contact</th>
                <th class="text-left p-3 hidden sm:table-cell">Email</th>
                <th class="text-left p-3 hidden md:table-cell">Phone</th>
                <th class="text-left p-3 hidden lg:table-cell">City</th>
                <th class="text-center p-3 hidden lg:table-cell">Preferred</th>
                <th class="text-center p-3">Status</th>
                <th class="text-right p-3">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach($rows as $r): ?>
              <tr class="border-b last:border-0 hover:bg-slate-50">
                <td class="p-3 font-mono"><?= htmlspecialchars($r['supplier_code'] ?: '-') ?></td>
                <td class="p-3 font-medium">
                  <div><?= htmlspecialchars($r['company_name']) ?>
                  <?php if (bool01($r['is_prefered'] ?? 0)): ?>
                    <span class="chip chip-preferred lg:hidden ml-2"><i data-lucide="star"></i> Preferred</span>
                  <?php endif; ?>
                  </div>
                  <div class="sm:hidden text-xs text-slate-500">
                    <?= htmlspecialchars(($r['main_email'] ?: '')) ?>
                    <?php if (!empty($r['city'])): ?> • <?= htmlspecialchars($r['city']) ?><?php endif; ?>
                    <?php if (!empty($r['is_prefered'])): ?> • <span class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-full border border-amber-200 bg-amber-50 text-amber-700">★ Pref</span><?php endif; ?>
                    <?php
                      $nm_m = trim(($r['pc_first_name'] ?? '').' '.($r['pc_last_name'] ?? ''));
                      if ($nm_m === '') $nm_m = (string)($r['pc_email'] ?? '');
                      if ($nm_m !== '') {
                        echo ' • Primary: ' . htmlspecialchars($nm_m, ENT_QUOTES, 'UTF-8');
                      }
                    ?>
                    <?php
                      $nm_m = trim(($r['pc_first_name'] ?? '').' '.($r['pc_last_name'] ?? ''));
                      if ($nm_m === '') $nm_m = (string)($r['pc_email'] ?? '');
                      if ($nm_m !== '') {
                        echo ' • Primary: ' . htmlspecialchars($nm_m, ENT_QUOTES, 'UTF-8');
                      }
                      $tel = (string)($r['pc_mobile'] ?? '');
                      if ($tel !== '') {
                        // Format tel: plain digits + plus
                        $tel_href = preg_replace('/[^0-9+]/', '', $tel);
                        if ($tel_href !== '') {
                          echo ' • <a href="tel:' . htmlspecialchars($tel_href, ENT_QUOTES, 'UTF-8') . '" class="underline">📞</a>';
                        }
                      }
                    ?>
                    <?php
                      $nm_m = trim(($r['pc_first_name'] ?? '').' '.($r['pc_last_name'] ?? ''));
                      if ($nm_m === '') $nm_m = (string)($r['pc_email'] ?? '');
                      if ($nm_m !== '') {
                        echo ' • Primary: ' . htmlspecialchars($nm_m, ENT_QUOTES, 'UTF-8');
                      }
                      $tel = (string)($r['pc_mobile'] ?? '');
                      if ($tel === '' && !empty($r['pc_office_phone'])) { $tel = (string)$r['pc_office_phone']; }
                      if ($tel !== '') {
                        $tel_href = preg_replace('/[^0-9+]/', '', $tel);
                        if ($tel_href !== '') {
                          echo ' • <a href="tel:' . htmlspecialchars($tel_href, ENT_QUOTES, 'UTF-8') . '" class="underline" title="' . htmlspecialchars($tel, ENT_QUOTES, 'UTF-8') . '">📞</a>';
                        }
                      }
                    ?>
    
    
    
                  </div>
                </td>
                <td class="p-3 hidden sm:table-cell">
                  <?php
                    $nm = trim(($r['pc_first_name'] ?? '').' '.($r['pc_last_name'] ?? ''));
                    if ($nm === '') $nm = (string)($r['pc_email'] ?? '');
                    echo htmlspecialchars($nm !== '' ? $nm : '-');
                  ?>
                </td>
                <td class="p-3 hidden sm:table-cell"><?= htmlspecialchars($r['main_email'] ?: '-') ?></td>
                <td class="p-3 hidden md:table-cell"><?= htmlspecialchars($r['main_phone'] ?: '-') ?></td>
                <td class="p-3 hidden lg:table-cell"><?= htmlspecialchars($r['city'] ?: '-') ?></td>
                <td class="p-3 text-center hidden lg:table-cell">
                  <?php if (bool01($r['is_prefered'] ?? 0)): ?>
                    <span class="chip chip-preferred"><i data-lucide="star"></i> Preferred</span>
                  <?php else: ?>
                    <span class="chip chip-muted">Not preferred</span>
                  <?php endif; ?>
                </td>
                <td class="p-3 text-center">
                  <?php if (norm_status($r['status'] ?? 'active')==='active'): ?>
                    <span class="badge badge-green"><i data-lucide="check"></i> Active</span>
                  <?php else: ?>
                    <span class="badge badge-slate"><?= htmlspecialchars(ucfirst(norm_status($r['status'] ?? 'inactive'))) ?></span>
                  <?php endif; ?>
                </td>
                <td class="p-3 text-right">
                  <div class="flex flex-nowrap justify-end items-center gap-2">
                    <button type="button" class="btn btn-xs" data-add-staff-id="<?= (int)$r['supplier_id'] ?>">
                      <i data-lucide="user-plus"></i> <span class="hidden sm:inline">Add Staff</span>
                    </button>
                    <a class="btn btn-xs" href="<?= $SELF ?>?action=edit&id=<?= (int)$r['supplier_id'] ?>"><i data-lucide="pencil"></i> <span class="hidden sm:inline">Edit</span></a>
                    <form class="inline-block" method="post" action="<?= $SELF ?>?action=delete" onsubmit="return confirm('Delete this supplier and contacts?')">
                      <input type="hidden" name="csrf" value="<?= $CSRF ?>">
                      <input type="hidden" name="supplier_id" value="<?= (int)$r['supplier_id'] ?>">
                      <button class="btn btn-danger btn-xs" type="submit"><i data-lucide="trash-2"></i> <span class="hidden sm:inline">Delete</span></button>
                    </form>
                  </div>
                </td>
              </tr>
              <!-- Inline Add Staff row -->
              <tr class="border-b last:border-0 hidden" id="row-addstaff-<?= (int)$r['supplier_id'] ?>">
                <td colspan="9" class="p-4 bg-slate-50">
                  <form method="post" action="<?= $SELF ?>?action=create_staff" class="grid grid-cols-1 md:grid-cols-4 gap-3 items-end">
                    <input type="hidden" name="csrf" value="<?= $CSRF ?>">
                    <input type="hidden" name="supplier_id" value="<?= (int)$r['supplier_id'] ?>">
                    <input class="input" name="first_name" placeholder="First name">
                    <input class="input" name="last_name" placeholder="Last name">
                    <input class="input" name="job_title" placeholder="Job title">
                    <input class="input" name="department" placeholder="Department">
                    <input class="input" type="email" name="email" placeholder="Email">
                    <input class="input" name="mobile" placeholder="Mobile">
                    <input class="input" name="office_phone" placeholder="Office phone">
                    <label class="inline-flex items-center gap-2"><input type="checkbox" name="is_primary"> Primary</label>
                    <div class="md:col-span-4 flex justify-end gap-2">
                      <button type="button" class="btn btn-xs" data-cancel-add-staff="<?= (int)$r['supplier_id'] ?>"><i data-lucide="x"></i> Cancel</button>
                      <button class="btn btn-primary btn-xs" type="submit"><i data-lucide="save"></i> Add Contact</button>
                    </div>
                  </form>
                </td>
              </tr>
              <?php endforeach; ?>
              <?php if (!$rows): ?>
              <tr><td colspan="9" class="p-6 text-center text-slate-500">No suppliers found.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>

        <?php if ($pages > 1): ?>
        <div class="mt-4 flex flex-col sm:flex-row sm:items-center gap-2 justify-between text-sm">
          <div>Showing <?= count($rows) ?> of <?= number_format($totalFiltered) ?></div>
          <div class="flex flex-wrap gap-2">
            <?php for ($i=1; $i <= $pages; $i++):
              $qs = $_GET; $qs['page']=$i; $url='?'.http_build_query($qs);
            ?>
              <a class="btn <?= $i===$page?'btn-primary':'' ?> btn-xs" href="<?= $url ?>"><?= $i ?></a>
            <?php endfor; ?>
          </div>
        </div>
        <?php endif; ?>
        <?php endif; ?>

        <?php
        // ---- Create / Edit form (unchanged from previous version) ----
        if ($action==='create' || $action==='edit'):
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
          <form method="post" action="<?= $SELF ?>?action=<?= $action ?>" class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <input type="hidden" name="csrf" value="<?= $CSRF ?>">
            <input type="hidden" name="supplier_id" value="<?= (int)$s['supplier_id'] ?>">

            <h2 class="text-lg font-semibold md:col-span-3"><?= $action==='edit' ? 'Edit Supplier' : 'New Supplier' ?></h2>

            <div><label class="block text-sm mb-1">Supplier Code</label><input class="input" name="supplier_code" value="<?= htmlspecialchars($s['supplier_code']) ?>"></div>
            <div class="md:col-span-2"><label class="block text-sm mb-1">Company Name <span class="text-rose-600">*</span></label><input class="input" name="company_name" required value="<?= htmlspecialchars($s['company_name']) ?>"></div>

            <!-- Primary Contact: dropdown with staff names on edit -->
            <div>
              <label class="block text-sm mb-1">Primary Contact</label>
              <?php if ($action==='edit'):
                $st = $pdo->prepare("SELECT * FROM `supplier_staff` WHERE `supplier_id`=? ORDER BY `is_primary` DESC, `first_name` ASC");
                $st->execute([(int)$s['supplier_id']]);
                $contacts = $st->fetchAll();
              ?>
                <select class="input" name="contact_person_id">
                  <option value="">— None —</option>
                  <?php foreach($contacts as $c):
                    $cid=(int)($c['contact_person_id']??0);
                    $nm = trim(($c['first_name']??'').' '.($c['last_name']??''));
                    $nm = $nm!=='' ? $nm : ($c['email']??('ID '.$cid));
                  ?>
                  <option value="<?= $cid ?>" <?= ((string)$s['contact_person_id'] === (string)$cid)?'selected':'' ?>>
                    <?= htmlspecialchars($nm) ?><?= !empty($c['email']) ? ' — '.htmlspecialchars($c['email']) : '' ?>
                  </option>
                  <?php endforeach; ?>
                </select>
                <div class="text-xs text-slate-500 mt-1">Change the supplier’s primary contact.</div>
              <?php else: ?>
                <input class="input" name="contact_person_id" placeholder="Add contacts after saving" disabled>
                <div class="text-xs text-slate-500 mt-1">Save this supplier first, then add staff.</div>
              <?php endif; ?>
            </div>

            <div><label class="block text_sm mb-1">Main Phone</label><input class="input" name="main_phone" value="<?= htmlspecialchars($s['main_phone']) ?>"></div>
            <div><label class="block text_sm mb-1">Main Email</label><input class="input" type="email" name="main_email" value="<?= htmlspecialchars($s['main_email']) ?>"></div>
            <div><label class="block text_sm mb-1">Website</label><input class="input" name="website" value="<?= htmlspecialchars($s['website']) ?>"></div>

            <div><label class="block text_sm mb-1">Fax</label><input class="input" name="fax" value="<?= htmlspecialchars($s['fax']) ?>"></div>
            <div><label class="block text_sm mb-1">Category</label><input class="input" name="category" value="<?= htmlspecialchars($s['category']) ?>"></div>
            <div><label class="block text_sm mb-1">Status</label>
              <select class="input" name="status">
                <?php $opts=['active','inactive','pending','suspended']; foreach($opts as $opt): ?>
                <option value="<?= $opt ?>" <?= (norm_status($s['status']??'')===$opt)?'selected':'' ?>><?= ucfirst($opt) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div><label class="block text_sm mb-1">Rating</label><input class="input" type="number" step="0.1" name="rating" value="<?= htmlspecialchars((string)$s['rating']) ?>"></div>
            <div><label class="block text_sm mb-1">Credit Limit</label><input class="input" type="number" step="0.01" name="credit_limit" value="<?= htmlspecialchars((string)$s['credit_limit']) ?>"></div>
            <div class="md:col-span-3"><label class="block text_sm mb-1">Payment Terms</label><input class="input" name="payment_terms" value="<?= htmlspecialchars($s['payment_terms']) ?>"></div>

            <div class="md:col-span-3"><label class="block text_sm mb-1">Description</label><textarea class="input" name="description" rows="3"><?= htmlspecialchars($s['description']) ?></textarea></div>

            <div class="md:col-span-3 flex items-center gap-2"><input type="checkbox" id="is_prefered" name="is_prefered" <?= !empty($s['is_prefered']) ? 'checked' : '' ?>><label for="is_prefered">Preferred Supplier</label></div>

            <div class="md:col-span-2"><label class="block text_sm mb-1">Address Line 1</label><input class="input" name="address_line1" value="<?= htmlspecialchars($s['address_line1']) ?>"></div>
            <div class="md:col-span-2"><label class="block text_sm mb-1">Address Line 2</label><input class="input" name="address_line2" value="<?= htmlspecialchars($s['address_line2']) ?>"></div>

            <div><label class="block text_sm mb-1">City</label><input class="input" name="city" value="<?= htmlspecialchars($s['city']) ?>"></div>
            <div><label class="block text_sm mb-1">Province/State</label><input class="input" name="province" value="<?= htmlspecialchars($s['province']) ?>"></div>
            <div><label class="block text_sm mb-1">Country</label><input class="input" name="country" value="<?= htmlspecialchars($s['country']) ?>"></div>
            <div><label class="block text_sm mb-1">Postal Code</label><input class="input" name="postal_code" value="<?= htmlspecialchars($s['postal_code']) ?>"></div>

            <div class="md:col-span-3 mt-2 flex flex-nowrap justify-between gap-2">
              <a class="btn btn-sm" href="<?= $SELF ?>"><i data-lucide="chevron-left"></i> Back</a>
              <div class="flex flex-nowrap gap-2">
                <?php if ($action==='edit'): ?>
                  <form method="post" action="<?= $SELF ?>?action=delete" onsubmit="return confirm('Delete this supplier and contacts?')" class="inline-block">
                    <input type="hidden" name="csrf" value="<?= $CSRF ?>">
                    <input type="hidden" name="supplier_id" value="<?= (int)$s['supplier_id'] ?>">
                    <button class="btn btn-danger btn-sm" type="submit"><i data-lucide="trash-2"></i> Delete Supplier</button>
                  </form>
                <?php endif; ?>
                <button class="btn btn-primary btn-sm" type="submit"><i data-lucide="save"></i> <?= $action==='edit'?'Update Supplier':'Create Supplier' ?></button>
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
            <table class="min-w-full w-full">
              <thead class="table-head">
                <tr>
                  <th class="text-left p-3">Primary</th>
                  <th class="text-left p-3">Name</th>
                  <th class="text-left p-3 hidden sm:table-cell">Job Title</th>
                  <th class="text-left p-3 hidden md:table-cell">Department</th>
                  <th class="text-left p-3">Email</th>
                  <th class="text-left p-3 hidden lg:table-cell">Mobile</th>
                  <th class="text-left p-3 hidden lg:table-cell">Office Phone</th>
                  <th class="text-right p-3">Actions</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach($contacts as $c): ?>
                <tr class="border-b last:border-0 hover:bg-slate-50">
                  <td class="p-3"><?= !empty($c['is_primary']) ? '✔' : '' ?></td>
                  <td class="p-3">
                    <div><?= htmlspecialchars(trim(($c['first_name']??'').' '.($c['last_name']??''))) ?></div>
                    <div class="sm:hidden text-xs text-slate-500"><?= htmlspecialchars(($c['job_title']??'')) ?></div>
                  </td>
                  <td class="p-3 hidden sm:table-cell"><?= htmlspecialchars($c['job_title']??'') ?></td>
                  <td class="p-3 hidden md:table-cell"><?= htmlspecialchars($c['department']??'') ?></td>
                  <td class="p-3"><?= htmlspecialchars($c['email']??'') ?></td>
                  <td class="p-3 hidden lg:table-cell"><?= htmlspecialchars($c['mobile']??'') ?></td>
                  <td class="p-3 hidden lg:table-cell"><?= htmlspecialchars($c['office_phone']??'') ?></td>
                  <td class="p-3 text-right">
                    <div class="flex flex-nowrap justify-end items-center gap-2">
                      <details class="inline-block">
                        <summary class="btn btn-xs">Edit</summary>
                        <form method="post" action="<?= $SELF ?>?action=edit_staff" class="mt-2 p-3 border rounded-lg bg-white shadow max-w-[720px]">
                          <input type="hidden" name="csrf" value="<?= $CSRF ?>">
                          <input type="hidden" name="supplier_id" value="<?= (int)$s['supplier_id'] ?>">
                          <input type="hidden" name="contact_person_id" value="<?= (int)$c['contact_person_id'] ?>">

                          <div class="grid grid-cols-1 md:grid-cols-3 gap-2">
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
                            <button class="btn btn-primary btn-sm" type="submit"><i data-lucide="save"></i> Save</button>
                          </div>
                        </form>
                      </details>

                      <form class="inline-block" method="post" action="<?= $SELF ?>?action=delete_staff" onsubmit="return confirm('Delete this contact?')">
                        <input type="hidden" name="csrf" value="<?= $CSRF ?>">
                        <input type="hidden" name="supplier_id" value="<?= (int)$s['supplier_id'] ?>">
                        <input type="hidden" name="contact_person_id" value="<?= (int)$c['contact_person_id'] ?>">
                        <button class="btn btn-danger btn-xs" type="submit"><i data-lucide="trash-2"></i> Delete</button>
                      </form>
                    </div>
                  </td>
                </tr>
                <?php endforeach; ?>
                <?php if (!$contacts): ?>
                <tr><td colspan="8" class="p-6 text-center text-slate-500">No contacts yet.</td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>

          <div class="mt-6 border-top pt-4">
            <h4 class="font-semibold mb-3">Add Contact</h4>
            <form method="post" action="<?= $SELF ?>?action=create_staff" class="grid grid-cols-1 md:grid-cols-4 gap-3">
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
                <button class="btn btn-primary btn-sm" type="submit"><i data-lucide="user-plus"></i> Add Contact</button>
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
    window.addEventListener('load', ()=>{
      if (window.lucide) lucide.createIcons();
      const btn = document.getElementById('menuToggle');
      const drawer = document.getElementById('mobileDrawer');
      if (btn && drawer){ btn.addEventListener('click', ()=> drawer.classList.toggle('hidden')); }
    });

    // Live Search client logic
    (function(){
      const input = document.getElementById('liveSearch');
      const box = document.getElementById('suggestBox');
      if(!input || !box) return;
      let timer = null;
      let cache = new Map();
      let currentIndex = -1;

      function debounce(fn, ms){
        return function(...args){
          clearTimeout(timer);
          timer = setTimeout(()=>fn.apply(this,args), ms);
        }
      }
      function escapeHtml(s){
        return s.replace(/[&<>\"']/g, function(m){ return ({ '&':'&amp;','<':'&lt;','>':'&gt;','\"':'&quot;', \"'\":'&#39;' })[m]; });
      }
      function highlight(text, q){
        if(!q) return escapeHtml(text);
        try{
          const rx = new RegExp('('+q.replace(/[.*+?^${}()|[\]\\]/g,'\\$&')+')','ig');
          return escapeHtml(text).replace(rx,'<span class=\"hl\">$1</span>');
        }catch(e){ return escapeHtml(text); }
      }
      function render(items, q){
        if(!Array.isArray(items)) items = [];
        if(items.length===0){
          box.innerHTML = `<div class="suggest-item"><div class="suggest-meta">No matches</div></div>`;
          box.classList.remove('hidden');
          currentIndex=-1; return;
        }
        const rows = items.map((it,i)=>{
          const title = highlight(it.company_name || '-', q);
          const code = it.supplier_code ? ' • ' + highlight(it.supplier_code, q) : '';
          const meta = [it.main_email||'', it.city||''].filter(Boolean).join(' • ');
          const pref = it.is_prefered ? '<span class=\"chip chip-preferred\">★ Preferred</span>' : '';
          return `<div class=\"suggest-item\" data-id=\"${it.supplier_id}\" data-i=\"${i}\" role=\"option\" aria-selected=\"${i===currentIndex}\">
                    <div>
                      <div class=\"suggest-title\">${title}${code}</div>
                      <div class=\"suggest-meta\">${escapeHtml(meta)}</div>
                    </div>
                    <div class=\"suggest-meta\">${pref}</div>
                  </div>`;
        }).join('');
        box.innerHTML = rows;
        box.classList.remove('hidden');
      }
      async function query(q){
        const key = q.trim().toLowerCase();
        if(cache.has(key)){ render(cache.get(key), q); return; }
        const url = `<?= $SELF ?>?action=live&q=${encodeURIComponent(q)}&limit=8`;
        box.innerHTML = `<div class="suggest-item"><div class="suggest-meta">Loading...</div></div>`;
        box.classList.remove('hidden');
        let data = null;
        try {
          const res = await fetch(url, {headers:{'Accept':'application/json'}});
          if(!res.ok){ box.innerHTML=`<div class="suggest-item"><div class="suggest-meta">Error ${res.status}</div></div>`; return; }
          data = await res.json();
        } catch (e) {
          box.innerHTML=`<div class="suggest-item"><div class="suggest-meta">Network error</div></div>`; return;
        }
        const items = (data && Array.isArray(data.items)) ? data.items : [];
        cache.set(key, items);
        render(items, q);
      }
      const debounced = debounce(()=>{
        const q = input.value.trim();
        if(q.length < 1){ box.innerHTML=''; box.classList.add('hidden'); currentIndex=-1; return; }
        query(q);
      }, 220);
      input.addEventListener('input', debounced);

      input.addEventListener('keydown', (e)=>{
        const items = Array.from(box.querySelectorAll('.suggest-item'));
        if(!items.length) return;
        if(e.key === 'ArrowDown'){ e.preventDefault(); currentIndex = (currentIndex+1) % items.length; updateActive(items); }
        else if(e.key === 'ArrowUp'){ e.preventDefault(); currentIndex = (currentIndex-1+items.length) % items.length; updateActive(items); }
        else if(e.key === 'Enter'){ if(currentIndex>=0){ e.preventDefault(); items[currentIndex].click(); } else { if(!box.classList.contains('hidden')) e.preventDefault(); } }
        else if(e.key === 'Escape'){ box.classList.add('hidden'); currentIndex=-1; }
      });
      function updateActive(items){
        items.forEach((el,i)=> el.setAttribute('aria-selected', i===currentIndex ? 'true':'false'));
        const active = items[currentIndex];
        if(active){
          const r = active.getBoundingClientRect();
          const b = box.getBoundingClientRect();
          if(r.bottom > b.bottom) active.scrollIntoView(false);
          if(r.top < b.top) active.scrollIntoView();
        }
      }
      box.addEventListener('click', (e)=>{
        const el = e.target.closest('.suggest-item');
        if(!el) return;
        const id = el.getAttribute('data-id');
        if(id){
          const t = el.querySelector('.suggest-title')?.textContent || '';
          input.value = t.trim();
          window.location.href = `<?= $SELF ?>?action=list&q=${encodeURIComponent(input.value)}`;
        }
      });
      document.addEventListener('click', (e)=>{
        if(!box.contains(e.target) && e.target !== input){
          box.classList.add('hidden');
        }
      });
    })();

    // Toggle inline Add Staff rows
    (function(){
      const on = (sel, ev, fn) => document.addEventListener(ev, e => {
        const t = e.target.closest(sel);
        if (t) fn(e, t);
      });
      on('[data-add-staff-id]', 'click', (e, btn) => {
        const id = btn.getAttribute('data-add-staff-id');
        const row = document.getElementById('row-addstaff-' + id);
        if (!row) return;
        row.classList.toggle('hidden');
        if (window.lucide) lucide.createIcons();
      });
      on('[data-cancel-add-staff]', 'click', (e, btn) => {
        const id = btn.getAttribute('data-cancel-add-staff');
        const row = document.getElementById('row-addstaff-' + id);
        if (!row) return;
        row.classList.add('hidden');
      });
    })();
  </script>
</body>
</html>

                <td class="p-3 hidden sm:table-cell">
                  <?php
                    $nm = trim(($r['pc_first_name'] ?? '').' '.($r['pc_last_name'] ?? ''));
                    if ($nm === '') $nm = (string)($r['pc_email'] ?? '');
                    echo htmlspecialchars($nm !== '' ? $nm : '-');
                  ?>
                </td>
                <td class="p-3 hidden sm:table-cell"><?= htmlspecialchars($r['main_email'] ?: '-') ?></td>
                <td class="p-3 hidden md:table-cell"><?= htmlspecialchars($r['main_phone'] ?: '-') ?></td>
                <td class="p-3 hidden lg:table-cell"><?= htmlspecialchars($r['city'] ?: '-') ?></td>
                <td class="p-3 text-center hidden lg:table-cell">
                  <?php if (bool01($r['is_prefered'] ?? 0)): ?>
                    <span class="chip chip-preferred"><i data-lucide="star"></i> Preferred</span>
                  <?php else: ?>
                    <span class="chip chip-muted">Not preferred</span>
                  <?php endif; ?>
                </td>
                <td class="p-3 text-center">
                  <?php if (norm_status($r['status'] ?? 'active')==='active'): ?>
                    <span class="badge badge-green"><i data-lucide="check"></i> Active</span>
                  <?php else: ?>
                    <span class="badge badge-slate"><?= htmlspecialchars(ucfirst(norm_status($r['status'] ?? 'inactive'))) ?></span>
                  <?php endif; ?>
                </td>
                <td class="p-3 text-right">
                  <div class="flex flex-nowrap justify-end items-center gap-2">
                    <button type="button" class="btn btn-xs" data-add-staff-id="<?= (int)$r['supplier_id'] ?>">
                      <i data-lucide="user-plus"></i> <span class="hidden sm:inline">Add Staff</span>
                    </button>
                    <a class="btn btn-xs" href="<?= $SELF ?>?action=edit&id=<?= (int)$r['supplier_id'] ?>"><i data-lucide="pencil"></i> <span class="hidden sm:inline">Edit</span></a>
                    <form class="inline-block" method="post" action="<?= $SELF ?>?action=delete" onsubmit="return confirm('Delete this supplier and contacts?')">
                      <input type="hidden" name="csrf" value="<?= $CSRF ?>">
                      <input type="hidden" name="supplier_id" value="<?= (int)$r['supplier_id'] ?>">
                      <button class="btn btn-danger btn-xs" type="submit"><i data-lucide="trash-2"></i> <span class="hidden sm:inline">Delete</span></button>
                    </form>
                  </div>
                </td>
              </tr>
              <!-- Inline Add Staff row -->
              <tr class="border-b last:border-0 hidden" id="row-addstaff-<?= (int)$r['supplier_id'] ?>">
                <td colspan="9" class="p-4 bg-slate-50">
                  <form method="post" action="<?= $SELF ?>?action=create_staff" class="grid grid-cols-1 md:grid-cols-4 gap-3 items-end">
                    <input type="hidden" name="csrf" value="<?= $CSRF ?>">
                    <input type="hidden" name="supplier_id" value="<?= (int)$r['supplier_id'] ?>">
                    <input class="input" name="first_name" placeholder="First name">
                    <input class="input" name="last_name" placeholder="Last name">
                    <input class="input" name="job_title" placeholder="Job title">
                    <input class="input" name="department" placeholder="Department">
                    <input class="input" type="email" name="email" placeholder="Email">
                    <input class="input" name="mobile" placeholder="Mobile">
                    <input class="input" name="office_phone" placeholder="Office phone">
                    <label class="inline-flex items-center gap-2"><input type="checkbox" name="is_primary"> Primary</label>
                    <div class="md:col-span-4 flex justify-end gap-2">
                      <button type="button" class="btn btn-xs" data-cancel-add-staff="<?= (int)$r['supplier_id'] ?>"><i data-lucide="x"></i> Cancel</button>
                      <button class="btn btn-primary btn-xs" type="submit"><i data-lucide="save"></i> Add Contact</button>
                    </div>
                  </form>
                </td>
              </tr>
              <?php endforeach; ?>
              <?php if (!$rows): ?>
              <tr><td colspan="9" class="p-6 text-center text-slate-500">No suppliers found.</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>

        <?php if ($pages > 1): ?>
        <div class="mt-4 flex flex-col sm:flex-row sm:items-center gap-2 justify-between text-sm">
          <div>Showing <?= count($rows) ?> of <?= number_format($totalFiltered) ?></div>
          <div class="flex flex-wrap gap-2">
            <?php for ($i=1; $i <= $pages; $i++):
              $qs = $_GET; $qs['page']=$i; $url='?'.http_build_query($qs);
            ?>
              <a class="btn <?= $i===$page?'btn-primary':'' ?> btn-xs" href="<?= $url ?>"><?= $i ?></a>
            <?php endfor; ?>
          </div>
        </div>
        <?php endif; ?>
        <?php endif; ?>

        <?php
        // ---- Create / Edit form (unchanged from previous version) ----
        if ($action==='create' || $action==='edit'):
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
          <form method="post" action="<?= $SELF ?>?action=<?= $action ?>" class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <input type="hidden" name="csrf" value="<?= $CSRF ?>">
            <input type="hidden" name="supplier_id" value="<?= (int)$s['supplier_id'] ?>">

            <h2 class="text-lg font-semibold md:col-span-3"><?= $action==='edit' ? 'Edit Supplier' : 'New Supplier' ?></h2>

            <div><label class="block text-sm mb-1">Supplier Code</label><input class="input" name="supplier_code" value="<?= htmlspecialchars($s['supplier_code']) ?>"></div>
            <div class="md:col-span-2"><label class="block text-sm mb-1">Company Name <span class="text-rose-600">*</span></label><input class="input" name="company_name" required value="<?= htmlspecialchars($s['company_name']) ?>"></div>

            <!-- Primary Contact: dropdown with staff names on edit -->
            <div>
              <label class="block text-sm mb-1">Primary Contact</label>
              <?php if ($action==='edit'):
                $st = $pdo->prepare("SELECT * FROM `supplier_staff` WHERE `supplier_id`=? ORDER BY `is_primary` DESC, `first_name` ASC");
                $st->execute([(int)$s['supplier_id']]);
                $contacts = $st->fetchAll();
              ?>
                <select class="input" name="contact_person_id">
                  <option value="">— None —</option>
                  <?php foreach($contacts as $c):
                    $cid=(int)($c['contact_person_id']??0);
                    $nm = trim(($c['first_name']??'').' '.($c['last_name']??''));
                    $nm = $nm!=='' ? $nm : ($c['email']??('ID '.$cid));
                  ?>
                  <option value="<?= $cid ?>" <?= ((string)$s['contact_person_id'] === (string)$cid)?'selected':'' ?>>
                    <?= htmlspecialchars($nm) ?><?= !empty($c['email']) ? ' — '.htmlspecialchars($c['email']) : '' ?>
                  </option>
                  <?php endforeach; ?>
                </select>
                <div class="text-xs text-slate-500 mt-1">Change the supplier’s primary contact.</div>
              <?php else: ?>
                <input class="input" name="contact_person_id" placeholder="Add contacts after saving" disabled>
                <div class="text-xs text-slate-500 mt-1">Save this supplier first, then add staff.</div>
              <?php endif; ?>
            </div>

            <div><label class="block text_sm mb-1">Main Phone</label><input class="input" name="main_phone" value="<?= htmlspecialchars($s['main_phone']) ?>"></div>
            <div><label class="block text_sm mb-1">Main Email</label><input class="input" type="email" name="main_email" value="<?= htmlspecialchars($s['main_email']) ?>"></div>
            <div><label class="block text_sm mb-1">Website</label><input class="input" name="website" value="<?= htmlspecialchars($s['website']) ?>"></div>

            <div><label class="block text_sm mb-1">Fax</label><input class="input" name="fax" value="<?= htmlspecialchars($s['fax']) ?>"></div>
            <div><label class="block text_sm mb-1">Category</label><input class="input" name="category" value="<?= htmlspecialchars($s['category']) ?>"></div>
            <div><label class="block text_sm mb-1">Status</label>
              <select class="input" name="status">
                <?php $opts=['active','inactive','pending','suspended']; foreach($opts as $opt): ?>
                <option value="<?= $opt ?>" <?= (norm_status($s['status']??'')===$opt)?'selected':'' ?>><?= ucfirst($opt) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div><label class="block text_sm mb-1">Rating</label><input class="input" type="number" step="0.1" name="rating" value="<?= htmlspecialchars((string)$s['rating']) ?>"></div>
            <div><label class="block text_sm mb-1">Credit Limit</label><input class="input" type="number" step="0.01" name="credit_limit" value="<?= htmlspecialchars((string)$s['credit_limit']) ?>"></div>
            <div class="md:col-span-3"><label class="block text_sm mb-1">Payment Terms</label><input class="input" name="payment_terms" value="<?= htmlspecialchars($s['payment_terms']) ?>"></div>

            <div class="md:col-span-3"><label class="block text_sm mb-1">Description</label><textarea class="input" name="description" rows="3"><?= htmlspecialchars($s['description']) ?></textarea></div>

            <div class="md:col-span-3 flex items-center gap-2"><input type="checkbox" id="is_prefered" name="is_prefered" <?= !empty($s['is_prefered']) ? 'checked' : '' ?>><label for="is_prefered">Preferred Supplier</label></div>

            <div class="md:col-span-2"><label class="block text_sm mb-1">Address Line 1</label><input class="input" name="address_line1" value="<?= htmlspecialchars($s['address_line1']) ?>"></div>
            <div class="md:col-span-2"><label class="block text_sm mb-1">Address Line 2</label><input class="input" name="address_line2" value="<?= htmlspecialchars($s['address_line2']) ?>"></div>

            <div><label class="block text_sm mb-1">City</label><input class="input" name="city" value="<?= htmlspecialchars($s['city']) ?>"></div>
            <div><label class="block text_sm mb-1">Province/State</label><input class="input" name="province" value="<?= htmlspecialchars($s['province']) ?>"></div>
            <div><label class="block text_sm mb-1">Country</label><input class="input" name="country" value="<?= htmlspecialchars($s['country']) ?>"></div>
            <div><label class="block text_sm mb-1">Postal Code</label><input class="input" name="postal_code" value="<?= htmlspecialchars($s['postal_code']) ?>"></div>

            <div class="md:col-span-3 mt-2 flex flex-nowrap justify-between gap-2">
              <a class="btn btn-sm" href="<?= $SELF ?>"><i data-lucide="chevron-left"></i> Back</a>
              <div class="flex flex-nowrap gap-2">
                <?php if ($action==='edit'): ?>
                  <form method="post" action="<?= $SELF ?>?action=delete" onsubmit="return confirm('Delete this supplier and contacts?')" class="inline-block">
                    <input type="hidden" name="csrf" value="<?= $CSRF ?>">
                    <input type="hidden" name="supplier_id" value="<?= (int)$s['supplier_id'] ?>">
                    <button class="btn btn-danger btn-sm" type="submit"><i data-lucide="trash-2"></i> Delete Supplier</button>
                  </form>
                <?php endif; ?>
                <button class="btn btn-primary btn-sm" type="submit"><i data-lucide="save"></i> <?= $action==='edit'?'Update Supplier':'Create Supplier' ?></button>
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
            <table class="min-w-full w-full">
              <thead class="table-head">
                <tr>
                  <th class="text-left p-3">Primary</th>
                  <th class="text-left p-3">Name</th>
                  <th class="text-left p-3 hidden sm:table-cell">Job Title</th>
                  <th class="text-left p-3 hidden md:table-cell">Department</th>
                  <th class="text-left p-3">Email</th>
                  <th class="text-left p-3 hidden lg:table-cell">Mobile</th>
                  <th class="text-left p-3 hidden lg:table-cell">Office Phone</th>
                  <th class="text-right p-3">Actions</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach($contacts as $c): ?>
                <tr class="border-b last:border-0 hover:bg-slate-50">
                  <td class="p-3"><?= !empty($c['is_primary']) ? '✔' : '' ?></td>
                  <td class="p-3">
                    <div><?= htmlspecialchars(trim(($c['first_name']??'').' '.($c['last_name']??''))) ?></div>
                    <div class="sm:hidden text-xs text-slate-500"><?= htmlspecialchars(($c['job_title']??'')) ?></div>
                  </td>
                  <td class="p-3 hidden sm:table-cell"><?= htmlspecialchars($c['job_title']??'') ?></td>
                  <td class="p-3 hidden md:table-cell"><?= htmlspecialchars($c['department']??'') ?></td>
                  <td class="p-3"><?= htmlspecialchars($c['email']??'') ?></td>
                  <td class="p-3 hidden lg:table-cell"><?= htmlspecialchars($c['mobile']??'') ?></td>
                  <td class="p-3 hidden lg:table-cell"><?= htmlspecialchars($c['office_phone']??'') ?></td>
                  <td class="p-3 text-right">
                    <div class="flex flex-nowrap justify-end items-center gap-2">
                      <details class="inline-block">
                        <summary class="btn btn-xs">Edit</summary>
                        <form method="post" action="<?= $SELF ?>?action=edit_staff" class="mt-2 p-3 border rounded-lg bg-white shadow max-w-[720px]">
                          <input type="hidden" name="csrf" value="<?= $CSRF ?>">
                          <input type="hidden" name="supplier_id" value="<?= (int)$s['supplier_id'] ?>">
                          <input type="hidden" name="contact_person_id" value="<?= (int)$c['contact_person_id'] ?>">

                          <div class="grid grid-cols-1 md:grid-cols-3 gap-2">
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
                            <button class="btn btn-primary btn-sm" type="submit"><i data-lucide="save"></i> Save</button>
                          </div>
                        </form>
                      </details>

                      <form class="inline-block" method="post" action="<?= $SELF ?>?action=delete_staff" onsubmit="return confirm('Delete this contact?')">
                        <input type="hidden" name="csrf" value="<?= $CSRF ?>">
                        <input type="hidden" name="supplier_id" value="<?= (int)$s['supplier_id'] ?>">
                        <input type="hidden" name="contact_person_id" value="<?= (int)$c['contact_person_id'] ?>">
                        <button class="btn btn-danger btn-xs" type="submit"><i data-lucide="trash-2"></i> Delete</button>
                      </form>
                    </div>
                  </td>
                </tr>
                <?php endforeach; ?>
                <?php if (!$contacts): ?>
                <tr><td colspan="8" class="p-6 text-center text-slate-500">No contacts yet.</td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>

          <div class="mt-6 border-top pt-4">
            <h4 class="font-semibold mb-3">Add Contact</h4>
            <form method="post" action="<?= $SELF ?>?action=create_staff" class="grid grid-cols-1 md:grid-cols-4 gap-3">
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
                <button class="btn btn-primary btn-sm" type="submit"><i data-lucide="user-plus"></i> Add Contact</button>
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
    window.addEventListener('load', ()=>{
      if (window.lucide) lucide.createIcons();
      const btn = document.getElementById('menuToggle');
      const drawer = document.getElementById('mobileDrawer');
      if (btn && drawer){ btn.addEventListener('click', ()=> drawer.classList.toggle('hidden')); }
    });

    // Live Search client logic
    (function(){
      const input = document.getElementById('liveSearch');
      const box = document.getElementById('suggestBox');
      if(!input || !box) return;
      let timer = null;
      let cache = new Map();
      let currentIndex = -1;

      function debounce(fn, ms){
        return function(...args){
          clearTimeout(timer);
          timer = setTimeout(()=>fn.apply(this,args), ms);
        }
      }
      function escapeHtml(s){
        return s.replace(/[&<>\"']/g, function(m){ return ({ '&':'&amp;','<':'&lt;','>':'&gt;','\"':'&quot;', \"'\":'&#39;' })[m]; });
      }
      function highlight(text, q){
        if(!q) return escapeHtml(text);
        try{
          const rx = new RegExp('('+q.replace(/[.*+?^${}()|[\]\\]/g,'\\$&')+')','ig');
          return escapeHtml(text).replace(rx,'<span class=\"hl\">$1</span>');
        }catch(e){ return escapeHtml(text); }
      }
      function render(items, q){
        if(!Array.isArray(items)) items = [];
        if(items.length===0){
          box.innerHTML = `<div class="suggest-item"><div class="suggest-meta">No matches</div></div>`;
          box.classList.remove('hidden');
          currentIndex=-1; return;
        }
        const rows = items.map((it,i)=>{
          const title = highlight(it.company_name || '-', q);
          const code = it.supplier_code ? ' • ' + highlight(it.supplier_code, q) : '';
          const meta = [it.main_email||'', it.city||''].filter(Boolean).join(' • ');
          const pref = it.is_prefered ? '<span class=\"chip chip-preferred\">★ Preferred</span>' : '';
          return `<div class=\"suggest-item\" data-id=\"${it.supplier_id}\" data-i=\"${i}\" role=\"option\" aria-selected=\"${i===currentIndex}\">
                    <div>
                      <div class=\"suggest-title\">${title}${code}</div>
                      <div class=\"suggest-meta\">${escapeHtml(meta)}</div>
                    </div>
                    <div class=\"suggest-meta\">${pref}</div>
                  </div>`;
        }).join('');
        box.innerHTML = rows;
        box.classList.remove('hidden');
      }
      async function query(q){
        const key = q.trim().toLowerCase();
        if(cache.has(key)){ render(cache.get(key), q); return; }
        const url = `<?= $SELF ?>?action=live&q=${encodeURIComponent(q)}&limit=8`;
        box.innerHTML = `<div class="suggest-item"><div class="suggest-meta">Loading...</div></div>`;
        box.classList.remove('hidden');
        let data = null;
        try {
          const res = await fetch(url, {headers:{'Accept':'application/json'}});
          if(!res.ok){ box.innerHTML=`<div class="suggest-item"><div class="suggest-meta">Error ${res.status}</div></div>`; return; }
          data = await res.json();
        } catch (e) {
          box.innerHTML=`<div class="suggest-item"><div class="suggest-meta">Network error</div></div>`; return;
        }
        const items = (data && Array.isArray(data.items)) ? data.items : [];
        cache.set(key, items);
        render(items, q);
      }
      const debounced = debounce(()=>{
        const q = input.value.trim();
        if(q.length < 1){ box.innerHTML=''; box.classList.add('hidden'); currentIndex=-1; return; }
        query(q);
      }, 220);
      input.addEventListener('input', debounced);

      input.addEventListener('keydown', (e)=>{
        const items = Array.from(box.querySelectorAll('.suggest-item'));
        if(!items.length) return;
        if(e.key === 'ArrowDown'){ e.preventDefault(); currentIndex = (currentIndex+1) % items.length; updateActive(items); }
        else if(e.key === 'ArrowUp'){ e.preventDefault(); currentIndex = (currentIndex-1+items.length) % items.length; updateActive(items); }
        else if(e.key === 'Enter'){ if(currentIndex>=0){ e.preventDefault(); items[currentIndex].click(); } else { if(!box.classList.contains('hidden')) e.preventDefault(); } }
        else if(e.key === 'Escape'){ box.classList.add('hidden'); currentIndex=-1; }
      });
      function updateActive(items){
        items.forEach((el,i)=> el.setAttribute('aria-selected', i===currentIndex ? 'true':'false'));
        const active = items[currentIndex];
        if(active){
          const r = active.getBoundingClientRect();
          const b = box.getBoundingClientRect();
          if(r.bottom > b.bottom) active.scrollIntoView(false);
          if(r.top < b.top) active.scrollIntoView();
        }
      }
      box.addEventListener('click', (e)=>{
        const el = e.target.closest('.suggest-item');
        if(!el) return;
        const id = el.getAttribute('data-id');
        if(id){
          const t = el.querySelector('.suggest-title')?.textContent || '';
          input.value = t.trim();
          window.location.href = `<?= $SELF ?>?action=list&q=${encodeURIComponent(input.value)}`;
        }
      });
      document.addEventListener('click', (e)=>{
        if(!box.contains(e.target) && e.target !== input){
          box.classList.add('hidden');
        }
      });
    })();

    // Toggle inline Add Staff rows
    (function(){
      const on = (sel, ev, fn) => document.addEventListener(ev, e => {
        const t = e.target.closest(sel);
        if (t) fn(e, t);
      });
      on('[data-add-staff-id]', 'click', (e, btn) => {
        const id = btn.getAttribute('data-add-staff-id');
        const row = document.getElementById('row-addstaff-' + id);
        if (!row) return;
        row.classList.toggle('hidden');
        if (window.lucide) lucide.createIcons();
      });
      on('[data-cancel-add-staff]', 'click', (e, btn) => {
        const id = btn.getAttribute('data-cancel-add-staff');
        const row = document.getElementById('row-addstaff-' + id);
        if (!row) return;
        row.classList.add('hidden');
      });
    })();
  </script>
</body>
</html>
