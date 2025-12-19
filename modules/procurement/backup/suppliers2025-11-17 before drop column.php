<?php
// modules/procurement/suppliers.php
// Supplier Management module (migrated from sup_v23_save_add_contact_cat_search_full.php)
// Assumes config/config.php has already been loaded and provides:
// - $pdo (PDO connection)
// - helper functions: g(), p(), redirect(), bool01(), norm_status(), check_csrf()
// - session + CSRF: $_SESSION['csrf'] and $CSRF
//
// $SELF is set in index.php and should be the entry script (e.g., 'index.php').

// Base URL for this module routed through index.php
$SUP_BASE = $SELF . '?section=procurement&sub=suppliers';

// ---------- Original Supplier logic ----------
$action = g('action','list');
$flash  = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);

// ---------- Live search JSON endpoint ----------
if ($action === 'live') {
  header('Content-Type: application/json; charset=utf-8');
  try {
    $q = g('q',''); $limit = max(1, min(10, (int)g('limit', 8)));
    if ($q==='') { echo json_encode(['items'=>[]]); exit; }
    $like = '%'.$q.'%';
    $sql = "SELECT id AS supplier_id, supplier_code, company_name, main_email, main_phone, city, category, status, is_prefered
            FROM suppliers
            WHERE company_name LIKE ? OR supplier_code LIKE ? OR main_email LIKE ? OR main_phone LIKE ? OR city LIKE ? OR category LIKE ?
            ORDER BY company_name ASC LIMIT $limit";
    $st = $pdo->prepare($sql);
    $st->execute([$like,$like,$like,$like,$like,$like]);
    $rows = $st->fetchAll();
    echo json_encode(['items'=>$rows]);
  } catch(Throwable $e){
    http_response_code(500);
    echo json_encode(['error'=>true,'message'=>$e->getMessage()]);
  }
  exit;
}

// ---------- Utilities for validation ----------

function validate_supplier_fields(array $data): array {
  $errors = [];
  if ($data['company_name'] === '') $errors[] = 'Company name is required.';
  if ($data['supplier_code'] === '') $errors[] = 'Supplier code is required.';
  if ($data['main_email'] !== '' && !filter_var($data['main_email'], FILTER_VALIDATE_EMAIL)) {
    $errors[] = 'Main email is invalid.';
  }
  if ($data['credit_limit'] !== '' && !is_numeric($data['credit_limit'])) {
    $errors[] = 'Credit limit must be numeric.';
  }
  if (!in_array($data['status'], ['active','inactive','pending','suspended'], true)) {
    $errors[] = 'Invalid status.';
  }
  if ($data['rating'] !== '' && (!ctype_digit($data['rating']) || (int)$data['rating'] < 1 || (int)$data['rating'] > 5)) {
    $errors[] = 'Rating must be between 1 and 5.';
  }
  return $errors;
}

function load_supplier_with_contacts(PDO $pdo, int $id): ?array {
  // Supplier
  $st = $pdo->prepare("SELECT * FROM suppliers WHERE id = ? AND deleted_at IS NULL");
  $st->execute([$id]);
  $sup = $st->fetch();
  if (!$sup) return null;

  // Contacts
  $st = $pdo->prepare("SELECT * FROM supplier_staff WHERE supplier_id = ? ORDER BY is_primary DESC, id ASC");
  $st->execute([$id]);
  $contacts = $st->fetchAll();

  $sup['contacts'] = $contacts;
  return $sup;
}

// ---------- Handle POST actions (create/update/delete) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();

  $postAction = p('post_action','');

  // -------- Save supplier (create or update) --------
  if ($postAction === 'save_supplier') {
    $mode        = p('mode','create');
    $supplier_id = (int)p('supplier_id', 0);

    $fields = [
      'supplier_code'    => p('supplier_code',''),
      'company_name'     => p('company_name',''),
      'contact_person_id'=> p('contact_person_id','') !== '' ? (int)p('contact_person_id',0) : null,
      'main_phone'       => p('main_phone',''),
      'website'          => p('website',''),
      'fax'              => p('fax',''),
      'main_email'       => p('main_email',''),
      'category'         => p('category',''),
      'status'           => norm_status(p('status','inactive')),
      'rating'           => p('rating',''),
      'credit_limit'     => p('credit_limit',''),
      'payment_terms'    => p('payment_terms',''),
      'description'      => p('description',''),
      'is_prefered'      => bool01(p('is_prefered',0)),
      'address_line1'    => p('address_line1',''),
      'address_line2'    => p('address_line2',''),
      'city'             => p('city',''),
      'province'         => p('province',''),
      'country'          => p('country',''),
      'postal_code'      => p('postal_code',''),
    ];

    $errors = validate_supplier_fields($fields);
    if ($errors) {
      $_SESSION['flash'] = ['type'=>'error','msg'=>implode('<br>', $errors)];
      $back = $action==='edit' ? ($SUP_BASE.'&action=edit&id='.$supplier_id) : ($SUP_BASE.'&action=create');
      redirect($back);
    }

    $cols = array_keys($fields);

    if ($mode === 'edit' && $supplier_id > 0) {
      // Update existing
      $set = implode(', ', array_map(fn($c)=>"$c = :$c", $cols));
      $sql = "UPDATE suppliers SET $set, updated_at = NOW() WHERE id = :id";
      $st  = $pdo->prepare($sql);
      foreach ($fields as $k=>$v) {
        if ($k === 'credit_limit' && $v === '') $v = null;
        if ($k === 'rating' && $v === '') $v = null;
        $st->bindValue(':'.$k, $v);
      }
      $st->bindValue(':id', $supplier_id, PDO::PARAM_INT);
      $st->execute();
      $_SESSION['flash'] = ['type'=>'ok','msg'=>'Supplier updated'];
      redirect($SUP_BASE.'&action=edit&id='.$supplier_id);
    } else {
      // Create new supplier
      $colsStr = implode(',', $cols);
      $phStr   = implode(',', array_map(fn($c)=>":$c",$cols));
      $sql = "INSERT INTO suppliers ($colsStr, created_at, updated_at) VALUES ($phStr, NOW(), NOW())";
      $st  = $pdo->prepare($sql);
      foreach ($fields as $k=>$v) {
        if ($k === 'credit_limit' && $v === '') $v = null;
        if ($k === 'rating' && $v === '') $v = null;
        $st->bindValue(':'.$k, $v);
      }
      $st->execute();
      $newId = (int)$pdo->lastInsertId();
      $_SESSION['flash'] = ['type'=>'ok','msg'=>'Supplier created'];
      if (p('after') === 'add_contact') {
        redirect($SUP_BASE.'&action=edit&id='.$newId.'#add-contact');
      } else {
        redirect($SUP_BASE.'&action=edit&id='.$newId);
      }
    }
  }

  // -------- Delete supplier & contacts --------
  if ($postAction === 'delete_supplier') {
    $supplier_id = (int)p('supplier_id',0);
    if ($supplier_id > 0) {
      // soft delete supplier
      $st = $pdo->prepare("UPDATE suppliers SET deleted_at = NOW() WHERE id = ?");
      $st->execute([$supplier_id]);
      // delete contacts
      $st = $pdo->prepare("DELETE FROM supplier_staff WHERE supplier_id = ?");
      $st->execute([$supplier_id]);
      $_SESSION['flash'] = ['type'=>'ok','msg'=>'Supplier and contacts deleted'];
    }
    redirect($SUP_BASE);
  }

  // -------- Create / edit / delete staff (contacts) --------
  if ($postAction === 'save_staff') {
    $supplier_id = (int)p('supplier_id',0);
    $staff_id    = (int)p('staff_id',0);
    $is_primary  = bool01(p('is_primary',0));

    $fields = [
      'first_name'  => p('first_name',''),
      'last_name'   => p('last_name',''),
      'email'       => p('email',''),
      'phone'       => p('phone',''),
      'position'    => p('position',''),
      'notes'       => p('notes',''),
      'is_primary'  => $is_primary,
    ];

    $errors = [];
    if ($fields['first_name'] === '' && $fields['last_name'] === '') {
      $errors[] = 'Contact name is required.';
    }
    if ($fields['email'] !== '' && !filter_var($fields['email'], FILTER_VALIDATE_EMAIL)) {
      $errors[] = 'Email is invalid.';
    }

    if ($errors) {
      $_SESSION['flash'] = ['type'=>'error','msg'=>implode('<br>', $errors)];
      redirect($SUP_BASE.'&action=edit&id='.$supplier_id);
    }

    // Ensure only one primary per supplier
    if ($is_primary && $supplier_id > 0) {
      $st = $pdo->prepare("UPDATE supplier_staff SET is_primary = 0 WHERE supplier_id = ?");
      $st->execute([$supplier_id]);
    }

    if ($staff_id > 0) {
      // update
      $set = implode(', ', array_map(fn($c)=>"$c = :$c", array_keys($fields)));
      $sql = "UPDATE supplier_staff SET $set, updated_at = NOW() WHERE id = :id AND supplier_id = :supplier_id";
      $st  = $pdo->prepare($sql);
      foreach ($fields as $k=>$v) {
        $st->bindValue(':'.$k, $v);
      }
      $st->bindValue(':id', $staff_id, PDO::PARAM_INT);
      $st->bindValue(':supplier_id', $supplier_id, PDO::PARAM_INT);
      $st->execute();
      $_SESSION['flash'] = ['type'=>'ok','msg'=>'Contact updated'];
    } else {
      // insert
      $cols = array_keys($fields);
      $colsStr = implode(',', $cols);
      $phStr   = implode(',', array_map(fn($c)=>":$c",$cols));
      $sql = "INSERT INTO supplier_staff ($colsStr, supplier_id, created_at, updated_at)
              VALUES ($phStr, :supplier_id, NOW(), NOW())";
      $st  = $pdo->prepare($sql);
      foreach ($fields as $k=>$v) {
        $st->bindValue(':'.$k, $v);
      }
      $st->bindValue(':supplier_id', $supplier_id, PDO::PARAM_INT);
      $st->execute();
      $newContactId = (int)$pdo->lastInsertId();

      // If supplier has no primary yet, make this one primary and update supplier.contact_person_id
      if ($is_primary) {
        $st = $pdo->prepare("UPDATE suppliers SET contact_person_id = ?, updated_at = NOW() WHERE id = ?");
        $st->execute([$newContactId, $supplier_id]);
      }

      $_SESSION['flash'] = ['type'=>'ok','msg'=>'Contact added'];
    }

    redirect($SUP_BASE.'&action=edit&id='.$supplier_id);
  }

  if ($postAction === 'delete_staff') {
    $supplier_id = (int)p('supplier_id',0);
    $staff_id    = (int)p('staff_id',0);

    if ($supplier_id > 0 && $staff_id > 0) {
      // If this was primary, clear supplier.contact_person_id
      $st = $pdo->prepare("SELECT is_primary FROM supplier_staff WHERE id = ? AND supplier_id = ?");
      $st->execute([$staff_id, $supplier_id]);
      $row = $st->fetch();
      $wasPrimary = $row && !empty($row['is_primary']);

      $st = $pdo->prepare("DELETE FROM supplier_staff WHERE id = ? AND supplier_id = ?");
      $st->execute([$staff_id, $supplier_id]);

      if ($wasPrimary) {
        $st = $pdo->prepare("UPDATE suppliers SET contact_person_id = NULL, updated_at = NOW() WHERE id = ?");
        $st->execute([$supplier_id]);
      }

      $_SESSION['flash'] = ['type'=>'ok','msg'=>'Contact deleted'];
    }

    redirect($SUP_BASE.'&action=edit&id='.$supplier_id);
  }
}

// ---------- Fetch data for listing / editing ----------

$searchQ = g('q','');
$statusFilter = g('status','');
$categoryFilter = g('category','');

$suppliers = [];
$currentSupplier = null;
$contacts = [];

if ($action === 'edit') {
  $id = (int)g('id',0);
  if ($id > 0) {
    $currentSupplier = load_supplier_with_contacts($pdo, $id);
    if ($currentSupplier) {
      $contacts = $currentSupplier['contacts'] ?? [];
    }
  }
}

// For list view
if ($action === 'list' || $action === 'edit' || $action === 'create') {
    // start with suppliers table alias `s`
    $where = ["s.deleted_at IS NULL"];
    $params = [];

    if ($searchQ !== '') {
        $where[] = "(s.company_name   LIKE ?
                 OR s.supplier_code  LIKE ?
                 OR s.main_email     LIKE ?
                 OR s.main_phone     LIKE ?
                 OR s.city           LIKE ?
                 OR s.category       LIKE ?)";
        $like = '%' . $searchQ . '%';
        $params = array_merge($params, [$like,$like,$like,$like,$like,$like]);
    }

    if ($statusFilter !== '') {
        $where[] = "s.status = ?";
        $params[] = norm_status($statusFilter);
    }

    if ($categoryFilter !== '') {
        $where[] = "s.category LIKE ?";
        $params[] = '%' . $categoryFilter . '%';
    }

    $sql = "SELECT 
                s.*, 
                ss.first_name AS primary_first_name,
                ss.last_name  AS primary_last_name,
                ss.email      AS primary_email,
                s.main_phone  AS primary_phone
            FROM suppliers s
            LEFT JOIN supplier_staff ss 
              ON ss.supplier_id = s.id 
             AND ss.is_primary  = 1
            WHERE " . implode(' AND ', $where) . "
            ORDER BY s.company_name ASC";

    $st = $pdo->prepare($sql);
    $st->execute($params);
    $suppliers = $st->fetchAll();
}

// Build category options (distinct)
$catRows = $pdo->query("SELECT DISTINCT category FROM suppliers WHERE category IS NOT NULL AND category <> '' ORDER BY category ASC")->fetchAll();
$categories = array_map(fn($r)=>$r['category'],$catRows);
$showDetail = ($action === 'create') || ($action === 'edit' && $currentSupplier);

?>
<style>
    .glass{backdrop-filter:blur(10px);background:rgba(255,255,255,.7)}
    .gradient-bar{background:linear-gradient(135deg,#3b82f6,#06b6d4);box-shadow:0 8px 20px rgba(2,6,23,.15)}
    .card{background:#fff;border-radius:1rem;box-shadow:0 12px 24px rgba(2,6,23,.06),0 2px 8px rgba(2,6,23,.08)}
    .dept-btn{display:inline-flex;align-items:center;gap:.5rem;padding:.5rem .75rem;border-radius:.75rem;font-weight:600}
    .dept-btn:hover{background:#e2e8f0}
    .sub-nav{display:flex;gap:.25rem;flex-wrap:nowrap;overflow-x:auto;-webkit-overflow-scrolling:touch;scrollbar-width:thin}
    .sub-nav-btn{padding:.25rem .5rem;border-radius:.5rem;border:1px solid transparent;font-weight:600;font-size:.85rem;line-height:1.1;white-space:nowrap;color:#0f172a}
    .sub-nav-btn:hover{background:#e2e8f0}
    .sub-nav-btn-active{background:#0f172a;color:#fff}
    .btn{display:inline-flex;align-items:center;gap:.4rem;padding:.45rem .7rem;font-weight:600;border-radius:.75rem;border:1px solid #cbd5e1;background:#fff;font-size:.9rem}
    .btn:hover{background:#e2e8f0}
    .btn-primary{background:#0f172a;color:#fff;border-color:#0f172a}
    .btn-primary:hover{opacity:.9}
    .btn-xs{padding:.2rem .45rem;font-size:.75rem;border-radius:.5rem}
    .btn-sm{padding:.35rem .6rem;font-size:.8rem}
    .btn-ghost{background:transparent;border-color:transparent}
    .btn-ghost:hover{background:#e2e8f0}
    .chip{display:inline-flex;align-items:center;padding:0 .5rem;border-radius:999px;font-size:.7rem;font-weight:600;line-height:1.5}
    .chip-status-active{background:#dcfce7;color:#166534}
    .chip-status-inactive{background:#fee2e2;color:#b91c1c}
    .chip-status-pending{background:#fef9c3;color:#854d0e}
    .chip-status-suspended{background:#e0f2fe;color:#1d4ed8}
    .chip-preferred{background:#fef3c7;color:#92400e}
    .tag{display:inline-flex;align-items:center;padding:0 .4rem;border-radius:.5rem;font-size:.7rem;background:#e5e7eb;color:#374151}
    .tag-muted{background:#e5e7eb;color:#4b5563}
    .tag-primary{background:#dbeafe;color:#1d4ed8}
    .tag-soft{background:#f3e8ff;color:#6d28d9}
    .input{width:100%;border-radius:.75rem;border:1px solid #cbd5e1;padding:.4rem .7rem;font-size:.9rem}
    .input:focus{outline:none;border-color:#0f172a;box-shadow:0 0 0 1px #0f172a33}
    .input-sm{padding:.3rem .55rem;font-size:.8rem;border-radius:.6rem}
    .input[disabled]{background:#f9fafb;color:#9ca3af}
    .select{width:100%;border-radius:.75rem;border:1px solid #cbd5e1;padding:.4rem .7rem;font-size:.9rem;background-color:#fff}
    .select:focus{outline:none;border-color:#0f172a;box-shadow:0 0 0 1px #0f172a33}
    .textarea{width:100%;min-height:70px;border-radius:.75rem;border:1px solid #cbd5e1;padding:.4rem .7rem;font-size:.9rem}
    .textarea:focus{outline:none;border-color:#0f172a;box-shadow:0 0 0 1px #0f172a33}
    .table{width:100%;border-collapse:separate;border-spacing:0;border-radius:1rem;overflow:hidden}
    .table thead th{background:#f1f5f9;font-size:.75rem;font-weight:600;text-transform:uppercase;letter-spacing:.05em;color:#64748b;padding:.5rem .75rem;border-bottom:1px solid #e5e7eb;white-space:nowrap}
    .table tbody td{padding:.45rem .75rem;font-size:.85rem;color:#0f172a;border-bottom:1px solid #e5e7eb;vertical-align:top}
    .table tbody tr:hover{background:#f9fafb}
    .table tbody tr:last-child td{border-bottom:none}
    .badge-rating{display:inline-flex;align-items:center;gap:.15rem;font-size:.7rem;font-weight:600;padding:.05rem .35rem;border-radius:999px;background:#eff6ff;color:#1d4ed8}
    .badge-credit{font-size:.7rem;padding:.05rem .35rem;border-radius:999px;background:#fef9c3;color:#854d0e}
    .pill-filter{display:inline-flex;align-items:center;gap:.25rem;padding:.25rem .55rem;border-radius:999px;font-size:.75rem;border:1px solid #cbd5e1;background:#fff;cursor:pointer}
    .pill-filter-active{background:#0f172a;color:#fff;border-color:#0f172a}
    .pill-filter i{width:.9rem;height:.9rem}
    .hl{background:#fef08a}
    .suggest-box{position:absolute;z-index:30;top:100%;left:0;right:0;border-radius:.75rem;border:1px solid #e5e7eb;background:#fff;box-shadow:0 10px 25px rgba(15,23,42,.1);max-height:260px;overflow:auto}
    .suggest-item{padding:.35rem .6rem;border-bottom:1px solid #f1f5f9;font-size:.85rem;cursor:pointer;display:flex;align-items:center;justify-content:space-between;gap:.75rem}
    .suggest-item:last-child{border-bottom:none}
    .suggest-item[aria-selected=\"true\"]{background:#eff6ff}
    .suggest-title{font-weight:600}
    .suggest-meta{font-size:.75rem;color:#6b7280}
    .w_full{width:100%}
    @media(min-width:640px){.w_full{width:auto}}
</style>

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

        <div class="grid gap-4 <?= $showDetail ? 'lg:grid-cols-2' : 'lg:grid-cols-1' ?> items-start">

          <!-- Left: list & search -->
          <div class="card p-4 lg:p-5 w-full">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between mb-3">
              <div>
                <div class="text-sm font-semibold text-slate-800 flex items-center gap-2">
                  <i data-lucide="truck"></i>
                  <span>Suppliers</span>
                </div>
                <div class="text-xs text-slate-500 mt-0.5">
                  Manage supplier master data and primary contacts.
                </div>
              </div>
            </div>

            <form class="grid grid-cols-1 md:grid-cols-5 gap-3 items-start md:items-center" method="get" action="<?= $SUP_BASE ?>">
              <input type="hidden" name="section" value="procurement">
              <input type="hidden" name="sub" value="suppliers">
              <div class="md:col-span-2 relative">
                <label class="block text-xs font-semibold text-slate-500 mb-1">Search</label>
                <div class="relative">
                  <input id="liveSearch" name="q" class="input input-sm pl-7" placeholder="Search by name, code, email, city, category..." value="<?= htmlspecialchars($searchQ) ?>">
                  <div class="absolute inset-y-0 left-2 flex items-center pointer-events-none">
                    <i data-lucide="search" class="w-3.5 h-3.5 text-slate-400"></i>
                  </div>
                </div>
                <div id="suggestBox" class="suggest-box hidden mt-1"></div>
              </div>

              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Status</label>
                <select name="status" class="select select-sm">
                  <option value="">All</option>
                  <option value="active"   <?= $statusFilter==='active'?'selected':'' ?>>Active</option>
                  <option value="inactive" <?= $statusFilter==='inactive'?'selected':'' ?>>Inactive</option>
                  <option value="pending"  <?= $statusFilter==='pending'?'selected':'' ?>>Pending</option>
                  <option value="suspended"<?= $statusFilter==='suspended'?'selected':'' ?>>Suspended</option>
                </select>
              </div>

              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Category</label>
                <input list="supplierCategories" name="category" class="input input-sm" value="<?= htmlspecialchars($categoryFilter) ?>" placeholder="Category">
                <datalist id="supplierCategories">
                  <?php foreach ($categories as $cat): ?>
                    <option value="<?= htmlspecialchars($cat) ?>"></option>
                  <?php endforeach; ?>
                </datalist>
              </div>

              <div class="flex gap-2 justify-end md:justify-start">
                <button class="btn btn-sm w_full sm:w-auto" type="submit">
                  <i data-lucide="filter"></i><span>Filter</span>
                </button>
                <a class="btn btn-sm w_full sm:w-auto" href="<?= $SUP_BASE ?>"><i data-lucide="x"></i> Clear</a>
              </div>
            </form>

            <div class="mt-4 flex justify-between items-center">
              <div class="text-xs text-slate-500">
                <?= count($suppliers) ?> supplier(s) found
              </div>
              <a class="btn btn-primary btn-sm w_full sm:w-auto" href="<?= $SUP_BASE ?>&action=create">
                <i data-lucide="user-plus"></i> New Supplier
              </a>
            </div>

            <div class="mt-3 overflow-x-auto">
              <table class="table">
                <thead>
                  <tr>
                    <th>Supplier</th>
                    <th>Primary Contact</th>
                    <th>Category & Status</th>
                    <th class="text-right">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  <?php if (!$suppliers): ?>
                    <tr>
                      <td colspan="4" class="text-center text-sm text-slate-500 py-6">
                        No suppliers found. Try adjusting filters or create a new supplier.
                      </td>
                    </tr>
                  <?php else: ?>
                    <?php foreach ($suppliers as $s): ?>
                      <?php
                        $pref = !empty($s['is_prefered']);
                        $rating = $s['rating'] !== null && $s['rating'] !== '' ? (int)$s['rating'] : null;
                        $credit = $s['credit_limit'] !== null && $s['credit_limit'] !== '' ? (float)$s['credit_limit'] : null;
                      ?>
                      <tr>
                        <td>
                          <div class="font-semibold text-slate-900">
                            <?= htmlspecialchars($s['company_name'] ?: '-') ?>
                            <?php if ($pref): ?>
                              <span class="chip chip-preferred ml-1">★ Preferred</span>
                            <?php endif; ?>
                          </div>
                          <div class="text-xs text-slate-500 mt-0.5 flex flex-wrap gap-1">
                            <?php if ($s['supplier_code']): ?>
                              <span class="tag tag-muted">Code: <?= htmlspecialchars($s['supplier_code']) ?></span>
                            <?php endif; ?>
                            <?php if ($s['city']): ?>
                              <span class="tag tag-soft"><?= htmlspecialchars($s['city']) ?></span>
                            <?php endif; ?>
                            <?php if ($s['main_email']): ?>
                              <span class="tag tag-muted"><?= htmlspecialchars($s['main_email']) ?></span>
                            <?php endif; ?>
                            <?php if ($credit !== null): ?>
                              <span class="badge-credit">Limit $<?= number_format($credit,2) ?></span>
                            <?php endif; ?>
                            <?php if ($rating !== null): ?>
                              <span class="badge-rating"><?= str_repeat('★',$rating) ?><span><?= $rating ?>/5</span></span>
                            <?php endif; ?>
                          </div>
                        </td>
                        <td>
                          <?php if (!empty($s['primary_first_name']) || !empty($s['primary_last_name'])): ?>
                            <div class="font-medium text-slate-900">
                              <?= htmlspecialchars(trim(($s['primary_first_name'] ?? '').' '.($s['primary_last_name'] ?? ''))) ?>
                            </div>
                            <div class="text-xs text-slate-500 mt-0.5 space-y-0.5">
                              <?php if (!empty($s['primary_email'])): ?>
                                <div><?= htmlspecialchars($s['primary_email']) ?></div>
                              <?php endif; ?>
                              <?php if (!empty($s['primary_phone'])): ?>
                                <div><?= htmlspecialchars($s['primary_phone']) ?></div>
                              <?php endif; ?>
                            </div>
                          <?php else: ?>
                            <div class="text-xs text-slate-500 italic">No primary contact</div>
                          <?php endif; ?>
                        </td>
                        <td>
                          <div class="flex flex-wrap gap-1 text-xs">
                            <?php if ($s['category']): ?>
                              <span class="tag tag-primary"><?= htmlspecialchars($s['category']) ?></span>
                            <?php endif; ?>
                            <?php
                              $status = $s['status'] ?? 'inactive';
                              $chipCls = 'chip-status-inactive';
                              if     ($status==='active')    $chipCls='chip-status-active';
                              elseif ($status==='pending')   $chipCls='chip-status-pending';
                              elseif ($status==='suspended') $chipCls='chip-status-suspended';
                            ?>
                            <span class="chip <?= $chipCls ?>"><?= ucfirst($status) ?></span>
                          </div>
                        </td>
                        <td class="text-right">
                          <div class="inline-flex gap-1">
                            <a class="btn btn-xs btn-ghost" href="<?= $SUP_BASE ?>&action=edit&id=<?= (int)$s['id'] ?>">
                              <i data-lucide="eye"></i> <span class="hidden sm:inline">View</span>
                            </a>
                            <a class="btn btn-xs btn-ghost" href="<?= $SUP_BASE ?>&action=edit&id=<?= (int)$s['id'] ?>#edit-core">
                              <i data-lucide="pencil"></i> <span class="hidden sm:inline">Modify</span>
                            </a>
                          </div>
                        </td>
                      </tr>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </tbody>
              </table>
            </div>
          </div>

          <!-- Right: detail / create form -->
        <?php if ($showDetail): ?> 
          <div class="card p-4 lg:p-5 w-full">
            <?php if ($action === 'create'): ?>
              <h2 class="text-lg font-semibold text-slate-900 mb-1 flex items-center gap-2" id="edit-core">
                <i data-lucide="user-plus"></i>
                <span>New Supplier</span>
              </h2>
              <p class="text-xs text-slate-500 mb-4">Create a new supplier record and optionally add contacts.</p>
            <?php elseif ($action === 'edit' && $currentSupplier): ?>
              <h2 class="text-lg font-semibold text-slate-900 mb-1 flex items-center gap-2" id="edit-core">
                <i data-lucide="truck"></i>
                <span>Edit Supplier</span>
              </h2>
              <p class="text-xs text-slate-500 mb-4">Update supplier details and manage contacts.</p>
            <?php else: ?>
              <div class="text-sm text-slate-500">
                Select a supplier from the list, or create a new one.
              </div>
            <?php endif; ?>

            <?php if ($action === 'create' || ($action === 'edit' && $currentSupplier)): ?>
              <?php
                $sup = $currentSupplier ?: [
                  'id'              => null,
                  'supplier_code'   => '',
                  'company_name'    => '',
                  'contact_person_id'=> null,
                  'main_phone'      => '',
                  'website'         => '',
                  'fax'             => '',
                  'main_email'      => '',
                  'category'        => '',
                  'status'          => 'active',
                  'rating'          => null,
                  'credit_limit'    => null,
                  'payment_terms'   => '',
                  'description'     => '',
                  'is_prefered'     => 0,
                  'address_line1'   => '',
                  'address_line2'   => '',
                  'city'            => '',
                  'province'        => '',
                  'country'         => '',
                  'postal_code'     => '',
                ];
              ?>
              <form id="main-form" method="post" action="<?= $SUP_BASE ?>&action=<?= $action ?>" class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
                <input type="hidden" name="post_action" value="save_supplier">
                <input type="hidden" name="mode" value="<?= $action === 'edit' ? 'edit' : 'create' ?>">
                <input type="hidden" name="supplier_id" value="<?= (int)($sup['id'] ?? 0) ?>">

                <div class="md:col-span-3 flex justify-between items-center mb-2">
                  <div class="flex items-center gap-2 text-xs text-slate-500">
                    <a class="btn btn-sm" href="<?= $SUP_BASE ?>"><i data-lucide="chevron-left"></i> Back</a>
                    <?php if (!empty($sup['id'])): ?>
                      <span>ID #<?= (int)$sup['id'] ?></span>
                    <?php endif; ?>
                  </div>
                  <?php if (!empty($sup['id'])): ?>
                    <form method="post" action="<?= $SUP_BASE ?>&action=delete" onsubmit="return confirm('Delete this supplier and contacts?')" class="inline-block">
                      <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
                      <input type="hidden" name="post_action" value="delete_supplier">
                      <input type="hidden" name="supplier_id" value="<?= (int)$sup['id'] ?>">
                      <button class="btn btn-xs btn-ghost text-red-600" type="submit">
                        <i data-lucide="trash-2"></i> Delete
                      </button>
                    </form>
                  <?php endif; ?>
                </div>

                <div class="md:col-span-2 space-y-3">
                  <div>
                    <label class="block text-xs font-semibold text-slate-500 mb-1">Company Name<span class="text-rose-500">*</span></label>
                    <input class="input input-sm" name="company_name" value="<?= htmlspecialchars($sup['company_name']) ?>" required>
                  </div>

                  <div class="grid grid-cols-2 gap-3">
                    <div>
                      <label class="block text-xs font-semibold text-slate-500 mb-1">Supplier Code<span class="text-rose-500">*</span></label>
                      <input class="input input-sm" name="supplier_code" value="<?= htmlspecialchars($sup['supplier_code']) ?>" required>
                    </div>
                    <div>
                      <label class="block text-xs font-semibold text-slate-500 mb-1">Status</label>
                      <select class="select select-sm" name="status">
                        <?php
                          $statuses = ['active'=>'Active','inactive'=>'Inactive','pending'=>'Pending','suspended'=>'Suspended'];
                          foreach ($statuses as $k=>$label):
                        ?>
                          <option value="<?= $k ?>" <?= ($sup['status'] ?? 'inactive')===$k ? 'selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                  </div>

                  <div class="grid grid-cols-2 gap-3">
                    <div>
                      <label class="block text-xs font-semibold text-slate-500 mb-1">Category</label>
                      <input class="input input-sm" name="category" value="<?= htmlspecialchars($sup['category']) ?>">
                    </div>
                    <div>
                      <label class="block text-xs font-semibold text-slate-500 mb-1">Preferred</label>
                      <label class="inline-flex items-center gap-2 text-xs text-slate-600">
                        <input type="checkbox" name="is_prefered" value="1" <?= !empty($sup['is_prefered']) ? 'checked' : '' ?>>
                        <span>Mark as preferred supplier</span>
                      </label>
                    </div>
                  </div>

                  <div class="grid grid-cols-2 gap-3">
                    <div>
                      <label class="block text-xs font-semibold text-slate-500 mb-1">Rating (1-5)</label>
                      <input class="input input-sm" name="rating" value="<?= htmlspecialchars((string)($sup['rating'] ?? '')) ?>" placeholder="1-5">
                    </div>
                    <div>
                      <label class="block text-xs font-semibold text-slate-500 mb-1">Credit Limit</label>
                      <input class="input input-sm" name="credit_limit" value="<?= htmlspecialchars((string)($sup['credit_limit'] ?? '')) ?>" placeholder="e.g. 5000.00">
                    </div>
                  </div>

                  <div class="grid grid-cols-2 gap-3">
                    <div>
                      <label class="block text-xs font-semibold text-slate-500 mb-1">Main Phone</label>
                      <input class="input input-sm" name="main_phone" value="<?= htmlspecialchars($sup['main_phone']) ?>">
                    </div>
                    <div>
                      <label class="block text-xs font-semibold text-slate-500 mb-1">Fax</label>
                      <input class="input input-sm" name="fax" value="<?= htmlspecialchars($sup['fax']) ?>">
                    </div>
                  </div>

                  <div class="grid grid-cols-2 gap-3">
                    <div>
                      <label class="block text-xs font-semibold text-slate-500 mb-1">Main Email</label>
                      <input class="input input-sm" name="main_email" value="<?= htmlspecialchars($sup['main_email']) ?>">
                    </div>
                    <div>
                      <label class="block text-xs font-semibold text-slate-500 mb-1">Website</label>
                      <input class="input input-sm" name="website" value="<?= htmlspecialchars($sup['website']) ?>">
                    </div>
                  </div>

                  <div>
                    <label class="block text-xs font-semibold text-slate-500 mb-1">Payment Terms</label>
                    <input class="input input-sm" name="payment_terms" value="<?= htmlspecialchars($sup['payment_terms']) ?>" placeholder="e.g. Net 30 days">
                  </div>

                  <div>
                    <label class="block text-xs font-semibold text-slate-500 mb-1">Description / Notes</label>
                    <textarea class="textarea text-sm" name="description" placeholder="Additional details about this supplier..."><?= htmlspecialchars($sup['description']) ?></textarea>
                  </div>
                </div>

                <div class="space-y-3">
                  <div>
                    <label class="block text-xs font-semibold text-slate-500 mb-1">Address line 1</label>
                    <input class="input input-sm" name="address_line1" value="<?= htmlspecialchars($sup['address_line1']) ?>">
                  </div>
                  <div>
                    <label class="block text-xs font-semibold text-slate-500 mb-1">Address line 2</label>
                    <input class="input input-sm" name="address_line2" value="<?= htmlspecialchars($sup['address_line2']) ?>">
                  </div>
                  <div class="grid grid-cols-2 gap-3">
                    <div>
                      <label class="block text-xs font-semibold text-slate-500 mb-1">City</label>
                      <input class="input input-sm" name="city" value="<?= htmlspecialchars($sup['city']) ?>">
                    </div>
                    <div>
                      <label class="block text-xs font-semibold text-slate-500 mb-1">Province / State</label>
                      <input class="input input-sm" name="province" value="<?= htmlspecialchars($sup['province']) ?>">
                    </div>
                  </div>
                  <div class="grid grid-cols-2 gap-3">
                    <div>
                      <label class="block text-xs font-semibold text-slate-500 mb-1">Country</label>
                      <input class="input input-sm" name="country" value="<?= htmlspecialchars($sup['country']) ?>">
                    </div>
                    <div>
                      <label class="block text-xs font-semibold text-slate-500 mb-1">Postal / Zip code</label>
                      <input class="input input-sm" name="postal_code" value="<?= htmlspecialchars($sup['postal_code']) ?>">
                    </div>
                  </div>

                  <div class="pt-2 border-t border-slate-200 mt-2">
                    <div class="flex flex-col gap-2">
                      <div class="flex items-center justify-between gap-2">
                        <span class="text-xs font-semibold text-slate-500">Primary contact</span>
                        <span class="text-[11px] text-slate-400">
                          First contact will be set as primary if none selected.
                        </span>
                      </div>
                      <select class="select select-sm" name="contact_person_id">
                        <option value="">-- No primary contact --</option>
                        <?php foreach ($contacts as $c): ?>
                          <?php
                            $cid = (int)$c['id'];
                            $full = trim(($c['first_name'] ?? '').' '.($c['last_name'] ?? ''));
                          ?>
                          <option value="<?= $cid ?>" <?= ($sup['contact_person_id'] ?? null) == $cid ? 'selected' : '' ?>>
                            <?= htmlspecialchars($full ?: ('Contact #'.$cid)) ?>
                          </option>
                        <?php endforeach; ?>
                      </select>
                    </div>
                  </div>

                  <div class="flex flex-col gap-2 mt-2">
                    <button class="btn btn-primary btn-sm" type="submit">
                      <i data-lucide="save"></i>
                      <span><?= $action === 'edit' ? 'Save Changes' : 'Create Supplier' ?></span>
                    </button>
                    <?php if ($action === 'create'): ?>
                      <button class="btn btn-sm" type="submit" name="after" value="add_contact">
                        <i data-lucide="user-plus"></i>
                        <span>Save and Add Contact</span>
                      </button>
                    <?php endif; ?>
                  </div>
                </div>
              </form>

              <?php if ($action === 'edit' && $currentSupplier): ?>
                <div class="mt-5 border-t border-slate-200 pt-4" id="add-contact">
                  <div class="flex items-center justify-between mb-2">
                    <div class="text-sm font-semibold text-slate-800 flex items-center gap-2">
                      <i data-lucide="users"></i>
                      <span>Contacts</span>
                    </div>
                    <button class="btn btn-xs btn-ghost" data-add-staff-id="<?= (int)$sup['id'] ?>">
                      <i data-lucide="plus"></i> <span class="hidden sm:inline">Add Contact</span>
                    </button>
                  </div>

                  <?php if (!$contacts): ?>
                    <div class="text-xs text-slate-500 mb-2">
                      No contacts yet. Add the first contact and it will be set as primary.
                    </div>
                  <?php endif; ?>

                  <div class="space-y-3">
                    <?php foreach ($contacts as $c): ?>
                      <div class="border rounded-lg p-3 bg-slate-50/60">
                        <div class="flex justify-between items-start gap-2">
                          <div>
                            <div class="font-semibold text-sm text-slate-900">
                              <?= htmlspecialchars(trim(($c['first_name'] ?? '').' '.($c['last_name'] ?? ''))) ?: 'Unnamed contact' ?>
                              <?php if (!empty($c['is_primary'])): ?>
                                <span class="chip chip-status-active ml-1">Primary</span>
                              <?php endif; ?>
                            </div>
                            <div class="text-xs text-slate-500 mt-0.5 space-y-0.5">
                              <?php if ($c['position']): ?>
                                <div><?= htmlspecialchars($c['position']) ?></div>
                              <?php endif; ?>
                              <?php if ($c['email']): ?>
                                <div><?= htmlspecialchars($c['email']) ?></div>
                              <?php endif; ?>
                              <?php if ($c['phone']): ?>
                                <div><?= htmlspecialchars($c['phone']) ?></div>
                              <?php endif; ?>
                            </div>
                            <?php if ($c['notes']): ?>
                              <div class="mt-1 text-[11px] text-slate-500">
                                <?= nl2br(htmlspecialchars($c['notes'])) ?>
                              </div>
                            <?php endif; ?>
                          </div>
                          <div class="flex flex-col gap-1 items-end">
                            <form class="inline-block" method="post" action="<?= $SUP_BASE ?>&action=edit#edit-core">
                              <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
                              <input type="hidden" name="post_action" value="save_staff">
                              <input type="hidden" name="supplier_id" value="<?= (int)$sup['id'] ?>">
                              <input type="hidden" name="staff_id" value="<?= (int)$c['id'] ?>">
                              <input type="hidden" name="is_primary" value="1">
                              <button class="btn btn-xs btn-ghost" type="submit">
                                <i data-lucide="star"></i>
                              </button>
                            </form>

                            <form class="inline-block" method="post" action="<?= $SUP_BASE ?>&action=edit#edit-core" onsubmit="return confirm('Delete this contact?')">
                              <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
                              <input type="hidden" name="post_action" value="delete_staff">
                              <input type="hidden" name="supplier_id" value="<?= (int)$sup['id'] ?>">
                              <input type="hidden" name="staff_id" value="<?= (int)$c['id'] ?>">
                              <button class="btn btn-xs btn-ghost text-rose-600" type="submit">
                                <i data-lucide="trash-2"></i>
                              </button>
                            </form>
                          </div>
                        </div>
                      </div>
                    <?php endforeach; ?>
                  </div>

                  <div class="mt-3 border rounded-lg bg-slate-50">
                    <div class="px-3 py-2 border-b border-slate-200 flex items-center justify-between">
                      <div class="text-xs font-semibold text-slate-600 flex items-center gap-2">
                        <i data-lucide="user-plus"></i>
                        <span>Add New Contact</span>
                      </div>
                    </div>
                    <div class="p-3">
                      <form method="post" action="<?= $SUP_BASE ?>&action=create_staff" class="grid grid-cols-1 md:grid-cols-4 gap-3 items-end">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
                        <input type="hidden" name="post_action" value="save_staff">
                        <input type="hidden" name="supplier_id" value="<?= (int)$sup['id'] ?>">
                        <input type="hidden" name="staff_id" value="0">

                        <div>
                          <label class="block text-xs font-semibold text-slate-500 mb-1">First Name</label>
                          <input class="input input-sm" name="first_name">
                        </div>
                        <div>
                          <label class="block text-xs font-semibold text-slate-500 mb-1">Last Name</label>
                          <input class="input input-sm" name="last_name">
                        </div>
                        <div>
                          <label class="block text-xs font-semibold text-slate-500 mb-1">Email</label>
                          <input class="input input-sm" name="email">
                        </div>
                        <div>
                          <label class="block text-xs font-semibold text-slate-500 mb-1">Phone</label>
                          <input class="input input-sm" name="phone">
                        </div>
                        <div class="md:col-span-2">
                          <label class="block text-xs font-semibold text-slate-500 mb-1">Position</label>
                          <input class="input input-sm" name="position">
                        </div>
                        <div class="md:col-span-2">
                          <label class="block text-xs font-semibold text-slate-500 mb-1">Notes</label>
                          <input class="input input-sm" name="notes">
                        </div>

                        <label class="inline-flex items-center gap-2">
                          <input type="checkbox" name="is_primary" value="1">
                          <span class="text-xs text-slate-600">Primary contact</span>
                        </label>

                        <div class="md:col-span-4 text-right">
                          <button class="btn btn-primary btn-sm" type="submit">
                            <i data-lucide="user-plus"></i> Add Contact
                          </button>
                        </div>
                      </form>
                    </div>
                  </div>
                </div>
              <?php endif; ?>

            <?php else: ?>
              <div class="text-sm text-slate-500">
                Use the list on the left to select a supplier, or click “New Supplier” to create one.
              </div>
            <?php endif; ?>
          </div>
        <?php endif; ?>
        </div>
     

      </section>

<script>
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
        return s.replace(/[&<>"']/g, m => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;','\'':'&#39;' }[m]));
      }
      function highlight(text, q){
        if(!q) return escapeHtml(text);
        try{
          const rx = new RegExp('('+q.replace(/[.*+?^${}()|[\\]\\\\]/g,'\\\\$&')+')','ig');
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
          const meta = [it.main_email||'', it.city||'', it.category||''].filter(Boolean).join(' • ');
          const pref = it.is_prefered ? '<span class=\"chip chip-preferred\">★ Preferred</span>' : '';
          return `<div class=\"suggest-item\" data-id=\"${it.supplier_id}\" data-index=\"${i}\" role=\"option\" aria-selected=\"${i===currentIndex}\">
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
        const url = `<?= $SUP_BASE ?>&action=live&q=${encodeURIComponent(q)}&limit=8`;
        // loading row
        box.innerHTML = `<div class="suggest-item"><div class="suggest-meta">Loading...</div></div>`;
        box.classList.remove('hidden');
        let data = null;
        try {
          const res = await fetch(url, {headers:{'Accept':'application/json'}});
          if(!res.ok){
            console.error('Live search HTTP', res.status);
            box.innerHTML=`<div class="suggest-item"><div class="suggest-meta">Error ${res.status}</div></div>`;
            return;
          }
          data = await res.json();
        } catch (e) {
          console.error('Live search fetch failed', e);
          box.innerHTML=`<div class="suggest-item"><div class="suggest-meta">Network error</div></div>`;
          return;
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

      // Keyboard nav
      input.addEventListener('keydown', (e)=>{
        if(!box.classList.contains('hidden') && e.key==='Enter' && currentIndex<0){ e.preventDefault(); }
        const items = Array.from(box.querySelectorAll('.suggest-item'));
        if(!items.length) return;
        if(e.key === 'ArrowDown'){
          e.preventDefault();
          currentIndex = (currentIndex+1) % items.length;
          updateActive(items);
        }
        else if(e.key === 'ArrowUp'){
          e.preventDefault();
          currentIndex = (currentIndex-1+items.length) % items.length;
          updateActive(items);
        }
        else if(e.key === 'Enter'){
          if(currentIndex>=0){
            e.preventDefault();
            items[currentIndex].click();
          }
        }
        else if(e.key === 'Escape'){
          box.classList.add('hidden');
          currentIndex=-1;
        }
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
      // Click selection
      box.addEventListener('click', (e)=>{
        const el = e.target.closest('.suggest-item');
        if(!el) return;
        const id = el.getAttribute('data-id');
        if(id){
          const t = el.querySelector('.suggest-title')?.textContent || '';
          input.value = t.trim();
          window.location.href = `<?= $SUP_BASE ?>&action=list&q=${encodeURIComponent(input.value)}`;
        }
      });
      // Close on outside click
      document.addEventListener('click', (e)=>{
        if(e.target.closest('#suggestBox') || e.target.closest('#liveSearch')) return;
        box.classList.add('hidden');
        currentIndex=-1;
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
