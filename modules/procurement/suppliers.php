<?php
// modules/procurement/suppliers.php
// Supplier Management module WITHOUT supplier_code.
//
// Assumes:
// - config/config.php already required in index.php
// - $pdo (PDO connection) is available
// - helper functions: g(), p(), redirect(), bool01(), norm_status(), check_csrf()
// - $SELF is set in index.php (the entry script name, e.g., 'index.php').

$SUP_BASE = $SELF . '?section=procurement&sub=suppliers';

$action = g('action','list');
$flash  = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);

$currentUser = $_SESSION['user']['username'] ?? ($_SESSION['user']['name'] ?? 'system');

// ---------- Live search JSON endpoint (no supplier_code) ----------
if ($action === 'live') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $q = g('q','');
        $limit = max(1, min(10, (int)g('limit', 8)));
        if ($q === '') {
            echo json_encode(['items' => []]);
            exit;
        }
        $like = '%'.$q.'%';

        $sql = "SELECT 
                    id   AS supplier_id,
                    company_name,
                    main_email,
                    main_phone,
                    city,
                    category,
                    status
                FROM suppliers
                WHERE deleted_at IS NULL
                  AND (company_name LIKE ?
                       OR main_email  LIKE ?
                       OR main_phone  LIKE ?
                       OR city        LIKE ?
                       OR category    LIKE ?)
                ORDER BY company_name ASC
                LIMIT $limit";

        $st = $pdo->prepare($sql);
        $st->execute([$like,$like,$like,$like,$like]);
        $rows = $st->fetchAll();
        echo json_encode(['items'=>$rows]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['error'=>true,'message'=>$e->getMessage()]);
    }
    exit;
}

// ---------- Utilities ----------

function validate_supplier_fields(array $data): array {
    $errors = [];
    if ($data['company_name'] === '') {
        $errors[] = 'Company name is required.';
    }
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

// ---------- Handle POST actions ----------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $postAction = p('post_action','');

    // ---- Save supplier (create or update) ----
    if ($postAction === 'save_supplier') {
        $mode        = p('mode','create');
        $supplier_id = (int)p('supplier_id', 0);

        $fields = [
            'company_name'      => p('company_name',''),
            'contact_person_id' => p('contact_person_id','') !== '' ? (int)p('contact_person_id',0) : null,
            'main_phone'        => p('main_phone',''),
            'website'           => p('website',''),
            'fax'               => p('fax',''),
            'main_email'        => p('main_email',''),
            'category'          => p('category',''),
            'status'            => norm_status(p('status','inactive')),
            'rating'            => p('rating',''),
            'credit_limit'      => p('credit_limit',''),
            'payment_terms'     => p('payment_terms',''),
            'description'       => p('description',''),
            'approval_needed'   => bool01(p('approval_needed',0)),
            'is_approved'       => bool01(p('is_approved',0)),
            'address_line1'     => p('address_line1',''),
            'address_line2'     => p('address_line2',''),
            'city'              => p('city',''),
            'province'          => p('province',''),
            'country'           => p('country',''),
            'postal_code'       => p('postal_code',''),
        ];

        // Default approval metadata (may be overridden below)
        $fields['approved_by']              = null;
        $fields['approval_date']            = null;
        $fields['approval_expiration_date'] = null;

        $errors = validate_supplier_fields($fields);
        if ($errors) {
            $_SESSION['flash'] = ['type'=>'error','msg'=>implode('<br>', $errors)];
            $back = $action==='edit' ? ($SUP_BASE.'&action=edit&id='.$supplier_id) : ($SUP_BASE.'&action=create');
            redirect($back);
        }

        // Audit & approval metadata (handle approval / expiration)
        $isApprovedNew = !empty($fields['is_approved']);

        // Load previous approval state when editing, so we don't reset dates on every save
        $existingApproval = [
            'is_approved'               => 0,
            'approved_by'               => '',
            'approval_date'             => null,
            'approval_expiration_date'  => null,
        ];

        if ($mode === 'edit' && $supplier_id > 0) {
            $stPrev = $pdo->prepare("SELECT is_approved, approved_by, approval_date, approval_expiration_date FROM suppliers WHERE id = ?");
            $stPrev->execute([$supplier_id]);
            $rowPrev = $stPrev->fetch();
            if ($rowPrev) {
                $existingApproval['is_approved']              = !empty($rowPrev['is_approved']) ? 1 : 0;
                $existingApproval['approved_by']              = $rowPrev['approved_by'] ?? '';
                $existingApproval['approval_date']            = $rowPrev['approval_date'] ?? null;
                $existingApproval['approval_expiration_date'] = $rowPrev['approval_expiration_date'] ?? null;
            }
        }

        $isApprovedOld = !empty($existingApproval['is_approved']);

        if ($isApprovedNew) {
            if (!$isApprovedOld) {
                // Newly approved: set approver, timestamps and 1-year expiration
                $fields['approved_by'] = $currentUser;
                $now                   = date('Y-m-d H:i:s');
                $fields['approval_date'] = $now;

                $expiryTs = strtotime('+1 year', strtotime($now));
                $fields['approval_expiration_date'] = date('Y-m-d H:i:s', $expiryTs);
            } else {
                // Already approved before: keep previous metadata
                $fields['approved_by']              = $existingApproval['approved_by'];
                $fields['approval_date']            = $existingApproval['approval_date'];
                $fields['approval_expiration_date'] = $existingApproval['approval_expiration_date'];
            }
        } else {
            // Checkbox is unchecked: clear approval metadata
            $fields['approved_by']              = null;
            $fields['approval_date']            = null;
            $fields['approval_expiration_date'] = null;
        }

        if ($mode === 'edit' && $supplier_id > 0) {
            $fields['updated_by'] = $currentUser;
        } else {
            $fields['created_by'] = $currentUser;
            $fields['updated_by'] = $currentUser;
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

            try {
                $st->execute();
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    $_SESSION['flash'] = [
                        'type' => 'error',
                        'msg'  => 'Duplicate value in a unique field. Please adjust and try again.'
                    ];
                    redirect($SUP_BASE.'&action=edit&id='.$supplier_id);
                }
                throw $e;
            }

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

            try {
                $st->execute();
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') {
                    $_SESSION['flash'] = [
                        'type' => 'error',
                        'msg'  => 'Duplicate value in a unique field. Please adjust and try again.'
                    ];
                    redirect($SUP_BASE.'&action=create');
                }
                throw $e;
            }

            $newId = (int)$pdo->lastInsertId();
            $_SESSION['flash'] = ['type'=>'ok','msg'=>'Supplier created'];
            if (p('after') === 'add_contact') {
                redirect($SUP_BASE.'&action=edit&id='.$newId.'#add-contact');
            } else {
                redirect($SUP_BASE.'&action=edit&id='.$newId);
            }
        }
    }

    // ---- Delete supplier + contacts ----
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

    // ---- Save staff (contact) ----
    if ($postAction === 'save_staff') {
        $supplier_id = (int)p('supplier_id',0);
        $staff_id    = (int)p('staff_id',0);
        $is_primary  = bool01(p('is_primary',0));

        $fields = [
            'first_name'   => p('first_name',''),
            'last_name'    => p('last_name',''),
            'email'        => p('email',''),
            'office_phone' => p('office_phone',''),
            'mobile'       => p('mobile',''),
            'job_title'    => p('job_title',''),
            'department'   => p('department',''),
            'is_primary'   => $is_primary,
        ];

        $errors = [];
        if ($fields['first_name'] === '' && $fields['last_name'] === '') {
            $errors[] = 'Contact name is required.';
        }
        if ($fields['email'] !== '' && !filter_var($fields['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Contact email is invalid.';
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

            // If this contact is explicitly marked as primary, or if the supplier
            // doesn't have any primary contact yet, make this one the primary.
            $makePrimary = false;

            if ($is_primary) {
                $makePrimary = true;
            } elseif ($supplier_id > 0) {
                $st = $pdo->prepare("SELECT contact_person_id FROM suppliers WHERE id = ?");
                $st->execute([$supplier_id]);
                $currentPrimary = $st->fetchColumn();
                if (empty($currentPrimary)) {
                    $makePrimary = true;
                }
            }

            if ($makePrimary && $supplier_id > 0) {
                // Clear other primaries for this supplier
                $st = $pdo->prepare("UPDATE supplier_staff SET is_primary = 0 WHERE supplier_id = ?");
                $st->execute([$supplier_id]);

                // Mark this new contact as primary
                $st = $pdo->prepare("UPDATE supplier_staff SET is_primary = 1, updated_at = NOW() WHERE id = ? AND supplier_id = ?");
                $st->execute([$newContactId, $supplier_id]);

                // Update supplier's primary contact reference
                $st = $pdo->prepare("UPDATE suppliers SET contact_person_id = ?, updated_at = NOW() WHERE id = ?");
                $st->execute([$newContactId, $supplier_id]);
            }

            $_SESSION['flash'] = ['type'=>'ok','msg'=>'Contact added'];
        }

        redirect($SUP_BASE.'&action=edit&id='.$supplier_id);
    }

    
    // ---- Make staff primary ----
    if ($postAction === 'make_primary_staff') {
        $supplier_id = (int)p('supplier_id',0);
        $staff_id    = (int)p('staff_id',0);

        if ($supplier_id > 0 && $staff_id > 0) {
            // Clear other primaries for this supplier
            $st = $pdo->prepare("UPDATE supplier_staff SET is_primary = 0 WHERE supplier_id = ?");
            $st->execute([$supplier_id]);

            // Set this contact as primary
            $st = $pdo->prepare("UPDATE supplier_staff SET is_primary = 1, updated_at = NOW() WHERE id = ? AND supplier_id = ?");
            $st->execute([$staff_id, $supplier_id]);

            // Also update suppliers.contact_person_id
            $st = $pdo->prepare("UPDATE suppliers SET contact_person_id = ?, updated_at = NOW() WHERE id = ?");
            $st->execute([$staff_id, $supplier_id]);

            $_SESSION['flash'] = ['type'=>'ok','msg'=>'Primary contact updated'];
        }

        redirect($SUP_BASE.'&action=edit&id='.$supplier_id.'#edit-core');
    }

// ---- Delete staff ----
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

// ---------- Fetch data for listing / editing ----------

$searchQ       = g('q','');
$statusFilter  = g('status','');
$categoryFilter= g('category','');

$suppliers       = [];
$currentSupplier = null;
$contacts        = [];

if ($action === 'edit') {
    $id = (int)g('id',0);
    if ($id > 0) {
        $currentSupplier = load_supplier_with_contacts($pdo, $id);
        if ($currentSupplier) {
            $contacts = $currentSupplier['contacts'] ?? [];
        }
    }
}

// List for left panel
if ($action === 'list' || $action === 'edit' || $action === 'create') {
    $where  = ["s.deleted_at IS NULL"];
    $params = [];

    if ($searchQ !== '') {
        $where[] = "(s.company_name LIKE ?
                     OR s.main_email  LIKE ?
                     OR s.main_phone  LIKE ?
                     OR s.city        LIKE ?
                     OR s.category    LIKE ?)";
        $like = '%'.$searchQ.'%';
        $params = array_merge($params, [$like,$like,$like,$like,$like]);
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

// Categories
$catRows = $pdo->query(
    "SELECT DISTINCT category 
       FROM suppliers 
      WHERE deleted_at IS NULL 
        AND category IS NOT NULL 
        AND category <> '' 
   ORDER BY category ASC"
)->fetchAll();
$categories = array_map(fn($r)=>$r['category'],$catRows);

// Show detail (right panel) only when creating or editing
$showDetail = ($action === 'create') || ($action === 'edit' && $currentSupplier);

?>
<style>
/* --- Styles (same look, just no supplier_code bits) --- */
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
.chip-approved{background:#e0f2fe;color:#166534}
.chip-approval-needed{background:#fef9c3;color:#854d0e}
.tag{display:inline-flex;align-items:center;padding:0 .4rem;border-radius:.5rem;font-size:.7rem;background:#e5e7eb;color:#374151}
.tag-muted{background:#e5e7eb;color:#4b5563}
.tag-primary{background:#dbeafe;color:#1d4ed8}
.tag-soft{background:#e0f2fe;color:#1e3a8a} /* soft blue, more formal */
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
.w-full{width:100%}
@media(min-width:640px){.w-full{width:auto}}
.suggest-box{position:absolute;z-index:30;top:100%;left:0;right:0;border-radius:.75rem;border:1px solid #e5e7eb;background:#fff;box-shadow:0 10px 25px rgba(15,23,42,.1);max-height:260px;overflow:auto}
.suggest-item{padding:.35rem .6rem;border-bottom:1px solid #f1f5f9;font-size:.85rem;cursor:pointer;display:flex;align-items:center;justify-content:space-between;gap:.75rem}
.suggest-item:last-child{border-bottom:none}
.suggest-item[aria-selected="true"]{background:#eff6ff}
.hl{background:#fef08a}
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

  
  <?php if ($action === 'create' || ($action === 'edit' && $currentSupplier)): ?>
<div class="card p-4 lg:p-5 w-full">
      <?php if ($action === 'create' || ($action === 'edit' && $currentSupplier)): ?>
        <?php
          $sup = $currentSupplier ?: [
            'id'              => null,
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
            'approval_needed'=> 0,
            'is_approved'     => 0,
            'approved_by'     => '',
            'approval_date'   => '',
            'address_line1'   => '',
            'address_line2'   => '',
            'city'            => '',
            'province'        => '',
            'country'         => '',
            'postal_code'     => '',
          ];
        ?>
        <h2 class="text-lg font-semibold text-slate-900 mb-1 flex items-center gap-2" id="edit-core">
          <i data-lucide="<?= $action === 'edit' ? 'truck' : 'user-plus' ?>"></i>
          <span><?= $action === 'edit' ? 'Edit Supplier' : 'New Supplier' ?></span>
        </h2>
        <p class="text-xs text-slate-500 mb-4">
  <?= $action === 'edit' ? 'Update supplier details and contacts.' : 'Create a new supplier record and optionally add contacts.' ?>
        </p>

        <?php if ($action === 'edit' && !empty($sup['id'])): ?>
<?php
  $approvalExpired       = false;
  $approvalExpiringSoon  = false;

  if (!empty($sup['approval_expiration_date'])) {
      $expTs = strtotime($sup['approval_expiration_date']);
      if ($expTs !== false) {
          $now = time();

          if ($now > $expTs) {
              // Already expired
              $approvalExpired = true;
          } else {
              // Within next 30 days -> show warning
              if ($expTs - $now <= 30 * 24 * 60 * 60) {
                  $approvalExpiringSoon = true;
              }
          }
      }
  }
?>

        <div class="mt-2 mb-4 p-3 rounded border border-slate-200 bg-slate-50 text-[11px] text-slate-500 grid grid-cols-2 gap-2">
          <div><span class="font-semibold">Created by:</span> <?= htmlspecialchars($sup['created_by'] ?? '') ?></div>
          <div><span class="font-semibold">Created at:</span> <?= htmlspecialchars($sup['created_at'] ?? '') ?></div>
          <div><span class="font-semibold">Updated by:</span> <?= htmlspecialchars($sup['updated_by'] ?? '') ?></div>
          <div><span class="font-semibold">Updated at:</span> <?= htmlspecialchars($sup['updated_at'] ?? '') ?></div>
          <div><span class="font-semibold">Approved by:</span> <?= htmlspecialchars($sup['approved_by'] ?? '') ?></div>
<div>
  <span class="font-semibold">Approved on:</span>
  <?= htmlspecialchars($sup['approval_date'] ?? '') ?>
  <?php if (!empty($sup['approval_expiration_date'])): ?>
    <span class="ml-1">
      | Valid until <?= htmlspecialchars($sup['approval_expiration_date']) ?>
    </span>

    <?php if ($approvalExpired): ?>
      <span class="ml-1 text-red-600 font-semibold">
        (EXPIRED – please renew approval)
      </span>
    <?php elseif ($approvalExpiringSoon): ?>
      <span class="ml-1 text-amber-600 font-semibold">
        (Expiring within 30 days – please renew approval)
      </span>
    <?php endif; ?>

  <?php endif; ?>
</div>

        </div>
        <?php endif; ?>

        <form id="main-form"
              method="post"
            action="<?= $SUP_BASE ?>&action=<?= $action ?>"
              class="grid grid-cols-1 md:grid-cols-3 gap-4">
          <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
          <input type="hidden" name="post_action" value="save_supplier">
          <input type="hidden" name="mode" value="<?= $action === 'edit' ? 'edit' : 'create' ?>">
          <input type="hidden" name="supplier_id" value="<?= (int)($sup['id'] ?? 0) ?>">

          <!-- Header row inside the form (Back + ID only, NO delete form here) -->
          <div class="md:col-span-3 flex justify-between items-center mb-2">
            <div class="flex items-center gap-2 text-xs text-slate-500">
              <a class="btn btn-sm" href="<?= $SUP_BASE ?>">
                <i data-lucide="chevron-left"></i> Back
              </a>
              <?php if (!empty($sup['id'])): ?>
                <span>ID #<?= (int)$sup['id'] ?></span>
              <?php endif; ?>
            </div>
          </div>

                    <!-- Supplier core information -->
          <div class="md:col-span-3 space-y-4">
            <!-- Basic info row -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
              <div class="md:col-span-2">
                <label class="block text-xs font-semibold text-slate-500 mb-1">
                  Company Name<span class="text-rose-500">*</span>
                </label>
                <input class="input input-sm"
                       name="company_name"
                       value="<?= htmlspecialchars($sup['company_name']) ?>"
                       required>
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Status</label>
                <select class="input input-sm" name="status">
                  <?php
                    $st = $sup['status'] ?? 'active';
                    $statuses = ['active'=>'Active','inactive'=>'Inactive','pending'=>'Pending','suspended'=>'Suspended'];
                    foreach ($statuses as $k=>$label):
                  ?>
                    <option value="<?= $k ?>" <?= $st===$k?'selected':'' ?>><?= $label ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>

            <!-- Flags + Rating + Category -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Flags</label>
                <div class="space-y-1 text-xs text-slate-600">
                  <label class="inline-flex items-center gap-2">
                    <input type="checkbox"
                           name="approval_needed"
                           id="approval_needed"
                           value="1"
                           <?= !empty($sup['approval_needed']) ? 'checked' : '' ?>>
                    <span>Requires approval before use</span>
                  </label>
                  <div id="approved-wrapper" style="<?= !empty($sup['approval_needed']) ? '' : 'display:none;' ?>">
                    <label class="inline-flex items-center gap-2">
                      <input type="checkbox"
                             name="is_approved"
                             id="is_approved"
                             value="1"
                             <?= !empty($sup['is_approved']) ? 'checked' : '' ?>>
                      <span>Approved supplier</span>
                    </label>
                    <?php if (!empty($sup['approval_expiration_date'])): ?>
                      <?php
                        $expTs = strtotime($sup['approval_expiration_date']);
                        $expiredFlag = ($expTs !== false && time() > $expTs);
                      ?>
                      <p class="mt-1 text-[11px] text-slate-500">
                        Current approval is valid until
                        <span class="font-medium"><?= htmlspecialchars($sup['approval_expiration_date']) ?></span>
                        <?php if ($expiredFlag): ?>
                          <span class="ml-1 text-red-600 font-semibold">(EXPIRED)</span>
                        <?php endif; ?>
                      </p>
                    <?php endif; ?>
                  </div>
                </div>
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Category</label>
                <input class="input input-sm"
                       name="category"
                       value="<?= htmlspecialchars($sup['category']) ?>"
                       placeholder="e.g. Packaging, Meat, Produce">
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Rating (1–5)</label>
                <input class="input input-sm"
                       name="rating"
                       value="<?= htmlspecialchars((string)($sup['rating'] ?? '')) ?>"
                       placeholder="1–5">
              </div>
            </div>

            <!-- Financial & payment -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Credit limit</label>
                <input class="input input-sm"
                       name="credit_limit"
                       value="<?= htmlspecialchars((string)($sup['credit_limit'] ?? '')) ?>"
                       placeholder="e.g. 10000.00">
              </div>
              <div class="md:col-span-2">
                <label class="block text-xs font-semibold text-slate-500 mb-1">Payment terms</label>
                <input class="input input-sm"
                       name="payment_terms"
                       value="<?= htmlspecialchars($sup['payment_terms']) ?>"
                       placeholder="e.g. Net 30 days">
              </div>
            </div>

            <!-- Contact information -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Main Phone</label>
                <input class="input input-sm"
                       name="main_phone"
                       value="<?= htmlspecialchars($sup['main_phone']) ?>">
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Fax</label>
                <input class="input input-sm"
                       name="fax"
                       value="<?= htmlspecialchars($sup['fax']) ?>">
              </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Main Email</label>
                <input class="input input-sm"
                       name="main_email"
                       value="<?= htmlspecialchars($sup['main_email']) ?>">
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Website</label>
                <input class="input input-sm"
                       name="website"
                       value="<?= htmlspecialchars($sup['website']) ?>"
                       placeholder="https://example.com">
              </div>
            </div>

            <!-- Description -->
            <div>
              <label class="block text-xs font-semibold text-slate-500 mb-1">Internal notes / Description</label>
              <textarea class="input input-sm"
                        name="description"
                        rows="2"
                        placeholder="Additional details about the supplier, delivery notes, etc."><?= htmlspecialchars($sup['description']) ?></textarea>
            </div>

            <!-- Address block BELOW other info -->
            <div class="pt-2 border-t border-slate-200 mt-2 space-y-3">
              <div class="text-xs font-semibold text-slate-500">Address</div>
              <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                <div>
                  <label class="block text-xs font-semibold text-slate-500 mb-1">Address line 1</label>
                  <input class="input input-sm"
                         name="address_line1"
                         value="<?= htmlspecialchars($sup['address_line1']) ?>">
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-500 mb-1">Address line 2</label>
                  <input class="input input-sm"
                         name="address_line2"
                         value="<?= htmlspecialchars($sup['address_line2']) ?>">
                </div>
              </div>

              <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                <div>
                  <label class="block text-xs font-semibold text-slate-500 mb-1">City</label>
                  <input class="input input-sm"
                         name="city"
                         value="<?= htmlspecialchars($sup['city']) ?>">
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-500 mb-1">Province / State</label>
                  <input class="input input-sm"
                         name="province"
                         value="<?= htmlspecialchars($sup['province']) ?>">
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-500 mb-1">Country</label>
                  <input class="input input-sm"
                         name="country"
                         value="<?= htmlspecialchars($sup['country']) ?>">
                </div>
              </div>

              <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                <div class="md:col-span-1">
                  <label class="block text-xs font-semibold text-slate-500 mb-1">Postal / Zip code</label>
                  <input class="input input-sm"
                         name="postal_code"
                         value="<?= htmlspecialchars($sup['postal_code']) ?>">
                </div>
              </div>
            </div>
          </div>

            <div class="pt-2 mt-2 md:col-span-3">
              <div class="flex flex-col gap-2">
                <div class="flex items-center justify-between gap-2">
                  <span class="text-xs font-semibold text-slate-500">Primary contact</span>
                </div>

<?php
                  // Determine which contact should be selected by default
                  $selectedContactId = $sup['contact_person_id'] ?? null;
                  if (empty($selectedContactId) && !empty($contacts)) {
                    // Prefer an explicitly marked primary staff
                    foreach ($contacts as $cc) {
                      if (!empty($cc['is_primary']) && !empty($cc['id'])) {
                        $selectedContactId = (int)$cc['id'];
                        break;
                      }
                    }
                    // If still none, fall back to the first staff in the list
                    if (empty($selectedContactId)) {
                      $firstContact = $contacts[0] ?? null;
                      if ($firstContact && !empty($firstContact['id'])) {
                        $selectedContactId = (int)$firstContact['id'];
                      }
                    }
                  }
                ?>
                <select class="select select-sm" name="contact_person_id">
                  <option value="">-- No primary contact --</option>
                  <?php foreach ($contacts as $c): ?>
                    <?php
                      $cid  = (int)$c['id'];
                      $full = trim(($c['first_name'] ?? '').' '.($c['last_name'] ?? ''));
                    ?>
                    <option value="<?= $cid ?>" <?= ($selectedContactId ?? null) == $cid ? 'selected' : '' ?>>
                      <?= htmlspecialchars($full ?: ('Contact #'.$cid)) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>

                      </div>

          <div class="md:col-span-3 pt-3 border-t border-slate-200 mt-4 w-full">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <!-- Left: Save buttons -->
              <div class="flex flex-wrap items-center gap-2">
                <button class="btn btn-primary btn-sm w-40" type="submit">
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

              <!-- Right: Delete (only in edit mode) -->
              <?php if ($action === 'edit' && !empty($sup['id'])): ?>
                <button class="btn btn-sm btn-ghost text-red-600 flex items-center gap-1 w-40"
                        type="button"
                        onclick="document.getElementById('delete-supplier-form').submit();">
                  <i data-lucide="trash-2"></i>
                  <span>Delete Supplier</span>
                </button>
              <?php endif; ?>
            </div>
          </div>
          
        </form>

        <?php if (!empty($sup['id'])): ?>
          <form id="delete-supplier-form"
                method="post"
                action="<?= $SUP_BASE ?>&action=delete"
                onsubmit="return confirm('Delete this supplier and contacts?')"
                class="hidden">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
            <input type="hidden" name="post_action" value="delete_supplier">
            <input type="hidden" name="supplier_id" value="<?= (int)$sup['id'] ?>">
          </form>
        <?php endif; ?>


        <?php if ($action === 'edit' && $currentSupplier): ?>
          <div class="mt-5 border-t border-slate-200 pt-4 w-full" id="add-contact">
            <div class="flex items-center justify-between mb-2">
              <div class="text-sm font-semibold text-slate-800 flex items-center gap-2">
                <i data-lucide="users"></i>
                <span>Contacts</span>
              </div>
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
                <?php
                  // Try multiple possible column names so it works with your existing table
                  $first  = $c['first_name']         ?? $c['contact_first_name'] ?? $c['name'] ?? '';
                  $last   = $c['last_name']          ?? $c['contact_last_name'] ?? '';
                  $full   = trim($first.' '.$last);

                  $title  = $c['job_title']         ?? '';
                  $phone  = $c['office_phone']       ?? $c['mobile'] ?? '';
                  $dept   = $c['department']         ?? '';
                ?>
                <div class="font-semibold text-sm text-slate-900">
                  <?= htmlspecialchars($full !== '' ? $full : ($title !== '' ? $title : 'Unnamed contact')) ?>
                  <?php if (!empty($c['is_primary'])): ?>
                    <span class="chip chip-status-active ml-1">Primary</span>
                  <?php endif; ?>
                </div>
                <div class="text-xs text-slate-500 mt-0.5 space-y-0.5">
                  <?php if ($title): ?>
                    <div><?= htmlspecialchars($title) ?></div>
                  <?php endif; ?>
                  <?php if (!empty($c['email'])): ?>
                    <div><?= htmlspecialchars($c['email']) ?></div>
                  <?php endif; ?>
                  <?php if ($phone): ?>
                    <div><?= htmlspecialchars($phone) ?></div>
                  <?php endif; ?>
                </div>

                    </div>
                      <div class="flex flex-col gap-1 items-end">
                        <button type="button"
                                class="btn btn-xs btn-ghost"
                                title="Edit contact"
                                onclick='editContact(
                                  <?= (int)$c['id'] ?>,
                                  <?= json_encode($first) ?>,
                                  <?= json_encode($last) ?>,
                                  <?= json_encode($c['email'] ?? "") ?>,
                                  <?= json_encode($c['office_phone'] ?? "") ?>,
                                  <?= json_encode($c['mobile'] ?? "") ?>,
                                  <?= json_encode($c['job_title'] ?? "") ?>,
                                  <?= json_encode($c['department'] ?? "") ?>,
                                  <?= !empty($c['is_primary']) ? "1" : "0" ?>
                                )'>
                          <i data-lucide="pencil"></i>
                        </button>

                        <?php if (empty($c['is_primary'])): ?>
                          <form class="inline-block"
                                method="post"
                                action="<?= $SUP_BASE ?>&action=edit#edit-core">
                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
                            <input type="hidden" name="post_action" value="make_primary_staff">
                            <input type="hidden" name="supplier_id" value="<?= (int)$sup['id'] ?>">
                            <input type="hidden" name="staff_id" value="<?= (int)$c['id'] ?>">
                            <button class="btn btn-xs btn-ghost" type="submit" title="Make primary">
                              <i data-lucide="star"></i>
                            </button>
                          </form>
                        <?php endif; ?>

                        <form class="inline-block"
                              method="post"
                              action="<?= $SUP_BASE ?>&action=edit#edit-core"
                              onsubmit="return confirm('Delete this contact?')">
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
                  <span id="contact-form-title">Add New Contact</span>
                </div>
              </div>
              <div class="p-3">
                <form method="post" action="<?= $SUP_BASE ?>&action=create_staff" id="contact-form" class="grid grid-cols-1 md:grid-cols-4 gap-3 items-end">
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
                    <label class="block text-xs font-semibold text-slate-500 mb-1">Office Phone</label>
                    <input class="input input-sm" name="office_phone">
                  </div>
                  <div>
                    <label class="block text-xs font-semibold text-slate-500 mb-1">Mobile</label>
                    <input class="input input-sm" name="mobile">
                  </div>
                  <div>
                    <label class="block text-xs font-semibold text-slate-500 mb-1">Job Title</label>
                    <input class="input input-sm" name="job_title">
                  </div>
                  <div class="md:col-span-2">
                    <label class="block text-xs font-semibold text-slate-500 mb-1">Department</label>
                    <input class="input input-sm" name="department">
                  </div>

                  <label class="inline-flex items-center gap-2">
                    <input type="checkbox" name="is_primary" value="1">
                    <span class="text-xs text-slate-600">Primary contact</span>
                  </label>

                  <div class="md:col-span-4 text-right">
                    <button class="btn btn-primary btn-sm" type="submit">
                      <i data-lucide="user-plus"></i> <span id="contact-form-submit-label">Add Contact</span>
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
  <?php else: ?>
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

      <form id="supplier-search-form" class="grid grid-cols-1 md:grid-cols-3 gap-3 items-end" method="get" action="<?= $SUP_BASE ?>">
        <input type="hidden" name="section" value="procurement">
        <input type="hidden" name="sub" value="suppliers">

        <div class="relative">
          <label class="block text-xs font-semibold text-slate-500 mb-1">Search</label>
          <div class="relative">
<input id="liveSearch"
       name="q"
       class="input input-sm pl-9"
       style="padding-left: 2.5rem;"
       placeholder="Search by name, email, city, category..."
       value="<?= htmlspecialchars($searchQ) ?>">
            <div class="absolute inset-y-0 left-2 flex items-center pointer-events-none">
              <i data-lucide="search" class="w-3.5 h-3.5 text-slate-400"></i>
            </div>
          </div>
          <div id="suggestBox" class="suggest-box hidden mt-1"></div>
        </div>

        <div>
          <label class="block text-xs font-semibold text-slate-500 mb-1">Status</label>
          <select name="status" class="input input-sm">
            <option value="">All</option>
            <option value="active"   <?= $statusFilter==='active'?'selected':'' ?>>Active</option>
            <option value="inactive" <?= $statusFilter==='inactive'?'selected':'' ?>>Inactive</option>
            <option value="pending"  <?= $statusFilter==='pending'?'selected':'' ?>>Pending</option>
            <option value="suspended"<?= $statusFilter==='suspended'?'selected':'' ?>>Suspended</option>
          </select>
        </div>

        <div>
          <label class="block text-xs font-semibold text-slate-500 mb-1">Category</label>
          <input list="supplierCategories" name="category" class="input input-sm"
                 value="<?= htmlspecialchars($categoryFilter) ?>" placeholder="Category">
          <datalist id="supplierCategories">
            <?php foreach ($categories as $cat): ?>
              <option value="<?= htmlspecialchars($cat) ?>"></option>
            <?php endforeach; ?>
          </datalist>
        </div>

      </form>

      <div class="mt-4 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
        <div class="text-xs text-slate-500">
          <?= count($suppliers) ?> supplier(s) found
        </div>
        <div class="flex flex-wrap gap-2 justify-end">
          <button class="btn btn-sm" type="submit" form="supplier-search-form">
            <i data-lucide="filter"></i><span>Filter</span>
          </button>
          <a class="btn btn-sm" href="<?= $SUP_BASE ?>">
            <i data-lucide="x"></i> Clear
          </a>
          <a class="btn btn-primary btn-sm" href="<?= $SUP_BASE ?>&action=create">
            <i data-lucide="user-plus"></i> New Supplier
          </a>
        </div>
      </div>

<div class="mt-3 overflow-x-auto">
        <table class="table">
          <thead>
            <tr>
              <th>Supplier</th>
              <th>Primary Contact</th>
              <th>Category</th>
              <th>Status</th>
              <th class="text-center">Actions</th>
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
                  $approvalNeeded = !empty($s['approval_needed']);
                  $approved       = !empty($s['is_approved']);
                  $rating = $s['rating'] !== null && $s['rating'] !== '' ? (int)$s['rating'] : null;
                  $credit = $s['credit_limit'] !== null && $s['credit_limit'] !== '' ? (float)$s['credit_limit'] : null;
                ?>
                <tr>
                  <td>
                    <div class="font-semibold text-slate-900">
                      <?= htmlspecialchars($s['company_name'] ?: '-') ?>
                      <?php if ($approvalNeeded && !$approved): ?>
                        <span class="chip chip-approval-needed ml-1">⏳ Approval required</span>
                      <?php endif; ?>
                      <?php if ($approved): ?>
                        <span class="chip chip-approved ml-1">✓ Approved</span>
                      <?php endif; ?>
                    </div>
                    <div class="text-xs text-slate-500 mt-0.5 flex flex-wrap gap-1">
                      <?php if ($s['city']): ?>
                        <span class="tag tag-soft"><?= htmlspecialchars($s['city']) ?></span>
                      <?php endif; ?>
                      <?php if ($s['main_email']): ?>
                        <span class="tag tag-muted"><?= htmlspecialchars($s['main_email']) ?></span>
                      <?php endif; ?>
<?php if ($s['main_phone']): ?>
  <span class="tag tag-soft inline-flex items-center gap-1">
    <i data-lucide="phone" class="w-3 h-3"></i>
    <span><?= htmlspecialchars($s['main_phone']) ?></span>
  </span>
<?php endif; ?>

<?php if ($s['fax']): ?>
  <span class="tag tag-soft inline-flex items-center gap-1">
    <i data-lucide="printer" class="w-3 h-3"></i>
    <span><?= htmlspecialchars($s['fax']) ?></span>
  </span>
<?php endif; ?>
                      <?php if (!empty($s['website'])): ?>
                            <?php
                              $rawUrl = $s['website'];
                              if (!preg_match('~^https?://~i', $rawUrl)) {
                                $rawUrl = 'https://' . $rawUrl;
                              }
                            ?>
                            <a href="<?= htmlspecialchars($rawUrl) ?>"
                              target="_blank"
                              rel="noopener"
                              class="tag tag-soft underline">
                              Website
                            </a>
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
                          <div class="inline-flex items-center gap-1">
                            <i data-lucide="phone" class="w-3 h-3"></i>
                            <span><?= htmlspecialchars($s['primary_phone']) ?></span>
                          </div>
                        <?php endif; ?>
                      </div>
                    <?php else: ?>
                      <div class="text-xs text-slate-500 italic">No primary contact</div>
                    <?php endif; ?>
                  </td>
<!-- Category column -->
<td class="text-center">
    <?php if ($s['category']): ?>
        <span class="tag tag-primary"><?= htmlspecialchars($s['category']) ?></span>
    <?php else: ?>
        <span class="text-xs text-slate-400 italic">—</span>
    <?php endif; ?>
</td>

<!-- Status column -->
<td class="text-center">
    <?php
        $status  = $s['status'] ?? 'inactive';
        $chipCls = 'chip-status-inactive';
        if     ($status==='active')    $chipCls='chip-status-active';
        elseif ($status==='pending')   $chipCls='chip-status-pending';
        elseif ($status==='suspended') $chipCls='chip-status-suspended';
    ?>
    <span class="chip <?= $chipCls ?>"><?= ucfirst($status) ?></span>
</td>


                  <td class="text-right">
                    <div class="inline-flex gap-1">
                      <!-- Modify button: primary action -->
                      <a class="btn btn-xs btn-ghost border border-slate-200"
                         href="<?= $SUP_BASE ?>&action=edit&id=<?= (int)$s['id'] ?>#edit-core">
                        <i data-lucide="pencil"></i>
                        <span class="hidden sm:inline">Modify</span>
                      </a>

                      <!-- Delete button: destructive action -->
                      <form method="post"
                            action="<?= $SUP_BASE ?>"
                            class="inline-block"
                            onsubmit="return confirm('Delete this supplier and all contacts?');">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
                        <input type="hidden" name="post_action" value="delete_supplier">
                        <input type="hidden" name="supplier_id" value="<?= (int)$s['id'] ?>">
                        <button class="btn btn-xs btn-ghost text-rose-600 border border-transparent hover:border-rose-200"
                                type="submit">
                          <i data-lucide="trash-2"></i>
                          <span class="hidden sm:inline">Delete</span>
                        </button>
                      </form>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endif; ?>
</section>
<!-- Approval confirm modal -->
<div id="approvalConfirmModal"
     class="fixed inset-0 z-40 hidden items-center justify-center bg-black/40">
  <div class="bg-white rounded-xl shadow-lg max-w-md w-full mx-4 p-5">
    <div class="flex items-start gap-3">
      <div class="mt-1 flex h-9 w-9 items-center justify-center rounded-full bg-emerald-50 border border-emerald-100">
        <i data-lucide="shield-check" class="w-4 h-4"></i>
      </div>
      <div class="flex-1">
        <h3 id="approvalConfirmTitle"
            class="text-sm font-semibold text-slate-900">
          Confirm approval change
        </h3>
        <p id="approvalConfirmMessage"
           class="mt-1 text-xs text-slate-600">
          <!-- Filled by JavaScript -->
        </p>
        <div class="mt-4 flex justify-end gap-2">
          <button type="button"
                  id="approvalConfirmCancel"
                  class="btn btn-xs btn-outline">
            Cancel
          </button>
          <button type="button"
                  id="approvalConfirmOk"
                  class="btn btn-xs btn-primary">
            Yes, continue
          </button>
        </div>
      </div>
    </div>
  </div>
</div>

<script>
// Toggle Approved checkbox visibility based on Approval Needed
document.addEventListener('DOMContentLoaded', function () {
  const approvalNeeded = document.querySelector('input[name="approval_needed"]');
  const approvedWrapper = document.getElementById('approved-wrapper');
  if (!approvalNeeded || !approvedWrapper) return;

  const syncApprovalVisibility = () => {
    if (approvalNeeded.checked) {
      approvedWrapper.style.display = '';
    } else {
      approvedWrapper.style.display = 'none';
      const approvedCheckbox = approvedWrapper.querySelector('input[name="is_approved"]');
      if (approvedCheckbox) {
        approvedCheckbox.checked = false;
      }
    }
  };

  approvalNeeded.addEventListener('change', syncApprovalVisibility);
  syncApprovalVisibility();
});

// Confirm when toggling "Approved supplier"
document.addEventListener('DOMContentLoaded', function () {
  const approvalCheckbox = document.getElementById('is_approved');
  const modal            = document.getElementById('approvalConfirmModal');
  if (!approvalCheckbox || !modal) return;

  const titleEl   = document.getElementById('approvalConfirmTitle');
  const messageEl = document.getElementById('approvalConfirmMessage');
  const btnCancel = document.getElementById('approvalConfirmCancel');
  const btnOk     = document.getElementById('approvalConfirmOk');

  let lastState    = approvalCheckbox.checked; // what it was on page load
  let pendingState = lastState;               // what user is trying to switch to

  const openModal = (mode) => {
    pendingState = (mode === 'approve');

    // Update texts
    if (mode === 'approve') {
      titleEl.textContent = 'Approve this supplier?';
      messageEl.textContent =
        'This will mark the supplier as approved, set the approval date to today and create a new expiration date one year from now. You still need to click "Save Changes" to apply this.';
    } else {
      titleEl.textContent = 'Remove approval for this supplier?';
      messageEl.textContent =
        'This will clear the approval information. You still need to click "Save Changes" to apply this.';
    }

    modal.classList.remove('hidden');
    modal.classList.add('flex');
  };

  const closeModal = () => {
    modal.classList.add('hidden');
    modal.classList.remove('flex');
  };

  // When user clicks the checkbox
  approvalCheckbox.addEventListener('change', function () {
    const newState = approvalCheckbox.checked;

    // Immediately revert visual state until they confirm
    approvalCheckbox.checked = lastState;

    const mode = newState ? 'approve' : 'unapprove';
    openModal(mode);
  });

  // Cancel: keep previous state
  btnCancel.addEventListener('click', function () {
    approvalCheckbox.checked = lastState;
    closeModal();
  });

  // OK: apply new state and remember it
  btnOk.addEventListener('click', function () {
    approvalCheckbox.checked = pendingState;
    lastState = pendingState;
    closeModal();
  });

  // Optional: clicking on dark background closes modal (and reverts)
  modal.addEventListener('click', function (e) {
    if (e.target === modal) {
      approvalCheckbox.checked = lastState;
      closeModal();
    }
  });
});


// Live Search (no supplier_code)
(function(){
  const input = document.getElementById('liveSearch');
  const box   = document.getElementById('suggestBox');
  if (!input || !box) return;
  let timer = null;
  let cache = new Map();
  let currentIndex = -1;

  function debounce(fn, ms){
    return function(...args){
      clearTimeout(timer);
      timer = setTimeout(()=>fn.apply(this,args), ms);
    }
  }

function escapeHtml(s) {
    if (s == null) return '';
    const escapeMap = {
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;',
        '`': '&#96;'
    };
    return String(s).replace(/[&<>"'`]/g, m => escapeMap[m]);
}

  function highlight(text, q){
    if (!q) return escapeHtml(text);
    try{
      const rx = new RegExp('('+q.replace(/[.*+?^${}()|[\\]\\\\]/g,'\\\\$&')+')','ig');
      return escapeHtml(text).replace(rx,'<span class="hl">$1</span>');
    }catch(e){ return escapeHtml(text); }
  }
  function render(items, q){
    if (!Array.isArray(items)) items = [];
    if (items.length===0){
      box.innerHTML = '<div class="suggest-item"><div class="suggest-meta">No matches</div></div>';
      box.classList.remove('hidden');
      currentIndex=-1; return;
    }
    const rows = items.map((it,i)=>{
      const title = highlight(it.company_name || '-', q);
      const metaParts = [it.main_email||'', it.city||'', it.category||''].filter(Boolean);
      const meta = metaParts.join(' • ');
      const pref = '';
      return `<div class="suggest-item" data-id="${it.supplier_id}" data-index="${i}" role="option" aria-selected="${i===currentIndex}">
                <div>
                  <div class="suggest-title">${title}</div>
                  <div class="suggest-meta">${escapeHtml(meta)}</div>
                </div>
                <div class="suggest-meta">${pref}</div>
              </div>`;
    }).join('');
    box.innerHTML = rows;
    box.classList.remove('hidden');
  }

  async function query(q){
    const key = q.trim().toLowerCase();
    if (cache.has(key)){ render(cache.get(key), q); return; }
    const url = `<?= $SUP_BASE ?>&action=live&q=${encodeURIComponent(q)}&limit=8`;
    box.innerHTML = '<div class="suggest-item"><div class="suggest-meta">Loading...</div></div>';
    box.classList.remove('hidden');
    let data = null;
    try {
      const res = await fetch(url, {headers:{'Accept':'application/json'}});
      if (!res.ok){
        box.innerHTML = `<div class="suggest-item"><div class="suggest-meta">Error ${res.status}</div></div>`;
        return;
      }
      data = await res.json();
    } catch(e){
      box.innerHTML = '<div class="suggest-item"><div class="suggest-meta">Network error</div></div>';
      return;
    }
    const items = (data && Array.isArray(data.items)) ? data.items : [];
    cache.set(key, items);
    render(items, q);
  }

  const debounced = debounce(()=>{
    const q = input.value.trim();
    if (q.length < 1){
      box.innerHTML='';
      box.classList.add('hidden');
      currentIndex=-1;
      return;
    }
    query(q);
  }, 220);

  input.addEventListener('input', debounced);

  input.addEventListener('keydown', (e)=>{
    if (!box.classList.contains('hidden') && e.key==='Enter' && currentIndex<0){
      e.preventDefault();
    }
    const items = Array.from(box.querySelectorAll('.suggest-item'));
    if (!items.length) return;

    if (e.key === 'ArrowDown'){
      e.preventDefault();
      currentIndex = (currentIndex+1) % items.length;
      updateActive(items);
    } else if (e.key === 'ArrowUp'){
      e.preventDefault();
      currentIndex = (currentIndex-1+items.length) % items.length;
      updateActive(items);
    } else if (e.key === 'Enter'){
      if (currentIndex>=0){
        e.preventDefault();
        items[currentIndex].click();
      }
    } else if (e.key === 'Escape'){
      box.classList.add('hidden');
      currentIndex=-1;
    }
  });

  function updateActive(items){
    items.forEach((el,i)=> el.setAttribute('aria-selected', i===currentIndex ? 'true':'false'));
    const active = items[currentIndex];
    if (active){
      const r = active.getBoundingClientRect();
      const b = box.getBoundingClientRect();
      if (r.bottom > b.bottom) active.scrollIntoView(false);
      if (r.top < b.top) active.scrollIntoView();
    }
  }

  box.addEventListener('click', (e)=>{
    const el = e.target.closest('.suggest-item');
    if (!el) return;
    const id = el.getAttribute('data-id');
    if (id){
      const t = el.querySelector('.suggest-title')?.textContent || '';
      input.value = t.trim();
      window.location.href = `<?= $SUP_BASE ?>&action=edit&id=${encodeURIComponent(id)}`;
    }
  });

  document.addEventListener('click', (e)=>{
    if (e.target.closest('#suggestBox') || e.target.closest('#liveSearch')) return;
    box.classList.add('hidden');
    currentIndex=-1;
  });
})();
</script>


<script>
function editContact(id, first, last, email, officePhone, mobile, jobTitle, department, isPrimary) {
  var form = document.getElementById('contact-form');
  if (!form) return;

  if (form.staff_id) form.staff_id.value = id || 0;
  if (form.first_name) form.first_name.value = first || '';
  if (form.last_name) form.last_name.value = last || '';
  if (form.email) form.email.value = email || '';
  if (form.office_phone) form.office_phone.value = officePhone || '';
  if (form.mobile) form.mobile.value = mobile || '';
  if (form.job_title) form.job_title.value = jobTitle || '';
  if (form.department) form.department.value = department || '';
  if (form.is_primary) form.is_primary.checked = !!isPrimary;

  var titleEl = document.getElementById('contact-form-title');
  if (titleEl) titleEl.textContent = 'Edit Contact';

  var submitLabel = document.getElementById('contact-form-submit-label');
  if (submitLabel) submitLabel.textContent = 'Save Contact';

  form.scrollIntoView({ behavior: 'smooth', block: 'start' });
}
</script>
