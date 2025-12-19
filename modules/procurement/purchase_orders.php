<?php
// modules/procurement/purchase_orders.php

// Make sure config / DB are loaded BEFORE this file is included.
if (!isset($pdo)) {
    // adjust path if needed
    require_once __DIR__ . '/../../config/config.php';
}

// Helper: get current user name (fallback if helper not defined)
function po_current_username() {
    if (function_exists('current_user')) {
        $u = current_user();
        if (is_array($u)) {
            return $u['full_name'] ?? $u['username'] ?? 'system';
        }
    }
    return 'system';
}

$action = $_GET['action'] ?? 'list';
$errors = [];
$success_message = '';

// Handle POST (create new PO)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'store') {
    // CSRF protection if available in your system
    if (function_exists('validate_csrf')) {
        if (!validate_csrf($_POST['csrf_token'] ?? '')) {
            $errors[] = 'Security token invalid. Please refresh and try again.';
        }
    }

    $supplier_id   = isset($_POST['supplier_id']) ? (int)$_POST['supplier_id'] : 0;
    $warehouse_id  = isset($_POST['warehouse_id']) ? (int)$_POST['warehouse_id'] : 0;
    $order_date    = $_POST['order_date'] ?? '';
    $expected_date = $_POST['expected_date'] ?? null;
    $remark        = $_POST['remark'] ?? '';
    $status        = 'draft'; // initial status

    // Line items
    $item_ids      = $_POST['item_id']      ?? [];
    $ordered_qtys  = $_POST['ordered_qty']  ?? [];
    $uoms          = $_POST['uom']          ?? [];
    $unit_prices   = $_POST['unit_price']   ?? [];

    // Basic validation
    if ($supplier_id <= 0) {
        $errors[] = 'Please select a supplier.';
    }
    if ($warehouse_id <= 0) {
        $errors[] = 'Please select a warehouse.';
    }
    if (empty($order_date)) {
        $errors[] = 'Order date is required.';
    }

    $lineItems = [];
    $subtotal  = 0.00;

    // Build line items from posted arrays
    if (empty($item_ids)) {
        $errors[] = 'Please add at least one item.';
    } else {
        foreach ($item_ids as $idx => $item_id_raw) {
            $item_id = (int)$item_id_raw;
            $qty     = isset($ordered_qtys[$idx]) ? (float)$ordered_qtys[$idx] : 0;
            $uom     = trim($uoms[$idx] ?? '');
            $price   = isset($unit_prices[$idx]) ? (float)$unit_prices[$idx] : 0;

            // skip blank item rows
            if ($item_id <= 0 && $qty <= 0 && $price <= 0 && $uom === '') {
                continue;
            }

            if ($item_id <= 0) {
                $errors[] = 'Line ' . ($idx + 1) . ': please select an item.';
                continue;
            }
            if ($qty <= 0) {
                $errors[] = 'Line ' . ($idx + 1) . ': quantity must be greater than 0.';
                continue;
            }

            $line_total = $qty * $price;
            $subtotal  += $line_total;

            $lineItems[] = [
                'item_id'    => $item_id,
                'ordered_qty'=> $qty,
                'uom'        => $uom,
                'unit_price' => $price,
                'unit_total' => $line_total,
            ];
        }

        if (empty($lineItems)) {
            $errors[] = 'No valid line items found.';
        }
    }

    // Tax: compute automatically from items.tax_rate (e.g., 13 or 0) based on line totals
    $tax = 0.00;
    if (!empty($lineItems)) {
        $stmtItemTax = $pdo->prepare("SELECT tax_rate FROM items WHERE id = ?");
        foreach ($lineItems as $li) {
            $itemId    = (int)$li['item_id'];
            $lineTotal = (float)$li['unit_total'];

            $stmtItemTax->execute([$itemId]);
            $taxRate = $stmtItemTax->fetchColumn();
            if ($taxRate === false) {
                $taxRate = 0.0;
            }
            $taxRate = (float)$taxRate;
            if ($taxRate < 0) {
                $taxRate = 0.0;
            }

            $tax += $lineTotal * $taxRate / 100.0;
        }
    }
    $total = $subtotal + $tax;

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            // Generate PO number (simple example: PO-YYYYMMDD-XXXX)
            $datePart = date('Ymd', strtotime($order_date));
            $stmtCnt = $pdo->prepare("SELECT COUNT(*) FROM purchase_orders WHERE order_date = ?");
            $stmtCnt->execute([$order_date]);
            $countForDay = (int)$stmtCnt->fetchColumn() + 1;
            $po_number = sprintf('PO-%s-%04d', $datePart, $countForDay);

            // Insert into purchase_orders
            $sqlPo = "
                INSERT INTO purchase_orders
                    (po_number, supplier_id, warehouse_id, order_date, expected_date, status,
                     subtotal, tax, total, remark, created_by, created_at)
                VALUES
                    (:po_number, :supplier_id, :warehouse_id, :order_date, :expected_date, :status,
                     :subtotal, :tax, :total, :remark, :created_by, NOW())
            ";
            $stPo = $pdo->prepare($sqlPo);
            $stPo->execute([
                ':po_number'    => $po_number,
                ':supplier_id'  => $supplier_id,
                ':warehouse_id' => $warehouse_id ?: null,
                ':order_date'   => $order_date,
                ':expected_date'=> $expected_date ?: null,
                ':status'       => $status,
                ':subtotal'     => $subtotal,
                ':tax'          => $tax,
                ':total'        => $total,
                ':remark'       => $remark,
                ':created_by'   => po_current_username(),
            ]);

            $po_id = (int)$pdo->lastInsertId();

            // Insert line items
            $sqlLine = "
                INSERT INTO purchase_order_items
                    (po_id, item_id, ordered_qty, uom, unit_price, unit_total, remark)
                VALUES
                    (:po_id, :item_id, :ordered_qty, :uom, :unit_price, :unit_total, :remark)
            ";
            $stLine = $pdo->prepare($sqlLine);

            foreach ($lineItems as $line) {
                $stLine->execute([
                    ':po_id'       => $po_id,
                    ':item_id'     => $line['item_id'],
                    ':ordered_qty' => $line['ordered_qty'],
                    ':uom'         => $line['uom'],
                    ':unit_price'  => $line['unit_price'],
                    ':unit_total'  => $line['unit_total'],
                    ':remark'      => null,
                ]);
            }

            $pdo->commit();
            header('Location: ?section=procurement&sub=purchase_orders');
        } catch (Exception $e) {
            $pdo->rollBack();
            $errors[] = 'Database error while saving PO: ' . $e->getMessage();
        }
    } else {
        // Show the form again with previous values
        $action = 'new';
    }
}

// Helper: fetch suppliers (using your real schema)
function po_fetch_suppliers(PDO $pdo) {
    $sql = "SELECT id, supplier_code, company_name FROM suppliers WHERE deleted_at IS NULL OR deleted_at IS NULL ORDER BY company_name";
    try {
        return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
}

// Helper: fetch items (using your real schema)
function po_fetch_items(PDO $pdo) {
    $sql = "SELECT id, supplier_id, sku, name, cn_name, uom, price, tax_rate FROM items WHERE deleted_at IS NULL OR deleted_at IS NULL ORDER BY sku";
    try {
        return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
}

?>

<div class="p-4 sm:p-6">
    <div class="flex items-center justify-between mb-4">
        <h1 class="text-2xl font-semibold text-slate-800 flex items-center gap-2">
            <i data-lucide="file-text" class="w-6 h-6"></i>
            Purchase Orders
        </h1>

        <?php if ($action === 'list'): ?>
            <a href="?section=procurement&sub=purchase_orders&action=new"
               class="inline-flex items-center gap-2 px-4 py-2 rounded-lg border border-slate-800 text-slate-900 text-sm font-medium hover:bg-slate-100">
                <i data-lucide="plus" class="w-4 h-4"></i>
                New Purchase Order
            </a>
        <?php else: ?>
            <a href="?section=procurement&sub=purchase_orders"
               class="inline-flex items-center gap-2 px-4 py-2 rounded-lg border border-slate-300 text-slate-700 text-sm font-medium hover:bg-slate-50">
                <i data-lucide="arrow-left" class="w-4 h-4"></i>
                Back to List
            </a>
        <?php endif; ?>
    </div>

    <?php if (!empty($errors)): ?>
        <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
            <div class="font-semibold mb-1">Please fix the following:</div>
            <ul class="list-disc list-inside space-y-1">
                <?php foreach ($errors as $err): ?>
                    <li><?= htmlspecialchars($err) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if (!empty($success_message)): ?>
        <div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            <?= htmlspecialchars($success_message) ?>
        </div>
    <?php endif; ?>

    <?php if ($action === 'new'): ?>

        <?php
        $suppliers = po_fetch_suppliers($pdo);
        $items     = po_fetch_items($pdo);

        // Fetch warehouses for delivery
        try {
            $stmtWh = $pdo->query("SELECT id, name, address_line1, address_line2, city, province_state, postal_code, country
                                   FROM warehouses
                                   WHERE is_active = 1
                                   ORDER BY name");
            $warehouses = $stmtWh->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            $warehouses = [];
        }


        // Sticky form values
        $old_supplier_id   = $_POST['supplier_id']   ?? '';
        $old_warehouse_id  = $_POST['warehouse_id']  ?? '';
        $old_order_date    = $_POST['order_date']    ?? date('Y-m-d');
        $old_expected_date = $_POST['expected_date'] ?? '';
        $old_remark        = $_POST['remark']        ?? '';
        $old_tax           = $_POST['tax']           ?? '0.00';

        $po_supplier_search = '';
        if ($old_supplier_id !== '') {
            foreach ($suppliers as $s) {
                if ((string)$s['id'] === (string)$old_supplier_id) {
                    $po_supplier_search = $s['company_name'];
                    break;
                }
            }
        }

        $old_item_ids = $_POST['item_id']     ?? [''];
        $old_qtys     = $_POST['ordered_qty'] ?? [''];
        $old_uoms     = $_POST['uom']         ?? [''];
        $old_prices   = $_POST['unit_price']  ?? [''];
        ?>

        <div class="bg-white shadow-sm rounded-xl border border-slate-200 p-4 sm:p-6 space-y-6">
            <form method="post" action="?section=procurement&sub=purchase_orders&action=store" id="po-form">
                <?php if (function_exists('csrf_token')): ?>
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                <?php endif; ?>

                <!-- Header fields -->
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-slate-700 mb-1">
                            Supplier<span class="text-red-500">*</span>
                        </label>
                        <div class="space-y-1">
                            <div class="relative">
                                <input
                                    id="po_supplier_search"
                                    type="text"
                                    class="block w-full px-2 py-1 pl-8 rounded-md border border-slate-300 bg-white text-sm
                                           focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800"
                                    placeholder="Search supplier by name, email, city..."
                                    autocomplete="off"
                                    value="<?= htmlspecialchars($po_supplier_search ?? '') ?>"
                                >
                                <div class="absolute inset-y-0 left-2 flex items-center pointer-events-none">
                                    <i data-lucide="search" class="w-4 h-4 text-slate-400"></i>
                                </div>
                                <div id="po_supplier_suggest" class="suggest-box hidden mt-1"></div>
                            </div>

                            <select
                                name="supplier_id"
                                id="po_supplier_id"
                                class="block w-full px-2 py-1 rounded-md border border-slate-400 bg-white text-sm
                                       focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800"
                            >
                                <option value="">-- Select Supplier --</option>
                                <?php foreach ($suppliers as $s): ?>
                                    <option value="<?= (int)$s['id'] ?>"
                                        <?= ($old_supplier_id == $s['id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($s['company_name']) ?>
                                        <?php if (!empty($s['supplier_code'])): ?>
                                            (<?= htmlspecialchars($s['supplier_code']) ?>)
                                        <?php endif; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-sm font-medium text-slate-700 mb-1">
                                Order Date<span class="text-red-500">*</span>
                            </label>
                         <input
    type="date"
    name="order_date"
    value="<?= htmlspecialchars($old_order_date) ?>"
    class="block w-full px-2 py-1 rounded-md border border-slate-400 bg-white text-sm
           focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800"
>

                        </div>
                        <div>
                            <label class="block text-sm font-medium text-slate-700 mb-1">Expected Date</label>
<input
    type="date"
    name="expected_date"
    value="<?= htmlspecialchars($old_expected_date) ?>"
    class="block w-full px-2 py-1 rounded-md border border-slate-400 bg-white text-sm
           focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800"
>
                      </div>
                    </div>
                </div>

                <div>
                    <label class="block text-sm font-medium text-slate-700 mb-1">Remark</label>
                    <textarea name="remark" rows="2"
                              class="block w-full rounded-lg border-slate-300 text-sm"><?= htmlspecialchars($old_remark) ?></textarea>
                </div>


                <!-- Deliver to warehouse -->
                <div class="mt-4">
                    <label class="block text-sm font-medium text-slate-700 mb-1">
                        Deliver To Warehouse<span class="text-red-500">*</span>
                    </label>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <div>
                            <select
                                name="warehouse_id"
                                id="warehouse_id"
                                class="block w-full px-2 py-1 rounded-md border border-slate-400 bg-white text-sm
                                       focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800"
                                required
                            >
                                <option value="">-- Select Warehouse --</option>
                                <?php if (!empty($warehouses)): ?>
                                    <?php foreach ($warehouses as $wh): ?>
                                        <option value="<?= (int)$wh['id'] ?>"
                                            <?= ($old_warehouse_id == $wh['id']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($wh['name']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </select>
                        </div>
                        <div id="warehouse-address"
                             class="text-xs text-slate-700 leading-tight border border-slate-200 rounded-md p-2 bg-slate-50">
                            <em>Select a warehouse to see the delivery address.</em>
                        </div>
                    </div>
                </div>

                <!-- Line items -->
                <div class="overflow-x-auto">
                    <div class="flex items-center justify-between bg-slate-50 px-4 py-3">
    <div class="text-sm font-medium text-slate-700">Line Items</div>
    <div class="flex items-center gap-2">
        <button type="button" id="po-add-item-btn"
                class="inline-flex items-center gap-1 text-xs font-medium px-3 py-1.5 rounded-lg border border-slate-300 hover:bg-slate-100">
            <i data-lucide="plus-circle" class="w-3 h-3"></i>
            Add Item
        </button>
        <button type="button" id="add-line-btn"
                class="inline-flex items-center gap-1 text-xs font-medium px-3 py-1.5 rounded-lg border border-slate-300 hover:bg-slate-100">
            <i data-lucide="plus" class="w-3 h-3"></i>
            Add Line
        </button>
    </div>
</div>
                    </div>

                    <div class="overflow-x-auto">
                        <table class="min-w-full text-xs border-t border-slate-200" id="po-items-table">
                            <thead class="bg-slate-50 hidden md:table-header-group">
                                <tr>
                                    <th class="px-3 py-2 text-left font-semibold text-slate-600">Item</th>
                                    <th class="px-3 py-2 text-left font-semibold text-slate-600">Qty</th>
                                    <th class="px-3 py-2 text-left font-semibold text-slate-600">UOM</th>
                                    <th class="px-3 py-2 text-left font-semibold text-slate-600">Unit Price</th>
                                    <th class="px-3 py-2 text-right font-semibold text-slate-600">Line Total</th>
                                    <th class="px-3 py-2 text-center font-semibold text-slate-600">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $lineCount = max(count($old_item_ids), 1);
                                for ($i = 0; $i < $lineCount; $i++):
                                    $li_item_id = $old_item_ids[$i] ?? '';
                                    $li_qty     = $old_qtys[$i] ?? '';
                                    $li_uom     = $old_uoms[$i] ?? '';
                                    $li_price   = $old_prices[$i] ?? '';
                                ?>
                                <tr class="po-line border-b border-slate-200 md:border-0">
                                    <td class="px-3 py-2 block md:table-cell">
                                       <select
    name="item_id[]"
    class="w-64 md:w-72 px-2 py-1 text-xs rounded-md border border-slate-400 bg-white
           focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800 po-item-select"
>
                                            <option value="">-- Select Item --</option>
                                            <?php foreach ($items as $it): ?>
                                                <?php
                                                $label = $it['sku'] . ' - ' . $it['name'];
                                                if (!empty($it['cn_name'])) {
                                                    $label .= ' (' . $it['cn_name'] . ')';
                                                }
                                                ?>
                                                <option value="<?= (int)$it['id'] ?>"
                                                    data-uom="<?= htmlspecialchars($it['uom']) ?>"
                                                    data-tax-rate="<?= htmlspecialchars($it['tax_rate'] ?? 0) ?>"
                                                    data-price="<?= htmlspecialchars($it['price'] ?? '0.00') ?>"
                                                    data-supplier-id="<?= (int)($it['supplier_id'] ?? 0) ?>"
                                                    <?= ($li_item_id == $it['id']) ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($label) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </td>
<td class="px-3 py-2 block md:table-cell">
        <div class="block text-xs font-medium text-slate-700 mb-1 md:hidden">Qty</div>
    <input
        type="number" step="0.01" min="0"
        name="ordered_qty[]"
        value="<?= htmlspecialchars($li_qty) ?>"
        placeholder="Qty"
        class="w-24 md:w-28 px-2 py-1 text-right text-xs rounded-md border border-slate-400 bg-white
               focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800 po-qty"
    >
</td>
<td class="px-3 py-2 block md:table-cell">
        <div class="block text-xs font-medium text-slate-700 mb-1 md:hidden">UOM</div>
    <input
        type="text"
        name="uom[]"
        value="<?= htmlspecialchars($li_uom) ?>"
        placeholder="UOM"
        class="w-24 md:w-28 px-2 py-1 text-xs rounded-md border border-slate-400 bg-white
               focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800 po-uom"
    >
</td>
<td class="px-3 py-2 block md:table-cell">
        <div class="block text-xs font-medium text-slate-700 mb-1 md:hidden">Unit Price</div>
    <input
        type="number" step="0.01" min="0"
        name="unit_price[]"
        value="<?= htmlspecialchars($li_price) ?>"
        placeholder="Price"
        class="w-28 md:w-32 px-2 py-1 text-right text-xs rounded-md border border-slate-400 bg-white
               focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800 po-price"
    >
</td>

                                    <td class="px-3 py-2 block md:table-cell text-right">
        <div class="block text-xs font-medium text-slate-700 mb-1 md:hidden">Line Total</div>
                                        <span class="po-line-total">0.00</span>
                                    </td>
                                    <td class="px-3 py-2 block md:table-cell text-right md:text-center">
                                        <button type="button"
                                                class="inline-flex items-center justify-center w-7 h-7 rounded-full border border-slate-300 hover:bg-slate-100 po-remove-line">
                                            <i data-lucide="x" class="w-3 h-3"></i>
                                        </button>
                                    </td>
                                </tr>
                                <?php endfor; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Summary -->
                <div class="flex flex-col md:flex-row md:justify-end md:items-end gap-4 mt-4">
                    <div class="w-full md:w-64 space-y-2 text-sm">
                        <div class="flex justify-between">
                            <span class="text-slate-600">Subtotal</span>
                            <span id="summary-subtotal" class="font-medium text-slate-800">0.00</span>
                        </div>
                        <div class="flex justify-between items-center gap-2">
                            <span class="text-slate-600">Tax</span>
                            <span id="summary-tax" class="font-medium text-slate-800"><?= htmlspecialchars($old_tax) ?></span>
                        </div>
                        <div class="flex justify-between border-t border-slate-200 pt-2">
                            <span class="text-slate-700 font-semibold">Total</span>
                            <span id="summary-total" class="font-semibold text-slate-900">0.00</span>
                        </div>
                    </div>
                </div>

                <div class="mt-6 flex justify-end gap-3">
                    <button type="submit"
                            class="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-slate-900 text-white text-sm font-medium hover:bg-slate-800">
                        <i data-lucide="save" class="w-4 h-4"></i>
                        Save Purchase Order
                    </button>
                </div>
            </form>
        </div>


        <style>
            .suggest-box {
                position: absolute;
                z-index: 30;
                top: 100%;
                left: 0;
                right: 0;
                margin-top: 0.25rem;
                background: #ffffff;
                border-radius: 0.75rem;
                border: 1px solid #e5e7eb;
                box-shadow: 0 10px 25px rgba(15, 23, 42, 0.1);
                max-height: 260px;
                overflow: auto;
            }
            .suggest-item {
                padding: 0.35rem 0.6rem;
                border-bottom: 1px solid #f1f5f9;
                font-size: 0.8rem;
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 0.75rem;
            }
            .suggest-item:last-child {
                border-bottom: none;
            }
            .suggest-item[aria-selected="true"] {
                background: #eff6ff;
            }
            .suggest-title {
                font-weight: 600;
                color: #0f172a;
            }
            .suggest-meta {
                color: #64748b;
                font-size: 0.75rem;
            }
            .hl {
                background: #fef08a;
            }
        </style>

        <script>
        (function() {

            const tableBody = document.querySelector('#po-items-table tbody');
            const addLineBtn = document.getElementById('add-line-btn');
            const warehouseSelect = document.getElementById('warehouse_id');
            const warehouseAddressDiv = document.getElementById('warehouse-address');
            const warehousesData = <?php echo json_encode($warehouses ?? [], JSON_UNESCAPED_UNICODE); ?>;

            const addItemBtn = document.getElementById('po-add-item-btn');
            const subtotalSpan = document.getElementById('summary-subtotal');
            const totalSpan = document.getElementById('summary-total');
            const supplierSelect = document.querySelector('select[name="supplier_id"]');
            const taxSpan = document.getElementById('summary-tax');

            function filterItemsBySupplier() {
                const supplierId = supplierSelect ? supplierSelect.value : '';
                document.querySelectorAll('.po-item-select').forEach(function(select) {
                    Array.from(select.options).forEach(function(opt) {
                        if (!opt.value) {
                            // always show the placeholder option
                            opt.hidden = false;
                            return;
                        }
                        const optSid = opt.getAttribute('data-supplier-id') || '';
                        if (!supplierId || !optSid || optSid === supplierId) {
                            opt.hidden = false;
                        } else {
                            opt.hidden = true;
                        }
                    });
                });
                recalc();
            }

            function recalc() {
                let subtotal = 0;
                let tax = 0;

                document.querySelectorAll('#po-items-table tbody tr.po-line').forEach(function(row) {
                    const qtyInput = row.querySelector('.po-qty');
                    const priceInput = row.querySelector('.po-price');
                    const lineTotalSpan = row.querySelector('.po-line-total');
                    const itemSelect = row.querySelector('.po-item-select');

                    const qty = parseFloat(qtyInput && qtyInput.value) || 0;
                    const price = parseFloat(priceInput && priceInput.value) || 0;
                    const lineTotal = qty * price;

                    if (lineTotalSpan) {
                        lineTotalSpan.textContent = lineTotal.toFixed(2);
                    }
                    subtotal += lineTotal;

                    if (itemSelect && itemSelect.selectedOptions.length > 0) {
                        const opt = itemSelect.selectedOptions[0];
                        const taxRate = parseFloat(opt.dataset.taxRate || '0') || 0;
                        if (taxRate > 0) {
                            tax += lineTotal * taxRate / 100.0;
                        }
                    }
                });

                if (subtotalSpan) {
                    subtotalSpan.textContent = subtotal.toFixed(2);
                }
                if (taxSpan) {
                    taxSpan.textContent = tax.toFixed(2);
                }
                if (totalSpan) {
                    const total = subtotal + tax;
                    totalSpan.textContent = total.toFixed(2);
                }
            }

            function addLine() {
                const row = document.createElement('tr');
                row.className = 'po-line border-b border-slate-200 md:border-0';
                row.innerHTML = `
                    <td class="px-3 py-2 block md:table-cell">
                        <select
                            name="item_id[]"
                            class="w-64 md:w-72 px-2 py-1 text-xs rounded-md border border-slate-400 bg-white
                                   focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800 po-item-select"
                        >
                            ${document.querySelector('.po-item-select').innerHTML}
                        </select>
                    </td>
                    <td class="px-3 py-2 block md:table-cell">
                        <div class="block text-xs font-medium text-slate-700 mb-1 md:hidden">Qty</div>
                        <input
                            type="number" step="0.01" min="0"
                            name="ordered_qty[]" value=""
                            placeholder="Qty"
                            class="w-24 md:w-28 px-2 py-1 text-right text-xs rounded-md border border-slate-400 bg-white
                                   focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800 po-qty"
                        >
                    </td>
                    <td class="px-3 py-2 block md:table-cell">
                        <div class="block text-xs font-medium text-slate-700 mb-1 md:hidden">UOM</div>
                        <input
                            type="text"
                            name="uom[]" value=""
                            placeholder="UOM"
                            class="w-24 md:w-28 px-2 py-1 text-xs rounded-md border border-slate-400 bg-white
                                   focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800 po-uom"
                        >
                    </td>
                    <td class="px-3 py-2 block md:table-cell">
                        <div class="block text-xs font-medium text-slate-700 mb-1 md:hidden">Unit Price</div>
                        <input
                            type="number" step="0.01" min="0"
                            name="unit_price[]" value=""
                            placeholder="Unit Price"
                            class="w-24 md:w-28 px-2 py-1 text-right text-xs rounded-md border border-slate-400 bg-white
                                   focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800 po-price"
                        >
                    </td>
                    <td class="px-3 py-2 block md:table-cell text-right">
                        <div class="block text-xs font-medium text-slate-700 mb-1 md:hidden">Line Total</div>
                        <span class="po-line-total">0.00</span>
                    </td>
                    <td class="px-3 py-2 block md:table-cell text-right md:text-center">
                        <button
                            type="button"
                            class="inline-flex items-center justify-center w-7 h-7 rounded-full border border-slate-300 hover:bg-slate-100 po-remove-line"
                        >
                            <i data-lucide="x" class="w-3 h-3"></i>
                        </button>
                    </td>
                `;
                tableBody.appendChild(row);
                filterItemsBySupplier(); // ensure new row is filtered too
            }

            // Auto-fill UOM when item changes
            if (tableBody) {
                tableBody.addEventListener('change', function(e) {
                    if (e.target.classList.contains('po-item-select')) {
                        const select = e.target;
                        const row = select.closest('tr');
                        const uomInput = row.querySelector('.po-uom');
                        const selectedOption = select.options[select.selectedIndex];
                        const uom = selectedOption.getAttribute('data-uom') || '';
                        if (uomInput && uom) {
                            uomInput.value = uom;
                        }

                        // Auto-fill Unit Price from item's default price (still editable by user)
                        const priceInput = row.querySelector('.po-price');
                        if (priceInput && selectedOption) {
                            const priceAttr = selectedOption.getAttribute('data-price');
                            if (priceAttr !== null && priceAttr !== '') {
                                const priceNum = parseFloat(priceAttr);
                                if (!isNaN(priceNum)) {
                                    priceInput.value = priceNum.toFixed(2);
                                } else {
                                    priceInput.value = '';
                                }
                            }
                        }
                        recalc();
                    }
                });

                tableBody.addEventListener('input', function(e) {
                    if (e.target.classList.contains('po-qty') || e.target.classList.contains('po-price')) {
                        recalc();
                    }
                });

                tableBody.addEventListener('click', function(e) {
                    if (e.target.closest('.po-remove-line')) {
                        const row = e.target.closest('tr');
                        if (row && tableBody.children.length > 1) {
                            row.remove();
                            recalc();
                        }
                    }
                });
            }

            if (addLineBtn) {
    addLineBtn.addEventListener('click', function() {
        addLine();
    });
}

if (addItemBtn && supplierSelect) {
    addItemBtn.addEventListener('click', function() {
        const supplierId = supplierSelect.value;
        if (!supplierId) {
            alert('Please select a supplier first before adding a new item.');
            return;
        }
        const url = `?section=procurement&sub=items&action=new&from_po=1&default_supplier_id=${encodeURIComponent(supplierId)}`;
        window.open(url, '_blank');
    });
}

            // Initial calculation and filtering
            recalc();
            if (supplierSelect) {
                supplierSelect.addEventListener('change', filterItemsBySupplier);
                filterItemsBySupplier();

                const supplierSearchInput = document.getElementById('po_supplier_search');
                const supplierSuggestBox = document.getElementById('po_supplier_suggest');
                if (supplierSearchInput && supplierSuggestBox) {
                    let supplierSearchTimer = null;

                    function supplierDebounce(fn, ms) {
                        return function(...args) {
                            clearTimeout(supplierSearchTimer);
                            supplierSearchTimer = setTimeout(() => fn.apply(this, args), ms);
                        };
                    }

                    function supplierEscapeHtml(s) {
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

                    function supplierRender(items, q) {
                        if (!Array.isArray(items)) items = [];
                        if (items.length === 0) {
                            supplierSuggestBox.innerHTML = '<div class="suggest-item"><div class="suggest-meta">No matches</div></div>';
                            supplierSuggestBox.classList.remove('hidden');
                            return;
                        }
                        const rows = items.map((it) => {
                            const title = it.company_name || '-';
                            const metaParts = [];
                            if (it.main_email) metaParts.push(it.main_email);
                            if (it.city) metaParts.push(it.city);
                            if (it.category) metaParts.push(it.category);
                            if (it.status) metaParts.push(it.status);
                            const meta = metaParts.join(' • ');
                            return `<div class="suggest-item" data-id="${it.supplier_id}">
                <div>
                  <div class="suggest-title">${supplierEscapeHtml(title)}</div>
                  <div class="suggest-meta">${supplierEscapeHtml(meta)}</div>
                </div>
              </div>`;
                        }).join('');
                        supplierSuggestBox.innerHTML = rows;
                        supplierSuggestBox.classList.remove('hidden');
                    }

                    async function supplierQuery(q) {
                        const url = `index.php?section=procurement&sub=suppliers&action=live&q=${encodeURIComponent(q)}&limit=8`;
                        if (!q) {
                            supplierSuggestBox.classList.add('hidden');
                            supplierSuggestBox.innerHTML = '';
                            return;
                        }
                        supplierSuggestBox.innerHTML = '<div class="suggest-item"><div class="suggest-meta">Loading...</div></div>';
                        supplierSuggestBox.classList.remove('hidden');
                        let data = null;
                        try {
                            const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
                            if (!res.ok) {
                                supplierSuggestBox.innerHTML = `<div class="suggest-item"><div class="suggest-meta">Error ${res.status}</div></div>`;
                                return;
                            }
                            data = await res.json();
                        } catch (e) {
                            supplierSuggestBox.innerHTML = '<div class="suggest-item"><div class="suggest-meta">Network error</div></div>';
                            return;
                        }
                        const items = (data && Array.isArray(data.items)) ? data.items : [];
                        supplierRender(items, q);
                    }

                    const supplierDebounced = supplierDebounce(() => {
                        const q = supplierSearchInput.value || '';
                        supplierQuery(q);
                    }, 220);

                    supplierSearchInput.addEventListener('input', supplierDebounced);

                    supplierSearchInput.addEventListener('focus', () => {
                        const q = supplierSearchInput.value || '';
                        if (q) {
                            supplierQuery(q);
                        }
                    });

                    supplierSuggestBox.addEventListener('click', (e) => {
                        const el = e.target.closest('.suggest-item');
                        if (!el) return;
                        const id = el.getAttribute('data-id');
                        if (id) {
                            const titleEl = el.querySelector('.suggest-title');
                            const name = titleEl ? titleEl.textContent.trim() : '';
                            supplierSelect.value = id;
                            supplierSelect.dispatchEvent(new Event('change', { bubbles: true }));
                            supplierSearchInput.value = name;
                            supplierSuggestBox.classList.add('hidden');
                        }
                    });

                    document.addEventListener('click', (e) => {
                        if (e.target.closest('#po_supplier_suggest') || e.target.closest('#po_supplier_search')) return;
                        supplierSuggestBox.classList.add('hidden');
                    });

                    // Sync search bar when user selects from dropdown
                    supplierSelect.addEventListener('change', () => {
                        const opt = supplierSelect.options[supplierSelect.selectedIndex];
                        if (!opt || !opt.value) {
                            supplierSearchInput.value = '';
                        } else {
                            supplierSearchInput.value = (opt.textContent || '').trim();
                        }
                    });

                    // Initial sync on load
                    if (supplierSelect.value) {
                        const opt = supplierSelect.options[supplierSelect.selectedIndex];
                        if (opt) {
                            supplierSearchInput.value = (opt.textContent || '').trim();
                        }
                    }
                }
            }

            // Warehouse delivery address preview
            if (warehouseSelect && warehouseAddressDiv && Array.isArray(warehousesData)) {
                function whEscapeHtml(str) {
                    if (str === null || str === undefined) return '';
                    return String(str)
                        .replace(/&/g, '&amp;')
                        .replace(/</g, '&lt;')
                        .replace(/>/g, '&gt;')
                        .replace(/"/g, '&quot;')
                        .replace(/'/g, '&#039;');
                }

                function updateWarehouseAddress() {
                    const id = warehouseSelect.value;
                    const wh = warehousesData.find(w => String(w.id) === String(id));
                    if (!wh) {
                        warehouseAddressDiv.innerHTML = '<em>Select a warehouse to see the delivery address.</em>';
                        return;
                    }
                    let html = '';
                    if (wh.name) {
                        html += '<div><strong>' + whEscapeHtml(wh.name) + '</strong></div>';
                    }
                    if (wh.address_line1) {
                        html += '<div>' + whEscapeHtml(wh.address_line1) + '</div>';
                    }
                    const parts = [];
                    if (wh.city) parts.push(wh.city);
                    if (wh.province_state) parts.push(wh.province_state);
                    if (wh.postal_code) parts.push(wh.postal_code);
                    if (parts.length > 0) {
                        html += '<div>' + whEscapeHtml(parts.join(', ')) + '</div>';
                    }
                    if (wh.country) {
                        html += '<div>' + whEscapeHtml(wh.country) + '</div>';
                    }
                    if (!html) {
                        html = '<em>No address on file for this warehouse.</em>';
                    }
                    warehouseAddressDiv.innerHTML = html;
                }

                warehouseSelect.addEventListener('change', updateWarehouseAddress);
                if (warehouseSelect.value) {
                    updateWarehouseAddress();
                }
            }

        })();
</script>

    
    <?php elseif ($action === 'view'): ?>

        <?php
        $poId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        $po = null;
        $poItems = [];

        if ($poId > 0) {
            try {
                $sqlPoView = "
                    SELECT po.*,
                           s.company_name,
                           s.supplier_code,
                           w.name AS warehouse_name,
                           w.address_line1 AS wh_address_line1,
                           w.address_line2 AS wh_address_line2,
                           w.city AS wh_city,
                           w.province_state AS wh_province_state,
                           w.postal_code AS wh_postal_code,
                           w.country AS wh_country,
                           w.phone AS wh_phone,
                           w.email AS wh_email,
                           w.contact_name AS wh_contact_name,
                           w.contact_phone AS wh_contact_phone,
                           w.contact_email AS wh_contact_email
                    FROM purchase_orders po
                    LEFT JOIN suppliers s ON po.supplier_id = s.id
                    LEFT JOIN warehouses w ON po.warehouse_id = w.id
                    WHERE po.id = :id
                    LIMIT 1
                ";
                $stPoView = $pdo->prepare($sqlPoView);
                $stPoView->execute([':id' => $poId]);
                $po = $stPoView->fetch(PDO::FETCH_ASSOC);

                if ($po) {
                    $sqlItemsView = "
                        SELECT li.*, i.sku, i.name, i.cn_name, i.uom
                        FROM purchase_order_items li
                        LEFT JOIN items i ON li.item_id = i.id
                        WHERE li.po_id = :id
                        ORDER BY li.id
                    ";
                    $stItemsView = $pdo->prepare($sqlItemsView);
                    $stItemsView->execute([':id' => $poId]);
                    $poItems = $stItemsView->fetchAll(PDO::FETCH_ASSOC);
                }
            } catch (Exception $e) {
                $po = null;
                $poItems = [];
            }
        }
        ?>

        <?php if (!$po): ?>
            <div class="bg-white shadow-sm rounded-xl border border-slate-200 p-4 sm:p-6">
                <p class="text-sm text-slate-700 mb-4">Purchase Order not found.</p>
                <a href="?section=procurement&sub=purchase_orders"
                   class="inline-flex items-center gap-2 px-4 py-2 rounded-lg border border-slate-300 text-slate-700 text-sm font-medium hover:bg-slate-50">
                    <i data-lucide="arrow-left" class="w-4 h-4"></i>
                    Back to Purchase Orders
                </a>
            </div>
        <?php else: ?>

            <div class="po-print-container bg-white shadow-sm rounded-xl border border-slate-200 p-4 sm:p-8 print:border-0 print:shadow-none print:p-0">
                <div class="flex items-center justify-between mb-6 print:mb-4">
                    <div>
                        <h2 class="text-2xl font-semibold text-slate-900 tracking-tight">Purchase Order</h2>
                        <div class="mt-1 text-sm text-slate-600">
                            <span class="uppercase text-xs text-slate-500 mr-1">PO #</span>
                            <span class="font-semibold text-slate-900"><?= htmlspecialchars($po['po_number']) ?></span>
                        </div>
                    </div>
                    <div class="flex items-center gap-3">
                        <div class="text-sm text-right">
                            <div class="text-slate-500">Status</div>
                            <div class="inline-flex px-2 py-0.5 rounded-full text-xs font-medium
                                <?= ($po['status'] ?? '') === 'draft'
                                    ? 'bg-slate-100 text-slate-700'
                                    : 'bg-emerald-50 text-emerald-700' ?>">
                                <?= htmlspecialchars(ucfirst($po['status'] ?? '')) ?>
                            </div>
                        </div>
                        <button type="button"
                                onclick="window.print()"
                                class="no-print inline-flex items-center gap-2 px-3 py-1.5 rounded-lg border border-slate-300 text-slate-700 text-xs font-medium hover:bg-slate-50">
                            <i data-lucide="printer" class="w-4 h-4"></i>
                            Print
                        </button>
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-6 po-header-grid">
                    <!-- Supplier (left) -->
                    <div>
                        <div class="h-full rounded-lg border border-slate-200 bg-slate-50 px-3 py-3">
                            <h3 class="text-sm font-semibold text-slate-800 mb-2">Supplier</h3>
                            <div class="text-sm text-slate-700 space-y-1">
                                <div class="font-medium">
                                    <?= htmlspecialchars($po['company_name'] ?? '') ?>
                                    <?php if (!empty($po['supplier_code'])): ?>
                                        <span class="text-xs text-slate-400">
                                            (<?= htmlspecialchars($po['supplier_code']) ?>)
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Deliver To (right) -->
                    <div>
                        <div class="h-full rounded-lg border border-slate-200 bg-slate-50 px-3 py-3">
                            <h3 class="text-sm font-semibold text-slate-800 mb-2">Deliver To</h3>
                            <div class="text-sm text-slate-700 space-y-1">
                                <?php if (!empty($po['warehouse_name'])): ?>
                                    <div class="font-medium"><?= htmlspecialchars($po['warehouse_name']) ?></div>
                                    <?php if (!empty($po['wh_address_line1'])): ?>
                                        <div><?= htmlspecialchars($po['wh_address_line1']) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($po['wh_address_line2'])): ?>
                                        <div><?= htmlspecialchars($po['wh_address_line2']) ?></div>
                                    <?php endif; ?>
                                    <?php
                                    $cityLine = [];
                                    if (!empty($po['wh_city'])) $cityLine[] = $po['wh_city'];
                                    if (!empty($po['wh_province_state'])) $cityLine[] = $po['wh_province_state'];
                                    if (!empty($po['wh_postal_code'])) $cityLine[] = $po['wh_postal_code'];
                                    ?>
                                    <?php if (!empty($cityLine)): ?>
                                        <div><?= htmlspecialchars(implode(', ', $cityLine)) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($po['wh_country'])): ?>
                                        <div><?= htmlspecialchars($po['wh_country']) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($po['wh_phone'])): ?>
                                        <div class="mt-1 text-xs text-slate-600">Phone: <?= htmlspecialchars($po['wh_phone']) ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($po['wh_email'])): ?>
                                        <div class="text-xs text-slate-600">Email: <?= htmlspecialchars($po['wh_email']) ?></div>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <div class="text-xs text-slate-500">No warehouse selected.</div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-6 text-sm text-slate-700">
                    <div>
                        <div class="text-slate-500 text-xs">Order Date</div>
                        <div class="font-medium"><?= htmlspecialchars($po['order_date']) ?></div>
                    </div>
                    <div>
                        <div class="text-slate-500 text-xs">Expected Date</div>
                        <div class="font-medium">
                            <?= !empty($po['expected_date']) ? htmlspecialchars($po['expected_date']) : '-' ?>
                        </div>
                    </div>
                    <div>
                        <div class="text-slate-500 text-xs">Created By</div>
                        <div class="font-medium">
                            <?= htmlspecialchars($po['created_by'] ?? '') ?>
                        </div>
                    </div>
                </div>

                <div class="border border-slate-200 rounded-lg overflow-hidden mb-6">
                    <table class="min-w-full text-xs">
                        <thead class="bg-slate-50 border-b border-slate-200">
                            <tr>
                                <th class="px-3 py-2 text-left font-semibold text-slate-600">#</th>
                                <th class="px-3 py-2 text-left font-semibold text-slate-600">Item</th>
                                <th class="px-3 py-2 text-left font-semibold text-slate-600">Description</th>
                                <th class="px-3 py-2 text-right font-semibold text-slate-600">Qty</th>
                                <th class="px-3 py-2 text-left font-semibold text-slate-600">UOM</th>
                                <th class="px-3 py-2 text-right font-semibold text-slate-600">Unit Price</th>
                                <th class="px-3 py-2 text-right font-semibold text-slate-600">Line Total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($poItems)): ?>
                                <tr>
                                    <td colspan="7" class="px-3 py-4 text-center text-slate-500">
                                        No line items found.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php
                                $rowNo = 1;
                                foreach ($poItems as $li):
                                    $desc = $li['name'] ?? '';
                                    if (!empty($li['cn_name'])) {
                                        $desc .= ' (' . $li['cn_name'] . ')';
                                    }
                                ?>
                                    <tr class="border-b border-slate-100">
                                        <td class="px-3 py-1.5 align-top"><?= $rowNo++ ?></td>
                                        <td class="px-3 py-1.5 align-top">
                                            <?= htmlspecialchars($li['sku'] ?? '') ?>
                                        </td>
                                        <td class="px-3 py-1.5 align-top">
                                            <?= htmlspecialchars($desc) ?>
                                        </td>
                                        <td class="px-3 py-1.5 text-right align-top">
                                            <?= number_format((float)($li['ordered_qty'] ?? 0), 2) ?>
                                        </td>
                                        <td class="px-3 py-1.5 align-top">
                                            <?= htmlspecialchars($li['uom'] ?? $li['uom'] ?? '') ?>
                                        </td>
                                        <td class="px-3 py-1.5 text-right align-top">
                                            <?= number_format((float)($li['unit_price'] ?? 0), 2) ?>
                                        </td>
                                        <td class="px-3 py-1.5 text-right align-top">
                                            <?= number_format((float)($li['unit_total'] ?? 0), 2) ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <div class="flex flex-col md:flex-row md:justify-between gap-4 text-sm">
                    <div class="md:w-1/2">
                        <div class="text-slate-500 text-xs mb-1">Remarks</div>
                        <div class="min-h-[3rem] px-3 py-2 rounded-md border border-slate-200 bg-slate-50 text-slate-700">
                            <?= nl2br(htmlspecialchars($po['remark'] ?? '')) ?>
                        </div>
                    </div>
                    <div class="md:w-1/3 md:self-end">
                        <div class="space-y-1">
                            <div class="flex justify-between">
                                <span class="text-slate-600">Subtotal</span>
                                <span class="font-medium text-slate-900">
                                    <?= number_format((float)($po['subtotal'] ?? 0), 2) ?>
                                </span>
                            </div>
                            <div class="flex justify-between">
                                <span class="text-slate-600">Tax</span>
                                <span class="font-medium text-slate-900">
                                    <?= number_format((float)($po['tax'] ?? 0), 2) ?>
                                </span>
                            </div>
                            <div class="flex justify-between border-t border-slate-200 pt-1 mt-1">
                                <span class="text-slate-800 font-semibold">Total</span>
                                <span class="font-semibold text-slate-900">
                                    <?= number_format((float)($po['total'] ?? 0), 2) ?>
                                </span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

        <?php endif; ?>

<?php else: ?>

        <?php
        // LIST VIEW – link purchase_orders to suppliers
        $sqlList = "
            SELECT po.*, s.company_name, s.supplier_code
            FROM purchase_orders po
            LEFT JOIN suppliers s ON po.supplier_id = s.id
            WHERE po.deleted_at IS NULL
            ORDER BY po.order_date DESC, po.id DESC
            LIMIT 200
        ";
        $orders = [];
        try {
            $orders = $pdo->query($sqlList)->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            $orders = [];
        }
        ?>

        <div class="bg-white shadow-sm rounded-xl border border-slate-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50 border-b border-slate-200">
                        <tr>
                            <th class="px-3 py-2 text-left font-semibold text-slate-600">PO #</th>
                            <th class="px-3 py-2 text-left font-semibold text-slate-600">Supplier</th>
                            <th class="px-3 py-2 text-left font-semibold text-slate-600">Order Date</th>
                            <th class="px-3 py-2 text-left font-semibold text-slate-600">Expected</th>
                            <th class="px-3 py-2 text-left font-semibold text-slate-600">Status</th>
                            <th class="px-3 py-2 text-right font-semibold text-slate-600">Total</th>
                            <th class="px-3 py-2 text-left font-semibold text-slate-600">Created By</th>
                            <th class="px-3 py-2 text-center font-semibold text-slate-600">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($orders)): ?>
                            <tr>
                                <td colspan="8" class="px-3 py-6 text-center text-sm text-slate-500">
                                    No purchase orders yet. Click <strong>New Purchase Order</strong> to create one.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($orders as $row): ?>
                                <tr class="border-b border-slate-100 hover:bg-slate-50">
                                    <td class="px-3 py-2 text-slate-800 font-medium">
                                        <?= htmlspecialchars($row['po_number']) ?>
                                    </td>
                                    <td class="px-3 py-2 text-slate-700">
                                        <?= htmlspecialchars($row['company_name'] ?? '') ?>
                                        <?php if (!empty($row['supplier_code'])): ?>
                                            <span class="text-xs text-slate-400">
                                                (<?= htmlspecialchars($row['supplier_code']) ?>)
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-3 py-2 text-slate-700">
                                        <?= htmlspecialchars($row['order_date']) ?>
                                    </td>
                                    <td class="px-3 py-2 text-slate-700">
                                        <?= htmlspecialchars($row['expected_date'] ?? '') ?>
                                    </td>
                                    <td class="px-3 py-2">
                                        <span class="inline-flex px-2 py-0.5 rounded-full text-xs font-medium
                                            <?= $row['status'] === 'draft'
                                                ? 'bg-slate-100 text-slate-700'
                                                : 'bg-emerald-50 text-emerald-700' ?>">
                                            <?= htmlspecialchars(ucfirst($row['status'])) ?>
                                        </span>
                                    </td>
                                    <td class="px-3 py-2 text-right text-slate-800">
                                        <?= number_format((float)$row['total'], 2) ?>
                                    </td>
                                    <td class="px-3 py-2 text-slate-700">
                                        <?= htmlspecialchars($row['created_by']) ?>
                                    </td>
                                    <td class="px-3 py-2 text-center">
                                        <div class="inline-flex items-center gap-1">
                                            <a href="?section=procurement&sub=purchase_orders&action=view&id=<?= (int)$row['id'] ?>"
                                               class="inline-flex items-center justify-center w-7 h-7 rounded-full border border-slate-300 hover:bg-slate-100"
                                               title="View (to be implemented)">
                                                <i data-lucide="eye" class="w-3 h-3"></i>
                                            </a>
                                            <a href="#"
                                               class="inline-flex items-center justify-center w-7 h-7 rounded-full border border-slate-300 hover:bg-slate-100"
                                               title="Receive (to be implemented)">
                                                <i data-lucide="package" class="w-3 h-3"></i>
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

    <?php endif; ?>

<style>
@media print {
    .no-print {
        display: none !important;
    }
    body {
        background: #ffffff;
    }
}
</style>

<style>
@media print {
    body {
        background: #ffffff;
    }
    /* Hide everything by default */
    body * {
        visibility: hidden;
    }
    /* Show only the PO container and its contents */
    .po-print-container, .po-print-container * {
        visibility: visible;
    }
    .po-print-container {
        position: absolute;
        left: 0;
        top: 0;
        width: 100%;
        margin: 0;
        padding: 0.5in 0.7in;
        box-shadow: none !important;
        border: none !important;
    }
    /* Hide any explicit no-print controls (buttons, nav, etc.) */
    .no-print {
        display: none !important;
    }
}
</style>

<style>
@media print {
    /* Force Supplier / Deliver To to stay side-by-side even in portrait */
    .po-header-grid {
        display: flex !important;
        flex-direction: row !important;
        gap: 0.5rem !important;
    }
    .po-header-grid > div {
        width: 50% !important;
        max-width: 50% !important;
    }
}
</style>
</div>