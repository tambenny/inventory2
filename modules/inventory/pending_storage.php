<?php
// Make sure config is loaded
require_once __DIR__ . '/../../config/config.php';

// Then your header/layout (if you are loading it here)
require_once __DIR__ . '/../../layout/header.php';

// Fetch pending storage rows
$sql = "
    SELECT 
        it.id AS transaction_id,
        it.item_id,
        it.warehouse_id,
        it.quantity AS pending_qty,
        it.transaction_date,
        it.batch_number,
        it.expiry_date,
        it.source_document_type,
        it.source_document_id,
        i.sku,
        i.name,
        i.cn_name,
        w.name AS warehouse_name
    FROM inventory_transactions it
    JOIN items i ON it.item_id = i.id
    JOIN warehouses w ON it.warehouse_id = w.id
    WHERE it.location_id IS NULL
      AND it.transaction_type = 'PO_RECEIPT'
    ORDER BY it.transaction_date ASC, i.name ASC
";

$st = $pdo->query($sql);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

// For navbar badge "Pending Storage (N)" you can re-use COUNT query based on same WHERE.
?>
<div class="p-6">
    <h1 class="text-2xl font-semibold mb-4">Pending Storage</h1>

    <?php if (empty($rows)): ?>
        <p class="text-slate-600">No items waiting for storage.</p>
    <?php else: ?>
        <div class="overflow-x-auto bg-white shadow-sm rounded-xl border border-slate-200">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-3 py-2 text-left">Date</th>
                        <th class="px-3 py-2 text-left">Item</th>
                        <th class="px-3 py-2 text-left">Warehouse</th>
                        <th class="px-3 py-2 text-right">Pending Qty</th>
                        <th class="px-3 py-2 text-left">Batch / Expiry</th>
                        <th class="px-3 py-2 text-left">Source</th>
                        <th class="px-3 py-2 text-center">Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr class="border-t border-slate-100 hover:bg-slate-50">
                        <td class="px-3 py-2">
                            <?= htmlspecialchars($row['transaction_date']) ?>
                        </td>
                        <td class="px-3 py-2">
                            <div class="font-medium">
                                <?= htmlspecialchars($row['sku']) ?> - <?= htmlspecialchars($row['name']) ?>
                            </div>
                            <?php if (!empty($row['cn_name'])): ?>
                                <div class="text-xs text-slate-500">
                                    <?= htmlspecialchars($row['cn_name']) ?>
                                </div>
                            <?php endif; ?>
                        </td>
                        <td class="px-3 py-2">
                            <?= htmlspecialchars($row['warehouse_name']) ?>
                        </td>
                        <td class="px-3 py-2 text-right">
                            <?= number_format($row['pending_qty'], 2) ?>
                        </td>
                        <td class="px-3 py-2">
                            <?php if ($row['batch_number']): ?>
                                Batch: <?= htmlspecialchars($row['batch_number']) ?><br>
                            <?php endif; ?>
                            <?php if ($row['expiry_date']): ?>
                                Exp: <?= htmlspecialchars($row['expiry_date']) ?>
                            <?php endif; ?>
                        </td>
                        <td class="px-3 py-2">
                            <?= htmlspecialchars($row['source_document_type']) ?> #<?= (int)$row['source_document_id'] ?>
                        </td>
                        <td class="px-3 py-2 text-center">
 <a href="index.php?section=inventory&sub=pending_storage_allocate&tx_id=<?= (int)$row['transaction_id'] ?>"
   class="...">
  Allocate Storage
</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
