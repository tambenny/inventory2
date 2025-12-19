<?php
// modules/inventory/putaway.php

if (!isset($pdo)) {
    require_once __DIR__ . '/../../config/config.php';
}

$section = 'inventory';
$sub     = 'putaway';

$errors = [];
$success_message = '';

// --- Helpers ----------------------------------------------------------

function inv_fetch_warehouses(PDO $pdo): array {
    $sql = "SELECT id, name 
            FROM warehouses
            WHERE deleted_at IS NULL OR deleted_at IS NULL
            ORDER BY name";
    try {
        return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
}

/**
 * Fetch all active locations for a set of warehouses, grouped by warehouse_id.
 */
function inv_fetch_locations_grouped(PDO $pdo, array $warehouseIds): array {
    if (empty($warehouseIds)) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($warehouseIds), '?'));
    $sql = "SELECT id, warehouse_id, name
            FROM locations
            WHERE warehouse_id IN ($placeholders)
            ORDER BY warehouse_id, name";
    $st  = $pdo->prepare($sql);
    $st->execute($warehouseIds);

    $out = [];
    while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
        $wid = (int)$row['warehouse_id'];
        if (!isset($out[$wid])) {
            $out[$wid] = [];
        }
        $out[$wid][] = [
            'id'   => (int)$row['id'],
            'name' => $row['name'],
        ];
    }
    return $out;
}

/**
 * Get the transaction type code used for PO receipts, reusing your existing helper.
 */
function inv_get_po_receipt_trx_code(PDO $pdo): string {
    if (function_exists('rcv_get_po_receipt_trx_code')) {
        return rcv_get_po_receipt_trx_code($pdo);
    }
    // Fallback, adjust if your codes differ
    return 'PO_RECEIPT';
}

// --- Handle Put-Away Save --------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['mode'] ?? '') === 'save_putaway_queue') {
    $trxIds      = $_POST['trx_id']        ?? [];
    $locationIds = $_POST['location_id']   ?? [];

    if (empty($trxIds)) {
        $errors[] = 'No rows selected for put-away.';
    }

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            foreach ($trxIds as $idx => $trxIdRaw) {
                $trxId = (int)$trxIdRaw;
                $locId = isset($locationIds[$idx]) ? (int)$locationIds[$idx] : 0;

                if ($trxId <= 0) {
                    continue;
                }

                // Require a location for any row we are actually updating
                if ($locId <= 0) {
                    // skip silently or collect error per row if desired
                    continue;
                }

                // Only update rows that are still unlocated (safety)
                $sqlUpd = "UPDATE inventory_transactions
                           SET location_id = :loc_id
                           WHERE id = :id
                             AND (location_id IS NULL OR location_id = 0)";
                $stUpd = $pdo->prepare($sqlUpd);
                $stUpd->execute([
                    ':loc_id' => $locId,
                    ':id'     => $trxId,
                ]);
            }

            $pdo->commit();
            $success_message = 'Put-away locations have been saved.';
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = 'Failed to save put-away: ' . $e->getMessage();
        }
    }
}

// --- Filters ----------------------------------------------------------

$filterWarehouseId = isset($_GET['warehouse_id']) ? (int)$_GET['warehouse_id'] : 0;
$search            = trim($_GET['q'] ?? '');

// --- Fetch Put-Away Queue --------------------------------------------

$trxTypeCode = inv_get_po_receipt_trx_code($pdo);

// Base SQL: all PO receipt transactions with no location
$sqlQueue = "
    SELECT
        it.id,
        it.item_id,
        it.warehouse_id,
        it.quantity,
        it.batch_number,
        it.expiry_date,
        it.transaction_date,
        it.source_document_id AS po_id,
        i.sku,
        i.name,
        w.name  AS warehouse_name,
        s.company_name AS supplier_name,
        po.po_number
    FROM inventory_transactions it
    JOIN items i       ON it.item_id = i.id
    JOIN warehouses w  ON it.warehouse_id = w.id
    LEFT JOIN purchase_orders po ON po.id = it.source_document_id
         AND it.source_document_type = 'PO'
    LEFT JOIN suppliers s ON s.id = i.supplier_id
    WHERE it.source_document_type = 'PO'
      AND it.transaction_type     = :trx_code
      AND (it.location_id IS NULL OR it.location_id = 0)
";

$params = [':trx_code' => $trxTypeCode];

if ($filterWarehouseId > 0) {
    $sqlQueue .= " AND it.warehouse_id = :wh_id";
    $params[':wh_id'] = $filterWarehouseId;
}

if ($search !== '') {
    $sqlQueue .= " AND (
        i.sku LIKE :q
        OR i.name LIKE :q
        OR po.po_number LIKE :q
        OR s.company_name LIKE :q
    )";
    $params[':q'] = '%' . $search . '%';
}

$sqlQueue .= " ORDER BY it.transaction_date ASC, it.id ASC";

$stQueue = $pdo->prepare($sqlQueue);
$stQueue->execute($params);
$rowsQueue = $stQueue->fetchAll(PDO::FETCH_ASSOC);

// Prepare warehouse list and locations map
$warehouses   = inv_fetch_warehouses($pdo);
$warehouseMap = [];
foreach ($warehouses as $wh) {
    $warehouseMap[(int)$wh['id']] = $wh['name'];
}

// Collect warehouse_ids present in the queue
$queueWarehouseIds = [];
foreach ($rowsQueue as $r) {
    $wid = (int)$r['warehouse_id'];
    $queueWarehouseIds[$wid] = true;
}
$locsByWarehouse = inv_fetch_locations_grouped($pdo, array_keys($queueWarehouseIds));

?>
<div class="max-w-7xl mx-auto px-4 md:px-6 py-4">
    <div class="flex items-center justify-between mb-4">
        <div>
            <div class="flex items-center gap-2">
                <i data-lucide="warehouse" class="w-5 h-5 text-slate-500"></i>
                <h1 class="text-xl font-semibold text-slate-800">
                    Put-Away Queue
                </h1>
            </div>
            <p class="text-xs text-slate-500 mt-1">
                Items received from POs that are accepted but not yet stored in a proper location.
            </p>
        </div>

        <div class="text-right">
            <?php $count = count($rowsQueue); ?>
            <div class="inline-flex items-center gap-2 rounded-full bg-slate-100 px-3 py-1 text-xs text-slate-700">
                <i data-lucide="alert-triangle" class="w-3 h-3"></i>
                <span><?= (int)$count ?> item<?= $count === 1 ? '' : 's' ?> awaiting put-away</span>
            </div>
        </div>
    </div>

    <?php if (!empty($errors)): ?>
        <div class="mb-3 rounded-md border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700">
            <strong class="block mb-1">Please fix the following:</strong>
            <ul class="list-disc list-inside space-y-0.5">
                <?php foreach ($errors as $err): ?>
                    <li><?= htmlspecialchars($err) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if (!empty($success_message)): ?>
        <div class="mb-3 rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs text-emerald-700">
            <i data-lucide="check-circle-2" class="inline-block w-4 h-4 mr-1"></i>
            <?= htmlspecialchars($success_message) ?>
        </div>
    <?php endif; ?>

    <!-- Filters -->
    <form method="get" class="mb-4 flex flex-col sm:flex-row gap-2 sm:items-end">
        <input type="hidden" name="section" value="inventory">
        <input type="hidden" name="sub" value="putaway">

        <div class="flex-1">
            <label class="block text-xs font-medium text-slate-600 mb-1">Warehouse</label>
            <select name="warehouse_id"
                    class="w-full border rounded-lg px-2 py-1.5 text-sm">
                <option value="0">All warehouses</option>
                <?php foreach ($warehouses as $wh): ?>
                    <option value="<?= (int)$wh['id'] ?>"
                        <?= $filterWarehouseId === (int)$wh['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($wh['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="flex-1">
            <label class="block text-xs font-medium text-slate-600 mb-1">Search</label>
            <input type="text"
                   name="q"
                   value="<?= htmlspecialchars($search) ?>"
                   class="w-full border rounded-lg px-2 py-1.5 text-sm"
                   placeholder="Search by SKU, item name, PO, supplier...">
        </div>

        <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">&nbsp;</label>
            <button type="submit" class="btn btn-sm btn-primary">
                <i data-lucide="search" class="w-4 h-4 mr-1"></i>
                Filter
            </button>
        </div>
    </form>

    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
        <?php if (empty($rowsQueue)): ?>
            <div class="px-4 py-6 text-sm text-slate-500">
                No items currently awaiting put-away. All received stock has assigned locations.
            </div>
        <?php else: ?>
            <form method="post">
                <input type="hidden" name="mode" value="save_putaway_queue">
                <div class="overflow-x-auto">
                    <table class="min-w-full text-xs">
                        <thead class="bg-slate-50 text-slate-600 uppercase tracking-wide text-[11px]">
                            <tr>
                                <th class="px-3 py-2 text-left">PO</th>
                                <th class="px-3 py-2 text-left">Item</th>
                                <th class="px-3 py-2 text-left">Warehouse</th>
                                <th class="px-3 py-2 text-right">Qty</th>
                                <th class="px-3 py-2 text-left">Batch / Expiry</th>
                                <th class="px-3 py-2 text-left">Received At</th>
                                <th class="px-3 py-2 text-left">Location</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <?php foreach ($rowsQueue as $idx => $row): ?>
                                <?php
                                    $wid = (int)$row['warehouse_id'];
                                    $locsForWh = $locsByWarehouse[$wid] ?? [];
                                ?>
                                <tr class="hover:bg-slate-50/60">
                                    <td class="px-3 py-1.5 align-top">
                                        <div class="font-medium text-[11px] text-slate-800">
                                            <?= htmlspecialchars($row['po_number'] ?? ('PO#' . $row['po_id'])) ?>
                                        </div>
                                        <?php if (!empty($row['supplier_name'])): ?>
                                            <div class="text-[11px] text-slate-500">
                                                <?= htmlspecialchars($row['supplier_name']) ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-3 py-1.5 align-top">
                                        <div class="font-medium text-[11px] text-slate-800">
                                            <?= htmlspecialchars($row['sku']) ?>
                                        </div>
                                        <div class="text-[11px] text-slate-500">
                                            <?= htmlspecialchars($row['name']) ?>
                                        </div>
                                        <input type="hidden" name="trx_id[<?= $idx ?>]" value="<?= (int)$row['id'] ?>">
                                    </td>
                                    <td class="px-3 py-1.5 align-top text-[11px] text-slate-700">
                                        <?= htmlspecialchars($row['warehouse_name']) ?>
                                    </td>
                                    <td class="px-3 py-1.5 align-top text-right text-[11px] text-slate-800">
                                        <?= number_format((float)$row['quantity'], 3) ?>
                                    </td>
                                    <td class="px-3 py-1.5 align-top text-[11px] text-slate-700">
                                        <?php if (!empty($row['batch_number'])): ?>
                                            <div>Batch: <?= htmlspecialchars($row['batch_number']) ?></div>
                                        <?php endif; ?>
                                        <?php if (!empty($row['expiry_date'])): ?>
                                            <div>Expiry: <?= htmlspecialchars($row['expiry_date']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-3 py-1.5 align-top text-[11px] text-slate-700 whitespace-nowrap">
                                        <?= htmlspecialchars($row['transaction_date']) ?>
                                    </td>
                                    <td class="px-3 py-1.5 align-top">
                                        <?php if (empty($locsForWh)): ?>
                                            <span class="text-[11px] text-amber-600">
                                                No locations configured for this warehouse
                                            </span>
                                        <?php else: ?>
                                            <select name="location_id[<?= $idx ?>]"
                                                    class="border rounded-lg px-2 py-1 text-[11px] w-full">
                                                <option value="0">Select location...</option>
                                                <?php foreach ($locsForWh as $loc): ?>
                                                    <option value="<?= (int)$loc['id'] ?>">
                                                        <?= htmlspecialchars($loc['name']) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <div class="flex justify-end px-4 py-3 border-t border-slate-100">
                    <button type="submit" class="btn btn-primary btn-sm">
                        <i data-lucide="save-all" class="w-4 h-4 mr-1"></i>
                        Save Put-Away
                    </button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>
