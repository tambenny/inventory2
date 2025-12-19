<?php
/**
 * suppliers_ui.php — compact single-file UI for Suppliers + Staff
 * Drop into: C:\xampp\htdocs\inventory\suppliers_ui.php
 * Update the DB config below. Tailwind CSS should be built at /inventory/assets/css/tailwind.css (Tailwind v4 CLI).
 */

declare(strict_types=1);
session_start();

/* =========================
   CONFIG — EDIT THESE
   ========================= */

$DB_HOST = '127.0.0.1';
$DB_HOST = getenv('DB_HOST') ?: '127.0.0.1';
$DB_NAME = getenv('DB_NAME') ?: 'inventory';
$DB_USER = getenv('DB_USER') ?: 'benny_ls';
$DB_PASS = getenv('DB_PASS') ?: 'Ben@ls123';
$DB_CHARSET = 'utf8mb4';


$TAILWIND_PATH = '/inventory/assets/css/tailwind.css';

/* =========================
   HELPER FUNCTIONS
   ========================= */

/** Simple HTML escape */
function h(string $v): string {
    return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** CSRF helpers */
function csrf_get(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_check(?string $token): void {
    if (!$token || !hash_equals($_SESSION['csrf'] ?? '', $token)) {
        http_response_code(400);
        exit('CSRF token mismatch');
    }
}

/** DB connection (PDO singleton) */
function db(): PDO {
    static $pdo = null;
    global $DB_HOST, $DB_NAME, $DB_USER, $DB_PASS, $DB_CHARSET;
    if ($pdo) return $pdo;

    $dsn = "mysql:host={$DB_HOST};dbname={$DB_NAME};charset={$DB_CHARSET}";
    $opt = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];
    $pdo = new PDO($dsn, $DB_USER, $DB_PASS, $opt);
    return $pdo;
}

/** Read POST helper */
function post(string $key, $default = null) {
    return $_POST[$key] ?? $default;
}

/** Flash message helpers */
function flash(string $msg, string $type = 'success'): void {
    $_SESSION['flash'][] = ['msg' => $msg, 'type' => $type];
}

function flash_take(): array {
    $msgs = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $msgs;
}

/* =========================
   HANDLE ACTIONS (POST)
   ========================= */
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = post('action', '');
    $token  = post('csrf');
    csrf_check($token);

    try {
        if ($action === 'save_supplier') {
            // Create or update supplier
            $supplier_id      = (int)post('supplier_id', 0); // 0 => new
            $supplier_code    = trim((string)post('supplier_code', ''));
            $company_name     = trim((string)post('company_name', ''));
            $main_email       = trim((string)post('main_email', ''));
            $main_phone       = trim((string)post('main_phone', ''));
            $category         = trim((string)post('category', ''));
            $status           = trim((string)post('status', 'active'));
            $contact_person_id= (int)post('contact_person_id', 0);

            if ($supplier_id > 0) {
                $stmt = $pdo->prepare("
                    UPDATE suppliers
                    SET supplier_code     = ?,
                        company_name      = ?,
                        main_email        = ?,
                        main_phone        = ?,
                        category          = ?,
                        status            = ?,
                        contact_person_id = ?,
                        updated_at        = NOW()
                    WHERE id = ? AND deleted_at IS NULL
                ");
                $stmt->execute([
                    $supplier_code,
                    $company_name,
                    $main_email,
                    $main_phone,
                    $category,
                    $status,
                    $contact_person_id ?: null,
                    $supplier_id,
                ]);
                flash("Supplier updated.");
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO suppliers
                        (supplier_code, company_name, main_email, main_phone, category, status, contact_person_id, created_at, updated_at)
                    VALUES
                        (?,             ?,            ?,          ?,          ?,        ?,      ?,                NOW(),     NOW())
                ");
                $stmt->execute([
                    $supplier_code,
                    $company_name,
                    $main_email,
                    $main_phone,
                    $category,
                    $status,
                    $contact_person_id ?: null,
                ]);
                flash("Supplier created.");
            }

        } elseif ($action === 'delete_supplier') {
            $supplier_id = (int)post('supplier_id', 0);
            if ($supplier_id > 0) {
                $pdo->beginTransaction();
                // Soft-delete staff for that supplier
                $stmt = $pdo->prepare("
                    UPDATE supplier_staff
                    SET deleted_at = NOW()
                    WHERE supplier_id = ? AND deleted_at IS NULL
                ");
                $stmt->execute([$supplier_id]);

                // Soft-delete supplier itself (use id, not supplier_id)
                $stmt = $pdo->prepare("
                    UPDATE suppliers
                    SET deleted_at = NOW()
                    WHERE id = ? AND deleted_at IS NULL
                ");
                $stmt->execute([$supplier_id]);

                $pdo->commit();
                flash("Supplier deleted.");
            }

        } elseif ($action === 'add_staff') {
            $supplier_id  = (int)post('supplier_id', 0);
            $first_name   = trim((string)post('first_name', ''));
            $last_name    = trim((string)post('last_name', ''));
            $office_phone = trim((string)post('office_phone', ''));
            $mobile       = trim((string)post('mobile', ''));
            $email        = trim((string)post('email', ''));
            $job_title    = trim((string)post('job_title', ''));
            $department   = trim((string)post('department', ''));
            $is_primary   = (int)post('is_primary', 0);

            if ($supplier_id > 0) {
                $pdo->beginTransaction();

                if ($is_primary === 1) {
                    // Drop other primaries for this supplier
                    $stmt = $pdo->prepare("
                        UPDATE supplier_staff
                        SET is_primary = 0
                        WHERE supplier_id = ? AND deleted_at IS NULL
                    ");
                    $stmt->execute([$supplier_id]);
                }

                $stmt = $pdo->prepare("
                    INSERT INTO supplier_staff
                        (supplier_id, first_name, last_name, office_phone, mobile, email, job_title, department, is_primary, created_at, updated_at)
                    VALUES
                        (?,          ?,          ?,          ?,           ?,      ?,     ?,         ?,          ?,          NOW(),     NOW())
                ");
                $stmt->execute([
                    $supplier_id,
                    $first_name,
                    $last_name,
                    $office_phone,
                    $mobile,
                    $email,
                    $job_title,
                    $department,
                    $is_primary,
                ]);
                $new_staff_id = (int)$pdo->lastInsertId();

                if ($is_primary === 1) {
                    // Link this staff as supplier's primary contact (suppliers.id)
                    $stmt = $pdo->prepare("
                        UPDATE suppliers
                        SET contact_person_id = ?
                        WHERE id = ?
                    ");
                    $stmt->execute([$new_staff_id, $supplier_id]);
                }

                $pdo->commit();
                flash("Staff added.");
            }

        } elseif ($action === 'delete_staff') {
            $staff_id = (int)post('staff_id', 0);
            if ($staff_id > 0) {
                $stmt = $pdo->prepare("
                    UPDATE supplier_staff
                    SET deleted_at = NOW()
                    WHERE id = ? AND deleted_at IS NULL
                ");
                $stmt->execute([$staff_id]);
                flash("Staff deleted.");
            }

        } elseif ($action === 'set_primary') {
            $staff_id    = (int)post('staff_id', 0);
            $supplier_id = (int)post('supplier_id', 0);
            if ($staff_id > 0 && $supplier_id > 0) {
                $pdo->beginTransaction();
                // Drop other primaries
                $stmt = $pdo->prepare("
                    UPDATE supplier_staff
                    SET is_primary = 0
                    WHERE supplier_id = ? AND deleted_at IS NULL
                ");
                $stmt->execute([$supplier_id]);

                // Set this one
                $stmt = $pdo->prepare("
                    UPDATE supplier_staff
                    SET is_primary = 1
                    WHERE id = ? AND deleted_at IS NULL
                ");
                $stmt->execute([$staff_id]);

                // Link to suppliers.id
                $stmt = $pdo->prepare("
                    UPDATE suppliers
                    SET contact_person_id = ?
                    WHERE id = ?
                ");
                $stmt->execute([$staff_id, $supplier_id]);

                $pdo->commit();
                flash("Primary contact updated.");
            }
        }

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash("Error: " . $e->getMessage(), 'error');
    }

    // After POST, redirect to avoid resubmission
    header("Location: " . basename(__FILE__));
    exit;
}

/* =========================
   LOAD DATA (GET)
   ========================= */

$search = trim($_GET['search'] ?? '');
$status_filter = $_GET['status'] ?? ''; // '', 'active', 'inactive' etc.

$where = "s.deleted_at IS NULL";
$params = [];

if ($search !== '') {
    $where .= " AND (s.company_name LIKE ? OR s.main_email LIKE ? OR s.supplier_code LIKE ?)";
    $like = '%' . $search . '%';
    $params[] = $like; $params[] = $like; $params[] = $like;
}
if ($status_filter !== '') {
    $where .= " AND s.status = ?";
    $params[] = $status_filter;
}

$sql = "
SELECT
  s.id AS supplier_id,
  s.supplier_code,
  s.company_name,
  s.main_email,
  s.main_phone,
  s.category,
  s.status,
  s.contact_person_id,
  -- Primary contact fields (if linked)
  ps.first_name  AS primary_first_name,
  ps.last_name   AS primary_last_name,
  ps.email       AS primary_email,
  -- Staff count
  COALESCE(cnt.cnt_staff, 0) AS staff_count
FROM suppliers s
LEFT JOIN supplier_staff ps
  ON ps.id = s.contact_person_id AND ps.deleted_at IS NULL
LEFT JOIN (
  SELECT supplier_id, COUNT(*) AS cnt_staff
  FROM supplier_staff
  WHERE deleted_at IS NULL
  GROUP BY supplier_id
) cnt ON cnt.supplier_id = s.id
WHERE $where
ORDER BY s.company_name ASC
LIMIT 200
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

/** Load staff per supplier (for expansion) */
$supplierIds = array_column($rows, 'supplier_id');
$staffBySupplier = [];
if ($supplierIds) {
    $in = implode(',', array_fill(0, count($supplierIds), '?'));
    $sqlStaff = "
        SELECT *
        FROM supplier_staff
        WHERE deleted_at IS NULL
          AND supplier_id IN ($in)
        ORDER BY supplier_id, is_primary DESC, first_name, last_name
    ";
    $st = $pdo->prepare($sqlStaff);
    $st->execute($supplierIds);
    while ($r = $st->fetch()) {
        $sid = (int)$r['supplier_id'];
        $staffBySupplier[$sid][] = $r;
    }
}

$CSRF = csrf_get();
$SELF = basename(__FILE__);
$flashMsgs = flash_take();

?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Suppliers UI</title>
  <link rel="stylesheet" href="<?php echo h($TAILWIND_PATH); ?>">
  <style>
    .container { max-width: 1200px; margin: 0 auto; }
    .btn { display:inline-flex; align-items:center; padding:0.25rem 0.75rem; border-radius:9999px; font-size:0.875rem; font-weight:500; }
    .btn-primary { background:#2563EB; color:#fff; }
    .btn-danger { background:#DC2626; color:#fff; }
    .btn-outline { border:1px solid #CBD5F5; color:#1E293B; background:#fff; }
    .badge { border-radius:9999px; padding:0.125rem 0.5rem; font-size:0.75rem; }
    .badge-green { background:#DCFCE7; color:#166534; }
    .badge-gray { background:#E5E7EB; color:#374151; }
    .badge-blue { background:#DBEAFE; color:#1D4ED8; }
    .table-row { transition: background-color 0.15s; }
    .table-row:hover { background:#F9FAFB; }
    .fade-enter { opacity:0; transform:translateY(-4px); }
    .fade-enter-active { opacity:1; transform:translateY(0); transition:all 0.15s; }
  </style>
</head>
<body class="bg-slate-50">
<div class="min-h-screen py-6">
  <div class="container bg-white shadow-lg rounded-2xl p-6">
    <div class="flex items-center justify-between mb-4">
      <div>
        <h1 class="text-2xl font-semibold text-slate-800">Suppliers</h1>
        <p class="text-sm text-slate-500">Manage suppliers and their contacts.</p>
      </div>
      <button type="button"
              onclick="toggleNewSupplier()"
              class="btn btn-primary">
        + New Supplier
      </button>
    </div>

    <?php if ($flashMsgs): ?>
      <div class="space-y-2 mb-4">
        <?php foreach ($flashMsgs as $f): ?>
          <div class="px-3 py-2 rounded-md text-sm <?php echo $f['type']==='error'?'bg-red-50 text-red-700':'bg-emerald-50 text-emerald-700'; ?>">
            <?php echo h($f['msg']); ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <!-- Search / filter bar -->
    <form method="get" class="flex flex-wrap gap-3 items-center mb-4">
      <div class="flex-1 min-w-[200px]">
        <input type="text"
               name="search"
               value="<?php echo h($search); ?>"
               placeholder="Search by company, email, or code..."
               class="w-full border border-slate-200 rounded-full px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500" />
      </div>
      <div>
        <select name="status"
                class="border border-slate-200 rounded-full px-3 py-1.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
          <option value="">All status</option>
          <option value="active"   <?php if($status_filter==='active')   echo 'selected'; ?>>Active</option>
          <option value="inactive" <?php if($status_filter==='inactive') echo 'selected'; ?>>Inactive</option>
        </select>
      </div>
      <button type="submit" class="btn btn-outline">
        Search
      </button>
    </form>

    <!-- New supplier form (collapsible) -->
    <div id="new-supplier-panel" class="hidden mb-4 border border-dashed border-slate-300 rounded-2xl p-4 bg-slate-50">
      <h2 class="text-sm font-semibold text-slate-700 mb-3">New Supplier</h2>
      <form method="post" class="grid grid-cols-1 md:grid-cols-3 gap-3">
        <input type="hidden" name="csrf" value="<?php echo h($CSRF); ?>">
        <input type="hidden" name="action" value="save_supplier">
        <input type="hidden" name="supplier_id" value="0">

        <div>
          <label class="block text-xs font-medium text-slate-500 mb-1">Supplier Code</label>
          <input type="text" name="supplier_code" class="w-full border border-slate-200 rounded-lg px-2 py-1.5 text-sm">
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-500 mb-1">Company Name</label>
          <input type="text" name="company_name" class="w-full border border-slate-200 rounded-lg px-2 py-1.5 text-sm" required>
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-500 mb-1">Category</label>
          <input type="text" name="category" class="w-full border border-slate-200 rounded-lg px-2 py-1.5 text-sm">
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-500 mb-1">Main Email</label>
          <input type="email" name="main_email" class="w-full border border-slate-200 rounded-lg px-2 py-1.5 text-sm">
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-500 mb-1">Main Phone</label>
          <input type="text" name="main_phone" class="w-full border border-slate-200 rounded-lg px-2 py-1.5 text-sm">
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-500 mb-1">Status</label>
          <select name="status" class="w-full border border-slate-200 rounded-lg px-2 py-1.5 text-sm">
            <option value="active">Active</option>
            <option value="inactive">Inactive</option>
          </select>
        </div>
        <div class="md:col-span-3 flex gap-2 justify-end pt-2">
          <button type="button" onclick="toggleNewSupplier()" class="btn btn-outline">Cancel</button>
          <button type="submit" class="btn btn-primary">Save Supplier</button>
        </div>
      </form>
    </div>

    <!-- Suppliers table -->
    <div class="overflow-x-auto border border-slate-200 rounded-2xl">
      <table class="min-w-full text-sm">
        <thead class="bg-slate-50 border-b border-slate-200">
          <tr>
            <th class="px-3 py-2 text-left text-xs font-semibold text-slate-500">Code</th>
            <th class="px-3 py-2 text-left text-xs font-semibold text-slate-500">Company</th>
            <th class="px-3 py-2 text-left text-xs font-semibold text-slate-500">Primary Contact</th>
            <th class="px-3 py-2 text-left text-xs font-semibold text-slate-500">Email</th>
            <th class="px-3 py-2 text-left text-xs font-semibold text-slate-500">Phone</th>
            <th class="px-3 py-2 text-left text-xs font-semibold text-slate-500">Staff</th>
            <th class="px-3 py-2 text-left text-xs font-semibold text-slate-500">Status</th>
            <th class="px-3 py-2 text-right text-xs font-semibold text-slate-500">Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php if (!$rows): ?>
          <tr>
            <td colspan="8" class="px-3 py-6 text-center text-slate-400">No suppliers found.</td>
          </tr>
        <?php else: ?>
          <?php foreach ($rows as $r): ?>
            <?php
              $sid      = (int)$r['supplier_id'];
              $staffCnt = (int)$r['staff_count'];
              $pname = trim(($r['primary_first_name'] ?? '') . ' ' . ($r['primary_last_name'] ?? ''));
            ?>
            <tr class="table-row border-b border-slate-100">
              <td class="px-3 py-2 font-mono text-xs text-slate-600"><?php echo h($r['supplier_code'] ?? ''); ?></td>
              <td class="px-3 py-2">
                <div class="font-medium text-slate-800"><?php echo h($r['company_name'] ?? ''); ?></div>
                <div class="text-xs text-slate-400"><?php echo h($r['category'] ?? ''); ?></div>
              </td>
              <td class="px-3 py-2">
                <?php if ($pname): ?>
                  <div class="text-slate-800 text-sm"><?php echo h($pname); ?></div>
                <?php else: ?>
                  <span class="badge badge-gray">No primary</span>
                <?php endif; ?>
              </td>
              <td class="px-3 py-2 text-xs text-slate-600"><?php echo h($r['primary_email'] ?: $r['main_email'] ?? ''); ?></td>
              <td class="px-3 py-2 text-xs text-slate-600"><?php echo h($r['main_phone'] ?? ''); ?></td>
              <td class="px-3 py-2">
                <span class="badge badge-blue"><?php echo $staffCnt; ?> staff</span>
              </td>
              <td class="px-3 py-2">
                <?php if (($r['status'] ?? '') === 'active'): ?>
                  <span class="badge badge-green">Active</span>
                <?php else: ?>
                  <span class="badge badge-gray"><?php echo h($r['status'] ?? ''); ?></span>
                <?php endif; ?>
              </td>
              <td class="px-3 py-2 text-right">
                <button type="button"
                        onclick="toggleStaff(<?php echo $sid; ?>)"
                        class="btn btn-outline mr-1">
                  Staff
                </button>
                <form method="post" action="<?php echo h($SELF); ?>" class="inline-block"
                      onsubmit="return confirm('Delete this supplier and all its staff?');">
                  <input type="hidden" name="csrf" value="<?php echo h($CSRF); ?>">
                  <input type="hidden" name="action" value="delete_supplier">
                  <input type="hidden" name="supplier_id" value="<?php echo $sid; ?>">
                  <button type="submit" class="btn btn-danger">Delete</button>
                </form>
              </td>
            </tr>

            <!-- Staff expansion row -->
            <tr id="row-staff-<?php echo $sid; ?>" class="hidden bg-slate-50 border-b border-slate-100">
              <td colspan="8" class="px-4 py-3">
                <div class="flex justify-between items-center mb-2">
                  <div class="text-xs font-semibold text-slate-600">Staff for: <?php echo h($r['company_name'] ?? ''); ?></div>
                  <button type="button"
                          onclick="toggleAddStaff(<?php echo $sid; ?>)"
                          class="btn btn-primary btn-xs">
                    + Add Staff
                  </button>
                </div>

                <div class="overflow-x-auto border border-slate-200 rounded-xl bg-white">
                  <table class="min-w-full text-xs">
                    <thead class="bg-slate-50 border-b border-slate-200">
                      <tr>
                        <th class="px-2 py-1 text-left">Name</th>
                        <th class="px-2 py-1 text-left">Job Title</th>
                        <th class="px-2 py-1 text-left">Department</th>
                        <th class="px-2 py-1 text-left">Office</th>
                        <th class="px-2 py-1 text-left">Mobile</th>
                        <th class="px-2 py-1 text-left">Email</th>
                        <th class="px-2 py-1 text-left">Primary</th>
                        <th class="px-2 py-1 text-right">Actions</th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php if (empty($staffBySupplier[$sid])): ?>
                        <tr><td colspan="8" class="px-2 py-3 text-center text-slate-400">No staff.</td></tr>
                      <?php else: ?>
                        <?php foreach ($staffBySupplier[$sid] as $st): ?>
                          <tr class="border-b border-slate-100">
                            <td class="px-2 py-1"><?php echo h(trim(($st['first_name'] ?? '') . ' ' . ($st['last_name'] ?? ''))); ?></td>
                            <td class="px-2 py-1"><?php echo h($st['job_title'] ?? ''); ?></td>
                            <td class="px-2 py-1"><?php echo h($st['department'] ?? ''); ?></td>
                            <td class="px-2 py-1"><?php echo h($st['office_phone'] ?? ''); ?></td>
                            <td class="px-2 py-1"><?php echo h($st['mobile'] ?? ''); ?></td>
                            <td class="px-2 py-1"><?php echo h($st['email'] ?? ''); ?></td>
                            <td class="px-2 py-1">
                              <?php if (!empty($st['is_primary'])): ?>
                                <span class="badge badge-green">Primary</span>
                              <?php else: ?>
                                <form method="post" action="<?php echo h($SELF); ?>" class="inline">
                                  <input type="hidden" name="csrf" value="<?php echo h($CSRF); ?>">
                                  <input type="hidden" name="action" value="set_primary">
                                  <input type="hidden" name="staff_id" value="<?php echo (int)$st['id']; ?>">
                                  <input type="hidden" name="supplier_id" value="<?php echo $sid; ?>">
                                  <button type="submit" class="btn btn-outline btn-xs">Set Primary</button>
                                </form>
                              <?php endif; ?>
                            </td>
                            <td class="px-2 py-1 text-right">
                              <form method="post" action="<?php echo h($SELF); ?>" class="inline"
                                    onsubmit="return confirm('Delete this staff?');">
                                <input type="hidden" name="csrf" value="<?php echo h($CSRF); ?>">
                                <input type="hidden" name="action" value="delete_staff">
                                <input type="hidden" name="staff_id" value="<?php echo (int)$st['id']; ?>">
                                <button type="submit" class="btn btn-danger btn-xs">Delete</button>
                              </form>
                            </td>
                          </tr>
                        <?php endforeach; ?>
                      <?php endif; ?>
                    </tbody>
                  </table>
                </div>

                <!-- Inline Add Staff form -->
                <div id="row-addstaff-<?php echo $sid; ?>" class="hidden mt-3">
                  <form method="post" action="<?php echo h($SELF); ?>" class="grid grid-cols-1 md:grid-cols-4 gap-2">
                    <input type="hidden" name="csrf" value="<?php echo h($CSRF); ?>">
                    <input type="hidden" name="action" value="add_staff">
                    <input type="hidden" name="supplier_id" value="<?php echo $sid; ?>">
                    <div>
                      <label class="block text-[11px] text-slate-500 mb-1">First Name</label>
                      <input name="first_name" class="w-full border border-slate-200 rounded-lg px-2 py-1 text-xs" required>
                    </div>
                    <div>
                      <label class="block text-[11px] text-slate-500 mb-1">Last Name</label>
                      <input name="last_name" class="w-full border border-slate-200 rounded-lg px-2 py-1 text-xs">
                    </div>
                    <div>
                      <label class="block text-[11px] text-slate-500 mb-1">Job Title</label>
                      <input name="job_title" class="w-full border border-slate-200 rounded-lg px-2 py-1 text-xs">
                    </div>
                    <div>
                      <label class="block text-[11px] text-slate-500 mb-1">Department</label>
                      <input name="department" class="w-full border border-slate-200 rounded-lg px-2 py-1 text-xs">
                    </div>
                    <div>
                      <label class="block text-[11px] text-slate-500 mb-1">Office Phone</label>
                      <input name="office_phone" class="w-full border border-slate-200 rounded-lg px-2 py-1 text-xs">
                    </div>
                    <div>
                      <label class="block text-[11px] text-slate-500 mb-1">Mobile</label>
                      <input name="mobile" class="w-full border border-slate-200 rounded-lg px-2 py-1 text-xs">
                    </div>
                    <div>
                      <label class="block text-[11px] text-slate-500 mb-1">Email</label>
                      <input type="email" name="email" class="w-full border border-slate-200 rounded-lg px-2 py-1 text-xs">
                    </div>
                    <div>
                      <label class="block text-[11px] text-slate-500 mb-1">Primary?</label>
                      <select name="is_primary" class="w-full border border-slate-200 rounded-lg px-2 py-1 text-xs">
                        <option value="0">No</option>
                        <option value="1">Yes</option>
                      </select>
                    </div>
                    <div class="md:col-span-4 flex justify-end gap-2 pt-1">
                      <button type="button" class="btn btn-outline btn-xs"
                              data-cancel-add-staff="<?php echo $sid; ?>">
                        Cancel
                      </button>
                      <button type="submit" class="btn btn-primary btn-xs">
                        Save Staff
                      </button>
                    </div>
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
</div>

<script>
function toggleNewSupplier(){
  var el = document.getElementById('new-supplier-panel');
  if (!el) return;
  el.classList.toggle('hidden');
}

function toggleStaff(id){
  var row = document.getElementById('row-staff-' + id);
  if (!row) return;
  row.classList.toggle('hidden');
}

function toggleAddStaff(id){
  var row = document.getElementById('row-addstaff-' + id);
  if (!row) return;
  row.classList.toggle('hidden');
}

// Cancel buttons for Add Staff
document.addEventListener('click', function(e){
  var btn = e.target.closest('[data-cancel-add-staff]');
  if (!btn) return;
  var id = btn.getAttribute('data-cancel-add-staff');
  var row = document.getElementById('row-addstaff-' + id);
  if (row) row.classList.add('hidden');
});
</script>
</body>
</html>
