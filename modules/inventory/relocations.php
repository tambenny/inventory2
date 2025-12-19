<?php
// modules/inventory/relocations.php
// Inventory Relocations (Move stock from A -> B)
//
// Requires:
// - inventory_transactions.move_group_id (VARCHAR(36) NULL)
// - inventory_transaction_types has MOVE_OUT (direction OUT) and MOVE_IN (direction IN)
//
// Works both ways:
// 1) Included via index.php (full UI page)
// 2) Accessed directly for AJAX JSON:
//    /inventory/modules/inventory/relocations.php?action=onhand&item_id=7&warehouse_id=...

// ------------------------ Bootstrap / Safe defaults ---------------------------

// Start session if needed (for CSRF + flash)
if (session_status() !== PHP_SESSION_ACTIVE) {
    @session_start();
}

// Ensure config/DB if accessed directly (AJAX)
if (!isset($pdo) || !($pdo instanceof PDO)) {
    require_once __DIR__ . '/../../config/config.php';
}

// Provide g() if not available (standalone)
if (!function_exists('g')) {
    function g($key, $default = null) {
        return isset($_GET[$key]) ? $_GET[$key] : $default;
    }
}

// Provide p() if not available (standalone)
if (!function_exists('p')) {
    function p($key, $default = null) {
        return isset($_POST[$key]) ? $_POST[$key] : $default;
    }
}

// Provide redirect() if not available (standalone)
if (!function_exists('redirect')) {
    function redirect($url) {
        header('Location: ' . $url);
        exit;
    }
}

// $SELF fallback (standalone)
if (!isset($SELF) || !$SELF) {
    $SELF = 'index.php';
}

if (!function_exists('safe_redirect')) {
    function safe_redirect($url) {
        if (!headers_sent()) {
            redirect($url);
            exit;
        }
        // If headers already sent, fall through.
    }
}

// Basic CSRF token setup
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$CSRF = $_SESSION['csrf_token'];

function csrf_ok($token) {
    return isset($_SESSION['csrf_token'])
        && is_string($token)
        && hash_equals($_SESSION['csrf_token'], $token);
}

function uuid36() {
    $data = random_bytes(16);
    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
    $hex = bin2hex($data);
    return sprintf('%s-%s-%s-%s-%s',
        substr($hex, 0, 8),
        substr($hex, 8, 4),
        substr($hex, 12, 4),
        substr($hex, 16, 4),
        substr($hex, 20, 12)
    );
}

/**
 * Compute on-hand quantity.
 * Filters apply only when provided (warehouse/location >0, batch non-empty, expiry non-empty).
 */
function compute_onhand(PDO $pdo, array $filters) {
    $where = ["it.item_id = :item_id"];
    $params = [':item_id' => (int)$filters['item_id']];

    if (!empty($filters['warehouse_id']) && (int)$filters['warehouse_id'] > 0) {
        $where[] = "it.warehouse_id = :warehouse_id";
        $params[':warehouse_id'] = (int)$filters['warehouse_id'];
    }
    if (!empty($filters['location_id']) && (int)$filters['location_id'] > 0) {
        $where[] = "it.location_id = :location_id";
        $params[':location_id'] = (int)$filters['location_id'];
    }
    if (isset($filters['batch_number']) && trim((string)$filters['batch_number']) !== '') {
        $where[] = "it.batch_number = :batch_number";
        $params[':batch_number'] = trim((string)$filters['batch_number']);
    }
    if (isset($filters['expiry_date']) && trim((string)$filters['expiry_date']) !== '') {
        $where[] = "it.expiry_date = :expiry_date";
        $params[':expiry_date'] = trim((string)$filters['expiry_date']);
    }

    $sql = "
        SELECT COALESCE(SUM(
            CASE
                WHEN tt.direction = 'IN'     THEN it.quantity
                WHEN tt.direction = 'OUT'    THEN -it.quantity
                WHEN tt.direction = 'ADJUST' THEN it.quantity
                ELSE it.quantity
            END
        ), 0) AS on_hand
        FROM inventory_transactions it
        LEFT JOIN inventory_transaction_types tt
          ON tt.code = it.transaction_type
        WHERE " . implode(" AND ", $where) . "
    ";

    $st = $pdo->prepare($sql);
    $st->execute($params);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ? (float)$row['on_hand'] : 0.0;
}

/**
 * Optional: ensure a location belongs to a warehouse (avoids mismatched selections).
 * Returns true if location_id is 0 (not selected).
 */
function location_belongs_to_wh(PDO $pdo, int $locationId, int $warehouseId): bool {
    if ($locationId <= 0 || $warehouseId <= 0) return true;
    try {
        $st = $pdo->prepare("SELECT COUNT(*) AS c FROM locations WHERE id = :id AND warehouse_id = :wh");
        $st->execute([':id' => $locationId, ':wh' => $warehouseId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return ((int)($row['c'] ?? 0)) > 0;
    } catch (Exception $e) {
        return true; // fail open
    }
}

// ------------------------ Routing state --------------------------------------

$MOVE_BASE = $SELF . '?section=inventory&sub=relocations';
$action    = g('action', 'list');

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// ------------------------ JSON helper (critical) -----------------------------

function json_response(array $payload, int $status = 200) {
    while (ob_get_level() > 0) { @ob_end_clean(); }

    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// If this is the onhand endpoint, force JSON-only behavior even if warnings occur.
if ($action === 'onhand') {

    set_error_handler(function($severity, $message, $file, $line) {
        json_response([
            'ok' => false,
            'qty_on_hand' => 0,
            'message' => "PHP warning: {$message} @ {$file}:{$line}"
        ], 500);
    });

    register_shutdown_function(function() {
        $err = error_get_last();
        if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            json_response([
                'ok' => false,
                'qty_on_hand' => 0,
                'message' => "Fatal error: {$err['message']} @ {$err['file']}:{$err['line']}"
            ], 500);
        }
    });

    $itemId = (int) g('item_id', 0);
    if ($itemId <= 0) {
        json_response(['ok' => false, 'qty_on_hand' => 0, 'message' => 'No item selected.'], 400);
    }

    $filters = [
        'item_id'      => $itemId,
        'warehouse_id' => (int) g('warehouse_id', 0),
        'location_id'  => (int) g('location_id', 0),
        'batch_number' => trim((string) g('batch_number', '')),
        'expiry_date'  => trim((string) g('expiry_date', '')),
    ];

    try {
        $onHand = compute_onhand($pdo, $filters);
        json_response(['ok' => true, 'qty_on_hand' => $onHand], 200);
    } catch (Exception $e) {
        json_response(['ok' => false, 'qty_on_hand' => 0, 'message' => $e->getMessage()], 500);
    }
}


// ------------------------ AJAX: lots/expiry breakdown ------------------------
// Returns lot/expiry rows for an item (optionally filtered by warehouse/location).
// Used by UI so user can select *which* expiry/batch/location to move.
if ($action === 'lots') {

    set_error_handler(function($severity, $message, $file, $line) {
        json_response([
            'ok' => false,
            'rows' => [],
            'message' => "PHP warning: {$message} @ {$file}:{$line}"
        ], 500);
    });

    register_shutdown_function(function() {
        $err = error_get_last();
        if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            json_response([
                'ok' => false,
                'rows' => [],
                'message' => "Fatal error: {$err['message']} @ {$err['file']}:{$err['line']}"
            ], 500);
        }
    });

    $itemId = (int) g('item_id', 0);
    if ($itemId <= 0) {
        json_response(['ok' => false, 'rows' => [], 'message' => 'No item selected.'], 400);
    }

    $whId  = (int) g('warehouse_id', 0);
    $locId = (int) g('location_id', 0);

    $where = ["it.item_id = :item_id"];
    $params = [':item_id' => $itemId];

    if ($whId > 0) {
        $where[] = "it.warehouse_id = :warehouse_id";
        $params[':warehouse_id'] = $whId;
    }
    if ($locId > 0) {
        $where[] = "it.location_id = :location_id";
        $params[':location_id'] = $locId;
    }

    // NOTE:
    // - If expiry exists -> show expiry (FEFO meaning)
    // - If no expiry -> show first_txn_date (FIFO meaning) as "Received YYYY-MM-DD" in UI
    $sql = "
        SELECT
            it.warehouse_id,
            w.name AS warehouse_name,
            it.location_id,
            l.name AS location_name,
            it.batch_number,
            it.expiry_date,

            COALESCE(SUM(
                CASE
                    WHEN tt.direction = 'IN'     THEN it.quantity
                    WHEN tt.direction = 'OUT'    THEN -it.quantity
                    WHEN tt.direction = 'ADJUST' THEN it.quantity
                    ELSE it.quantity
                END
            ), 0) AS on_hand,

            MIN(DATE(it.transaction_date)) AS first_txn_date,

            CASE
                WHEN it.expiry_date IS NULL OR it.expiry_date='0000-00-00' THEN 0
                ELSE 1
            END AS has_expiry,

            CASE
                WHEN it.expiry_date IS NULL OR it.expiry_date='0000-00-00'
                    THEN MIN(DATE(it.transaction_date))
                ELSE NULLIF(it.expiry_date,'0000-00-00')
            END AS display_date

        FROM inventory_transactions it
        LEFT JOIN inventory_transaction_types tt
          ON tt.code = it.transaction_type
        LEFT JOIN warehouses w
          ON w.id = it.warehouse_id
        LEFT JOIN locations l
          ON l.id = it.location_id
        WHERE " . implode(" AND ", $where) . "
        GROUP BY it.warehouse_id, w.name, it.location_id, l.name, it.batch_number, it.expiry_date
        HAVING on_hand > 0.0000001
        ORDER BY has_expiry DESC, display_date ASC, first_txn_date ASC
    ";

    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);

        $today = date('Y-m-d');
        $rows = [];
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {

            $expRaw = $r['expiry_date'] ?? null;
            $hasExp = (int)($r['has_expiry'] ?? 0);

            // Only mark expired if it actually has an expiry date
            $expired = false;
            if ($hasExp === 1 && $expRaw && $expRaw !== '0000-00-00') {
                $expired = ($expRaw < $today);
            }

            $rows[] = [
                'warehouse_id'   => (int)($r['warehouse_id'] ?? 0),
                'warehouse_name' => (string)($r['warehouse_name'] ?? ''),
                'location_id'    => (int)($r['location_id'] ?? 0),
                'location_name'  => (string)($r['location_name'] ?? ''),
                'batch_number'   => (string)($r['batch_number'] ?? ''),

                // Keep for filtering/selection
                'expiry_date'    => (string)($expRaw ?? ''),
                'first_txn_date' => (string)($r['first_txn_date'] ?? ''),

                // New fields for UI
                'has_expiry'     => $hasExp,
                'display_date'   => (string)($r['display_date'] ?? ''),

                'on_hand'        => (float)($r['on_hand'] ?? 0),
                'is_expired'     => $expired ? 1 : 0,
            ];
        }

        json_response(['ok' => true, 'rows' => $rows], 200);
    } catch (Exception $e) {
        json_response(['ok' => false, 'rows' => [], 'message' => $e->getMessage()], 500);
    }
}


// ------------------------ POST: Save relocation ------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postAction = p('post_action', '');

    if ($postAction === 'save_move') {
        $csrf = p('csrf', '');
        if (!csrf_ok($csrf)) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invalid CSRF token.'];
            safe_redirect($MOVE_BASE);
        }

        $itemId   = (int)p('item_id', 0);

        $srcWh    = (int)p('src_warehouse_id', 0);
        $srcLoc   = (int)p('src_location_id', 0);
        $srcBatch = trim((string)p('src_batch_number', ''));
        $srcExp   = trim((string)p('src_expiry_date', ''));

        $dstWh    = (int)p('dst_warehouse_id', 0);
        $dstLoc   = (int)p('dst_location_id', 0);

        $carryLot = isset($_POST['carry_lot']) ? 1 : 0;
        $dstBatch = trim((string)p('dst_batch_number', ''));
        $dstExp   = trim((string)p('dst_expiry_date', ''));

        $qty      = abs((float)p('quantity', 0));
        $remarks  = trim((string)p('remarks', ''));
        $moveDate = trim((string)p('transaction_date', ''));

        // Normalize datetime-local
        if ($moveDate === '') {
            $moveDate = date('Y-m-d H:i:s');
        } else {
            $dt = str_replace('T', ' ', $moveDate);
            $ts = strtotime($dt);
            $moveDate = ($ts === false) ? date('Y-m-d H:i:s') : date('Y-m-d H:i:s', $ts);
        }

        // Normalize expiry
        if ($srcExp === '') $srcExp = null;
        if ($dstExp === '') $dstExp = null;

        // Carry-over batch/expiry default
        if ($carryLot === 1) {
            $dstBatch = $srcBatch;
            $dstExp   = $srcExp;
        }

        $errors = [];
        if ($itemId <= 0) $errors[] = 'Item is required.';
        if ($srcWh <= 0)  $errors[] = 'Source warehouse is required.';
        if ($dstWh <= 0)  $errors[] = 'Destination warehouse is required.';
        if ($qty <= 0)    $errors[] = 'Quantity must be greater than zero.';
        if ($srcWh === $dstWh && (int)$srcLoc === (int)$dstLoc) {
            $errors[] = 'Source and destination cannot be the same warehouse/location.';
        }

        // Safety: location must belong to warehouse
        if (!$errors) {
            if (!location_belongs_to_wh($pdo, $srcLoc, $srcWh)) $errors[] = 'Source location does not belong to selected source warehouse.';
            if (!location_belongs_to_wh($pdo, $dstLoc, $dstWh)) $errors[] = 'Destination location does not belong to selected destination warehouse.';
        }

        // Validate on-hand at source (filtered)
        if (!$errors) {
            try {
                $onHand = compute_onhand($pdo, [
                    'item_id'      => $itemId,
                    'warehouse_id' => $srcWh,
                    'location_id'  => $srcLoc,
                    'batch_number' => $srcBatch,
                    'expiry_date'  => $srcExp,
                ]);
                if (($onHand - $qty) < -0.0001) {
                    $errors[] = 'Cannot move more than on-hand at source. On hand: ' . number_format($onHand, 3);
                }
            } catch (Exception $e) {
                $errors[] = 'Failed to compute on-hand: ' . $e->getMessage();
            }
        }

        if ($errors) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => implode(' ', $errors)];
            safe_redirect($MOVE_BASE . '&action=create');
        }

        $createdById = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
        $groupId = uuid36();

        try {
            $pdo->beginTransaction();

            $sqlIns = "
                INSERT INTO inventory_transactions (
                    item_id, warehouse_id, location_id,
                    transaction_date, quantity, uom_id, unit_cost,
                    transaction_type, source_document_type, source_document_id,
                    batch_number, expiry_date, created_by, remarks,
                    move_group_id
                ) VALUES (
                    :item_id, :warehouse_id, :location_id,
                    :transaction_date, :quantity, :uom_id, :unit_cost,
                    :transaction_type, :source_document_type, :source_document_id,
                    :batch_number, :expiry_date, :created_by, :remarks,
                    :move_group_id
                )
            ";

            // MOVE_OUT
            $st = $pdo->prepare($sqlIns);
            $st->execute([
                ':item_id'              => $itemId,
                ':warehouse_id'         => $srcWh,
                ':location_id'          => ($srcLoc > 0) ? $srcLoc : null,
                ':transaction_date'     => $moveDate,
                ':quantity'             => $qty,
                ':uom_id'               => 0,
                ':unit_cost'            => null,
                ':transaction_type'     => 'MOVE_OUT',
                ':source_document_type' => 'MOVE',
                ':source_document_id'   => null,
                ':batch_number'         => ($srcBatch !== '') ? $srcBatch : null,
                ':expiry_date'          => $srcExp,
                ':created_by'           => $createdById,
                ':remarks'              => ($remarks !== '' ? $remarks . ' ' : '') . '[Relocation OUT]',
                ':move_group_id'        => $groupId,
            ]);

            // MOVE_IN
            $st = $pdo->prepare($sqlIns);
            $st->execute([
                ':item_id'              => $itemId,
                ':warehouse_id'         => $dstWh,
                ':location_id'          => ($dstLoc > 0) ? $dstLoc : null,
                ':transaction_date'     => $moveDate,
                ':quantity'             => $qty,
                ':uom_id'               => 0,
                ':unit_cost'            => null,
                ':transaction_type'     => 'MOVE_IN',
                ':source_document_type' => 'MOVE',
                ':source_document_id'   => null,
                ':batch_number'         => ($dstBatch !== '') ? $dstBatch : null,
                ':expiry_date'          => $dstExp,
                ':created_by'           => $createdById,
                ':remarks'              => ($remarks !== '' ? $remarks . ' ' : '') . '[Relocation IN]',
                ':move_group_id'        => $groupId,
            ]);

            $pdo->commit();

            $_SESSION['flash'] = ['type' => 'ok', 'msg' => 'Relocation saved. Group: ' . $groupId];
            safe_redirect($MOVE_BASE);
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Database error: ' . $e->getMessage()];
            safe_redirect($MOVE_BASE . '&action=create');
        }
    }
}

// ------------------------ Dropdown data --------------------------------------

$items = [];
$itemMap = [];

$warehouses = [];
$whMap = [];

$locations = [];
$locMap = [];
$locByWh = [];

try {
    $st = $pdo->query("SELECT id, sku, name, uom FROM items ORDER BY sku, name");
    $items = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($items as $it) $itemMap[(int)$it['id']] = $it;
} catch (Exception $e) {
    $items = []; $itemMap = [];
}

try {
    $st = $pdo->query("SELECT id, name FROM warehouses ORDER BY name");
    $warehouses = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($warehouses as $wh) $whMap[(int)$wh['id']] = $wh;
} catch (Exception $e) {
    $warehouses = []; $whMap = [];
}

try {
    $st = $pdo->query("SELECT id, warehouse_id, name FROM locations ORDER BY warehouse_id, name");
    $locations = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($locations as $loc) {
        $id = (int)$loc['id'];
        $wid = (int)$loc['warehouse_id'];
        $locMap[$id] = $loc;
        if (!isset($locByWh[$wid])) $locByWh[$wid] = [];
        $locByWh[$wid][] = ['id' => $id, 'name' => (string)$loc['name']];
    }
} catch (Exception $e) {
    $locations = []; $locMap = []; $locByWh = [];
}

// ------------------------ List moves -----------------------------------------

$moves = [];
if ($action === 'list') {
    $sqlMoves = "
        SELECT
            it.move_group_id,
            MAX(it.transaction_date) AS moved_at,
            it.item_id,

            MAX(CASE WHEN it.transaction_type='MOVE_OUT' THEN it.warehouse_id END) AS src_wh,
            MAX(CASE WHEN it.transaction_type='MOVE_OUT' THEN it.location_id END)  AS src_loc,
            MAX(CASE WHEN it.transaction_type='MOVE_OUT' THEN it.batch_number END) AS src_batch,
            MAX(CASE WHEN it.transaction_type='MOVE_OUT' THEN it.expiry_date END)  AS src_exp,

            MAX(CASE WHEN it.transaction_type='MOVE_IN' THEN it.warehouse_id END) AS dst_wh,
            MAX(CASE WHEN it.transaction_type='MOVE_IN' THEN it.location_id END)  AS dst_loc,
            MAX(CASE WHEN it.transaction_type='MOVE_IN' THEN it.batch_number END) AS dst_batch,
            MAX(CASE WHEN it.transaction_type='MOVE_IN' THEN it.expiry_date END)  AS dst_exp,

            MAX(CASE WHEN it.transaction_type='MOVE_OUT' THEN it.quantity END) AS qty
        FROM inventory_transactions it
        WHERE it.transaction_type IN ('MOVE_OUT','MOVE_IN')
          AND it.move_group_id IS NOT NULL
        GROUP BY it.move_group_id, it.item_id
        ORDER BY moved_at DESC
        LIMIT 200
    ";
    try {
        $st = $pdo->query($sqlMoves);
        $moves = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $moves = [];
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'List error: ' . $e->getMessage()];
    }
}

// ------------------------ Defaults -------------------------------------------

$todayLocal = date('Y-m-d\TH:i');
$defaults = ['transaction_date' => $todayLocal];

?>
<style>
.card{background:#ffffff;border-radius:0.75rem;border:1px solid #e5e7eb;box-shadow:0 10px 15px -3px rgba(15,23,42,0.05);}
.btn{display:inline-flex;align-items:center;gap:0.35rem;border-radius:0.75rem;border:1px solid #cbd5e1;padding:0.4rem 0.8rem;font-size:0.85rem;font-weight:500;background:#f8fafc;cursor:pointer;text-decoration:none;}
.btn:hover{background:#e5e7eb;}
.btn-primary{background:#0f172a;color:#f9fafb;border-color:#0f172a;}
.btn-primary:hover{background:#111827;}
.btn-ghost{background:transparent;border-color:transparent;}
.btn-ghost:hover{background:#e2e8f0;}
.btn-sm{padding:0.3rem 0.6rem;font-size:0.8rem;border-radius:0.6rem;}
.input{width:100%;border-radius:0.75rem;border:1px solid #cbd5e1;padding:0.4rem 0.7rem;font-size:0.9rem;}
.input:focus{outline:none;border-color:#0f172a;box-shadow:0 0 0 1px rgba(15,23,42,0.2);}
.input-sm{padding:0.3rem 0.55rem;font-size:0.8rem;border-radius:0.6rem;}
.select{border-radius:0.6rem;border:1px solid #cbd5e1;padding:0.3rem 0.55rem;font-size:0.8rem;width:100%;}
.select:disabled{background:#f1f5f9;color:#64748b;}
.table{width:100%;border-collapse:collapse;font-size:0.85rem;}
.table thead{background:#f8fafc;}
.table th,.table td{padding:0.45rem 0.6rem;border-bottom:1px solid #e5e7eb;white-space:nowrap;}
.table th{font-size:0.7rem;font-weight:600;text-transform:uppercase;letter-spacing:0.05em;color:#6b7280;}
.required::after{content:" *";color:#b91c1c;}
.badge{display:inline-flex;align-items:center;border-radius:999px;padding:0 0.5rem;font-size:0.7rem;font-weight:700;line-height:1.7;background:#eef2ff;color:#3730a3;}
</style>

<section class="max-w-7xl mx-auto px-4 md:px-6 py-6 relative">

  <?php if ($flash): ?>
    <div class="mb-4 card p-4 <?= $flash['type'] === 'ok' ? 'border-l-4 border-green-500' : 'border-l-4 border-rose-500' ?>">
      <div class="flex items-center gap-2">
        <i data-lucide="<?= $flash['type'] === 'ok' ? 'check-circle' : 'alert-triangle' ?>"></i>
        <div class="font-semibold">
          <?= htmlspecialchars($flash['type'] === 'ok' ? 'Success' : 'Error', ENT_QUOTES, 'UTF-8') ?>
        </div>
      </div>
      <div class="mt-1 text-sm opacity-80">
        <?= htmlspecialchars($flash['msg'], ENT_QUOTES, 'UTF-8') ?>
      </div>
    </div>
  <?php endif; ?>

  <?php if ($flash && $flash['type'] === 'error'): ?>
    <script>
      alert(<?= json_encode($flash['msg'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>);
    </script>
  <?php endif; ?>

  <?php if ($action !== 'create'): ?>
    <div class="card p-4 lg:p-5 w-full">
      <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between mb-4">
        <div>
          <div class="inline-flex items-center gap-2 text-xs font-semibold tracking-wide text-slate-500 uppercase">
            <span class="inline-flex w-8 h-8 rounded-full items-center justify-center bg-slate-900 text-white">
              <i data-lucide="arrow-left-right"></i>
            </span>
            <span>Inventory Relocations</span>
          </div>
          <p class="mt-1 text-xs text-slate-500 max-w-xl">
            Relocation creates two inventory transactions (MOVE_OUT + MOVE_IN) linked by a move group id.
          </p>
        </div>
        <div class="flex flex-col items-stretch gap-2 sm:flex-row sm:items-center">
          <a href="<?= $MOVE_BASE ?>&action=create" class="btn btn-primary btn-sm">
            <i data-lucide="plus"></i>
            <span>New Relocation</span>
          </a>
          <a href="<?= $SELF ?>?section=inventory&sub=movements" class="btn btn-sm">
            <i data-lucide="shuffle"></i>
            <span>View Movements Ledger</span>
          </a>
        </div>
      </div>

      <div class="overflow-x-auto">
        <table class="table">
          <thead>
            <tr>
              <th>Date</th>
              <th>Item</th>
              <th>From</th>
              <th>To</th>
              <th class="text-right">Qty</th>
              <th>Batch / Exp</th>
              <th>Group</th>
            </tr>
          </thead>
          <tbody>
          <?php if (!$moves): ?>
            <tr>
              <td colspan="7" class="text-center text-xs text-slate-500 py-4">
                No relocations yet. Click “New Relocation” to create the first move.
              </td>
            </tr>
          <?php else: ?>
            <?php foreach ($moves as $m): ?>
              <?php
                $itemLabel = '#' . (int)$m['item_id'];
                if (isset($itemMap[(int)$m['item_id']])) {
                    $it = $itemMap[(int)$m['item_id']];
                    $itemLabel = $it['sku'] . ' - ' . $it['name'];
                }

                $srcWhName = '—';
                $dstWhName = '—';
                $srcLocName = '—';
                $dstLocName = '—';

                $srcWhId = (int)($m['src_wh'] ?? 0);
                $dstWhId = (int)($m['dst_wh'] ?? 0);
                $srcLocId = (int)($m['src_loc'] ?? 0);
                $dstLocId = (int)($m['dst_loc'] ?? 0);

                if ($srcWhId && isset($whMap[$srcWhId])) $srcWhName = $whMap[$srcWhId]['name'];
                if ($dstWhId && isset($whMap[$dstWhId])) $dstWhName = $whMap[$dstWhId]['name'];
                if ($srcLocId && isset($locMap[$srcLocId])) $srcLocName = $locMap[$srcLocId]['name'];
                if ($dstLocId && isset($locMap[$dstLocId])) $dstLocName = $locMap[$dstLocId]['name'];

                $qty = (float)($m['qty'] ?? 0);
                $grp = (string)($m['move_group_id'] ?? '');
                $batch = (string)($m['src_batch'] ?? '');
                $exp   = (string)($m['src_exp'] ?? '');
              ?>
              <tr>
                <td><?= htmlspecialchars($m['moved_at'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
                <td><?= htmlspecialchars($itemLabel, ENT_QUOTES, 'UTF-8') ?></td>
                <td>
                  <?= htmlspecialchars($srcWhName, ENT_QUOTES, 'UTF-8') ?>
                  <span class="text-slate-400">/</span>
                  <?= htmlspecialchars($srcLocName, ENT_QUOTES, 'UTF-8') ?>
                </td>
                <td>
                  <?= htmlspecialchars($dstWhName, ENT_QUOTES, 'UTF-8') ?>
                  <span class="text-slate-400">/</span>
                  <?= htmlspecialchars($dstLocName, ENT_QUOTES, 'UTF-8') ?>
                </td>
                <td class="text-right"><?= number_format($qty, 3) ?></td>
                <td>
                  <span class="text-slate-700"><?= htmlspecialchars($batch, ENT_QUOTES, 'UTF-8') ?></span>
                  <?php if ($exp): ?>
                    <span class="text-slate-400">/</span>
                    <span class="text-slate-700"><?= htmlspecialchars($exp, ENT_QUOTES, 'UTF-8') ?></span>
                  <?php endif; ?>
                </td>
                <td>
                  <span class="badge" title="<?= htmlspecialchars($grp, ENT_QUOTES, 'UTF-8') ?>">
                    <?= htmlspecialchars(substr($grp, 0, 8), ENT_QUOTES, 'UTF-8') ?>
                  </span>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
  <?php endif; ?>

  <?php if ($action === 'create'): ?>
    <div class="card w-full p-4 lg:p-6 relative">
      <button type="button"
              class="btn btn-ghost btn-sm absolute top-3 right-3"
              onclick="window.location.href='<?= $MOVE_BASE ?>'">
        <i data-lucide="x"></i>
      </button>

      <div class="flex items-center justify-between gap-3 mb-3">
        <div>
          <h2 class="text-lg font-semibold">New Relocation</h2>
          <p class="text-xs text-slate-500">
            System will create two transactions: <strong>MOVE_OUT</strong> (source) and <strong>MOVE_IN</strong> (destination).
          </p>
        </div>
      </div>

      <form method="post" action="<?= $MOVE_BASE ?>" class="grid grid-cols-1 lg:grid-cols-3 gap-4">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="post_action" value="save_move">

        <div class="lg:col-span-2 space-y-3">
          <div class="grid grid-cols-1 md:grid-cols-3 gap-2">
            <div class="md:col-span-2">
              <label class="block text-xs font-semibold text-slate-500 mb-1 required">Item</label>
              <select name="item_id" id="item_id" class="select" required>
                <option value="0">Select item...</option>
                <?php foreach ($items as $it): ?>
                  <option value="<?= (int)$it['id'] ?>">
                    <?= htmlspecialchars($it['sku'] . ' - ' . $it['name'], ENT_QUOTES, 'UTF-8') ?>
                  </option>
                <?php endforeach; ?>
              </select>
              <p class="mt-1 text-[11px] text-slate-400">Tip: keep Batch/Expiry filled for food audit traceability.</p>
            </div>
            <div>
              <label class="block text-xs font-semibold text-slate-500 mb-1">Move date/time</label>
              <input type="datetime-local" name="transaction_date" class="input input-sm"
                     value="<?= htmlspecialchars($defaults['transaction_date'], ENT_QUOTES, 'UTF-8') ?>">
            </div>
          </div>

          <div class="grid grid-cols-1 md:grid-cols-3 gap-2">
            <div>
              <label class="block text-xs font-semibold text-slate-500 mb-1 required">Quantity</label>
              <input type="number" step="0.001" min="0" name="quantity" id="quantity"
                     class="input input-sm" value="0">
            </div>
            <div class="md:col-span-2 flex items-end">
              <p class="text-[11px] text-slate-500">
                On-hand at source (filtered by source warehouse/location/batch/expiry):
                <span id="onhand-value" class="font-semibold">—</span>
                <span id="onhand-loading" class="ms-2 text-[10px] text-slate-400 hidden">Loading...</span>
                <span id="onhand-debug" class="ms-2 text-[10px] text-rose-600"></span>
              </p>
            </div>
          </div>

          <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 mt-2">
            <!-- SOURCE -->
            <div class="border border-slate-200 rounded-xl p-3">
              <div class="flex items-center gap-2 mb-2">
                <i data-lucide="corner-left-up"></i>
                <div class="text-sm font-semibold">Source (From)</div>
              </div>

              <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
                <div>
                  <label class="block text-xs font-semibold text-slate-500 mb-1 required">Warehouse</label>
                  <select name="src_warehouse_id" id="src_warehouse_id" class="select" required>
                    <option value="0">Select warehouse...</option>
                    <?php foreach ($warehouses as $wh): ?>
                      <option value="<?= (int)$wh['id'] ?>">
                        <?= htmlspecialchars($wh['name'], ENT_QUOTES, 'UTF-8') ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-500 mb-1">Location</label>
                  <select name="src_location_id" id="src_location_id" class="select" disabled>
                    <option value="0">Select warehouse first...</option>
                  </select>
                  <p class="mt-1 text-[11px] text-slate-400" id="src_loc_hint"></p>
                </div>
              </div>

              <div class="grid grid-cols-1 md:grid-cols-2 gap-2 mt-2">
                <div>
                  <label class="block text-xs font-semibold text-slate-500 mb-1">Batch #</label>
                  <input type="text" name="src_batch_number" id="src_batch_number" class="input input-sm" value="">
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-500 mb-1">Expiry date</label>
                  <input type="date" name="src_expiry_date" id="src_expiry_date" class="input input-sm" value="">
                </div>
              </div>
            </div>

            <div class="mt-3 border border-slate-200 rounded-xl p-3 bg-slate-50">
              <div class="flex items-center justify-between gap-2 mb-2">
                <div class="flex items-center gap-2">
                  <i data-lucide="calendar-search"></i>
                  <div class="text-xs font-semibold text-slate-700">Available lots (FEFO / FIFO) (click a row to select)</div>
                </div>
                <div class="flex items-center gap-2">
                  <button type="button" class="btn btn-sm" id="btn_autopick" title="Auto-select earliest Expiry (FEFO). If no expiry dates exist, selects oldest received lot (FIFO).">
                    <i data-lucide="wand-2"></i>
                    <span>Auto-pick</span>
                  </button>
                  <div class="text-[11px] text-slate-500" id="lots_hint"></div>
                </div>
              </div>

              <div class="overflow-x-auto">
                <table class="table" style="font-size:12px;">
                  <thead>
                    <tr>
                      <th>Expiry / Received</th>
                      <th>Batch</th>
                      <th>Wh / Loc</th>
                      <th class="text-right">On hand</th>
                      <th>Status</th>
                    </tr>
                  </thead>
                  <tbody id="lots_tbody">
                    <tr>
                      <td colspan="5" class="text-center text-xs text-slate-500 py-3">Select an item to load lots.</td>
                    </tr>
                  </tbody>
                </table>
              </div>

              <p class="mt-2 text-[11px] text-slate-500">
                Tip: If you need to move an expired lot to a quarantine area, click that expiry row first, then pick the destination.
              </p>
            </div>

            <!-- DESTINATION -->
            <div class="border border-slate-200 rounded-xl p-3">
              <div class="flex items-center gap-2 mb-2">
                <i data-lucide="corner-right-down"></i>
                <div class="text-sm font-semibold">Destination (To)</div>
              </div>

              <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
                <div>
                  <label class="block text-xs font-semibold text-slate-500 mb-1 required">Warehouse</label>
                  <select name="dst_warehouse_id" id="dst_warehouse_id" class="select" required>
                    <option value="0">Select warehouse...</option>
                    <?php foreach ($warehouses as $wh): ?>
                      <option value="<?= (int)$wh['id'] ?>">
                        <?= htmlspecialchars($wh['name'], ENT_QUOTES, 'UTF-8') ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-500 mb-1">Location</label>
                  <select name="dst_location_id" id="dst_location_id" class="select" disabled>
                    <option value="0">Select warehouse first...</option>
                  </select>
                  <p class="mt-1 text-[11px] text-slate-400" id="dst_loc_hint"></p>
                </div>
              </div>

              <div class="mt-2">
                <label class="inline-flex items-center gap-2 text-xs text-slate-600">
                  <input type="checkbox" name="carry_lot" id="carry_lot" value="1" checked>
                  Carry over Batch/Expiry to destination (recommended)
                </label>
              </div>

              <div class="grid grid-cols-1 md:grid-cols-2 gap-2 mt-2">
                <div>
                  <label class="block text-xs font-semibold text-slate-500 mb-1">Dest Batch #</label>
                  <input type="text" name="dst_batch_number" id="dst_batch_number" class="input input-sm" value="" disabled>
                </div>
                <div>
                  <label class="block text-xs font-semibold text-slate-500 mb-1">Dest Expiry</label>
                  <input type="date" name="dst_expiry_date" id="dst_expiry_date" class="input input-sm" value="" disabled>
                </div>
              </div>
            </div>
          </div>

          <div>
            <label class="block text-xs font-semibold text-slate-500 mb-1">Remarks</label>
            <textarea name="remarks" class="input input-sm" rows="3" style="resize:vertical;min-height:60px;"></textarea>
          </div>
        </div>

        <div class="space-y-3">
          <div class="card p-4">
            <div class="flex items-center gap-2 mb-2">
              <i data-lucide="shield-check"></i>
              <div class="font-semibold text-sm">Validation</div>
            </div>
            <ul class="text-xs text-slate-600 list-disc ms-4 space-y-1">
              <li>Move qty must be <= on-hand at source (filtered).</li>
              <li>Relocation is saved as MOVE_OUT + MOVE_IN (atomic).</li>
              <li>Use Batch/Expiry for audit traceability.</li>
            </ul>
          </div>

          <div class="pt-2 border-t border-slate-200">
            <div class="flex justify-end gap-2">
              <button type="button" class="btn btn-ghost btn-sm"
                      onclick="window.location.href='<?= $MOVE_BASE ?>'">
                Cancel
              </button>
              <button type="submit" class="btn btn-primary btn-sm" id="btn_save">
                <i data-lucide="save"></i>
                Save Relocation
              </button>
            </div>
          </div>
        </div>

      </form>
    </div>

    <script>
    (function(){
      const itemSel = document.getElementById('item_id');

      const srcWh   = document.getElementById('src_warehouse_id');
      const srcLoc  = document.getElementById('src_location_id');
      const srcBatch= document.getElementById('src_batch_number');
      const srcExp  = document.getElementById('src_expiry_date');

      const dstWh   = document.getElementById('dst_warehouse_id');
      const dstLoc  = document.getElementById('dst_location_id');

      const carry   = document.getElementById('carry_lot');
      const dstBatch= document.getElementById('dst_batch_number');
      const dstExp  = document.getElementById('dst_expiry_date');

      const onhandSpan = document.getElementById('onhand-value');
      const loading    = document.getElementById('onhand-loading');
      const dbgSpan    = document.getElementById('onhand-debug');

      const srcLocHint = document.getElementById('src_loc_hint');
      const dstLocHint = document.getElementById('dst_loc_hint');

      // Direct endpoint (bypasses index.php layout -> prevents <!DOCTYPE html> contamination)
      const ONHAND_URL_BASE = 'modules/inventory/relocations.php?action=onhand';

      const LOTS_URL_BASE  = 'modules/inventory/relocations.php?action=lots';
      const lotsTbody = document.getElementById('lots_tbody');
      const lotsHint  = document.getElementById('lots_hint');
      const btnAutoPick = document.getElementById('btn_autopick');

      const LOC_BY_WH = <?= json_encode($locByWh, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

      // Snapshot original source warehouse options (for reset)
      const SRC_WH_OPTIONS_HTML = srcWh ? srcWh.innerHTML : '';
      try { if (srcWh) srcWh.dataset.userPicked = '0'; } catch(e) {}

      function restoreAllSourceWarehouses() {
        if (!srcWh) return;
        srcWh.innerHTML = SRC_WH_OPTIONS_HTML || '<option value="0">Select warehouse...</option>';
        // reset selection + dependent location dropdown
        srcWh.value = '0';
        try { srcWh.dataset.userPicked = '0'; } catch(e) {}
        rebuildLocations(srcLoc, '0', '0');
        setLocHint(srcWh, srcLocHint);
      }

      async function filterSourceWarehouses() {
        if (!itemSel || !srcWh) return;

        const itemId = String(itemSel.value || '0');
        if (itemId === '0') {
          restoreAllSourceWarehouses();
          return;
        }

        // Query lots for this item (no WH/LOC filters) and extract warehouses that have on-hand rows
        const url = LOTS_URL_BASE + '&item_id=' + encodeURIComponent(itemId);

        try {
          const data = await fetchJsonSafe(url);
          const rows = (data && data.ok) ? (data.rows || []) : [];

          const whSeen = new Map(); // id -> name
          rows.forEach(r => {
            const id = String(r.warehouse_id || '0');
            if (id !== '0') whSeen.set(id, String(r.warehouse_name || ('#' + id)));
          });

          // Rebuild source warehouse dropdown to only show warehouses that have lot stock for this item
          const prev = String(srcWh.value || '0');

          srcWh.innerHTML = '<option value="0">Select warehouse...</option>';

          const entries = Array.from(whSeen.entries())
            .sort((a, b) => String(a[1]).localeCompare(String(b[1])));

          for (const [id, name] of entries) {
            const opt = document.createElement('option');
            opt.value = id;
            opt.textContent = name;
            srcWh.appendChild(opt);
          }

          // Auto-select if only one possible warehouse, else keep previous if still valid
          if (entries.length === 1) {
            srcWh.value = entries[0][0];
          } else {
            const exists = Array.from(srcWh.options).some(o => o.value === prev);
            srcWh.value = exists ? prev : '0';
          }

          // Track whether warehouse was intentionally chosen (affects lots filtering)
          try {
            if (entries.length === 1) {
              srcWh.dataset.userPicked = '1'; // only one choice -> treat as chosen
            } else {
              srcWh.dataset.userPicked = (srcWh.value !== '0' && String(srcWh.value) === prev && prev !== '0') ? '1' : '0';
            }
          } catch(e) {}

          // Rebuild source locations for the selected warehouse
          rebuildLocations(srcLoc, srcWh.value, '0');
          setLocHint(srcWh, srcLocHint);

        } catch (e) {
          // If lots endpoint fails, fail open (show all warehouses)
          restoreAllSourceWarehouses();
        }
      }

      function syncDestLotFields() {
        const carryOn = !!(carry && carry.checked);
        if (!dstBatch || !dstExp) return;

        dstBatch.disabled = carryOn;
        dstExp.disabled   = carryOn;

        if (carryOn) {
          dstBatch.value = (srcBatch && srcBatch.value) ? srcBatch.value : '';
          dstExp.value   = (srcExp && srcExp.value) ? srcExp.value : '';
        }
      }

      function setLocHint(whSel, hintEl) {
        if (!whSel || !hintEl) return;
        const whId = String(whSel.value || '0');
        if (whId === '0') { hintEl.textContent = ''; return; }
        const locs = LOC_BY_WH[whId] || [];
        hintEl.textContent = locs.length ? ('Locations in this warehouse: ' + locs.length) : 'No locations found for this warehouse.';
      }

      // Build location dropdown options based on selected warehouse
      function rebuildLocations(selectEl, whId, previousSelected) {
        if (!selectEl) return;

        const w = String(whId || '0');
        if (w === '0') {
          selectEl.innerHTML = '<option value="0">Select warehouse first...</option>';
          selectEl.value = '0';
          selectEl.disabled = true;
          return;
        }

        const locs = LOC_BY_WH[w] || [];
        selectEl.disabled = false;

        // Always include "Select location..." as first option
        selectEl.innerHTML = '<option value="0">Select location...</option>';

        for (const loc of locs) {
          const opt = document.createElement('option');
          opt.value = String(loc.id);
          opt.textContent = String(loc.name);
          selectEl.appendChild(opt);
        }

        // Restore selection if still valid; otherwise reset to 0
        const prev = String(previousSelected || '0');
        if (prev !== '0') {
          const exists = Array.from(selectEl.options).some(o => o.value === prev);
          selectEl.value = exists ? prev : '0';
        } else {
          selectEl.value = '0';
        }
      }

      async function fetchJsonSafe(url) {
        const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
        const text = await res.text();
        try {
          return JSON.parse(text);
        } catch (e) {
          throw new Error('Non-JSON response: ' + text.slice(0, 160));
        }
      }

      function badgeStatus(row) {
        if (!row) return '';
        if (Number(row.is_expired || 0) === 1) return 'EXPIRED';
        return '';
      }

      function renderLots(rows) {
        if (!lotsTbody) return;

        if (!rows || !rows.length) {
          lotsTbody.innerHTML = '<tr><td colspan="5" class="text-center text-xs text-slate-500 py-3">No lot/expiry stock found for this item.</td></tr>';
          if (lotsHint) lotsHint.textContent = '';
          return;
        }

        if (lotsHint) {
          const expCount = rows.filter(r => Number(r.is_expired || 0) === 1).length;
          lotsHint.textContent = rows.length + ' lot rows' + (expCount ? (' (' + expCount + ' expired)') : '');
        }

        const html = rows.map(function(r) {
          const hasExp = Number(r.has_expiry || 0) === 1;

          let dateText = String(r.display_date || '');
          if (!dateText) dateText = '—';
          if (!hasExp && dateText !== '—') dateText = 'Received ' + dateText;

          const batch = r.batch_number ? r.batch_number : '—';
          const whLoc = (r.warehouse_name || ('#' + r.warehouse_id)) + ' / ' + (r.location_name || '—');
          const status = badgeStatus(r);

          const statusHtml = status
            ? '<span class="badge" style="background:#fee2e2;color:#b91c1c;">' + status + '</span>'
            : '<span class="text-slate-400">—</span>';

          return (
            '<tr class="lot-row" ' +
              'data-wh="' + String(r.warehouse_id || 0) + '" ' +
              'data-loc="' + String(r.location_id || 0) + '" ' +
              'data-batch="' + String(r.batch_number || '') + '" ' +
              'data-exp="' + String(r.expiry_date || '') + '"' +
            ' style="cursor:pointer">' +
              '<td>' + dateText + '</td>' +
              '<td>' + batch + '</td>' +
              '<td>' + whLoc + '</td>' +
              '<td class="text-right">' + Number(r.on_hand || 0).toFixed(3) + '</td>' +
              '<td>' + statusHtml + '</td>' +
            '</tr>'
          );
        }).join('');

        lotsTbody.innerHTML = html;

        // click-to-select
        Array.from(lotsTbody.querySelectorAll('tr.lot-row')).forEach(function(tr) {
          tr.addEventListener('click', function() {
            const wh = tr.getAttribute('data-wh') || '0';
            const loc = tr.getAttribute('data-loc') || '0';
            const b = tr.getAttribute('data-batch') || '';
            const e = tr.getAttribute('data-exp') || '';

            // Set source warehouse first so location list is built correctly
            if (srcWh) { srcWh.value = wh; try { srcWh.dataset.userPicked = '1'; } catch(e) {} }
            rebuildLocations(srcLoc, wh, srcLoc ? srcLoc.value : '0');
            setLocHint(srcWh, srcLocHint);
            if (srcLoc) srcLoc.value = loc;

            if (srcBatch) srcBatch.value = b;
            if (srcExp)   srcExp.value = (e && e !== '0000-00-00') ? e : '';

            syncDestLotFields();
            refreshOnHand();
          });
        });
      }

      function autoPickBestLot() {
        if (!lotsTbody) return;
        const first = lotsTbody.querySelector('tr.lot-row');
        if (first) first.click();
      }

      function refreshLots() {
        if (!itemSel || !lotsTbody) return;

        const itemId = itemSel.value;
        if (!itemId || itemId === '0') {
          lotsTbody.innerHTML = '<tr><td colspan="5" class="text-center text-xs text-slate-500 py-3">Select an item to load lots.</td></tr>';
          if (lotsHint) lotsHint.textContent = '';
          return;
        }

        const params = new URLSearchParams();
        params.set('item_id', itemId);

        // Optionally narrow by source WH only when user actually selected it
        if (srcWh && srcWh.value && srcWh.value !== '0') {
          const up = (srcWh.dataset && srcWh.dataset.userPicked) ? String(srcWh.dataset.userPicked) : '0';
          if (up === '1') params.set('warehouse_id', srcWh.value);
        }
        if (srcLoc && srcLoc.value && srcLoc.value !== '0') params.set('location_id', srcLoc.value);

        const url = LOTS_URL_BASE + '&' + params.toString();

        fetchJsonSafe(url)
          .then(function(data) {
            if (data && data.ok) {
              renderLots(data.rows || []);
            } else {
              renderLots([]);
            }
          })
          .catch(function(err) {
            if (lotsTbody) {
              lotsTbody.innerHTML = '<tr><td colspan="5" class="text-center text-xs text-rose-600 py-3">Lots error: ' + String(err.message || '').slice(0,120) + '</td></tr>';
            }
            if (lotsHint) lotsHint.textContent = '';
          });
      }

      function refreshOnHand() {
        if (!itemSel || !onhandSpan) return;

        const itemId = itemSel.value;
        if (!itemId || itemId === '0') {
          onhandSpan.textContent = '—';
          if (dbgSpan) dbgSpan.textContent = '';
          if (loading) loading.classList.add('hidden');
          return;
        }

        if (loading) loading.classList.remove('hidden');

        const params = new URLSearchParams();
        params.set('item_id', itemId);

        if (srcWh && srcWh.value && srcWh.value !== '0') params.set('warehouse_id', srcWh.value);
        if (srcLoc && srcLoc.value && srcLoc.value !== '0') params.set('location_id', srcLoc.value);

        if (srcBatch && srcBatch.value.trim() !== '') params.set('batch_number', srcBatch.value.trim());
        if (srcExp && srcExp.value) params.set('expiry_date', srcExp.value);

        const url = ONHAND_URL_BASE + '&' + params.toString();

        fetchJsonSafe(url)
          .then(data => {
            if (data && data.ok) {
              const val = Number(data.qty_on_hand || 0);
              onhandSpan.textContent = val.toFixed(3);
              if (dbgSpan) dbgSpan.textContent = '(qty_on_hand=' + val.toFixed(3) + ')';
            } else {
              onhandSpan.textContent = '0.000';
              if (dbgSpan) dbgSpan.textContent = '(ok=false: ' + String((data && data.message) || '').slice(0,80) + ')';
            }
            if (loading) loading.classList.add('hidden');
          })
          .catch((err) => {
            onhandSpan.textContent = '0.000';
            if (dbgSpan) dbgSpan.textContent = '(error: ' + String(err.message || 'unknown').slice(0,120) + ')';
            if (loading) loading.classList.add('hidden');
          });
      }

      // ---------------- Events ----------------

      if (btnAutoPick) btnAutoPick.addEventListener('click', function(){
        autoPickBestLot();
      });

      if (itemSel) itemSel.addEventListener('change', async function(){
        if (srcBatch) srcBatch.value = '';
        if (srcExp)   srcExp.value = '';
        if (srcLoc) { srcLoc.value = '0'; }
        if (srcWh)  { srcWh.value = '0'; }

        await filterSourceWarehouses();
        refreshLots();
        refreshOnHand();
      });

      if (srcWh) srcWh.addEventListener('change', function(){
        try { srcWh.dataset.userPicked = '1'; } catch(e) {}
        const prev = srcLoc ? srcLoc.value : '0';
        rebuildLocations(srcLoc, srcWh.value, prev);

        setLocHint(srcWh, srcLocHint);
        refreshOnHand();
        refreshLots();
      });

      if (srcLoc) srcLoc.addEventListener('change', function(){ refreshOnHand(); refreshLots(); });

      if (srcBatch) srcBatch.addEventListener('input', function(){
        syncDestLotFields();
        refreshOnHand();
        refreshLots();
      });

      if (srcExp) srcExp.addEventListener('change', function(){
        syncDestLotFields();
        refreshOnHand();
        refreshLots();
      });

      if (carry) carry.addEventListener('change', syncDestLotFields);

      if (dstWh) dstWh.addEventListener('change', function(){
        const prev = dstLoc ? dstLoc.value : '0';
        rebuildLocations(dstLoc, dstWh.value, prev);

        setLocHint(dstWh, dstLocHint);
      });

      // ---------------- Initial ----------------

      syncDestLotFields();

      rebuildLocations(srcLoc, srcWh ? srcWh.value : '0', srcLoc ? srcLoc.value : '0');
      rebuildLocations(dstLoc, dstWh ? dstWh.value : '0', dstLoc ? dstLoc.value : '0');

      setLocHint(srcWh, srcLocHint);
      setLocHint(dstWh, dstLocHint);

      filterSourceWarehouses().then(function(){
        refreshLots();
        refreshOnHand();
      });
    })();
    </script>
  <?php endif; ?>

</section>
