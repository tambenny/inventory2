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

// Path to your compiled Tailwind CSS (built with @tailwindcss/cli)
$TAILWIND_PATH = '/inventory/assets/css/tailwind.css'; // Adjust if your folder differs

/* =========================
   CSRF
   ========================= */
function csrf_get(): string {
  if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
  }
  return $_SESSION['csrf'];
}
function csrf_check(): void {
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ok = isset($_POST['csrf']) && hash_equals($_SESSION['csrf'] ?? '', (string)$_POST['csrf']);
    if (!$ok) {
      http_response_code(400);
      exit('Bad Request (CSRF)');
    }
  }
}

/* =========================
   DB CONNECTION (PDO)
   ========================= */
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

/* =========================
   HELPERS
   ========================= */
function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function post_str(string $key, string $default=''): string { return isset($_POST[$key]) ? trim((string)$_POST[$key]) : $default; }
function post_int(string $key, int $default=0): int { return isset($_POST[$key]) ? (int)$_POST[$key] : $default; }
function get_str(string $key, string $default=''): string { return isset($_GET[$key]) ? trim((string)$_GET[$key]) : $default; }
function get_int(string $key, int $default=0): int { return isset($_GET[$key]) ? (int)$_GET[$key] : $default; }

/* =========================
   ACTIONS (POST)
   ========================= */
$action = get_str('action');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  csrf_check();
  switch ($action) {
    case 'create_staff': {
      $supplier_id = post_int('supplier_id');
      if ($supplier_id <= 0) { http_response_code(400); exit('Missing supplier_id'); }

      $first_name  = post_str('first_name');
      $last_name   = post_str('last_name');
      $email       = post_str('email');
      $mobile      = post_str('mobile');
      $office_phone= post_str('office_phone');
      $job_title   = post_str('job_title');
      $department  = post_str('department');
      $is_primary  = isset($_POST['is_primary']) ? 1 : 0;

      $pdo = db();
      // Insert staff
      $pdo->beginTransaction();
      try {
        if ($is_primary === 1) {
          // Drop other primaries and update supplier link
          $pdo->prepare("UPDATE supplier_staff SET is_primary=0 WHERE supplier_id=?")->execute([$supplier_id]);
        }
        $stmt = $pdo->prepare("
          INSERT INTO supplier_staff
            (supplier_id, first_name, last_name, office_phone, mobile, email, job_title, department, is_primary, created_at, updated_at)
          VALUES
            (?,           ?,          ?,         ?,            ?,      ?,     ?,         ?,          ?,          NOW(),     NOW())
        ");
        $stmt->execute([$supplier_id, $first_name, $last_name, $office_phone, $mobile, $email, $job_title, $department, $is_primary]);
        $new_staff_id = (int)$pdo->lastInsertId();

        if ($is_primary === 1) {
          $pdo->prepare("UPDATE suppliers SET contact_person_id=? WHERE id=?")->execute([$new_staff_id, $supplier_id]);
        }

        $pdo->commit();
      } catch (Throwable $e) {
        $pdo->rollBack();
        http_response_code(500);
        exit('Create staff failed: ' . $e->getMessage());
      }

      header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?')); // back to list
      exit;
    }

    case 'delete_supplier': {
      $supplier_id = post_int('supplier_id');
      if ($supplier_id <= 0) { http_response_code(400); exit('Missing supplier_id'); }
      $pdo = db();
      try {
        // Soft-delete supplier + their staff (if you use deleted_at)
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE supplier_staff SET deleted_at=NOW() WHERE supplier_id=? AND deleted_at IS NULL")->execute([$supplier_id]);
        $pdo->prepare("UPDATE suppliers SET deleted_at=NOW() WHERE supplier_id=? AND deleted_at IS NULL")->execute([$supplier_id]);
        $pdo->commit();
      } catch (Throwable $e) {
        $pdo->rollBack();
        http_response_code(500);
        exit('Delete failed: ' . $e->getMessage());
      }
      header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
      exit;
    }

    default:
      // Unknown POST action
      http_response_code(400);
      exit('Unknown action');
  }
}

/* =========================
   FETCH LIST
   ========================= */
$search = get_str('q');
$pdo = db();

// We assume suppliers has primary key supplier_id (INT/BIGINT).
// If your PK is `id` instead, change s.supplier_id to s.id in all queries below.
$where = "s.deleted_at IS NULL";
$params = [];
if ($search !== '') {
  $where .= " AND (s.company_name LIKE ? OR s.main_email LIKE ? OR s.supplier_code LIKE ?)";
  $like = '%' . $search . '%';
  $params[] = $like; $params[] = $like; $params[] = $like;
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
) cnt ON cnt.supplier_id = s.supplier_id
WHERE $where
ORDER BY s.company_name ASC
LIMIT 200
";
$rows = $pdo->prepare($sql);
$rows->execute($params);
$rows = $rows->fetchAll();

$CSRF = csrf_get();
$SELF = basename(__FILE__);

?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Suppliers UI</title>
  <link rel="stylesheet" href="<?php echo h($TAILWIND_PATH); ?>">
  <style>
    .container { max-width: 1200px; margin: 0 auto; }
    .btn { display:inline-flex; align-items:center; gap:.4rem; padding:.45rem .7rem; border-radius:.5rem; border:1px solid #e2e8f0; background:#fff; }
    .btn:hover { background:#f8fafc; }
    .btn-primary { background:#0f172a; color:#fff; border-color:#0f172a; }
    .btn-danger { background:#991b1b; color:#fff; border-color:#7f1d1d; }
    .btn-xs { padding:.25rem .5rem; font-size:.825rem; }
    .input { width:100%; border:1px solid #e2e8f0; border-radius:.5rem; padding:.5rem .65rem; }
    .badge { display:inline-block; padding:.15rem .45rem; border-radius:.375rem; font-size:.75rem; background:#e2e8f0; }
    .table { width:100%; border-collapse:collapse; }
    .table th, .table td { padding:.75rem; border-bottom:1px solid #e5e7eb; vertical-align:top; }
    .table th { background:#f8fafc; text-align:left; font-weight:600; }
  </style>
</head>
<body class="bg-slate-50 text-slate-900">
  <header class="bg-white border-b">
    <div class="container px-4 py-4 flex flex-wrap gap-3 items-center justify-between">
      <h1 class="text-xl font-semibold">Suppliers</h1>
      <form method="get" action="<?= h($SELF) ?>" class="flex items-center gap-2">
        <input type="text" class="input" name="q" placeholder="Search by name / email / code" value="<?= h($search) ?>" />
        <button class="btn btn-primary" type="submit">Search</button>
        <?php if ($search !== ''): ?>
          <a class="btn" href="<?= h($SELF) ?>">Clear</a>
        <?php endif; ?>
      </form>
    </div>
  </header>

  <main class="container px-4 py-6">
    <div class="overflow-x-auto bg-white rounded-xl shadow-sm">
      <table class="table">
        <thead>
          <tr>
            <th>Company</th>
            <th>Code</th>
            <th>Primary Contact</th>
            <th>Email</th>
            <th>Phone</th>
            <th>Staff</th>
            <th>Status</th>
            <th style="width:220px;">Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="8" class="p-6 text-center text-slate-500">No suppliers found.</td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td>
              <div class="font-medium"><?= h($r['company_name'] ?? '') ?></div>
              <div class="text-sm text-slate-500"><?= h($r['main_email'] ?? '') ?></div>
            </td>
            <td><span class="badge"><?= h($r['supplier_code'] ?? '') ?></span></td>
            <td>
              <?php if (!empty($r['primary_first_name']) || !empty($r['primary_last_name'])): ?>
                <?= h(trim(($r['primary_first_name'] ?? '') . ' ' . ($r['primary_last_name'] ?? ''))) ?>
              <?php else: ?>
                <span class="text-slate-400">—</span>
              <?php endif; ?>
            </td>
            <td><?= h($r['primary_email'] ?? '') ?></td>
            <td><?= h($r['main_phone'] ?? '') ?></td>
            <td><?= (int)($r['staff_count'] ?? 0) ?></td>
            <td><?= h($r['status'] ?? '') ?></td>
            <td class="space-x-1 whitespace-nowrap">
              <a class="btn btn-xs" href="<?= h($SELF) ?>?action=edit&id=<?= (int)$r['supplier_id'] ?>">Edit</a>
              <button class="btn btn-xs" data-add-staff-id="<?= (int)$r['supplier_id'] ?>">Add staff</button>

              <form class="inline-block"
                    method="post"
                    action="<?= h($SELF) ?>?action=delete_supplier"
                    onsubmit="return confirm('Delete this supplier and their contacts?')">
                <input type="hidden" name="csrf" value="<?= h($CSRF) ?>">
                <input type="hidden" name="supplier_id" value="<?= (int)$r['supplier_id'] ?>">
                <button class="btn btn-danger btn-xs" type="submit">Delete</button>
              </form>
            </td>
          </tr>

          <!-- Inline Add Staff row -->
          <tr class="hidden" id="row-addstaff-<?= (int)$r['supplier_id'] ?>">
            <td colspan="8" class="bg-slate-50">
              <form method="post"
                    action="<?= h($SELF) ?>?action=create_staff"
                    class="grid grid-cols-1 md:grid-cols-4 gap-3 p-4 items-end">
                <input type="hidden" name="csrf" value="<?= h($CSRF) ?>">
                <input type="hidden" name="supplier_id" value="<?= (int)$r['supplier_id'] ?>">

                <input class="input" name="first_name" placeholder="First name" required>
                <input class="input" name="last_name" placeholder="Last name" required>
                <input class="input" name="job_title" placeholder="Job title">
                <input class="input" name="department" placeholder="Department">

                <input class="input" type="email" name="email" placeholder="Email">
                <input class="input" name="mobile" placeholder="Mobile">
                <input class="input" name="office_phone" placeholder="Office phone">

                <label class="inline-flex items-center gap-2">
                  <input type="checkbox" name="is_primary" value="1"> Set as primary
                </label>

                <div class="md:col-span-4 flex justify-end gap-2">
                  <button type="button" class="btn btn-xs" data-cancel-add-staff="<?= (int)$r['supplier_id'] ?>">Cancel</button>
                  <button class="btn btn-primary btn-xs" type="submit">Save Contact</button>
                </div>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </main>

  <script>
  // Tiny event delegation helper
  function on(sel, evt, fn) {
    document.addEventListener(evt, function(e){
      var t = e.target.closest(sel);
      if (t) fn(e, t);
    });
  }
  // Toggle inline "Add Staff" rows
  on('[data-add-staff-id]', 'click', function(e, btn){
    var id = btn.getAttribute('data-add-staff-id');
    var row = document.getElementById('row-addstaff-' + id);
    if (row) row.classList.toggle('hidden');
  });
  on('[data-cancel-add-staff]', 'click', function(e, btn){
    var id = btn.getAttribute('data-cancel-add-staff');
    var row = document.getElementById('row-addstaff-' + id);
    if (row) row.classList.add('hidden');
  });
  </script>
</body>
</html>
