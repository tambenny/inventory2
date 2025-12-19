<?php
// modules/procurement/purchase_orders.php
// Assumes: $pdo, $CSRF, g(), p(), redirect() already available (same as suppliers.php / items.php)

$action  = g('action', 'list');
$poId    = (int)g('id', 0);

// --- Helpers ---------------------------------------------------------------

function po_status_badge(string $status): string {
    $status = strtolower(trim($status));
    $class  = 'bg-slate-100 text-slate-700';

    if (in_array($status, ['draft'])) {
        $class = 'bg-slate-100 text-slate-700';
    } elseif (in_array($status, ['submitted', 'approved'])) {
        $class = 'bg-emerald-100 text-emerald-700';
    } elseif (in_array($status, ['partial', 'receiving'])) {
        $class = 'bg-amber-100 text-amber-700';
    } elseif (in_array($status, ['closed'])) {
        $class = 'bg-blue-100 text-blue-700';
    } elseif (in_array($status, ['cancelled'])) {
        $class = 'bg-rose-100 text-rose-700';
    }

    return sprintf(
        '<span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium %s">%s</span>',
        $class,
        htmlspecialchars(ucfirst($status), ENT_QUOTES, 'UTF-8')
    );
}

// --- Load reference data for UI (suppliers, items) -------------------------
// You can optimize / cache this later.

$suppliers = [];
$items     = [];

try {
    $stmt = $pdo->query("
        SELECT id, company_name, main_phone, category, status
        FROM suppliers
        WHERE (deleted_at IS NULL OR deleted_at = '0000-00-00 00:00:00')
          AND status <> 'inactive'
        ORDER BY company_name ASC
    ");
    $suppliers = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Exception $e) {
    $suppliers = [];
}

try {
    $stmt = $pdo->query("
        SELECT id, sku, name, cn_name, uom, cost, supplier_id, category
        FROM items
        WHERE (deleted_at IS NULL OR deleted_at = '0000-00-00 00:00:00')
          AND (is_active IS NULL OR is_active = 1)
        ORDER BY name ASC
        LIMIT 1000
    ");
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Exception $e) {
    $items = [];
}

// --- Stub: PO data (replace with real queries) -----------------------------
$currentPo   = null;
$poItems     = [];
$poList      = [];

// TODO: Replace this stub with real SELECT from purchase_orders + purchase_order_items
if ($action === 'view' || $action === 'edit') {
    // Example stub current PO
    $currentPo = [
        'id'            => $poId,
        'po_number'     => 'PO-2025-0001',
        'supplier_id'   => $suppliers[0]['id'] ?? null,
        'supplier_name' => $suppliers[0]['company_name'] ?? 'Sample Supplier',
        'status'        => 'draft',
        'po_date'       => date('Y-m-d'),
        'expected_date' => date('Y-m-d', strtotime('+7 days')),
        'subtotal'      => 100.00,
        'tax'           => 13.00,
        'total'         => 113.00,
        'notes'         => 'Sample notes for layout only.',
        'payment_terms' => 'Net 30',
    ];

    $poItems = [
        [
            'item_id'   => $items[0]['id'] ?? null,
            'sku'       => $items[0]['sku'] ?? 'SKU-001',
            'name'      => $items[0]['name'] ?? 'Sample Item',
            'uom'       => $items[0]['uom'] ?? 'EA',
            'qty'       => 10,
            'cost'      => $items[0]['cost'] ?? 5.00,
            'total'     => 50.00,
        ],
    ];
}

if ($action === 'list') {
    // Example stub list; replace with SELECT from purchase_orders joined with suppliers
    $poList = [
        [
            'id'          => 1,
            'po_number'   => 'PO-2025-0001',
            'supplier'    => 'Sample Supplier A',
            'status'      => 'draft',
            'po_date'     => '2025-01-15',
            'expected'    => '2025-01-20',
            'total'       => 256.40,
        ],
        [
            'id'          => 2,
            'po_number'   => 'PO-2025-0002',
            'supplier'    => 'Sample Supplier B',
            'status'      => 'approved',
            'po_date'     => '2025-01-18',
            'expected'    => '2025-01-22',
            'total'       => 640.00,
        ],
    ];
}

?>
<div class="space-y-4">

  <!-- Header / Actions -->
  <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-3">
    <div>
      <h1 class="text-lg font-semibold text-slate-900 flex items-center gap-2">
        <i data-lucide="file-text" class="w-5 h-5 text-slate-500"></i>
        Purchase Orders
      </h1>
      <p class="text-xs text-slate-500">
        Create, track and receive purchase orders from your approved suppliers.
      </p>
    </div>

    <div class="flex items-center gap-2 text-xs">
      <?php if ($action === 'list'): ?>
        <a href="?section=procurement&sub=purchase_orders&action=create"
           class="inline-flex items-center gap-1 rounded-md bg-slate-900 text-white px-3 py-1.5 hover:bg-slate-800">
          <i data-lucide="plus" class="w-4 h-4"></i>
          New PO
        </a>
      <?php else: ?>
        <a href="?section=procurement&sub=purchase_orders"
           class="inline-flex items-center gap-1 rounded-md border border-slate-300 px-3 py-1.5 hover:bg-slate-50">
          <i data-lucide="chevron-left" class="w-4 h-4"></i>
          Back to list
        </a>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($action === 'list'): ?>
    <!-- PO List / Filters -->
    <div class="card border border-slate-200 rounded-xl p-4 md:p-5">
      <form method="get" class="mb-4">
        <input type="hidden" name="section" value="procurement">
        <input type="hidden" name="sub" value="purchase_orders">
        <div class="grid grid-cols-1 md:grid-cols-4 gap-3 text-xs">
          <div>
            <label class="block text-slate-500 mb-1">Search</label>
            <input type="text"
                   name="q"
                   value="<?= htmlspecialchars(g('q', ''), ENT_QUOTES, 'UTF-8') ?>"
                   class="w-full rounded-md border border-slate-300 px-2 py-1.5 text-xs"
                   placeholder="PO number or supplier...">
          </div>
          <div>
            <label class="block text-slate-500 mb-1">Supplier</label>
            <select name="supplier_id"
                    class="w-full rounded-md border border-slate-300 px-2 py-1.5 text-xs">
              <option value="">All suppliers</option>
              <?php foreach ($suppliers as $s): ?>
                <option value="<?= (int)$s['id'] ?>"
                  <?= (string)g('supplier_id','') === (string)$s['id'] ? 'selected' : '' ?>>
                  <?= htmlspecialchars($s['company_name'], ENT_QUOTES, 'UTF-8') ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label class="block text-slate-500 mb-1">Status</label>
            <select name="status"
                    class="w-full rounded-md border border-slate-300 px-2 py-1.5 text-xs">
              <option value="">All</option>
              <?php foreach (['draft','submitted','approved','partial','received','closed','cancelled'] as $st): ?>
                <option value="<?= $st ?>" <?= g('status','') === $st ? 'selected' : '' ?>>
                  <?= ucfirst($st) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="flex items-end gap-2">
            <button type="submit"
                    class="inline-flex items-center justify-center rounded-md bg-slate-900 text-white px-3 py-1.5 text-xs hover:bg-slate-800">
              <i data-lucide="filter" class="w-3 h-3 mr-1"></i> Filter
            </button>
            <a href="?section=procurement&sub=purchase_orders"
               class="inline-flex items-center justify-center rounded-md border border-slate-300 px-3 py-1.5 text-xs hover:bg-slate-50">
              Clear
            </a>
          </div>
        </div>
      </form>

      <div class="overflow-x-auto">
        <table class="min-w-full text-xs border-separate border-spacing-y-1">
          <thead>
            <tr class="text-left text-[11px] uppercase tracking-wide text-slate-500">
              <th class="px-2 py-1.5">PO #</th>
              <th class="px-2 py-1.5">Supplier</th>
              <th class="px-2 py-1.5">PO Date</th>
              <th class="px-2 py-1.5">Expected</th>
              <th class="px-2 py-1.5">Status</th>
              <th class="px-2 py-1.5 text-right">Total</th>
              <th class="px-2 py-1.5 text-center">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($poList)): ?>
              <tr>
                <td colspan="7" class="px-2 py-4 text-center text-slate-400">
                  No purchase orders yet.
                </td>
              </tr>
            <?php else: ?>
              <?php foreach ($poList as $row): ?>
                <tr class="bg-white hover:bg-slate-50 rounded-lg shadow-sm">
                  <td class="px-2 py-1.5 align-middle">
                    <span class="font-mono text-xs text-slate-900">
                      <?= htmlspecialchars($row['po_number'], ENT_QUOTES, 'UTF-8') ?>
                    </span>
                  </td>
                  <td class="px-2 py-1.5 align-middle">
                    <div class="text-slate-900 text-xs">
                      <?= htmlspecialchars($row['supplier'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                  </td>
                  <td class="px-2 py-1.5 align-middle text-slate-600">
                    <?= htmlspecialchars($row['po_date'], ENT_QUOTES, 'UTF-8') ?>
                  </td>
                  <td class="px-2 py-1.5 align-middle text-slate-600">
                    <?= htmlspecialchars($row['expected'], ENT_QUOTES, 'UTF-8') ?>
                  </td>
                  <td class="px-2 py-1.5 align-middle">
                    <?= po_status_badge($row['status']) ?>
                  </td>
                  <td class="px-2 py-1.5 align-middle text-right font-semibold text-slate-900">
                    <?= number_format((float)$row['total'], 2) ?>
                  </td>
                  <td class="px-2 py-1.5 align-middle text-center">
                    <div class="inline-flex items-center gap-1">
                      <a href="?section=procurement&sub=purchase_orders&action=view&id=<?= (int)$row['id'] ?>"
                         class="inline-flex items-center justify-center rounded-md border border-slate-200 bg-white px-2 py-1 hover:bg-slate-50"
                         title="View">
                        <i data-lucide="eye" class="w-3.5 h-3.5 text-slate-500"></i>
                      </a>
                      <a href="?section=procurement&sub=purchase_orders&action=edit&id=<?= (int)$row['id'] ?>"
                         class="inline-flex items-center justify-center rounded-md border border-slate-200 bg-white px-2 py-1 hover:bg-slate-50"
                         title="Edit">
                        <i data-lucide="pencil" class="w-3.5 h-3.5 text-slate-500"></i>
                      </a>
                    </div>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

  <?php else: ?>
    <!-- Create / Edit / View PO -->
    <?php
      $isView = ($action === 'view');
      $isEdit = ($action === 'edit');
      $isCreate = ($action === 'create');
    ?>
    <div class="card border border-slate-200 rounded-xl p-4 md:p-5">
      <div class="flex flex-col md:flex-row md:items-start md:justify-between gap-4 mb-4">
        <div>
          <div class="text-xs uppercase tracking-wide text-slate-400 mb-1">
            <?= $isCreate ? 'New Purchase Order' : 'Purchase Order' ?>
          </div>
          <div class="flex items-center gap-2">
            <div class="text-sm font-semibold text-slate-900">
              <?= htmlspecialchars($currentPo['po_number'] ?? 'Draft', ENT_QUOTES, 'UTF-8') ?>
            </div>
            <?php if (!empty($currentPo['status'])): ?>
              <?= po_status_badge($currentPo['status']) ?>
            <?php endif; ?>
          </div>
        </div>
        <?php if (!$isView): ?>
          <div class="flex items-center gap-2 text-xs">
            <button type="button"
                    form="po-form"
                    onclick="document.getElementById('po-form').submit();"
                    class="inline-flex items-center gap-1 rounded-md bg-slate-900 text-white px-3 py-1.5 hover:bg-slate-800">
              <i data-lucide="save" class="w-3.5 h-3.5"></i>
              Save Changes
            </button>
          </div>
        <?php endif; ?>
      </div>

      <form id="po-form" method="post" action="?section=procurement&sub=purchase_orders&action=<?= $isEdit ? 'update' : 'store' ?>">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF, ENT_QUOTES, 'UTF-8') ?>">
        <?php if ($isEdit): ?>
          <input type="hidden" name="po_id" value="<?= (int)($currentPo['id'] ?? 0) ?>">
        <?php endif; ?>

        <!-- PO Header -->
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4 text-xs mb-4">
          <div class="space-y-2">
            <div>
              <label class="block text-slate-500 mb-1">Supplier</label>
              <select name="supplier_id"
                      class="w-full rounded-md border border-slate-300 px-2 py-1.5 text-xs <?= $isView ? 'bg-slate-50 pointer-events-none' : '' ?>"
                      <?= $isView ? 'disabled' : '' ?>>
                <option value="">Select supplier...</option>
                <?php foreach ($suppliers as $s): ?>
                  <option value="<?= (int)$s['id'] ?>"
                    <?= (!empty($currentPo['supplier_id']) && (int)$currentPo['supplier_id'] === (int)$s['id']) ? 'selected' : '' ?>>
                    <?= htmlspecialchars($s['company_name'], ENT_QUOTES, 'UTF-8') ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div>
              <label class="block text-slate-500 mb-1">PO Date</label>
              <input type="date"
                     name="po_date"
                     value="<?= htmlspecialchars($currentPo['po_date'] ?? date('Y-m-d'), ENT_QUOTES, 'UTF-8') ?>"
                     class="w-full rounded-md border border-slate-300 px-2 py-1.5 text-xs <?= $isView ? 'bg-slate-50 pointer-events-none' : '' ?>"
                     <?= $isView ? 'readonly' : '' ?>>
            </div>
            <div>
              <label class="block text-slate-500 mb-1">Expected Date</label>
              <input type="date"
                     name="expected_date"
                     value="<?= htmlspecialchars($currentPo['expected_date'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                     class="w-full rounded-md border border-slate-300 px-2 py-1.5 text-xs <?= $isView ? 'bg-slate-50 pointer-events-none' : '' ?>"
                     <?= $isView ? 'readonly' : '' ?>>
            </div>
          </div>

          <div class="space-y-2">
            <div>
              <label class="block text-slate-500 mb-1">Payment Terms</label>
              <input type="text"
                     name="payment_terms"
                     value="<?= htmlspecialchars($currentPo['payment_terms'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                     class="w-full rounded-md border border-slate-300 px-2 py-1.5 text-xs <?= $isView ? 'bg-slate-50 pointer-events-none' : '' ?>"
                     <?= $isView ? 'readonly' : '' ?>
                     placeholder="Net 30, COD, etc.">
            </div>
            <div>
              <label class="block text-slate-500 mb-1">Status</label>
              <select name="status"
                      class="w-full rounded-md border border-slate-300 px-2 py-1.5 text-xs <?= $isView ? 'bg-slate-50 pointer-events-none' : '' ?>"
                      <?= $isView ? 'disabled' : '' ?>>
                <?php foreach (['draft','submitted','approved','partial','received','closed','cancelled'] as $st): ?>
                  <option value="<?= $st ?>" <?= (!empty($currentPo['status']) && $currentPo['status'] === $st) ? 'selected' : '' ?>>
                    <?= ucfirst($st) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>

          <div class="space-y-2">
            <div>
              <label class="block text-slate-500 mb-1">Notes</label>
              <textarea name="notes"
                        rows="4"
                        class="w-full rounded-md border border-slate-300 px-2 py-1.5 text-xs <?= $isView ? 'bg-slate-50 pointer-events-none' : '' ?>"
                        <?= $isView ? 'readonly' : '' ?>
                        placeholder="Special instructions, shipping notes, etc."><?= htmlspecialchars($currentPo['notes'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
            </div>
          </div>
        </div>

        <!-- PO Line Items -->
        <div class="border border-slate-200 rounded-lg mb-4">
          <div class="flex items-center justify-between px-3 py-2 border-b border-slate-200">
            <div class="text-xs font-semibold text-slate-700 flex items-center gap-2">
              <i data-lucide="package" class="w-4 h-4 text-slate-500"></i>
              Line Items
            </div>
            <?php if (!$isView): ?>
              <button type="button"
                      id="po-add-row"
                      class="inline-flex items-center gap-1 rounded-md border border-slate-300 px-2 py-1 text-[11px] hover:bg-slate-50">
                <i data-lucide="plus" class="w-3.5 h-3.5"></i>
                Add Item
              </button>
            <?php endif; ?>
          </div>

          <div class="overflow-x-auto">
            <table class="min-w-full text-xs">
              <thead class="bg-slate-50 border-b border-slate-200">
                <tr class="text-left text-[11px] uppercase tracking-wide text-slate-500">
                  <th class="px-2 py-1.5">Item</th>
                  <th class="px-2 py-1.5">SKU</th>
                  <th class="px-2 py-1.5 text-right">Qty</th>
                  <th class="px-2 py-1.5">UOM</th>
                  <th class="px-2 py-1.5 text-right">Cost</th>
                  <th class="px-2 py-1.5 text-right">Line Total</th>
                  <?php if (!$isView): ?>
                    <th class="px-2 py-1.5 text-center">Actions</th>
                  <?php endif; ?>
                </tr>
              </thead>
              <tbody id="po-items-body">
                <?php if (empty($poItems) && $isCreate): ?>
                  <!-- one empty row initially -->
                <?php endif; ?>

                <?php foreach ($poItems as $idx => $li): ?>
                  <tr class="border-b border-slate-100">
                    <td class="px-2 py-1.5 align-middle w-[220px]">
                      <select name="items[<?= $idx ?>][item_id]"
                              class="w-full rounded-md border border-slate-300 px-2 py-1 text-xs <?= $isView ? 'bg-slate-50 pointer-events-none' : '' ?>"
                              <?= $isView ? 'disabled' : '' ?>>
                        <option value="">Select item...</option>
                        <?php foreach ($items as $it): ?>
                          <option value="<?= (int)$it['id'] ?>"
                            <?= (int)$li['item_id'] === (int)$it['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($it['name'] . ' (' . $it['sku'] . ')', ENT_QUOTES, 'UTF-8') ?>
                          </option>
                        <?php endforeach; ?>
                      </select>
                    </td>
                    <td class="px-2 py-1.5 align-middle">
                      <input type="text"
                             name="items[<?= $idx ?>][sku]"
                             value="<?= htmlspecialchars($li['sku'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                             class="w-full rounded-md border border-slate-300 px-2 py-1 text-xs bg-slate-50"
                             readonly>
                    </td>
                    <td class="px-2 py-1.5 align-middle text-right">
                      <input type="number"
                             step="0.01"
                             min="0"
                             name="items[<?= $idx ?>][qty]"
                             value="<?= htmlspecialchars($li['qty'] ?? 0, ENT_QUOTES, 'UTF-8') ?>"
                             class="w-20 rounded-md border border-slate-300 px-2 py-1 text-xs text-right <?= $isView ? 'bg-slate-50 pointer-events-none' : '' ?>"
                             <?= $isView ? 'readonly' : '' ?>>
                    </td>
                    <td class="px-2 py-1.5 align-middle">
                      <input type="text"
                             name="items[<?= $idx ?>][uom]"
                             value="<?= htmlspecialchars($li['uom'] ?? 'EA', ENT_QUOTES, 'UTF-8') ?>"
                             class="w-16 rounded-md border border-slate-300 px-2 py-1 text-xs <?= $isView ? 'bg-slate-50 pointer-events-none' : '' ?>"
                             <?= $isView ? 'readonly' : '' ?>>
                    </td>
                    <td class="px-2 py-1.5 align-middle text-right">
                      <input type="number"
                             step="0.01"
                             min="0"
                             name="items[<?= $idx ?>][cost]"
                             value="<?= htmlspecialchars($li['cost'] ?? 0, ENT_QUOTES, 'UTF-8') ?>"
                             class="w-24 rounded-md border border-slate-300 px-2 py-1 text-xs text-right <?= $isView ? 'bg-slate-50 pointer-events-none' : '' ?>"
                             <?= $isView ? 'readonly' : '' ?>>
                    </td>
                    <td class="px-2 py-1.5 align-middle text-right">
                      <input type="text"
                             name="items[<?= $idx ?>][total]"
                             value="<?= htmlspecialchars(number_format((float)($li['total'] ?? 0), 2), ENT_QUOTES, 'UTF-8') ?>"
                             class="w-24 rounded-md border border-slate-100 px-2 py-1 text-xs text-right bg-slate-50"
                             readonly>
                    </td>
                    <?php if (!$isView): ?>
                      <td class="px-2 py-1.5 align-middle text-center">
                        <button type="button"
                                class="po-row-delete inline-flex items-center justify-center rounded-md border border-slate-200 px-2 py-1 hover:bg-rose-50"
                                title="Remove row">
                          <i data-lucide="trash-2" class="w-3.5 h-3.5 text-rose-500"></i>
                        </button>
                      </td>
                    <?php endif; ?>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>

        <!-- Totals -->
        <div class="flex flex-col md:flex-row md:justify-between gap-4 text-xs">
          <div class="text-slate-500">
            <?php if ($isView): ?>
              <p>This PO layout is ready for receiving and accounting integration.</p>
            <?php else: ?>
              <p>Quantities × cost will auto-calc line totals and overall PO total.</p>
            <?php endif; ?>
          </div>
          <div class="w-full md:w-64">
            <div class="space-y-1">
              <div class="flex justify-between gap-3">
                <span class="text-slate-500">Subtotal</span>
                <input type="text"
                       name="subtotal"
                       value="<?= htmlspecialchars(number_format((float)($currentPo['subtotal'] ?? 0), 2), ENT_QUOTES, 'UTF-8') ?>"
                       class="w-28 rounded-md border border-slate-300 px-2 py-1 text-xs text-right bg-slate-50"
                       readonly>
              </div>
              <div class="flex justify-between gap-3">
                <span class="text-slate-500">Tax</span>
                <input type="text"
                       name="tax"
                       value="<?= htmlspecialchars(number_format((float)($currentPo['tax'] ?? 0), 2), ENT_QUOTES, 'UTF-8') ?>"
                       class="w-28 rounded-md border border-slate-300 px-2 py-1 text-xs text-right <?= $isView ? 'bg-slate-50 pointer-events-none' : '' ?>"
                       <?= $isView ? 'readonly' : '' ?>>
              </div>
              <div class="flex justify-between gap-3 border-t border-slate-200 pt-2 mt-1">
                <span class="text-slate-700 font-semibold">Total</span>
                <input type="text"
                       name="total"
                       value="<?= htmlspecialchars(number_format((float)($currentPo['total'] ?? 0), 2), ENT_QUOTES, 'UTF-8') ?>"
                       class="w-28 rounded-md border border-slate-300 px-2 py-1 text-xs text-right bg-slate-50 font-semibold"
                       readonly>
              </div>
            </div>
          </div>
        </div>

      </form>
    </div>
  <?php endif; ?>
</div>

<script>
(function() {
  // Simple line calc + dynamic rows

  const itemsMaster = <?php
    // expose items to JS to auto-fill cost, sku, uom
    $jsItems = [];
    foreach ($items as $it) {
        $jsItems[] = [
            'id'   => (int)$it['id'],
            'sku'  => $it['sku'],
            'name' => $it['name'],
            'uom'  => $it['uom'],
            'cost' => (float)$it['cost'],
        ];
    }
    echo json_encode($jsItems, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  ?>;

  const body      = document.getElementById('po-items-body');
  const addRowBtn = document.getElementById('po-add-row');
  const isView    = <?= $isView ? 'true' : 'false' ?>;

  function createRow(index) {
    const tr = document.createElement('tr');
    tr.className = 'border-b border-slate-100';

    tr.innerHTML = `
      <td class="px-2 py-1.5 align-middle w-[220px]">
        <select name="items[${index}][item_id]"
                class="po-item-select w-full rounded-md border border-slate-300 px-2 py-1 text-xs">
          <option value="">Select item...</option>
          ${itemsMaster.map(it =>
            `<option value="${it.id}">${escapeHtml(it.name)} (${escapeHtml(it.sku)})</option>`
          ).join('')}
        </select>
      </td>
      <td class="px-2 py-1.5 align-middle">
        <input type="text"
               name="items[${index}][sku]"
               class="po-item-sku w-full rounded-md border border-slate-300 px-2 py-1 text-xs bg-slate-50"
               readonly>
      </td>
      <td class="px-2 py-1.5 align-middle text-right">
        <input type="number"
               step="0.01"
               min="0"
               name="items[${index}][qty]"
               value="0"
               class="po-item-qty w-20 rounded-md border border-slate-300 px-2 py-1 text-xs text-right">
      </td>
      <td class="px-2 py-1.5 align-middle">
        <input type="text"
               name="items[${index}][uom]"
               value="EA"
               class="po-item-uom w-16 rounded-md border border-slate-300 px-2 py-1 text-xs">
      </td>
      <td class="px-2 py-1.5 align-middle text-right">
        <input type="number"
               step="0.01"
               min="0"
               name="items[${index}][cost]"
               value="0.00"
               class="po-item-cost w-24 rounded-md border border-slate-300 px-2 py-1 text-xs text-right">
      </td>
      <td class="px-2 py-1.5 align-middle text-right">
        <input type="text"
               name="items[${index}][total]"
               value="0.00"
               class="po-item-total w-24 rounded-md border border-slate-100 px-2 py-1 text-xs text-right bg-slate-50"
               readonly>
      </td>
      <td class="px-2 py-1.5 align-middle text-center">
        <button type="button"
                class="po-row-delete inline-flex items-center justify-center rounded-md border border-slate-200 px-2 py-1 hover:bg-rose-50"
                title="Remove row">
          <i data-lucide="trash-2" class="w-3.5 h-3.5 text-rose-500"></i>
        </button>
      </td>
    `;
    return tr;
  }

  function escapeHtml(str) {
    return (str || '').replace(/[&<>"']/g, function (m) {
      return ({
        '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'
      })[m];
    });
  }

  function recalcRow(tr) {
    const qtyEl   = tr.querySelector('.po-item-qty');
    const costEl  = tr.querySelector('.po-item-cost');
    const totalEl = tr.querySelector('.po-item-total');
    if (!qtyEl || !costEl || !totalEl) return;

    const qty  = parseFloat(qtyEl.value) || 0;
    const cost = parseFloat(costEl.value) || 0;
    const total = qty * cost;

    totalEl.value = total.toFixed(2);

    recalcTotals();
  }

  function recalcTotals() {
    const totalInputs = body.querySelectorAll('.po-item-total');
    let subtotal = 0;
    totalInputs.forEach(function(el) {
      subtotal += parseFloat(el.value) || 0;
    });

    const subtotalEl = document.querySelector('input[name="subtotal"]');
    const taxEl      = document.querySelector('input[name="tax"]');
    const totalEl    = document.querySelector('input[name="total"]');

    if (subtotalEl) subtotalEl.value = subtotal.toFixed(2);

    const tax = taxEl ? (parseFloat(taxEl.value) || 0) : 0;
    if (totalEl) totalEl.value = (subtotal + tax).toFixed(2);
  }

  function bindRowEvents(tr) {
    const selectEl = tr.querySelector('.po-item-select');
    if (selectEl) {
      selectEl.addEventListener('change', function() {
        const id  = parseInt(this.value || '0', 10);
        const itm = itemsMaster.find(i => i.id === id);
        const skuEl  = tr.querySelector('.po-item-sku');
        const uomEl  = tr.querySelector('.po-item-uom');
        const costEl = tr.querySelector('.po-item-cost');

        if (itm) {
          if (skuEl)  skuEl.value  = itm.sku || '';
          if (uomEl)  uomEl.value  = itm.uom || 'EA';
          if (costEl) costEl.value = (itm.cost || 0).toFixed(2);
        }
        recalcRow(tr);
      });
    }

    const qtyEl  = tr.querySelector('.po-item-qty');
    const costEl = tr.querySelector('.po-item-cost');
    if (qtyEl)  qtyEl.addEventListener('input', function(){ recalcRow(tr); });
    if (costEl) costEl.addEventListener('input', function(){ recalcRow(tr); });

    const delBtn = tr.querySelector('.po-row-delete');
    if (delBtn) {
      delBtn.addEventListener('click', function() {
        tr.remove();
        recalcTotals();
      });
    }
  }

  if (!isView) {
    // If no rows yet (create mode), add one default row
    if (body && body.children.length === 0 && addRowBtn) {
      const first = createRow(0);
      body.appendChild(first);
      bindRowEvents(first);
    }

    if (addRowBtn && body) {
      addRowBtn.addEventListener('click', function() {
        const idx = body.children.length;
        const row = createRow(idx);
        body.appendChild(row);
        bindRowEvents(row);
        recalcTotals();
      });
    }

    // Bind events for any server-rendered existing rows
    if (body) {
      Array.prototype.forEach.call(body.querySelectorAll('tr'), function(tr) {
        bindRowEvents(tr);
      });
      recalcTotals();
    }

    const taxEl = document.querySelector('input[name="tax"]');
    if (taxEl) {
      taxEl.addEventListener('input', recalcTotals);
    }
  }
})();
</script>
