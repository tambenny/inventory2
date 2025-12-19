<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../layout/header.php';

$txId = isset($_GET['tx_id']) ? (int)$_GET['tx_id'] : 0;
if ($txId <= 0) {
    die('Invalid transaction id');
}

// Load original transaction (must still be pending)
$stTx = $pdo->prepare("
    SELECT it.*, i.sku, i.name, i.cn_name, w.name AS warehouse_name
    FROM inventory_transactions it
    JOIN items i ON it.item_id = i.id
    JOIN warehouses w ON it.warehouse_id = w.id
    WHERE it.id = :id
      AND it.location_id IS NULL
");
$stTx->execute(['id' => $txId]);
$tx = $stTx->fetch(PDO::FETCH_ASSOC);

if (!$tx) {
    die('Pending storage transaction not found or already allocated.');
}

$pendingQty = (float)$tx['quantity'];

// Load locations for this warehouse (adjust to match your locations table)
$stLoc = $pdo->prepare("
    SELECT id, name
    FROM locations
    WHERE warehouse_id = :wh   
    ORDER BY name
");
$stLoc->execute(['wh' => $tx['warehouse_id']]);
$locations = $stLoc->fetchAll(PDO::FETCH_ASSOC);

// Handle POST (save allocation)
$errors = [];
$success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $locIds = $_POST['location_id'] ?? [];
    $qtys   = $_POST['qty'] ?? [];

    $rows = [];
    $sum  = 0.0;

    foreach ($locIds as $idx => $locId) {
        $locId = (int)$locId;
        $qty   = isset($qtys[$idx]) ? (float)$qtys[$idx] : 0.0;

        if ($locId <= 0 || $qty <= 0) {
            continue; // skip empty rows
        }

        $rows[] = [
            'location_id' => $locId,
            'qty' => $qty,
        ];
        $sum += $qty;
    }

    if (empty($rows)) {
        $errors[] = 'Please enter at least one location with a positive quantity.';
    }

    if ($sum <= 0) {
        $errors[] = 'Total allocated quantity must be greater than zero.';
    }

    if ($sum > $pendingQty + 0.0001) {
        $errors[] = 'Total allocated quantity cannot exceed pending quantity.';
    }

    // Allow partial allocation: if sum < pendingQty, remainder stays pending
    $allowPartial = true;
    if (!$allowPartial && abs($sum - $pendingQty) > 0.0001) {
        $errors[] = 'You must allocate the full pending quantity.';
    }

    if (empty($errors)) {
        // Do the split inside a transaction
        try {
            $pdo->beginTransaction();

            // Refresh the quantity from DB and ensure still pending (avoid race)
            $stCheck = $pdo->prepare("
                SELECT quantity
                FROM inventory_transactions
                WHERE id = :id AND location_id IS NULL
                FOR UPDATE
            ");
            $stCheck->execute(['id' => $txId]);
            $current = $stCheck->fetch(PDO::FETCH_ASSOC);
            if (!$current) {
                throw new Exception('Transaction already allocated by another user.');
            }
            $currentPending = (float)$current['quantity'];
            if (abs($currentPending - $pendingQty) > 0.0001) {
                // someone changed it
                $pendingQty = $currentPending;
            }

            $totalAlloc = $sum;

            if ($totalAlloc >= $pendingQty - 0.0001) {
                // Case A: full allocation (or tiny rounding difference)
                // 1) Use original row for first allocation
                $first = array_shift($rows);

                $stUpdate = $pdo->prepare("
                    UPDATE inventory_transactions
                    SET location_id = :loc_id,
                        quantity    = :qty,
                        remarks     = CONCAT(COALESCE(remarks, ''), ' | Split storage')
                    WHERE id = :id
                ");
                $stUpdate->execute([
                    'loc_id' => $first['location_id'],
                    'qty'    => $first['qty'],
                    'id'     => $txId,
                ]);

                // 2) Insert extra rows for remaining allocations
                if (!empty($rows)) {
                    $sqlInsert = "
                        INSERT INTO inventory_transactions (
                            item_id,
                            warehouse_id,
                            location_id,
                            transaction_date,
                            quantity,
                            uom_id,
                            unit_cost,
                            transaction_type,
                            source_document_type,
                            source_document_id,
                            batch_number,
                            expiry_date,
                            created_by,
                            remarks,
                            created_at
                        )
                        SELECT
                            item_id,
                            warehouse_id,
                            :loc_id,
                            transaction_date,
                            :qty,
                            uom_id,
                            unit_cost,
                            transaction_type,
                            source_document_type,
                            source_document_id,
                            batch_number,
                            expiry_date,
                            created_by,
                            CONCAT(COALESCE(remarks, ''), ' | Split storage'),
                            NOW()
                        FROM inventory_transactions
                        WHERE id = :id
                    ";
                    $stInsert = $pdo->prepare($sqlInsert);

                    foreach ($rows as $rowAlloc) {
                        $stInsert->execute([
                            'loc_id' => $rowAlloc['location_id'],
                            'qty'    => $rowAlloc['qty'],
                            'id'     => $txId,
                        ]);
                    }
                }

            } else {
                // Case B: partial allocation (sum < pendingQty)
                // 1) Shrink original pending row to remaining quantity (still location_id NULL)
                $remaining = $pendingQty - $totalAlloc;

                $stUpdatePending = $pdo->prepare("
                    UPDATE inventory_transactions
                    SET quantity = :remaining
                    WHERE id = :id
                ");
                $stUpdatePending->execute([
                    'remaining' => $remaining,
                    'id'        => $txId,
                ]);

                // 2) Insert new rows for allocated quantities (each with a real location)
                $sqlInsert = "
                    INSERT INTO inventory_transactions (
                        item_id,
                        warehouse_id,
                        location_id,
                        transaction_date,
                        quantity,
                        uom_id,
                        unit_cost,
                        transaction_type,
                        source_document_type,
                        source_document_id,
                        batch_number,
                        expiry_date,
                        created_by,
                        remarks,
                        created_at
                    )
                    SELECT
                        item_id,
                        warehouse_id,
                        :loc_id,
                        transaction_date,
                        :qty,
                        uom_id,
                        unit_cost,
                        transaction_type,
                        source_document_type,
                        source_document_id,
                        batch_number,
                        expiry_date,
                        created_by,
                        CONCAT(COALESCE(remarks, ''), ' | Partial storage'),
                        NOW()
                    FROM inventory_transactions
                    WHERE id = :id
                ";
                $stInsert = $pdo->prepare($sqlInsert);

                foreach ($rows as $rowAlloc) {
                    $stInsert->execute([
                        'loc_id' => $rowAlloc['location_id'],
                        'qty'    => $rowAlloc['qty'],
                        'id'     => $txId,
                    ]);
                }
            }

            $pdo->commit();
            $success = true;

            // Redirect back to Pending Storage list
            header('Location: index.php?section=inventory&sub=pending_storage&msg=allocated');
            exit;

        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = 'Error saving allocation: ' . $e->getMessage();
        }
    }
}
?>

<div class="p-6">
    <h1 class="text-2xl font-semibold mb-4">Allocate Storage</h1>

    <div class="mb-4 p-4 bg-slate-50 border border-slate-200 rounded-xl">
        <div class="font-medium">
            Item: <?= htmlspecialchars($tx['sku']) ?> - <?= htmlspecialchars($tx['name']) ?>
        </div>
        <?php if (!empty($tx['cn_name'])): ?>
            <div class="text-sm text-slate-600">
                <?= htmlspecialchars($tx['cn_name']) ?>
            </div>
        <?php endif; ?>
        <div class="text-sm text-slate-600 mt-2">
            Warehouse: <?= htmlspecialchars($tx['warehouse_name']) ?><br>
            Pending Qty: <span id="pending-qty"><?= number_format($pendingQty, 2) ?></span>
            <?php if ($tx['batch_number']): ?>
                <br>Batch: <?= htmlspecialchars($tx['batch_number']) ?>
            <?php endif; ?>
            <?php if ($tx['expiry_date']): ?>
                <br>Expiry: <?= htmlspecialchars($tx['expiry_date']) ?>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!empty($errors)): ?>
        <div class="mb-4 p-3 bg-red-50 border border-red-200 text-red-700 rounded">
            <ul class="list-disc list-inside text-sm">
                <?php foreach ($errors as $err): ?>
                    <li><?= htmlspecialchars($err) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <form method="post" class="space-y-4" id="allocation-form">
        <div class="overflow-x-auto bg-white border border-slate-200 rounded-xl">
            <table class="min-w-full text-sm" id="alloc-table">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-3 py-2 text-left">Location</th>
                        <th class="px-3 py-2 text-right">Quantity</th>
                        <th class="px-3 py-2 text-center">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <tr class="alloc-row">
                        <td class="px-3 py-2">
<select name="location_id[]" class="border rounded px-2 py-1 w-full">
    <option value="">-- Select location --</option>
    <?php foreach ($locations as $loc): ?>
        <option value="<?= (int)$loc['id'] ?>">
            <?= htmlspecialchars($loc['name']) ?>
        </option>
    <?php endforeach; ?>
</select>


                        </td>
                        <td class="px-3 py-2">
                            <input type="number" step="0.001" min="0" name="qty[]" 
                                   class="border rounded px-2 py-1 w-32 text-right alloc-qty"
                                   placeholder="0.000">
                        </td>
                        <td class="px-3 py-2 text-center">
                            <button type="button" class="remove-row text-xs text-red-600">
                                Remove
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="flex items-center justify-between text-sm">
            <div>
                <button type="button" id="add-row"
                        class="px-3 py-1 border rounded-lg hover:bg-slate-100">
                    + Add location row
                </button>
            </div>
            <div class="text-right">
                <div>Allocated total: <span id="allocated-total">0.000</span></div>
                <div>Remaining: <span id="remaining-total"><?= number_format($pendingQty, 3) ?></span></div>
            </div>
        </div>

        <div class="flex gap-3 mt-4">
            <button type="submit"
                    class="px-4 py-2 bg-sky-600 text-white rounded-lg hover:bg-sky-700">
                Save allocation
            </button>
            <a href="pending_storage.php" class="px-4 py-2 border rounded-lg hover:bg-slate-100">
                Cancel
            </a>
        </div>
    </form>
</div>

<script>
(function() {
    function recalcTotals() {
        var rows = document.querySelectorAll('.alloc-qty');
        var total = 0;
        rows.forEach(function(input) {
            var v = parseFloat(input.value);
            if (!isNaN(v) && v > 0) {
                total += v;
            }
        });
        var pending = parseFloat(<?= json_encode($pendingQty) ?>);
        var remaining = pending - total;

        document.getElementById('allocated-total').textContent = total.toFixed(3);
        document.getElementById('remaining-total').textContent = remaining.toFixed(3);
    }

    document.getElementById('add-row').addEventListener('click', function() {
        var tbody = document.querySelector('#alloc-table tbody');
        var first = document.querySelector('#alloc-table tbody tr.alloc-row');
        var clone = first.cloneNode(true);

        // reset values
        clone.querySelector('select').selectedIndex = 0;
        var qtyInput = clone.querySelector('.alloc-qty');
        qtyInput.value = '';

        tbody.appendChild(clone);
    });

    document.addEventListener('click', function(e) {
        if (e.target.classList.contains('remove-row')) {
            var rows = document.querySelectorAll('#alloc-table tbody tr.alloc-row');
            if (rows.length > 1) {
                e.target.closest('tr').remove();
                recalcTotals();
            }
        }
    });

    document.addEventListener('input', function(e) {
        if (e.target.classList.contains('alloc-qty')) {
            recalcTotals();
        }
    });

    recalcTotals();
})();
</script>

<?php require_once __DIR__ . '/../../layout/footer.php'; ?>
