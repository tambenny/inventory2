<?php
// modules/procurement/receiving.php

// Make sure config / DB are loaded BEFORE this file is included.
if (!isset($pdo)) {
    require_once __DIR__ . '/../../config/config.php';
}

// Optional helper: get current user
function rcv_current_username() {
    if (function_exists('current_user')) {
        $u = current_user();
        if (is_array($u)) {
            return $u['full_name'] ?? $u['username'] ?? 'system';
        }
    }
    return 'system';
}

$action = $_GET['action'] ?? 'search';
$errors = [];
$success_message = '';

$poIdFromGet = isset($_GET['po_id']) ? (int)$_GET['po_id'] : 0;

// --- Helpers -----------------------------------------------------

/**
 * Fetch suppliers for search dropdown.
 */
function rcv_fetch_suppliers(PDO $pdo) {
    $sql = "SELECT id, company_name, supplier_code
            FROM suppliers
            WHERE deleted_at IS NULL OR deleted_at IS NULL
            ORDER BY company_name";
    try {
        return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return [];
    }
}

/**
 * Fetch un-closed POs by supplier.
 * Treat any status <> 'closed' as open.
 */
function rcv_fetch_open_pos_by_supplier(PDO $pdo, $supplierId) {
    $sql = "SELECT po.*
            FROM purchase_orders po
            WHERE po.supplier_id = :sid
              AND (po.status IS NULL OR po.status <> 'closed')
              AND po.deleted_at IS NULL
            ORDER BY po.order_date DESC, po.id DESC";
    $st = $pdo->prepare($sql);
    $st->execute([':sid' => $supplierId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Fetch a single PO + supplier + warehouse info.
 */
function rcv_fetch_po_header(PDO $pdo, $poId) {
    $sql = "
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
          AND po.deleted_at IS NULL
        LIMIT 1
    ";
    $st = $pdo->prepare($sql);
    $st->execute([':id' => $poId]);
    return $st->fetch(PDO::FETCH_ASSOC);
}

/**
 * Fetch PO lines with item info.
 */
function rcv_fetch_po_lines(PDO $pdo, $poId) {
    $sql = "
        SELECT li.*,
               i.sku, i.name, i.cn_name, i.uom,
               i.track_lot, i.track_expiry, i.shelf_life,
               i.qa_approval, i.is_approved, i.qa_approval_exp_date
        FROM purchase_order_items li
        LEFT JOIN items i ON li.item_id = i.id
        WHERE li.po_id = :id
        ORDER BY li.id
    ";
    $st = $pdo->prepare($sql);
    $st->execute([':id' => $poId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Fetch how much already received per PO line, per item.
 * NOTE: This assumes you will later store receiving into inventory_transactions.
 * For now, returns all zeros as a placeholder.
 */
function rcv_fetch_already_received(PDO $pdo, $poId) {
    /**
     * Returns an associative array: [item_id => total_qty_received]
     * Only counts receipts recorded as transaction_type = 'PO_RECEIPT' (or mapped) for this PO.
     */
    // We treat any inventory_transactions row with source_document_type='PO' and
    // source_document_id = $poId and transaction_type = the PO receipt code as received quantity.
    $code = rcv_get_po_receipt_trx_code($pdo);

    $sql = "SELECT item_id, SUM(quantity) AS qty_received
            FROM inventory_transactions
            WHERE source_document_type = 'PO'
              AND source_document_id = :po_id
              AND transaction_type = :code
            GROUP BY item_id";
    $st = $pdo->prepare($sql);
    $st->execute([':po_id' => $poId, ':code' => $code]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $map = [];
    foreach ($rows as $r) {
        $itemId = (int)$r['item_id'];
        $qty    = (float)($r['qty_received'] ?? 0);
        $map[$itemId] = $qty;
    }
    return $map;
}

/**
 * Get the transaction_type code for PO receiving.
 * Uses inventory_transaction_types.code = 'PO_RECEIPT' with direction='IN' when available.
 * Falls back to literal 'PO_RECEIPT' if the table or row is missing.
 */
function rcv_get_po_receipt_trx_code(PDO $pdo) {
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    try {
        $sql = "SELECT code, direction
                FROM inventory_transaction_types
                WHERE code = 'PO_RECEIPT' AND is_active = 1
                LIMIT 1";
        $st = $pdo->query($sql);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row && strtoupper($row['direction']) === 'IN') {
            $cached = $row['code'];
            return $cached;
        }
    } catch (Exception $e) {
        // If table doesn't exist or query fails, we silently fall back.
    }
    // Fallback literal
    $cached = 'PO_RECEIPT';
    return $cached;
}

/**
 * Try to resolve a UOM text code (e.g. 'EA', 'KG') to a uom_id.
 * If the uoms table or code is not present, returns 0 safely.
 */
function rcv_resolve_uom_id(PDO $pdo, $uomCode) {
    $uomCode = trim((string)$uomCode);
    if ($uomCode === '') {
        return 0;
    }
    static $cache = [];
    if (isset($cache[$uomCode])) {
        return $cache[$uomCode];
    }
    try {
        $st = $pdo->prepare("SELECT id FROM uoms WHERE code = :code LIMIT 1");
        $st->execute([':code' => $uomCode]);
        $id = (int)($st->fetchColumn() ?: 0);
        $cache[$uomCode] = $id;
        return $id;
    } catch (Exception $e) {
        // uoms table may not exist yet; safe fallback
        $cache[$uomCode] = 0;
        return 0;
    }
}

/**
 * Get current user id for inventory_transactions.created_by.
 * Returns null if user or id is not available.
 */
function rcv_current_user_id() {
    if (function_exists('current_user')) {
        $u = current_user();
        if (is_array($u) && !empty($u['id'])) {
            return (int)$u['id'];
        }
    }
    return null;
}

// --- Handle POST: 

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'receive_store') {
    // CSRF protection
    if (function_exists('validate_csrf')) {
        if (!validate_csrf($_POST['csrf_token'] ?? '')) {
            $errors[] = 'Security token invalid. Please refresh and try again.';
        }
    }

    $poId           = isset($_POST['po_id']) ? (int)$_POST['po_id'] : 0;
    $receipt_date   = $_POST['receipt_date'] ?? date('Y-m-d');
    $supplier_ref   = trim($_POST['supplier_ref'] ?? '');
    $overall_remark = trim($_POST['overall_remark'] ?? '');

    $line_ids      = $_POST['line_id'] ?? [];
    $receive_qtys  = $_POST['receive_qty'] ?? [];
    $batch_numbers = $_POST['batch_number'] ?? [];
    $expiry_dates  = $_POST['expiry_date'] ?? [];

    if ($poId <= 0) {
        $errors[] = 'Invalid purchase order.';
    }

    if (empty($line_ids)) {
        $errors[] = 'No line items selected for receiving.';
    }

    if (empty($errors)) {
        // Load PO and lines again (for validation)
        $po      = rcv_fetch_po_header($pdo, $poId);
        $poLines = rcv_fetch_po_lines($pdo, $poId);

        if (!$po) {
            $errors[] = 'Purchase order not found.';
        } elseif (empty($poLines)) {
            $errors[] = 'No line items for this PO.';
        } else {
            // Map lines by id for quick lookup
            $lineById = [];
            foreach ($poLines as $li) {
                $lineById[$li['id']] = $li;
            }

            // How much has already been received per item
            $alreadyMap    = rcv_fetch_already_received($pdo, $poId); // [item_id => qty_received]
            $perItemTotals = $alreadyMap; // will include new receiving too

            $hasPositive = false;

            // Validate each line: positive qty and not exceeding remaining
            foreach ($line_ids as $idx => $lineIdRaw) {
                $lineId = (int)$lineIdRaw;
                $qty    = isset($receive_qtys[$idx]) ? (float)$receive_qtys[$idx] : 0;

                if ($qty <= 0) {
                    continue;
                }
                $hasPositive = true;

                if (!isset($lineById[$lineId])) {
                    $errors[] = 'Invalid line item in receiving data.';
                    break;
                }

                $line = $lineById[$lineId];
                $itemId      = (int)$line['item_id'];
                $orderedQty  = (float)($line['ordered_qty'] ?? 0);
                $alreadyForItem = (float)($perItemTotals[$itemId] ?? 0);
                $remainingBefore = $orderedQty - $alreadyForItem;
                if ($remainingBefore < 0) {
                    $remainingBefore = 0;
                }

                if ($qty > $remainingBefore + 0.00001) {
                    $itemLabel = $line['sku'] ?? ('ID ' . $itemId);
                    $errors[] = 'Receive quantity cannot be greater than remaining for item ' . htmlspecialchars($itemLabel);
                    break;
                }

                // Tentatively accumulate so we can compute final status
                $perItemTotals[$itemId] = $alreadyForItem + $qty;
            }

            if (!$hasPositive && empty($errors)) {
                $errors[] = 'Please enter at least one positive receive quantity.';
            }

            // Ensure PO has a warehouse for inventory transactions
            $warehouseId = (int)($po['warehouse_id'] ?? 0);
            if ($warehouseId <= 0 && empty($errors)) {
                $errors[] = 'This PO has no warehouse assigned. Please edit the PO to set a warehouse before receiving.';
            }

            if (empty($errors)) {
                // Determine if PO becomes fully received or partial
                $allFullyReceived = true;
                foreach ($poLines as $line) {
                    $itemId     = (int)$line['item_id'];
                    $orderedQty = (float)($line['ordered_qty'] ?? 0);
                    $totalReceivedForItem = (float)($perItemTotals[$itemId] ?? 0);
                    if ($totalReceivedForItem + 0.00001 < $orderedQty) {
                        $allFullyReceived = false;
                        break;
                    }
                }

                try {
                    $pdo->beginTransaction();

                    $trxTypeCode   = rcv_get_po_receipt_trx_code($pdo);
                    $createdByUser = rcv_current_user_id();
                    $trxDateTime   = $receipt_date . ' ' . date('H:i:s');

                    $sqlTrx = "INSERT INTO inventory_transactions
                        (item_id, warehouse_id, location_id, transaction_date,
                         quantity, uom_id, unit_cost, transaction_type,
                         source_document_type, source_document_id,
                         batch_number, expiry_date, created_by, remarks)
                        VALUES
                        (:item_id, :warehouse_id, :location_id, :transaction_date,
                         :quantity, :uom_id, :unit_cost, :transaction_type,
                         :source_document_type, :source_document_id,
                         :batch_number, :expiry_date, :created_by, :remarks)";
                    $stTrx = $pdo->prepare($sqlTrx);

                    foreach ($line_ids as $idx => $lineIdRaw) {
                        $lineId = (int)$lineIdRaw;
                        $qty    = isset($receive_qtys[$idx]) ? (float)$receive_qtys[$idx] : 0;
                        if ($qty <= 0) {
                            continue; // already validated above
                        }
                        if (!isset($lineById[$lineId])) {
                            continue;
                        }
                        $line    = $lineById[$lineId];
                        $itemId  = (int)$line['item_id'];
                        $unitCost = isset($line['unit_price']) ? (float)$line['unit_price'] : 0.0;

                        $uomCode = $line['uom'] ?? '';
                        $uomId   = rcv_resolve_uom_id($pdo, $uomCode);

                        // Batch / expiry handling – only meaningful for items with tracking flags
                        $batch = $batch_numbers[$idx] ?? null;
                        $batch = trim((string)$batch);
                        if ($batch === '') {
                            $batch = null;
                        }

                        $expRaw = $expiry_dates[$idx] ?? null;
                        $expRaw = trim((string)$expRaw);
                        $expiryDate = $expRaw !== '' ? $expRaw : null;

                        $remarks = 'PO ' . ($po['po_number'] ?? '') . ' receiving';
                        if ($supplier_ref !== '') {
                            $remarks .= ' / Ref: ' . $supplier_ref;
                        }
                        if ($overall_remark !== '') {
                            $remarks .= ' / ' . $overall_remark;
                        }

                        $stTrx->execute([
                            ':item_id'              => $itemId,
                            ':warehouse_id'         => $warehouseId,
                            ':location_id'          => null,
                            ':transaction_date'     => $trxDateTime,
                            ':quantity'             => $qty,
                            ':uom_id'               => $uomId,
                            ':unit_cost'            => $unitCost,
                            ':transaction_type'     => $trxTypeCode,
                            ':source_document_type' => 'PO',
                            ':source_document_id'   => $poId,
                            ':batch_number'         => $batch,
                            ':expiry_date'          => $expiryDate,
                            ':created_by'           => $createdByUser,
                            ':remarks'              => $remarks,
                        ]);
                    }

                    // Update PO status based on receiving
                    $newStatus = $allFullyReceived ? 'closed' : 'partial';
                    $stPoUpd = $pdo->prepare("UPDATE purchase_orders SET status = :status, updated_at = NOW() WHERE id = :id");
                    $stPoUpd->execute([
                        ':status' => $newStatus,
                        ':id'     => $poId,
                    ]);

                    $pdo->commit();

                    $success_message = 'Receiving has been recorded and inventory updated.';
                    // Stay on the receiving page for same PO:
                    $action = 'receive';
                    $poIdFromGet = $poId;
                } catch (Exception $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    $errors[] = 'Database error while saving receiving: ' . $e->getMessage();
                    $action = 'receive';
                    $poIdFromGet = $poId;
                }
            } else {
                // Validation errors after loading PO and lines
                $action = 'receive';
                $poIdFromGet = $poId;
            }
        }
    } else {
        // Initial validation errors (no PO or no lines)
        $action = 'receive';
        $poIdFromGet = $poId;
    }
}

// --- Prepare data for rendering ---------------------------------

$suppliers = rcv_fetch_suppliers($pdo);

$search_po_number   = $_GET['search_po_number']   ?? '';
$search_supplier_id = isset($_GET['search_supplier_id']) ? (int)$_GET['search_supplier_id'] : 0;
$openPosForSupplier = [];

if ($search_supplier_id > 0) {
    $openPosForSupplier = rcv_fetch_open_pos_by_supplier($pdo, $search_supplier_id);
}

$selectedPo = null;
$selectedPoLines = [];
$alreadyReceivedMap = [];

if ($poIdFromGet > 0) {
    $selectedPo       = rcv_fetch_po_header($pdo, $poIdFromGet);
    $selectedPoLines  = rcv_fetch_po_lines($pdo, $poIdFromGet);
    $alreadyReceivedMap = rcv_fetch_already_received($pdo, $poIdFromGet);
} elseif ($search_po_number !== '') {
    // If user searched by PO number, try to find first open one
    $sqlSearchPo = "
        SELECT po.*
        FROM purchase_orders po
        WHERE po.po_number LIKE :pno
          AND (po.status IS NULL OR po.status <> 'closed')
          AND po.deleted_at IS NULL
        ORDER BY po.order_date DESC, po.id DESC
        LIMIT 1
    ";
    $st = $pdo->prepare($sqlSearchPo);
    $st->execute([':pno' => '%' . $search_po_number . '%']);
    $candidate = $st->fetch(PDO::FETCH_ASSOC);
    if ($candidate) {
        $poIdFromGet = (int)$candidate['id'];
        $selectedPo       = rcv_fetch_po_header($pdo, $poIdFromGet);
        $selectedPoLines  = rcv_fetch_po_lines($pdo, $poIdFromGet);
        $alreadyReceivedMap = rcv_fetch_already_received($pdo, $poIdFromGet);
    }
}

?>
<div class="p-4 sm:p-6">
    <div class="flex items-center justify-between mb-4">
        <h1 class="text-2xl font-semibold text-slate-800 flex items-center gap-2">
            <i data-lucide="package" class="w-6 h-6"></i>
            Receiving
        </h1>

        <a href="?section=procurement&sub=purchase_orders"
           class="inline-flex items-center gap-2 px-4 py-2 rounded-lg border border-slate-300 text-slate-700 text-sm font-medium hover:bg-slate-50">
            <i data-lucide="arrow-left" class="w-4 h-4"></i>
            Back to Purchase Orders
        </a>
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

    <!-- Search panel -->
    <div class="bg-white shadow-sm rounded-xl border border-slate-200 p-4 sm:p-6 mb-6">
        <h2 class="text-sm font-semibold text-slate-800 mb-3 flex items-center gap-2">
            <i data-lucide="search" class="w-4 h-4"></i>
            Find Purchase Order to Receive
        </h2>

        <form method="get" class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <input type="hidden" name="section" value="procurement">
            <input type="hidden" name="sub" value="receiving">
            <input type="hidden" name="action" value="search">

            <!-- Search by PO Number -->
            <div>
                <label class="block text-xs font-medium text-slate-600 mb-1">
                    Search by PO Number
                </label>
                <div class="flex gap-2">
                    <input
                        type="text"
                        name="search_po_number"
                        value="<?= htmlspecialchars($search_po_number) ?>"
                        placeholder="e.g. PO-20251201-0005"
                        class="flex-1 px-2 py-1 rounded-md border border-slate-300 bg-white text-sm
                               focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800"
                    >
                    <button type="submit"
                            class="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg border border-slate-300 text-sm hover:bg-slate-50">
                        <i data-lucide="arrow-right" class="w-3 h-3"></i>
                        Go
                    </button>
                </div>
                <p class="mt-1 text-xs text-slate-500">
                    Receiving will start with PO number first. Enter a PO and press Go.
                </p>
            </div>

            <!-- Search by Supplier -->
            <div>
                <label class="block text-xs font-medium text-slate-600 mb-1">
                    Or find un-closed POs by Supplier
                </label>
                <div class="flex gap-2">
                    <select
                        name="search_supplier_id"
                        class="flex-1 px-2 py-1 rounded-md border border-slate-300 bg-white text-sm
                               focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800"
                    >
                        <option value="">-- Select Supplier --</option>
                        <?php foreach ($suppliers as $s): ?>
                            <option value="<?= (int)$s['id'] ?>"
                                <?= ($search_supplier_id == $s['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($s['company_name']) ?>
                                <?php if (!empty($s['supplier_code'])): ?>
                                    (<?= htmlspecialchars($s['supplier_code']) ?>)
                                <?php endif; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit"
                            class="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg border border-slate-300 text-sm hover:bg-slate-50">
                        <i data-lucide="filter" class="w-3 h-3"></i>
                        Show
                    </button>
                </div>
                <p class="mt-1 text-xs text-slate-500">
                    Shows any PO with this supplier that is not closed.
                </p>
            </div>
        </form>

        <?php if (!empty($openPosForSupplier)): ?>
            <div class="mt-4 border-t border-slate-200 pt-3">
                <div class="text-xs font-semibold text-slate-700 mb-2">
                    Un-closed POs for selected supplier
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full text-xs">
                        <thead class="bg-slate-50 border-b border-slate-200">
                            <tr>
                                <th class="px-2 py-1 text-left font-semibold text-slate-600">PO #</th>
                                <th class="px-2 py-1 text-left font-semibold text-slate-600">Date</th>
                                <th class="px-2 py-1 text-left font-semibold text-slate-600">Status</th>
                                <th class="px-2 py-1 text-right font-semibold text-slate-600">Total</th>
                                <th class="px-2 py-1 text-center font-semibold text-slate-600">Receive</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($openPosForSupplier as $row): ?>
                                <tr class="border-b border-slate-100 hover:bg-slate-50">
                                    <td class="px-2 py-1"><?= htmlspecialchars($row['po_number']) ?></td>
                                    <td class="px-2 py-1"><?= htmlspecialchars($row['order_date']) ?></td>
                                    <td class="px-2 py-1">
                                        <span class="inline-flex px-2 py-0.5 rounded-full text-[11px] font-medium
                                            <?= ($row['status'] ?? 'draft') === 'draft'
                                                ? 'bg-slate-100 text-slate-700'
                                                : 'bg-emerald-50 text-emerald-700' ?>">
                                            <?= htmlspecialchars(ucfirst($row['status'] ?? 'draft')) ?>
                                        </span>
                                    </td>
                                    <td class="px-2 py-1 text-right">
                                        <?= number_format((float)($row['total'] ?? 0), 2) ?>
                                    </td>
                                    <td class="px-2 py-1 text-center">
                                        <a href="?section=procurement&sub=receiving&po_id=<?= (int)$row['id'] ?>"
                                           class="inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-slate-300 hover:bg-slate-50">
                                            <i data-lucide="package-check" class="w-3 h-3"></i>
                                            <span class="text-[11px]">Receive</span>
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($selectedPo): ?>

        <?php
        $receipt_date_default = $_POST['receipt_date'] ?? date('Y-m-d');
        $supplier_ref_default = $_POST['supplier_ref'] ?? '';
        $overall_remark_default = $_POST['overall_remark'] ?? '';
        ?>

        <div class="bg-white shadow-sm rounded-xl border border-slate-200 p-4 sm:p-6 mb-6">
            <div class="flex items-center justify-between mb-4">
                <div>
                    <div class="text-xs uppercase text-slate-500">Receiving for PO</div>
                    <div class="text-lg font-semibold text-slate-900">
                        <?= htmlspecialchars($selectedPo['po_number']) ?>
                    </div>
                    <div class="mt-1 text-xs text-slate-500">
                        Order Date: <?= htmlspecialchars($selectedPo['order_date']) ?>
                        <?php if (!empty($selectedPo['expected_date'])): ?>
                            • Expected: <?= htmlspecialchars($selectedPo['expected_date']) ?>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="text-right text-xs text-slate-500">
                    Status:
                    <span class="inline-flex px-2 py-0.5 rounded-full text-[11px] font-medium
                        <?= ($selectedPo['status'] ?? 'draft') === 'draft'
                            ? 'bg-slate-100 text-slate-700'
                            : 'bg-emerald-50 text-emerald-700' ?>">
                        <?= htmlspecialchars(ucfirst($selectedPo['status'] ?? 'draft')) ?>
                    </span>
                </div>
            </div>

            <!-- Supplier / Deliver To (same style as PO view) -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4 po-header-grid">
                <!-- Supplier -->
                <div>
                    <div class="h-full rounded-lg border border-slate-200 bg-slate-50 px-3 py-3">
                        <h3 class="text-sm font-semibold text-slate-800 mb-2">Supplier</h3>
                        <div class="text-sm text-slate-700 space-y-1">
                            <div class="font-medium">
                                <?= htmlspecialchars($selectedPo['company_name'] ?? '') ?>
                                <?php if (!empty($selectedPo['supplier_code'])): ?>
                                    <span class="text-xs text-slate-400">
                                        (<?= htmlspecialchars($selectedPo['supplier_code']) ?>)
                                    </span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
                <!-- Deliver To -->
                <div>
                    <div class="h-full rounded-lg border border-slate-200 bg-slate-50 px-3 py-3">
                        <h3 class="text-sm font-semibold text-slate-800 mb-2">Deliver To</h3>
                        <div class="text-sm text-slate-700 space-y-1">
                            <?php if (!empty($selectedPo['warehouse_name'])): ?>
                                <div class="font-medium"><?= htmlspecialchars($selectedPo['warehouse_name']) ?></div>
                                <?php if (!empty($selectedPo['wh_address_line1'])): ?>
                                    <div><?= htmlspecialchars($selectedPo['wh_address_line1']) ?></div>
                                <?php endif; ?>
                                <?php if (!empty($selectedPo['wh_address_line2'])): ?>
                                    <div><?= htmlspecialchars($selectedPo['wh_address_line2']) ?></div>
                                <?php endif; ?>
                                <?php
                                $cityLine = [];
                                if (!empty($selectedPo['wh_city'])) $cityLine[] = $selectedPo['wh_city'];
                                if (!empty($selectedPo['wh_province_state'])) $cityLine[] = $selectedPo['wh_province_state'];
                                if (!empty($selectedPo['wh_postal_code'])) $cityLine[] = $selectedPo['wh_postal_code'];
                                ?>
                                <?php if (!empty($cityLine)): ?>
                                    <div><?= htmlspecialchars(implode(', ', $cityLine)) ?></div>
                                <?php endif; ?>
                                <?php if (!empty($selectedPo['wh_country'])): ?>
                                    <div><?= htmlspecialchars($selectedPo['wh_country']) ?></div>
                                <?php endif; ?>
                            <?php else: ?>
                                <div class="text-xs text-slate-500">No warehouse selected.</div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Receiving header fields -->
            <form method="post" action="?section=procurement&sub=receiving&action=receive_store">
                <?php if (function_exists('csrf_token')): ?>
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                <?php endif; ?>
                <input type="hidden" name="po_id" value="<?= (int)$selectedPo['id'] ?>">

                <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-4 text-sm">
                    <div>
                        <label class="block text-xs font-medium text-slate-600 mb-1">
                            Receipt Date
                        </label>
                        <input
                            type="date"
                            name="receipt_date"
                            value="<?= htmlspecialchars($receipt_date_default) ?>"
                            class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white text-sm
                                   focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800"
                        >
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-600 mb-1">
                            Supplier Ref / Invoice #
                        </label>
                        <input
                            type="text"
                            name="supplier_ref"
                            value="<?= htmlspecialchars($supplier_ref_default) ?>"
                            class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white text-sm
                                   focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800"
                        >
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-600 mb-1">
                            Overall Remark
                        </label>
                        <input
                            type="text"
                            name="overall_remark"
                            value="<?= htmlspecialchars($overall_remark_default) ?>"
                            class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white text-sm
                                   focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800"
                        >
                    </div>
                </div>

                <!-- Line items receiving -->
                <div class="overflow-x-auto">
                    <table class="min-w-full text-xs border border-slate-200 rounded-lg overflow-hidden">
                        <thead class="bg-slate-50 border-b border-slate-200">
                            <tr>
                                <th class="px-2 py-2 text-left font-semibold text-slate-600">Item</th>
                                <th class="px-2 py-2 text-right font-semibold text-slate-600">Ordered</th>
                                <th class="px-2 py-2 text-right font-semibold text-slate-600">Received</th>
                                <th class="px-2 py-2 text-right font-semibold text-slate-600">Remaining</th>
                                <th class="px-2 py-2 text-right font-semibold text-slate-600">Receive Now</th>
                                <th class="px-2 py-2 text-left font-semibold text-slate-600">UOM</th>
                                <th class="px-2 py-2 text-left font-semibold text-slate-600">Batch #</th>
                                <th class="px-2 py-2 text-left font-semibold text-slate-600">Expiry Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($selectedPoLines)): ?>
                                <tr>
                                    <td colspan="6" class="px-3 py-4 text-center text-slate-500">
                                        No line items for this PO.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($selectedPoLines as $idx => $li): ?>
                                    <?php
                                    $orderedQty = (float)($li['ordered_qty'] ?? 0);
                                    $already = (float)($alreadyReceivedMap[$li['item_id']] ?? 0);
                                    $remaining = max(0, $orderedQty - $already);
                                    ?>
                                    <tr class="border-b border-slate-100 hover:bg-slate-50">
                                        <td class="px-2 py-2 align-top">
                                            <div class="font-medium text-slate-800">
                                                <?= htmlspecialchars($li['sku'] ?? '') ?>
                                            </div>
                                            <div class="text-[11px] text-slate-600">
                                                <?= htmlspecialchars($li['name'] ?? '') ?>
                                                <?php if (!empty($li['cn_name'])): ?>
                                                    (<?= htmlspecialchars($li['cn_name']) ?>)
                                                <?php endif; ?>
                                            </div>
                                            <?php if (!empty($li['is_approved']) && !empty($li['qa_approval_exp_date'])): ?>
                                                <div class="mt-1 text-[10px] text-emerald-700">
                                                    QA approved until <?= htmlspecialchars($li['qa_approval_exp_date']) ?>
                                                </div>
                                            <?php elseif (!empty($li['is_approved'])): ?>
                                                <div class="mt-1 text-[10px] text-emerald-700">
                                                    QA approved
                                                </div>
                                            <?php else: ?>
                                                <div class="mt-1 text-[10px] text-amber-700">
                                                    QA approval missing
                                                </div>
                                            <?php endif; ?>
                                            <input type="hidden" name="line_id[]" value="<?= (int)$li['id'] ?>">
                                        </td>
                                        <td class="px-2 py-2 align-top text-right">
                                            <?= number_format($orderedQty, 2) ?>
                                        </td>
                                        <td class="px-2 py-2 align-top text-right">
                                            <?= number_format($already, 2) ?>
                                        </td>
                                        <td class="px-2 py-2 align-top text-right">
                                            <?= number_format($remaining, 2) ?>
                                        </td>
                                        <td class="px-2 py-2 align-top text-right">
                                            <input
                                                type="number"
                                                step="0.01"
                                                min="0"
                                                max="<?= htmlspecialchars($remaining) ?>"
                                                name="receive_qty[]"
                                                value="<?= $remaining > 0 ? number_format($remaining, 2, '.', '') : '0.00' ?>"
                                                class="w-24 px-2 py-1 text-right rounded-md border border-slate-300 bg-white
                                                       focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800"
                                            >
                                        </td>
                                        <td class="px-2 py-2 align-top">
                                            <?= htmlspecialchars($li['uom'] ?? '') ?>
                                        </td>
                                        <td class="px-2 py-2 align-top">
                                            <?php if (!empty($li['track_lot'])): ?>
                                                <input
                                                    type="text"
                                                    name="batch_number[]"
                                                    value=""
                                                    placeholder="Batch"
                                                    class="w-24 px-2 py-1 rounded-md border border-slate-300 bg-white
                                                           focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800"
                                                >
                                            <?php else: ?>
                                                <input type="hidden" name="batch_number[]" value="">
                                                <span class="text-[11px] text-slate-400">N/A</span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="px-2 py-2 align-top">
                                            <?php if (!empty($li['track_expiry'])): ?>
                                                <input
                                                    type="date"
                                                    name="expiry_date[]"
                                                    value=""
                                                    class="w-32 px-2 py-1 rounded-md border border-slate-300 bg-white text-[11px]
                                                           focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800"
                                                >
                                            <?php else: ?>
                                                <input type="hidden" name="expiry_date[]" value="">
                                                <span class="text-[11px] text-slate-400">N/A</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <div class="mt-4 flex justify-end gap-3">
                    <button type="submit"
                            class="inline-flex items-center gap-2 px-4 py-2 rounded-lg bg-slate-900 text-white text-sm font-medium hover:bg-slate-800">
                        <i data-lucide="package-plus" class="w-4 h-4"></i>
                        Save Receiving
                    </button>
                </div>
            </form>
        </div>

    <?php endif; ?>
</div>
