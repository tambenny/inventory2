<?php
// modules/procurement/suppliers.php
// See ChatGPT description inside conversation for full comments.

$SUP_BASE = $SELF . '?section=procurement&sub=suppliers';

$action = g('action','list');
$flash  = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);

// Live search JSON
if ($action === 'live') {
  header('Content-Type: application/json; charset=utf-8');
  try {
    $q = g('q',''); $limit = max(1, min(10, (int)g('limit', 8)));
    if ($q==='') { echo json_encode(['items'=>[]]); exit; }
    $like = '%'.$q.'%';
    $sql = "SELECT id AS supplier_id, supplier_code, company_name, main_email, main_phone, city, category, status, is_prefered
            FROM suppliers
            WHERE deleted_at IS NULL
              AND (company_name LIKE ? OR supplier_code LIKE ? OR main_email LIKE ? OR main_phone LIKE ? OR city LIKE ? OR category LIKE ?)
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
  $st = $pdo->prepare("SELECT * FROM suppliers WHERE id = ? AND deleted_at IS NULL");
  $st->execute([$id]);
  $sup = $st->fetch();
  if (!$sup) return null;

  $st = $pdo->prepare("SELECT * FROM supplier_staff WHERE supplier_id = ? ORDER BY is_primary DESC, id ASC");
  $st->execute([$id]);
  $contacts = $st->fetchAll();

  $sup['contacts'] = $contacts;
  return $sup;
}

// POST handling
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $postAction = p('post_action','');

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

  if ($postAction === 'delete_supplier') {
    $supplier_id = (int)p('supplier_id',0);
    if ($supplier_id > 0) {
      $st = $pdo->prepare("UPDATE suppliers SET deleted_at = NOW() WHERE id = ?");
      $st->execute([$supplier_id]);
      $st = $pdo->prepare("DELETE FROM supplier_staff WHERE supplier_id = ?");
      $st->execute([$supplier_id]);
      $_SESSION['flash'] = ['type'=>'ok','msg'=>'Supplier and contacts deleted'];
    }
    redirect($SUP_BASE);
  }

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

    if ($is_primary && $supplier_id > 0) {
      $st = $pdo->prepare("UPDATE supplier_staff SET is_primary = 0 WHERE supplier_id = ?");
      $st->execute([$supplier_id]);
    }

    if ($staff_id > 0) {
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

// data for views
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

if ($action === 'list' || $action === 'edit' || $action === 'create') {
  $where = ["s.deleted_at IS NULL"];
  $params = [];

  if ($searchQ !== '') {
    $where[] = "(s.company_name LIKE ? OR s.supplier_code LIKE ? OR s.main_email LIKE ? OR s.main_phone LIKE ? OR s.city LIKE ? OR s.category LIKE ?)";
    $like = '%'.$searchQ.'%';
    $params = array_merge($params, [$like,$like,$like,$like,$like,$like]);
  }
  if ($statusFilter !== '') {
    $where[] = "s.status = ?";
    $params[] = norm_status($statusFilter);
  }
  if ($categoryFilter !== '') {
    $where[] = "s.category LIKE ?";
    $params[] = '%'.$categoryFilter.'%';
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
          WHERE ".implode(' AND ', $where)."
          ORDER BY s.company_name ASC";
  $st = $pdo->prepare($sql);
  $st->execute($params);
  $suppliers = $st->fetchAll();
}

$catRows = $pdo->query("SELECT DISTINCT category FROM suppliers WHERE deleted_at IS NULL AND category IS NOT NULL AND category <> '' ORDER BY category ASC")->fetchAll();
$categories = array_map(fn($r)=>$r['category'],$catRows);

$showDetail = ($action === 'create') || ($action === 'edit' && $currentSupplier);
?>

<!-- HTML + JS trimmed for brevity in this tool; user will paste full file from download -->
