<?php
// modules/inventory/pending_storage_allocate.php

// Load config + DB (index.php already sets $section, $sub, etc.)
require_once __DIR__ . '/../../config/config.php';

// Handle routing params
$txId = isset($_GET['tx_id']) ? (int)$_GET['tx_id'] : 0;
if ($txId <= 0) {
    die('Invalid transaction id.');
}

$errors  = [];
$success = false;

// Load the original pending transaction (must still be location_id IS NULL)
$stTx = $pdo->prepare("
    SELECT it.*,
           i.sku,
           i.name,
           i.cn_name,
           w.name AS warehouse_name
    FROM inventory_transactions it
    JOIN items      i ON it.item_id     = i.id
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

// Load locations for this warehouse
$stLoc = $pdo->prepare("
    SELECT id, name
    FROM locations
    WHERE warehouse_id = :wh
    ORDER BY name
");
$stLoc->execute(['wh' => $tx['warehouse_id']]);
$locations = $stLoc->fetchAll(PDO::FETCH_ASSOC);

// Process POST (save allocation) BEFORE sending any HTML
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $locIds = $_POST['location_id'] ?? [];
    $qtys   = $_POST['qty'] ?? [];

    $rows = [];
    $sum  = 0.0;

    foreach ($locIds as $idx => $locId) {
        $locId = (int)$locId;
        $qty   = isset($qtys[$idx]) ? (float)$qtys[$idx] : 0.0;

        if ($locId <= 0 || $qty <= 0) {
            continue; // skip invalid rows
        }

        $rows[] = [
            'location_id' => $locId,
            'qty'         => $qty,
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

    // Allow partial allocation: sum can be < pendingQty
    $allowPartial = true;
    if (!$allowPartial && abs($sum - $pendingQty) > 0.0001) {
        $errors[] = 'You must allocate the full pending quantity.';
    }

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            // Re-check the current pending row with a lock
            $stCheck = $pdo->prepare("
                SELECT quantity
                FROM inventory_transactions
                WHERE id = :id
                  AND location_id IS NULL
                FOR UPDATE
            ");
            $stCheck->execute(['id' => $txId]);
            $current = $stCheck->fetch(PDO::FETCH_ASSOC);

            if (!$current) {
                throw new Exception('This transaction was already allocated by another user.');
            }

            $currentPending = (float)$current['quantity'];
            // If changed, use the latest quantity
            $pendingQty = $currentPending;

            $totalAlloc = $sum;

            if ($totalAlloc >= $pendingQty - 0.0001) {
                // CASE A: Full allocation (allocate all pending quantity)

                // Use the first row to update the original transaction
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

                // Insert additional rows for remaining allocations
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
                // CASE B: Partial allocation (some qty remains pending)

                $remaining = $pendingQty - $totalAlloc;

                // 1) Shrink original row to remaining qty, still pending (location_id NULL)
                $stUpdatePending = $pdo->prepare("
                    UPDATE inventory_transactions
                    SET quantity = :remaining
                    WHERE id = :id
                ");
                $stUpdatePending->execute([
                    'remaining' => $remaining,
                    'id'        => $txId,
                ]);

                // 2) Insert allocated rows with real locations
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

            // Redirect back to Pending Storage list via router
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

// At this point, either it's a GET, or POST with validation errors.
// Now include the layout and render the page.
require_once __DIR__ . '/../../layout/header.php';
?>
<main class="p-4 md:p-6 space-y-4">
  <div class="flex items-center justify-between gap-2">
    <h1 class="text-xl md:text-2xl font-semibold text-slate-800">
      Allocate Storage
    </h1>
    <a href="index.php?section=inventory&sub=pending_storage"
       class="text-sm px-3 py-1 border rounded-lg hover:bg-slate-100">
      Back to Pending Storage
    </a>
  </div>

  <!-- Item summary -->
  <div class="bg-white border border-slate-200 rounded-xl p-4 shadow-sm">
    <div class="font-medium text-slate-800">
      Item: <?= htmlspecialchars($tx['sku']) ?> - <?= htmlspecialchars($tx['name']) ?>
    </div>
    <?php if (!empty($tx['cn_name'])): ?>
      <div class="text-sm text-slate-600">
        <?= htmlspecialchars($tx['cn_name']) ?>
      </div>
    <?php endif; ?>
    <div class="mt-2 text-sm text-slate-600 space-y-1">
      <div>Warehouse: <?= htmlspecialchars($tx['warehouse_name']) ?></div>
      <div>Pending quantity: <strong><?= number_format($pendingQty, 3) ?></strong></div>
      <?php if (!empty($tx['batch_number'])): ?>
        <div>Batch: <?= htmlspecialchars($tx['batch_number']) ?></div>
      <?php endif; ?>
      <?php if (!empty($tx['expiry_date'])): ?>
        <div>Expiry: <?= htmlspecialchars($tx['expiry_date']) ?></div>
      <?php endif; ?>
      <div>Transaction date: <?= htmlspecialchars($tx['transaction_date']) ?></div>
    </div>
  </div>

  <!-- Errors -->
  <?php if (!empty($errors)): ?>
    <div class="bg-red-50 border border-red-200 text-red-700 rounded-xl p-3 text-sm">
      <ul class="list-disc list-inside">
        <?php foreach ($errors as $err): ?>
          <li><?= htmlspecialchars($err) ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
  <?php endif; ?>

  <!-- Allocation form -->
  <form method="post" class="space-y-4" id="allocation-form">
    <div class="bg-white border border-slate-200 rounded-xl shadow-sm overflow-x-auto">
      <table class="min-w-full text-sm" id="alloc-table">
        <thead class="bg-slate-50">
          <tr>
            <th class="px-3 py-2 text-left">Location</th>
            <th class="px-3 py-2 text-right">Quantity</th>
            <th class="px-3 py-2 text-center">Action</th>
          </tr>
        </thead>
        <tbody>
          <tr class="alloc-row border-t border-slate-100">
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
                     class="border rounded px-2 py-1 w-28 text-right alloc-qty"
                     placeholder="0.000">
            </td>
            <td class="px-3 py-2 text-center">
              <button type="button" class="text-xs text-red-600 remove-row">
                Remove
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-3 text-sm">
      <button type="button" id="add-row"
              class="px-3 py-1 border rounded-lg hover:bg-slate-100 w-fit">
        + Add location row
      </button>
      <div class="text-right space-y-1">
        <div>Allocated total: <span id="allocated-total">0.000</span></div>
        <div>Remaining: <span id="remaining-total"><?= number_format($pendingQty, 3) ?></span></div>
      </div>
    </div>

    <div class="flex gap-3">
      <button type="submit"
              class="px-4 py-2 bg-sky-600 text-white rounded-lg hover:bg-sky-700 text-sm">
        Save allocation
      </button>
      <a href="index.php?section=inventory&sub=pending_storage"
         class="px-4 py-2 border rounded-lg hover:bg-slate-100 text-sm">
        Cancel
      </a>
    </div>
  </form>
</main>

<script>
(function() {
  function recalcTotals() {
    var inputs = document.querySelectorAll('.alloc-qty');
    var total = 0;
    inputs.forEach(function(input) {
      var v = parseFloat(input.value);
      if (!isNaN(v) && v > 0) {
        total += v;
      }
    });
    var pending = parseFloat(<?= json_encode($pendingQty) ?>);
    var remaining = pending - total;

    var allocSpan = document.getElementById('allocated-total');
    var remainSpan = document.getElementById('remaining-total');

    if (allocSpan)  allocSpan.textContent  = total.toFixed(3);
    if (remainSpan) remainSpan.textContent = remaining.toFixed(3);
  }

  var addBtn = document.getElementById('add-row');
  if (addBtn) {
    addBtn.addEventListener('click', function() {
      var tbody = document.querySelector('#alloc-table tbody');
      var firstRow = document.querySelector('#alloc-table tbody tr.alloc-row');
      if (!tbody || !firstRow) return;

      var clone = firstRow.cloneNode(true);
      // reset select + qty
      var sel = clone.querySelector('select');
      var qty = clone.querySelector('.alloc-qty');
      if (sel) sel.selectedIndex = 0;
      if (qty) qty.value = '';

      tbody.appendChild(clone);
    });
  }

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

  // Initial calculation
  recalcTotals();
})();
</script>

<?php
require_once __DIR__ . '/../../layout/footer.php';
