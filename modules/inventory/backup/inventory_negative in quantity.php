<?php
// modules/inventory/inventory.php
// Inventory Movements (CRUD screen)
// Assumes:
// - config/config.php already required in index.php
// - $pdo (PDO) and helper functions g(), p(), redirect(), check_csrf(), bool01() exist
// - $SELF is set in index.php

$INV_BASE = $SELF . '?section=inventory&sub=movements';

$action = g('action', 'list');
$flash  = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
// -----------------------------------------------------------------------------
// Pre-calc qty_on_hand per item for client-side display
// -----------------------------------------------------------------------------
$itemBalances = [];
try {
    $sqlBal = "SELECT item_id, COALESCE(SUM(quantity), 0) AS qty_on_hand
               FROM inventory_transactions
               GROUP BY item_id";
    $stBal = $pdo->query($sqlBal);
    while ($rowBal = $stBal->fetch(PDO::FETCH_ASSOC)) {
        $itemBalances[(int)$rowBal['item_id']] = (float)$rowBal['qty_on_hand'];
    }
} catch (Exception $e) {
    $itemBalances = [];
}


// -----------------------------------------------------------------------------
// AJAX endpoint: qty_on_hand for item / warehouse / location / batch / expiry
// -----------------------------------------------------------------------------
if ($action === 'onhand') {
    header('Content-Type: application/json; charset=UTF-8');

    $itemId = (int) g('item_id', 0);
    if ($itemId <= 0) {
        echo json_encode([
            'ok'          => false,
            'qty_on_hand' => 0,
            'message'     => 'No item selected.',
        ]);
        exit;
    }

    $whId  = (int) g('warehouse_id', 0);
    $locId = (int) g('location_id', 0);
    $batch = trim((string) g('batch_number', ''));
    $exp   = trim((string) g('expiry_date', ''));

    $paramsOnHand = [
        ':item_id'      => $itemId,
        ':warehouse_id' => $whId ?: null,
        ':location_id'  => $locId ?: null,
        ':batch_number' => ($batch !== '') ? $batch : null,
        ':expiry_date'  => ($exp   !== '') ? $exp   : null,
    ];

    $sqlOnHand = "
        SELECT COALESCE(SUM(quantity), 0) AS qty_on_hand
        FROM inventory_transactions
        WHERE item_id = :item_id
    ";

    try {
        $stOnHand = $pdo->prepare($sqlOnHand);
        $stOnHand->execute($paramsOnHand);
        $rowOnHand = $stOnHand->fetch(PDO::FETCH_ASSOC);
        $qtyOnHand = $rowOnHand ? (float)$rowOnHand['qty_on_hand'] : 0.0;

        echo json_encode([
            'ok'          => true,
            'qty_on_hand' => $qtyOnHand,
        ]);
    } catch (Exception $e) {
        echo json_encode([
            'ok'          => false,
            'qty_on_hand' => 0,
            'message'     => 'Error: ' . $e->getMessage(),
        ]);
    }
    exit;
}

// -----------------------------------------------------------------------------
// Handle POST (create / update / delete)
// -----------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $postAction = p('post_action', '');

    // Create / Update transaction
    if ($postAction === 'save_txn') {
        $mode   = p('mode', 'create');   // 'create' or 'edit'
        $txn_id = (int)p('txn_id', 0);

        // Collect fields
        $fields = [
            'item_id'            => (int)p('item_id', 0),
            'warehouse_id'       => (int)p('warehouse_id', 0),
            'location_id'        => (int)p('location_id', 0),
            'transaction_date'   => trim(p('transaction_date', '')),
            'quantity'           => (float)p('quantity', 0),
            'uom_id'             => (int)p('uom_id', 0),
            'unit_cost'          => p('unit_cost', '0'),
            'transaction_type'   => trim(p('transaction_type', '')),
            'source_document_type' => trim(p('source_document_type', '')),
            'source_document_id' => (int)p('source_document_id', 0),
            'batch_number'       => trim(p('batch_number', '')),
            'expiry_date'        => trim(p('expiry_date', '')),
            'remarks'            => trim(p('remarks', '')),
        ];

        $errors = [];

        if ($fields['item_id'] <= 0) {
            $errors[] = 'Item is required.';
        }
        if ($fields['quantity'] == 0) {
            $errors[] = 'Quantity cannot be zero.';
        }
        if ($fields['transaction_type'] === '') {
            $errors[] = 'Transaction type is required.';
        }
        // Normalize transaction date from HTML datetime-local (Y-m-d\TH:i)
        if ($fields['transaction_date'] === '') {
            $fields['transaction_date'] = date('Y-m-d H:i:s');
        } else {
            // Convert 2025-11-25T13:30 to 2025-11-25 13:30:00
            $dt = str_replace('T', ' ', $fields['transaction_date']);
            if (strlen($dt) === 16) {
                $dt .= ':00';
            }
            $fields['transaction_date'] = $dt;
        }

        // Normalize expiry_date
        if ($fields['expiry_date'] === '') {
            $fields['expiry_date'] = null;
        }

        // If this is an OUT transaction, validate against on-hand quantity
        if (empty($errors)) {
            $direction = null;
            if ($fields['transaction_type'] !== '') {
                try {
                    $stDir = $pdo->prepare("SELECT direction FROM inventory_transaction_types WHERE code = :code");
                    $stDir->execute([':code' => $fields['transaction_type']]);
                    $dirRow = $stDir->fetch(PDO::FETCH_ASSOC);
                    if ($dirRow && isset($dirRow['direction'])) {
                        $dirVal = strtolower(trim((string)$dirRow['direction']));
                        if ($dirVal === 'in' || $dirVal === 'out') {
                            $direction = $dirVal;
                        }
                    }
                } catch (Exception $e) {
                    // If lookup fails, leave $direction = null and fall back to quantity sign
                }
            }

            if ($direction === null) {
                // Infer from quantity sign if no valid direction is defined
                $direction = ($fields['quantity'] >= 0) ? 'in' : 'out';
            }

            // Normalize quantity sign based on resolved direction
            if ($direction === 'out') {
                $fields['quantity'] = -abs($fields['quantity']);
            } elseif ($direction === 'in') {
                $fields['quantity'] = abs($fields['quantity']);
            }

            if ($direction === 'out') {
                // Compute on-hand quantity for this item/warehouse/location/batch/expiry
                $paramsOnHand = [
                    ':item_id'       => $fields['item_id'],
                    ':warehouse_id'  => $fields['warehouse_id'] ?: null,
                    ':location_id'   => $fields['location_id'] ?: null,
                    ':batch_number'  => $fields['batch_number'] ?: null,
                    ':expiry_date'   => $fields['expiry_date'],
                ];

                $sqlOnHand = "
                    SELECT COALESCE(SUM(quantity), 0) AS on_hand
                    FROM inventory_transactions
                    WHERE item_id = :item_id
                      AND (warehouse_id <=> :warehouse_id)
                      AND (location_id  <=> :location_id)
                      AND (batch_number <=> :batch_number)
                      AND (expiry_date  <=> :expiry_date)
                ";

                // When editing, exclude this transaction itself from the current stock sum
                if ($mode === 'edit' && $txn_id > 0) {
                    $sqlOnHand .= " AND id <> :current_id";
                    $paramsOnHand[':current_id'] = $txn_id;
                }

                try {
                    $stOnHand = $pdo->prepare($sqlOnHand);
                    $stOnHand->execute($paramsOnHand);
                    $rowOnHand = $stOnHand->fetch(PDO::FETCH_ASSOC);
                    $onHand = $rowOnHand ? (float)$rowOnHand['on_hand'] : 0.0;
                } catch (Exception $e) {
                    $onHand = 0.0;
                }

                $newOnHand = $onHand + $fields['quantity'];

                if ($newOnHand < -0.0001) {
                    $errors[] = 'Cannot issue more than on-hand quantity. On hand: ' . number_format($onHand, 3);
                }
            }
        }

        if (!empty($errors)) {
            $_SESSION['flash'] = [
                'type' => 'error',
                'msg'  => implode(' ', $errors),
            ];
            // Keep simple: go back to list
            redirect($INV_BASE);
        }

        // Insert / Update
        try {
            if ($mode === 'edit' && $txn_id > 0) {
                $sql = "
                    UPDATE inventory_transactions
                    SET
                        item_id              = :item_id,
                        warehouse_id         = :warehouse_id,
                        location_id          = :location_id,
                        transaction_date     = :transaction_date,
                        quantity             = :quantity,
                        uom_id               = :uom_id,
                        unit_cost            = :unit_cost,
                        transaction_type     = :transaction_type,
                        source_document_type = :source_document_type,
                        source_document_id   = :source_document_id,
                        batch_number         = :batch_number,
                        expiry_date          = :expiry_date,
                        remarks              = :remarks
                    WHERE id = :id
                ";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    ':item_id'              => $fields['item_id'],
                    ':warehouse_id'         => $fields['warehouse_id'] ?: null,
                    ':location_id'          => $fields['location_id'] ?: null,
                    ':transaction_date'     => $fields['transaction_date'],
                    ':quantity'             => $fields['quantity'],
                    ':uom_id'               => $fields['uom_id'] ?: 0,
                    ':unit_cost'            => $fields['unit_cost'],
                    ':transaction_type'     => $fields['transaction_type'],
                    ':source_document_type' => $fields['source_document_type'] ?: null,
                    ':source_document_id'   => $fields['source_document_id'] ?: null,
                    ':batch_number'         => $fields['batch_number'] ?: null,
                    ':expiry_date'          => $fields['expiry_date'],
                    ':remarks'              => $fields['remarks'] ?: null,
                    ':id'                   => $txn_id,
                ]);

                $_SESSION['flash'] = ['type' => 'ok', 'msg' => 'Transaction updated.'];
            } else {
                $sql = "
                    INSERT INTO inventory_transactions (
                        item_id, warehouse_id, location_id,
                        transaction_date, quantity, uom_id, unit_cost,
                        transaction_type, source_document_type, source_document_id,
                        batch_number, expiry_date, created_by, remarks
                    ) VALUES (
                        :item_id, :warehouse_id, :location_id,
                        :transaction_date, :quantity, :uom_id, :unit_cost,
                        :transaction_type, :source_document_type, :source_document_id,
                        :batch_number, :expiry_date, :created_by, :remarks
                    )
                ";
                $stmt = $pdo->prepare($sql);

                // Detect current user id if available
                $createdById = null;
                if (isset($_SESSION['user_id'])) {
                    $createdById = (int)$_SESSION['user_id'];
                }

                $stmt->execute([
                    ':item_id'              => $fields['item_id'],
                    ':warehouse_id'         => $fields['warehouse_id'] ?: null,
                    ':location_id'          => $fields['location_id'] ?: null,
                    ':transaction_date'     => $fields['transaction_date'],
                    ':quantity'             => $fields['quantity'],
                    ':uom_id'               => $fields['uom_id'] ?: 0,
                    ':unit_cost'            => $fields['unit_cost'],
                    ':transaction_type'     => $fields['transaction_type'],
                    ':source_document_type' => $fields['source_document_type'] ?: null,
                    ':source_document_id'   => $fields['source_document_id'] ?: null,
                    ':batch_number'         => $fields['batch_number'] ?: null,
                    ':expiry_date'          => $fields['expiry_date'],
                    ':created_by'           => $createdById,
                    ':remarks'              => $fields['remarks'] ?: null,
                ]);

                $_SESSION['flash'] = ['type' => 'ok', 'msg' => 'Transaction created.'];
            }
        } catch (Exception $e) {
            $_SESSION['flash'] = [
                'type' => 'error',
                'msg'  => 'Database error: ' . $e->getMessage(),
            ];
        }

        redirect($INV_BASE);
    }

    // Delete transaction
    if ($postAction === 'delete_txn') {
        $id = (int)p('txn_id', 0);
        if ($id > 0) {
            try {
                $st = $pdo->prepare("DELETE FROM inventory_transactions WHERE id = :id");
                $st->execute([':id' => $id]);
                $_SESSION['flash'] = ['type' => 'ok', 'msg' => 'Transaction deleted.'];
            } catch (Exception $e) {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Cannot delete transaction: ' . $e->getMessage()];
            }
        }
        redirect($INV_BASE);
    }
}

// -----------------------------------------------------------------------------
// Data for list + popup
// -----------------------------------------------------------------------------

// For dropdowns
$itemsForDropdown = [];
$txnTypes         = [];
$txnTypeMap       = [];
$itemMap          = [];

$uoms   = [];
$uomMap = [];

try {
    $st = $pdo->query("
        SELECT id, code, name
        FROM uoms
        WHERE is_active = 1
        ORDER BY code, name
    ");
    $uoms = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($uoms as $u) {
        $uomMap[(int)$u['id']] = $u;
    }
} catch (Exception $e) {
    $uoms   = [];
    $uomMap = [];
}

$warehouses = [];
$whMap      = [];
$locations  = [];
$locMap     = [];

try {
    $st = $pdo->query("
        SELECT id, name
        FROM warehouses
        ORDER BY name
    ");
    $warehouses = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($warehouses as $wh) {
        $whMap[(int)$wh['id']] = $wh;
    }
} catch (Exception $e) {
    $warehouses = [];
    $whMap      = [];
}

try {
    $st = $pdo->query("
        SELECT id, warehouse_id, name
        FROM locations
        ORDER BY name
    ");
    $locations = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($locations as $loc) {
        $locMap[(int)$loc['id']] = $loc;
    }
} catch (Exception $e) {
    $locations = [];
    $locMap    = [];
}


try {
    $st = $pdo->query("
        SELECT id, sku, name, uom
        FROM items
        ORDER BY sku, name
    ");
    $itemsForDropdown = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($itemsForDropdown as $it) {
        $itemMap[(int)$it['id']] = $it;
    }
} catch (Exception $e) {
    $itemsForDropdown = [];
    $itemMap          = [];
}

try {
    $st = $pdo->query("
        SELECT code, description, direction
        FROM inventory_transaction_types
        ORDER BY code
    ");
    $txnTypes = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($txnTypes as $t) {
        $txnTypeMap[$t['code']] = $t;
    }
} catch (Exception $e) {
    $txnTypes   = [];
    $txnTypeMap = [];
}

// Current transaction for modal
$currentTxn = null;
$showModal  = false;

if ($action === 'edit') {
    $id = (int)g('id', 0);
    if ($id > 0) {
        $st = $pdo->prepare("SELECT * FROM inventory_transactions WHERE id = :id");
        $st->execute([':id' => $id]);
        $currentTxn = $st->fetch(PDO::FETCH_ASSOC);
        if ($currentTxn) {
            $showModal = true;
        }
    }
} elseif ($action === 'create') {
    $currentTxn = [
        'id'                => 0,
        'item_id'           => 0,
        'warehouse_id'      => 0,
        'location_id'       => 0,
        'transaction_date'  => date('Y-m-d H:i'),
        'quantity'          => 0,
        'uom_id'            => 0,
        'unit_cost'         => '0.00',
        'transaction_type'  => '',
        'source_document_type' => '',
        'source_document_id'   => 0,
        'batch_number'      => '',
        'expiry_date'       => '',
        'remarks'           => '',
    ];
    $showModal = true;
}

// Filters for list
$search    = trim(g('q', ''));
$dateFrom  = trim(g('date_from', ''));
$dateTo    = trim(g('date_to', ''));

$where  = [];
$params = [];

if ($search !== '') {
    $where[]         = "(remarks LIKE :q OR transaction_type LIKE :q OR batch_number LIKE :q)";
    $params[':q']    = '%' . $search . '%';
}
if ($dateFrom !== '') {
    $where[]         = "DATE(transaction_date) >= :df";
    $params[':df']   = $dateFrom;
}
if ($dateTo !== '') {
    $where[]         = "DATE(transaction_date) <= :dt";
    $params[':dt']   = $dateTo;
}

$sql = "SELECT * FROM inventory_transactions";
if ($where) {
    $sql .= " WHERE " . implode(" AND ", $where);
}
$sql .= " ORDER BY transaction_date DESC, id DESC LIMIT 200";

$transactions = [];
try {
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $transactions = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $transactions = [];
}

// Assume CSRF token already set globally as $CSRF (same as items.php)
if (!isset($CSRF) && function_exists('csrf_token')) {
    $CSRF = csrf_token();
}

$formOnHand = null;
if ($showModal && $currentTxn) {
    $itemId = isset($currentTxn['item_id']) ? (int)$currentTxn['item_id'] : 0;
    if ($itemId > 0) {
        $whId   = $currentTxn['warehouse_id'] ?? null;
        $locId  = $currentTxn['location_id'] ?? null;
        $batch  = $currentTxn['batch_number'] ?? null;
        $exp    = $currentTxn['expiry_date'] ?? null;

        $paramsOnHand = [
            ':item_id'      => $itemId,
            ':warehouse_id' => $whId ?: null,
            ':location_id'  => $locId ?: null,
            ':batch_number' => $batch ?: null,
            ':expiry_date'  => $exp,
        ];

        $sqlOnHand = "
            SELECT COALESCE(SUM(quantity), 0) AS on_hand
            FROM inventory_transactions
            WHERE item_id = :item_id
              AND (warehouse_id <=> :warehouse_id)
              AND (location_id  <=> :location_id)
              AND (batch_number <=> :batch_number)
              AND (expiry_date  <=> :expiry_date)
        ";

        // When editing, exclude this transaction itself from the current stock sum
        if ($action === 'edit' && !empty($currentTxn['id'])) {
            $sqlOnHand .= " AND id <> :current_id";
            $paramsOnHand[':current_id'] = (int)$currentTxn['id'];
        }

        try {
            $stOnHand = $pdo->prepare($sqlOnHand);
            $stOnHand->execute($paramsOnHand);
            $rowOnHand = $stOnHand->fetch(PDO::FETCH_ASSOC);
            $formOnHand = $rowOnHand ? (float)$rowOnHand['on_hand'] : 0.0;
        } catch (Exception $e) {
            $formOnHand = null;
        }
    }
}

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
.chip{display:inline-flex;align-items:center;padding:0 0.5rem;border-radius:999px;font-size:0.7rem;font-weight:600;line-height:1.5;}
.chip-in{background:#dcfce7;color:#166534;}
.chip-out{background:#fee2e2;color:#b91c1c;}
.badge-direction-in{background:#dcfce7;color:#166534;border-radius:999px;padding:0 0.5rem;font-size:0.7rem;font-weight:600;}
.badge-direction-out{background:#fee2e2;color:#b91c1c;border-radius:999px;padding:0 0.5rem;font-size:0.7rem;font-weight:600;}
.input{width:100%;border-radius:0.75rem;border:1px solid #cbd5e1;padding:0.4rem 0.7rem;font-size:0.9rem;}
.input:focus{outline:none;border-color:#0f172a;box-shadow:0 0 0 1px rgba(15,23,42,0.2);}
.input-sm{padding:0.3rem 0.55rem;font-size:0.8rem;border-radius:0.6rem;}
.select{border-radius:0.6rem;border:1px solid #cbd5e1;padding:0.3rem 0.55rem;font-size:0.8rem;width:100%;}
.table{width:100%;border-collapse:collapse;font-size:0.85rem;}
.table thead{background:#f8fafc;}
.table th,.table td{padding:0.45rem 0.6rem;border-bottom:1px solid #e5e7eb;white-space:nowrap;}
.table th{font-size:0.7rem;font-weight:600;text-transform:uppercase;letter-spacing:0.05em;color:#6b7280;}
.required::after{content:" *";color:#b91c1c;}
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

  <div class="card p-4 lg:p-5 w-full">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between mb-4">
      <div>
        <div class="inline-flex items-center gap-2 text-xs font-semibold tracking-wide text-slate-500 uppercase">
          <span class="inline-flex w-8 h-8 rounded-full items-center justify-center bg-slate-900 text-white">
            <i data-lucide="shuffle"></i>
          </span>
          <span>Inventory Movements</span>
        </div>
        <p class="mt-1 text-xs text-slate-500 max-w-xl">
          Record all inventory in/out transactions. Positive quantity = stock in, negative quantity = stock out.
        </p>
      </div>
      <div class="flex flex-col items-stretch gap-2 sm:flex-row sm:items-center">
        <a href="<?= $INV_BASE ?>&action=create" class="btn btn-primary btn-sm">
          <i data-lucide="plus"></i>
          <span>New Transaction</span>
        </a>
      </div>
    </div>

    <!-- Filters -->
    <form method="get" action="<?= $INV_BASE ?>" class="grid grid-cols-1 md:grid-cols-4 gap-2 mb-4">
      <input type="hidden" name="section" value="inventory">
      <input type="hidden" name="sub" value="movements">
      <div>
        <label class="block text-xs font-semibold text-slate-500 mb-1">Search</label>
        <input type="text"
               name="q"
               value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>"
               class="input input-sm"
               placeholder="Remarks, type, batch #">
      </div>
      <div>
        <label class="block text-xs font-semibold text-slate-500 mb-1">Date from</label>
        <input type="date"
               name="date_from"
               value="<?= htmlspecialchars($dateFrom, ENT_QUOTES, 'UTF-8') ?>"
               class="input input-sm">
      </div>
      <div>
        <label class="block text-xs font-semibold text-slate-500 mb-1">Date to</label>
        <input type="date"
               name="date_to"
               value="<?= htmlspecialchars($dateTo, ENT_QUOTES, 'UTF-8') ?>"
               class="input input-sm">
      </div>
      <div class="flex items-end gap-2">
        <button type="submit" class="btn btn-sm">
          <i data-lucide="filter"></i>
          <span>Filter</span>
        </button>
        <a href="<?= $INV_BASE ?>" class="btn btn-sm btn-ghost">
          <i data-lucide="x-circle"></i>
          <span>Clear</span>
        </a>
      </div>
    </form>

    <!-- Transactions table -->
    <div class="overflow-x-auto">
      <table class="table">
        <thead>
          <tr>
            <th>Date</th>
            <th>Item</th>
            <th>Wh</th>
            <th>Loc</th>
            <th class="text-right">Qty</th>
            <th>Type</th>
            <th>Direction</th>
            <th>Batch</th>
            <th>Expiry</th>
            <th>Remarks</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php if (!$transactions): ?>
          <tr>
            <td colspan="11" class="text-center text-xs text-slate-500 py-4">
              No transactions yet. Click "New Transaction" to add the first record.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($transactions as $row): ?>
            <?php
              $itemLabel = '#' . (int)$row['item_id'];
              if (isset($itemMap[(int)$row['item_id']])) {
                  $itm = $itemMap[(int)$row['item_id']];
                  $itemLabel = htmlspecialchars($itm['sku'] . ' - ' . $itm['name'], ENT_QUOTES, 'UTF-8');
              }

              $typeCode = $row['transaction_type'] ?? '';
              $typeDesc = $typeCode;
              $direction = null;

              if ($typeCode && isset($txnTypeMap[$typeCode])) {
                  $typeDesc = $txnTypeMap[$typeCode]['description'] ?: $typeCode;
                  // Normalize direction from DB to lowercase 'in' / 'out'
                  $dirVal = strtolower(trim((string)$txnTypeMap[$typeCode]['direction']));
                  if ($dirVal === 'in' || $dirVal === 'out') {
                      $direction = $dirVal;
                  }
              }

              if ($direction === null) {
                  // Fallback: infer from quantity sign if no valid direction is defined
                  $direction = ((float)$row['quantity'] >= 0) ? 'in' : 'out';
              }

              $qty = (float)$row['quantity'];
            ?>
            <tr>
              <td><?= htmlspecialchars($row['transaction_date'], ENT_QUOTES, 'UTF-8') ?></td>
              <td><?= $itemLabel ?></td>
              <td>
                <?php
                  $whId = (int)($row['warehouse_id'] ?? 0);
                  if ($whId && isset($whMap[$whId])) {
                      echo htmlspecialchars($whMap[$whId]['name'], ENT_QUOTES, 'UTF-8');
                  } else {
                      echo '—';
                  }
                ?>
              </td>
              <td>
                <?php
                  $locId = (int)($row['location_id'] ?? 0);
                  if ($locId && isset($locMap[$locId])) {
                      echo htmlspecialchars($locMap[$locId]['name'], ENT_QUOTES, 'UTF-8');
                  } else {
                      echo '—';
                  }
                ?>
              </td>
              <td class="text-right">
                <span class="chip <?= $qty >= 0 ? 'chip-in' : 'chip-out' ?>">
                  <?= number_format($qty, 3) ?>
                </span>
              </td>
              <td><?= htmlspecialchars($typeDesc, ENT_QUOTES, 'UTF-8') ?></td>
              <td>
                <?php if ($direction === 'in'): ?>
                  <span class="badge-direction-in">IN</span>
                <?php else: ?>
                  <span class="badge-direction-out">OUT</span>
                <?php endif; ?>
              </td>
              <td><?= htmlspecialchars($row['batch_number'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
              <td><?= htmlspecialchars($row['expiry_date'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
              <td>
                <span class="block max-w-[200px] truncate" title="<?= htmlspecialchars($row['remarks'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                  <?= htmlspecialchars($row['remarks'] ?? '', ENT_QUOTES, 'UTF-8') ?>
                </span>
              </td>
              <td>
                <div class="flex items-center gap-1">
                  <a href="<?= $INV_BASE . '&action=edit&id=' . (int)$row['id'] ?>"
                     class="btn btn-ghost btn-sm">
                    <i data-lucide="edit"></i>
                  </a>
                  <form method="post"
                        action="<?= $INV_BASE ?>"
                        onsubmit="return confirm('Delete this transaction?');"
                        class="inline-block">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="post_action" value="delete_txn">
                    <input type="hidden" name="txn_id" value="<?= (int)$row['id'] ?>">
                    <button type="submit" class="btn btn-ghost btn-sm">
                      <i data-lucide="trash-2"></i>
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

  <!-- POPUP FORM (Create / Edit transaction) -->
  <?php if ($showModal && $currentTxn): ?>
    <?php
      $isEdit = (isset($currentTxn['id']) && (int)$currentTxn['id'] > 0);

      // Convert DB datetime into HTML datetime-local
      $dtRaw = $currentTxn['transaction_date'] ?? '';
      $dtVal = '';
      if ($dtRaw) {
          $t = strtotime($dtRaw);
          if ($t !== false) {
              $dtVal = date('Y-m-d\TH:i', $t);
          }
      }
      if ($dtVal === '') {
          $dtVal = date('Y-m-d\TH:i');
      }

      $expiryVal = '';
      if (!empty($currentTxn['expiry_date']) && $currentTxn['expiry_date'] !== '0000-00-00') {
          $expiryVal = substr($currentTxn['expiry_date'], 0, 10);
      }

      // Pre-compute on-hand quantity for the current selection (for display only)
      $formOnHand = null;
      try {
          $itemId = isset($currentTxn['item_id']) ? (int)$currentTxn['item_id'] : 0;
          if ($itemId > 0) {
              $whId   = isset($currentTxn['warehouse_id']) ? (int)$currentTxn['warehouse_id'] : null;
              $locId  = isset($currentTxn['location_id']) ? (int)$currentTxn['location_id'] : null;
              $batch  = isset($currentTxn['batch_number']) && $currentTxn['batch_number'] !== '' ? $currentTxn['batch_number'] : null;
              $expVal = $expiryVal !== '' ? $expiryVal : null;

              $paramsOnHand = [
                  ':item_id'      => $itemId,
                  ':warehouse_id' => $whId ?: null,
                  ':location_id'  => $locId ?: null,
                  ':batch_number' => $batch,
                  ':expiry_date'  => $expVal,
              ];

              $sqlOnHand = "
                  SELECT COALESCE(SUM(quantity), 0) AS on_hand
                  FROM inventory_transactions
                  WHERE item_id = :item_id
                    AND (warehouse_id <=> :warehouse_id)
                    AND (location_id  <=> :location_id)
                    AND (batch_number <=> :batch_number)
                    AND (expiry_date  <=> :expiry_date)
              ";

              // When editing, exclude this transaction so we show stock before this line
              if ($isEdit && !empty($currentTxn['id'])) {
                  $sqlOnHand .= " AND id <> :current_id";
                  $paramsOnHand[':current_id'] = (int)$currentTxn['id'];
              }

              $stOnHand = $pdo->prepare($sqlOnHand);
              $stOnHand->execute($paramsOnHand);
              $rowOnHand = $stOnHand->fetch(PDO::FETCH_ASSOC);
              if ($rowOnHand) {
                  $formOnHand = (float)$rowOnHand['on_hand'];
              }
          }
      } catch (Exception $e) {
          $formOnHand = null;
      }
    ?>

    <div class="absolute inset-0 bg-black/40 flex items-start md:items-center justify-center p-4 z-40">
      <div class="card w-full max-w-3xl max-h-[90vh] overflow-y-auto p-4 lg:p-6 relative">
        <!-- Close button -->
        <button type="button"
                class="btn btn-ghost btn-sm absolute top-3 right-3"
                onclick="window.location.href='<?= $INV_BASE ?>'">
          <i data-lucide="x"></i>
        </button>

        <h2 class="text-lg font-semibold mb-1">
          <?= $isEdit ? 'Edit Transaction' : 'New Transaction' ?>
        </h2>
        <p class="text-xs text-slate-500 mb-4">
          Use positive quantity for stock in, negative for stock out.
        </p>

        <form method="post"
              action="<?= $INV_BASE ?>"
              class="grid grid-cols-1 md:grid-cols-3 gap-4 mt-2">
          <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF, ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="post_action" value="save_txn">
          <input type="hidden" name="mode" value="<?= $isEdit ? 'edit' : 'create' ?>">
          <input type="hidden" name="txn_id" value="<?= (int)($currentTxn['id'] ?? 0) ?>">

          <!-- Left column -->
          <div class="md:col-span-2 space-y-3">
            <div>
              <label class="block text-xs font-semibold text-slate-500 mb-1 required">Item</label>
              <div class="flex gap-2 items-start">
                <div class="flex-1">
                  <select name="item_id" id="item_id" class="select" required>
                    <option value="">Select item...</option>
                    <?php foreach ($itemsForDropdown as $it): ?>
                      <?php $sel = ((int)($currentTxn['item_id'] ?? 0) === (int)$it['id']) ? 'selected' : ''; ?>
                      <option value="<?= (int)$it['id'] ?>" <?= $sel ?>>
                        <?= htmlspecialchars($it['sku'] . ' - ' . $it['name'], ENT_QUOTES, 'UTF-8') ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div>
                  <a href="<?= $SELF . '?section=procurement&sub=items&action=create&return_to=inventory_movements' ?>"
                     class="btn btn-ghost btn-sm"
                     title="Create a new item and return to Inventory Movements">
                    <i data-lucide="package-plus"></i>
                    <span class="hidden sm:inline">New Item</span>
                  </a>
                </div>
              </div>
              <p class="mt-1 text-[11px] text-slate-400">
                If the item is not in the list, click <strong>New Item</strong>, create it, then you will return here automatically after saving.
              </p>
            </div>

            <p class="mt-1 text-[11px] text-slate-500">
              On hand for this item / warehouse / location / batch / expiry:
              <span id="onhand-value" class="font-semibold">
                <?php if ($formOnHand !== null): ?>
                  <?= number_format($formOnHand, 3) ?>
                <?php else: ?>
                  &mdash;
                <?php endif; ?>
              </span>
            </p>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-2">
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1 required">Transaction date</label>
                <input type="datetime-local"
                       name="transaction_date"
                       class="input input-sm"
                       value="<?= htmlspecialchars($dtVal, ENT_QUOTES, 'UTF-8') ?>">
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1 required">Quantity</label>
                <input type="number"
                       step="0.001"
                       name="quantity"
                       class="input input-sm"
                       value="<?= htmlspecialchars($currentTxn['quantity'] ?? '0', ENT_QUOTES, 'UTF-8') ?>">
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Unit of Measure</label>
                <input type="text"
                       id="uom_display"
                       class="input input-sm bg-slate-100"
                       value="<?php
                           if (!empty($currentTxn['item_id']) && isset($itemMap[(int)$currentTxn['item_id']]['uom'])) {
                               echo htmlspecialchars($itemMap[(int)$currentTxn['item_id']]['uom'], ENT_QUOTES, 'UTF-8');
                           }
                       ?>"
                       readonly>
              </div>
            </div>

            <?php if ($formOnHand !== null): ?>
            <p class="mt-1 text-[11px] text-slate-500">
              On hand for this item / warehouse / location / batch / expiry:
              <span class="font-semibold"><?= number_format($formOnHand, 3) ?></span>
            </p>
            <?php endif; ?>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-2">
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Warehouse</label>
                <select name="warehouse_id" id="warehouse_id" class="select">
                  <option value="0">Select warehouse...</option>
                  <?php foreach ($warehouses as $wh): ?>
                    <?php $sel = ((int)($currentTxn['warehouse_id'] ?? 0) === (int)$wh['id']) ? 'selected' : ''; ?>
                    <option value="<?= (int)$wh['id'] ?>" <?= $sel ?>>
                      <?= htmlspecialchars($wh['name'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Location</label>
                <select name="location_id" id="location_id" class="select">
                  <option value="0">Select location...</option>
                  <?php foreach ($locations as $loc): ?>
                    <?php $sel = ((int)($currentTxn['location_id'] ?? 0) === (int)$loc['id']) ? 'selected' : ''; ?>
                    <option value="<?= (int)$loc['id'] ?>" <?= $sel ?>>
                      <?= htmlspecialchars($loc['name'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Unit cost</label>
                <input type="number"
                       step="0.000001"
                       name="unit_cost"
                       class="input input-sm"
                       value="<?= htmlspecialchars($currentTxn['unit_cost'] ?? '0.00', ENT_QUOTES, 'UTF-8') ?>">
              </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-2">
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Batch #</label>
                <input type="text"
                       name="batch_number"
                       id="batch_number"
                       class="input input-sm"
                       value="<?= htmlspecialchars($currentTxn['batch_number'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Expiry date</label>
                <input type="date"
                       name="expiry_date"
                       id="expiry_date"
                       class="input input-sm"
                       value="<?= htmlspecialchars($expiryVal, ENT_QUOTES, 'UTF-8') ?>">
              </div>
            </div>

            <div>
              <label class="block text-xs font-semibold text-slate-500 mb-1">Remarks</label>
              <textarea name="remarks"
                        class="input input-sm"
                        rows="3"
                        style="resize:vertical;min-height:60px;"><?= htmlspecialchars($currentTxn['remarks'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
            </div>
          </div>

          <!-- Right column -->
          <div class="space-y-3">
            <div>
              <label class="block text-xs font-semibold text-slate-500 mb-1 required">Transaction type</label>
              <select name="transaction_type" class="select" required>
                <option value="">Select type...</option>
                <?php foreach ($txnTypes as $t): ?>
                  <?php
                    $code = $t['code'];
                    $label = $code . ' - ' . $t['description'];
                    $sel = ((string)($currentTxn['transaction_type'] ?? '') === (string)$code) ? 'selected' : '';
                  ?>
                  <option value="<?= htmlspecialchars($code, ENT_QUOTES, 'UTF-8') ?>" <?= $sel ?>>
                    <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div>
              <label class="block text-xs font-semibold text-slate-500 mb-1">Source document type</label>
              <input type="text"
                     name="source_document_type"
                     class="input input-sm"
                     placeholder="PO, GRN, SO, ADJ..."
                     value="<?= htmlspecialchars($currentTxn['source_document_type'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
            </div>

            <div>
              <label class="block text-xs font-semibold text-slate-500 mb-1">Source document ID</label>
              <input type="number"
                     name="source_document_id"
                     class="input input-sm"
                     value="<?= htmlspecialchars($currentTxn['source_document_id'] ?? '0', ENT_QUOTES, 'UTF-8') ?>">
            </div>

            <div class="pt-2 border-t border-slate-200 mt-4">
              <div class="flex justify-end gap-2">
                <button type="button"
                        class="btn btn-ghost btn-sm"
                        onclick="window.location.href='<?= $INV_BASE ?>'">
                  <span>Cancel</span>
                </button>
                <button type="submit" class="btn btn-primary btn-sm">
                  <i data-lucide="save"></i>
                  <span><?= $isEdit ? 'Save changes' : 'Create transaction' ?></span>
                </button>
              </div>
            </div>
          </div>
        </form>
      </div>
    </div>
  <?php endif; ?>

<script>
(function() {
  const itemSel = document.getElementById('item_id');
  const whSel   = document.getElementById('warehouse_id');
  const locSel  = document.getElementById('location_id');
  const batch   = document.getElementById('batch_number');
  const exp     = document.getElementById('expiry_date');
  const onhandSpan = document.getElementById('onhand-value');

  if (!itemSel || !onhandSpan) return;

  const ITEM_BALANCES = <?= json_encode($itemBalances, JSON_NUMERIC_CHECK) ?>;
  const ITEM_UOMS = <?= json_encode(array_column($itemMap, 'uom', 'id'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

  function refreshOnHand() {
    const itemId = itemSel.value;

    if (!itemId) {
      onhandSpan.textContent = '—';
      const uomInput = document.getElementById('uom_display');
      if (uomInput) uomInput.value = '';
      return;
    }

    const raw = ITEM_BALANCES[itemId] ?? 0;
    const val = Number(raw || 0);
    onhandSpan.textContent = val.toFixed(3);

    const uomInput = document.getElementById('uom_display');
    if (uomInput) {
      const uom = ITEM_UOMS[itemId] || '';
      uomInput.value = uom;
    }
  }


  ['change', 'blur'].forEach(function(evt) {
    itemSel && itemSel.addEventListener(evt, refreshOnHand);
  });

  if (itemSel.value) {
    refreshOnHand();
  }
})();
</script>
</section>