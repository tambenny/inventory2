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
$putawaySaved = isset($_GET['putaway_saved']) ? (int)($_GET['putaway_saved']) : 0;
$errors = [];
$success_message = '';
$lowTempLines = [];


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
               i.qa_approval, i.is_approved, i.qa_approval_exp_date,
               i.eatable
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
 * Fetch locations for a given warehouse (used by receiving storage popup).
 * Adjust table/column names if your schema differs.
 */
function rcv_fetch_locations(PDO $pdo, int $warehouseId): array
{
    if ($warehouseId <= 0) {
        return [];
    }

    $sql = "
        SELECT
            id,
            name
        FROM locations
        WHERE warehouse_id = :wh_id
        ORDER BY name
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([':wh_id' => $warehouseId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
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

    // Food safety fields (optional, used when PO has eatable items)
    $fs_vehicle_id        = trim($_POST['fs_vehicle_id'] ?? '');
    $fs_driver_name       = trim($_POST['fs_driver_name'] ?? '');
    $fs_delivery_company  = trim($_POST['fs_delivery_company'] ?? '');
    $fs_vehicle_clean     = $_POST['fs_vehicle_clean'] ?? null;
    $fs_vehicle_clean_notes = trim($_POST['fs_vehicle_clean_notes'] ?? '');
    $fs_pest_evidence     = $_POST['fs_pest_evidence'] ?? null;
    $fs_pest_notes        = trim($_POST['fs_pest_notes'] ?? '');
    $fs_vehicle_temp_raw  = trim($_POST['fs_vehicle_temp'] ?? '');
    $fs_vehicle_temp      = ($fs_vehicle_temp_raw === '') ? null : (float)$fs_vehicle_temp_raw;
    $fs_vehicle_temp_unit = $_POST['fs_vehicle_temp_unit'] ?? 'C';
    $fs_vehicle_temp_method = trim($_POST['fs_vehicle_temp_method'] ?? '');
    $fs_product_temp_raw  = trim($_POST['fs_product_temp'] ?? '');
    $fs_product_temp      = ($fs_product_temp_raw === '') ? null : (float)$fs_product_temp_raw;
    $fs_product_temp_unit = $_POST['fs_product_temp_unit'] ?? 'C';
    $fs_product_temp_items = trim($_POST['fs_product_temp_items'] ?? '');
    $fs_packaging_ok      = $_POST['fs_packaging_ok'] ?? 'ok';
    $fs_packaging_notes   = trim($_POST['fs_packaging_notes'] ?? '');
    $fs_labels_ok         = isset($_POST['fs_labels_ok']) ? 1 : 0;
    $fs_expiry_ok         = isset($_POST['fs_expiry_ok']) ? 1 : 0;
    $fs_overall_decision  = $_POST['fs_overall_decision'] ?? 'accepted';
    $fs_overall_notes     = trim($_POST['fs_overall_notes'] ?? '');
    $fs_receiver_name     = trim($_POST['fs_receiver_name'] ?? '');
    $fs_receiver_initials = trim($_POST['fs_receiver_initials'] ?? '');


    $line_ids          = $_POST['line_id'] ?? [];
    $receive_qtys      = $_POST['receive_qty'] ?? [];
    $reject_qtys       = $_POST['reject_qty'] ?? [];
    $reject_reasons    = $_POST['reject_reason'] ?? [];
    $line_dispositions = $_POST['line_disposition'] ?? [];
    $batch_numbers     = $_POST['batch_number'] ?? [];
    $expiry_dates      = $_POST['expiry_date'] ?? [];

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

            $hasPositiveReceive = false;
            $hasPositiveReject  = false;

            // Validate each line: positive qty and not exceeding remaining
            foreach ($line_ids as $idx => $lineIdRaw) {
                $lineId = (int)$lineIdRaw;
                $qty    = isset($receive_qtys[$idx]) ? (float)$receive_qtys[$idx] : 0;
                $rejQty = isset($reject_qtys[$idx]) ? (float)$reject_qtys[$idx] : 0;
                $disp   = $line_dispositions[$idx] ?? '';

                // Apply disposition: accept-only or reject-only
                if ($disp === 'accept') {
                    $rejQty = 0;
                } elseif ($disp === 'reject') {
                    $qty = 0;
                }

                if (!isset($lineById[$lineId])) {
                    $errors[] = 'Invalid line item in receiving data.';
                    break;
                }

                if ($qty < 0 || $rejQty < 0) {
                    $errors[] = 'Quantities cannot be negative.';
                    break;
                }

                if ($qty > 0) {
                    $hasPositiveReceive = true;
                }
                if ($rejQty > 0) {
                    $hasPositiveReject = true;
                }

                $line = $lineById[$lineId];
                $itemId      = (int)$line['item_id'];
                $orderedQty  = (float)($line['ordered_qty'] ?? 0);
                $alreadyForItem = (float)($perItemTotals[$itemId] ?? 0);
                $remainingBefore = $orderedQty - $alreadyForItem;
                if ($remainingBefore < 0) {
                    $remainingBefore = 0;
                }

                // Combined receive + reject cannot exceed remaining
                if ($qty + $rejQty > $remainingBefore + 0.00001) {
                    $itemLabel = $line['sku'] ?? ('ID ' . $itemId);
                    $errors[] = 'Receive + reject quantity cannot be greater than remaining for item ' . htmlspecialchars($itemLabel);
                    break;
                }

                // If overall decision is "rejected", user should not accept any qty
                if ($fs_overall_decision === 'rejected' && $qty > 0) {
                    $errors[] = 'Overall decision is Rejected, so receive quantities must all be zero.';
                    break;
                }

                // Tentatively accumulate so we can compute final status (only accepted qty increases received total)
                $perItemTotals[$itemId] = $alreadyForItem + $qty;
            }

            if (empty($errors)) {
                if ($fs_overall_decision === 'rejected') {
                    // For fully rejected deliveries we allow zero receive qty;
                    // you can still capture rejected_qty per line.
                    if (!$hasPositiveReject) {
                        $errors[] = 'When overall decision is Rejected, please enter at least one rejected quantity or change the decision.';
                    }
                } else {
                    if (!$hasPositiveReceive) {
                        $errors[] = 'Please enter at least one positive receive quantity.';
                    }
                }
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

                    $receiverName      = rcv_current_username();
                    $firstReceivingId = null;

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

                    // Optional: record rejected quantities per line in a separate table.
                    $stReject = null;
                    try {
                        $sqlReject = "INSERT INTO po_receiving_rejections
                            (po_id, po_item_id, item_id, rejected_qty, reason, created_at, created_by)
                            VALUES
                            (:po_id, :po_item_id, :item_id, :rejected_qty, :reason, NOW(), :created_by)";
                        $stReject = $pdo->prepare($sqlReject);
                    } catch (Exception $e) {
                        // If the rejections table doesn't exist yet, skip recording reject rows.
                        $stReject = null;
                    }

                    // Record line-level receiving rows (link target for receiving_food_safety)
                    $stPoRecv = null;
                    try {
                        $sqlPoRecv = "INSERT INTO po_receiving
                            (po_id, po_item_id, item_id, received_qty, lot_number, expiry_date, received_at, received_by)
                            VALUES
                            (:po_id, :po_item_id, :item_id, :received_qty, :lot_number, :expiry_date, :received_at, :received_by)";
                        $stPoRecv = $pdo->prepare($sqlPoRecv);
                    } catch (Exception $e) {
                        $stPoRecv = null;
                    }

                    foreach ($line_ids as $idx => $lineIdRaw) {
                        $lineId    = (int)$lineIdRaw;
                        $qty       = isset($receive_qtys[$idx]) ? (float)$receive_qtys[$idx] : 0;
                        $rejQty    = isset($reject_qtys[$idx]) ? (float)$reject_qtys[$idx] : 0;
                        $rejReason = trim($reject_reasons[$idx] ?? '');
                        $disp      = $line_dispositions[$idx] ?? '';

                        if (!isset($lineById[$lineId])) {
                            continue;
                        }

                        // Apply disposition
                        if ($disp === 'accept') {
                            $rejQty = 0;
                        } elseif ($disp === 'reject') {
                            $qty = 0;
                        }

                        $line     = $lineById[$lineId];
                        $poItemId = (int)$line['id'];
                        $itemId   = (int)$line['item_id'];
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

                        // Only create inventory transaction for accepted qty
                        if ($qty > 0) {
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

                        // Record receiving detail row (for traceability & FK to food safety)
                        if ($stPoRecv && ($qty > 0 || ($qty == 0 && $rejQty > 0 && $firstReceivingId === null))) {
                            $stPoRecv->execute([
                                ':po_id'        => $poId,
                                ':po_item_id'   => $poItemId,
                                ':item_id'      => $itemId,
                                ':received_qty' => $qty,
                                ':lot_number'   => $batch,
                                ':expiry_date'  => $expiryDate,
                                ':received_at'  => $trxDateTime,
                                ':received_by'  => $receiverName,
                            ]);
                            if ($firstReceivingId === null) {
                                $firstReceivingId = (int)$pdo->lastInsertId();
                            }
                        }

                        // Record any rejected quantity for this line (if table exists)
                        if ($stReject && $rejQty > 0) {
                            $stReject->execute([
                                ':po_id'        => $poId,
                                ':po_item_id'   => $poItemId,
                                ':item_id'      => $itemId,
                                ':rejected_qty' => $rejQty,
                                ':reason'       => $rejReason,
                                ':created_by'   => $createdByUser,
                            ]);
                        }
                    }

// Update PO status based on receiving
                    $newStatus = $allFullyReceived ? 'closed' : 'partial';
                    $stPoUpd = $pdo->prepare("UPDATE purchase_orders SET status = :status, updated_at = NOW() WHERE id = :id");
                    $stPoUpd->execute([
                        ':status' => $newStatus,
                        ':id'     => $poId,
                    ]);

                    // If any item on this PO is flagged as eatable, store a food safety record
                    $poHasEatable = false;
                    foreach ($poLines as $fsLine) {
                        if (!empty($fsLine['eatable'])) {
                            $poHasEatable = true;
                            break;
                        }
                    }

                    if ($poHasEatable) {
                        // Determine which po_receiving row to link to:
                        // 1) Prefer the first receiving row we created for this transaction.
                        // 2) If none (e.g. fully rejected delivery), try to insert a zero-qty row for the first PO line.
                        $receivingIdForFs = $firstReceivingId;

                        if ($receivingIdForFs === null && isset($stPoRecv) && $stPoRecv && !empty($lineById)) {
                            $anyLine  = reset($lineById);
                            $poItemIdFs = (int)$anyLine['id'];
                            $itemIdFs   = (int)$anyLine['item_id'];

                            try {
                                $stPoRecv->execute([
                                    ':po_id'        => $poId,
                                    ':po_item_id'   => $poItemIdFs,
                                    ':item_id'      => $itemIdFs,
                                    ':received_qty' => 0,
                                    ':lot_number'   => null,
                                    ':expiry_date'  => null,
                                    ':received_at'  => $trxDateTime,
                                    ':received_by'  => $receiverName,
                                ]);
                                $receivingIdForFs = (int)$pdo->lastInsertId();
                            } catch (Exception $e) {
                                // If this fails, we'll skip inserting food safety to avoid FK errors.
                            }
                        }

                        if ($receivingIdForFs) {
                            $sqlFs = "INSERT INTO receiving_food_safety (
                                receiving_id,
                                vehicle_id, driver_name, delivery_company,
                                vehicle_clean, vehicle_clean_notes,
                                pest_evidence, pest_notes,
                                vehicle_temp, vehicle_temp_unit, vehicle_temp_method,
                                product_temp, product_temp_unit, product_temp_items,
                                packaging_ok, packaging_notes,
                                labels_ok, expiry_ok,
                                overall_decision, overall_notes,
                                receiver_name, receiver_initials,
                                created_at
                            ) VALUES (
                                :receiving_id,
                                :vehicle_id, :driver_name, :delivery_company,
                                :vehicle_clean, :vehicle_clean_notes,
                                :pest_evidence, :pest_notes,
                                :vehicle_temp, :vehicle_temp_unit, :vehicle_temp_method,
                                :product_temp, :product_temp_unit, :product_temp_items,
                                :packaging_ok, :packaging_notes,
                                :labels_ok, :expiry_ok,
                                :overall_decision, :overall_notes,
                                :receiver_name, :receiver_initials,
                                NOW()
                            )";
                            $stFs = $pdo->prepare($sqlFs);
                            $stFs->execute([
                                ':receiving_id'      => $receivingIdForFs,
                                ':vehicle_id'        => $fs_vehicle_id,
                                ':driver_name'       => $fs_driver_name,
                                ':delivery_company'  => $fs_delivery_company,
                                ':vehicle_clean'     => $fs_vehicle_clean,
                                ':vehicle_clean_notes' => $fs_vehicle_clean_notes,
                                ':pest_evidence'     => $fs_pest_evidence,
                                ':pest_notes'        => $fs_pest_notes,
                                ':vehicle_temp'      => $fs_vehicle_temp,
                                ':vehicle_temp_unit' => $fs_vehicle_temp_unit,
                                ':vehicle_temp_method' => $fs_vehicle_temp_method,
                                ':product_temp'      => $fs_product_temp,
                                ':product_temp_unit' => $fs_product_temp_unit,
                                ':product_temp_items'=> $fs_product_temp_items,
                                ':packaging_ok'      => $fs_packaging_ok,
                                ':packaging_notes'   => $fs_packaging_notes,
                                ':labels_ok'         => $fs_labels_ok,
                                ':expiry_ok'         => $fs_expiry_ok,
                                ':overall_decision'  => $fs_overall_decision,
                                ':overall_notes'     => $fs_overall_notes,
                                ':receiver_name'     => $fs_receiver_name,
                                ':receiver_initials' => $fs_receiver_initials,
                            ]);
                        }
                    }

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

// Handle post-putaway location assignment for low-temp items
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'save_putaway') {
    if (function_exists('validate_csrf')) {
        if (!validate_csrf($_POST['csrf_token'] ?? '')) {
            $errors[] = 'Security token invalid. Please refresh and try again.';
        }
    }

    $poId        = isset($_POST['po_id']) ? (int)$_POST['po_id'] : 0;
    $warehouseId = isset($_POST['warehouse_id']) ? (int)$_POST['warehouse_id'] : 0;

    $recvIds    = $_POST['putaway_po_receiving_id'] ?? [];
    $itemIds    = $_POST['putaway_item_id'] ?? [];
    $qtys       = $_POST['putaway_qty'] ?? [];
    $locationIds= $_POST['putaway_location_id'] ?? [];

    if ($poId <= 0 || $warehouseId <= 0) {
        $errors[] = 'Missing PO or warehouse for put-away.';
    }

    if (empty($recvIds)) {
        $errors[] = 'No put-away rows submitted.';
    }

    // If this warehouse has defined locations, then any row with qty > 0
    // must have a location selected. Prevent saving if any such row is missing location.
    if ($warehouseId > 0 && empty($errors)) {
        $locsForWarehouse = rcv_fetch_locations($pdo, $warehouseId);
        if (!empty($locsForWarehouse)) {
            foreach ($recvIds as $idx => $recvIdRaw) {
                $qty   = isset($qtys[$idx]) ? (float)$qtys[$idx] : 0;
                $locId = isset($locationIds[$idx]) ? (int)$locationIds[$idx] : 0;

                // Only enforce when user is actually putting away some quantity
                if ($qty > 0 && $locId <= 0) {
                    $errors[] = 'Location is required for all items because this warehouse has defined locations.';
                    break;
                }
            }
        }
    }

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            $trxTypeCode = rcv_get_po_receipt_trx_code($pdo);

            foreach ($recvIds as $idx => $recvIdRaw) {
                $recvId = (int)$recvIdRaw;
                $itemId = isset($itemIds[$idx]) ? (int)$itemIds[$idx] : 0;
                $qty    = isset($qtys[$idx]) ? (float)$qtys[$idx] : 0;
                $locId  = isset($locationIds[$idx]) ? (int)$locationIds[$idx] : 0;

                if ($itemId <= 0 || $qty <= 0 || $locId <= 0) {
                    continue;
                }

                // Update the most recent PO_RECEIPT inventory transaction
                // for this item/PO/warehouse with no location set yet.
                $sqlUpd = "UPDATE inventory_transactions it
                           SET it.location_id = :loc_id
                           WHERE it.item_id = :item_id
                             AND it.warehouse_id = :wh_id
                             AND it.source_document_type = 'PO'
                             AND it.source_document_id = :po_id
                             AND it.transaction_type = :trx_code
                             AND it.location_id IS NULL
                           ORDER BY it.transaction_date DESC, it.id DESC
                           LIMIT 1";
                $stUpd = $pdo->prepare($sqlUpd);
                $stUpd->execute([
                    ':loc_id'   => $locId,
                    ':item_id'  => $itemId,
                    ':wh_id'    => $warehouseId,
                    ':po_id'    => $poId,
                    ':trx_code' => $trxTypeCode,
                ]);

                // Also store the location to po_receiving if you later add a column there,
                // but for now we only update the inventory transaction.
            }

            $pdo->commit();

            // After successfully saving put-away locations, redirect back to receiving page
            header(
                'Location: index.php?section=procurement&sub=receiving'
                . '&po_id=' . $poId
                . '&putaway_saved=1'
            );
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = 'Database error while saving put-away locations: ' . $e->getMessage();
        }
    } else {
        // Keep $action as 'save_putaway' so that the modal can be re-opened with errors
        $poIdFromGet = $poId;
    }
}

// --- Prepare data for rendering ---------------------------------

$suppliers = rcv_fetch_suppliers($pdo);

$search_po_number   = $_GET['search_po_number']   ?? '';
$search_supplier_id = isset($_GET['search_supplier_id']) ? (int)$_GET['search_supplier_id'] : 0;
$search_order_date  = $_GET['search_order_date']  ?? '';  // NEW: search by order date

$openPosForSupplier = [];

// NEW: datalist suggestions for PO numbers
$poListForSearch = [];
try {
    $stPoList = $pdo->query("
        SELECT DISTINCT po_number
        FROM purchase_orders
        WHERE deleted_at IS NULL
        ORDER BY po_number DESC
        LIMIT 100
    ");
    $poListForSearch = $stPoList->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $poListForSearch = [];
}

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
} elseif ($search_po_number !== '' || $search_order_date !== '') {
    // NEW: search by PO number + optional order date
    $sqlSearchPo = "
        SELECT id, po_number, supplier_id
        FROM purchase_orders
        WHERE 1 = 1
          AND status <> 'CLOSED'
    ";
    $params = [];
    if ($search_po_number !== '') {
        $sqlSearchPo .= " AND po_number LIKE :pno";
        $params[':pno'] = '%' . $search_po_number . '%';
    }
    if ($search_order_date !== '') {
        $sqlSearchPo .= " AND DATE(order_date) = :odate";
        $params[':odate'] = $search_order_date;
    }
    $sqlSearchPo .= " ORDER BY created_at DESC LIMIT 1";

    $st = $pdo->prepare($sqlSearchPo);
    $st->execute($params);
    $candidate = $st->fetch(PDO::FETCH_ASSOC);
    if ($candidate) {
        $poIdFromGet = (int)$candidate['id'];
        $selectedPo       = rcv_fetch_po_header($pdo, $poIdFromGet);
        $selectedPoLines  = rcv_fetch_po_lines($pdo, $poIdFromGet);
        $alreadyReceivedMap = rcv_fetch_already_received($pdo, $poIdFromGet);
    }
}

// Build list of items that still need storage location (location_id NULL or 0)
// after a successful receiving. This drives the post-receiving storage popup.
if (!$putawaySaved && !empty($selectedPo) && (!empty($success_message) || ($action === 'save_putaway' && !empty($errors)))) {
    $lowTempLines = [];
    try {
        $trxTypeCode = rcv_get_po_receipt_trx_code($pdo);
        $whIdForPut  = (int)($selectedPo['warehouse_id'] ?? 0);
        if ($whIdForPut > 0 && !empty($selectedPo['id'])) {
            $sqlLowTemp = "
                SELECT
                    it.item_id,
                    i.sku,
                    i.name,
                    SUM(it.quantity) AS qty
                FROM inventory_transactions it
                JOIN items i ON it.item_id = i.id
                WHERE it.source_document_type = 'PO'
                  AND it.source_document_id   = :po_id
                  AND it.transaction_type     = :trx_code
                  AND it.warehouse_id         = :wh_id
                  AND it.quantity             > 0
                  AND (it.location_id IS NULL OR it.location_id = 0)
                GROUP BY it.item_id, i.sku, i.name
                ORDER BY i.sku, i.name
            ";
            $stLowTemp = $pdo->prepare($sqlLowTemp);
            $stLowTemp->execute([
                ':po_id'    => (int)$selectedPo['id'],
                ':trx_code' => $trxTypeCode,
                ':wh_id'    => $whIdForPut,
            ]);
            $rowsLowTemp = $stLowTemp->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rowsLowTemp as $rowLt) {
                $lowTempLines[] = [
                    'po_receiving_id' => 0, // placeholder for future use
                    'item_id'        => (int)($rowLt['item_id'] ?? 0),
                    'sku'            => $rowLt['sku'] ?? '',
                    'name'           => $rowLt['name'] ?? '',
                    'qty'            => $rowLt['qty'] ?? 0,
                ];
            }
        }
    } catch (Exception $e) {
        // Don't block rendering if this fails; just log and skip popup.
        error_log('receiving.php lowTempLines build error: ' . $e->getMessage());
        $lowTempLines = [];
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

    <?php
    // After a successful receiving, if we detected low-temperature items,
    // popup a modal to assign storage locations in the same warehouse.
    if (!$putawaySaved && !empty($lowTempLines) && !empty($selectedPo) && (!empty($success_message) || ($action === 'save_putaway' && !empty($errors)))) :
        $whIdPutaway = (int)($selectedPo['warehouse_id'] ?? 0);
        $locsPutaway = $whIdPutaway > 0 ? rcv_fetch_locations($pdo, $whIdPutaway) : [];
    ?>
        <div id="low-temp-putaway-modal" class="fixed inset-0 z-40 flex items-center justify-center bg-black/40">
            <div class="bg-white w-full max-w-3xl rounded-xl shadow-lg border border-slate-200 p-4 sm:p-6 relative">
                <button id="low-temp-putaway-close"
                        class="absolute top-2 right-2 text-slate-400 hover:text-slate-600"
                        type="button">
                    <span class="sr-only">Close</span>
                    <i data-lucide="x" class="w-4 h-4"></i>
                </button>

                <?php if ($action === 'save_putaway' && !empty($errors)): ?>
                    <div class="mb-3 rounded-md border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700">
                        <strong class="block mb-1">Please fix the following:</strong>
                        <ul class="list-disc list-inside space-y-0.5">
                            <?php foreach ($errors as $err): ?>
                                <li><?= htmlspecialchars($err) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <h2 class="text-sm font-semibold text-slate-800 mb-2 flex items-center gap-2">
                    <i data-lucide="thermometer-snowflake" class="w-4 h-4"></i>
                    Put Away – Low Temperature Items
                </h2>
                <p class="text-xs text-slate-500 mb-3">
                    These items require chilled or frozen storage. Please select a location in warehouse
                    <span class="font-semibold">
                        <?= htmlspecialchars($selectedPo['warehouse_name'] ?? '') ?>
                    </span>.
                </p>

                <?php if (empty($locsPutaway)): ?>
                    <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800 mb-2">
                        No locations found for this warehouse. Please create locations in the Inventory &gt; Locations module first.
                    </div>
                    <div class="flex justify-end mt-3">
                        <button type="button" id="low-temp-putaway-close-fallback"
                                class="btn btn-outline btn-sm">
                            Close
                        </button>
                    </div>
                <?php else: ?>
                    <form method="post" action="?section=procurement&sub=receiving&action=save_putaway&po_id=<?= (int)($selectedPo['id'] ?? 0) ?>">
                        <?php if (function_exists('csrf_token')): ?>
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
                        <?php endif; ?>
                        <input type="hidden" name="po_id" value="<?= (int)($selectedPo['id'] ?? 0) ?>">
                        <input type="hidden" name="warehouse_id" value="<?= $whIdPutaway ?>">

                        <div class="overflow-x-auto border border-slate-200 rounded-lg mb-3">
                            <table class="min-w-full text-xs">
                                <thead class="bg-slate-100 border-b border-slate-200">
                                    <tr>
                                        <th class="px-2 py-2 text-left font-semibold text-slate-600">Item</th>
                                        <th class="px-2 py-2 text-right font-semibold text-slate-600">Qty</th>
                                        <th class="px-2 py-2 text-left font-semibold text-slate-600">Location</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($lowTempLines as $idx => $lt): ?>
                                        <tr class="border-b border-slate-100">
                                            <td class="px-2 py-2 align-top">
                                                <div class="font-medium text-slate-800">
                                                    <?= htmlspecialchars($lt['sku'] ?? '') ?>
                                                </div>
                                                <div class="text-[11px] text-slate-600">
                                                    <?= htmlspecialchars($lt['name'] ?? '') ?>
                                                </div>
                                                <input type="hidden" name="putaway_po_receiving_id[]" value="<?= (int)($lt['po_receiving_id'] ?? 0) ?>">
                                                <input type="hidden" name="putaway_item_id[]" value="<?= (int)($lt['item_id'] ?? 0) ?>">
                                                <input type="hidden" name="putaway_qty[]" value="<?= htmlspecialchars($lt['qty'] ?? '') ?>">
                                            </td>
                                            <td class="px-2 py-2 text-right align-top">
                                                <?= htmlspecialchars($lt['qty'] ?? '') ?>
                                            </td>
                                            <td class="px-2 py-2 align-top">
                                                <select name="putaway_location_id[]" class="select w-full">
                                                    <option value="">Select location...</option>
                                                    <?php foreach ($locsPutaway as $loc): ?>
                                                        <option value="<?= (int)$loc['id'] ?>">
                                                            <?= htmlspecialchars($loc['name']) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <div class="flex justify-end mt-2 gap-2">
                            <button type="button" id="low-temp-putaway-close-secondary"
                                    class="btn btn-outline btn-sm">
                                Cancel
                            </button>
                            <button type="submit" class="btn btn-primary btn-sm">
                                Save Pending Storage Locations
                            </button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        </div>
        <script>
        document.addEventListener('DOMContentLoaded', function () {
            var modal   = document.getElementById('low-temp-putaway-modal');
            var buttons = [
                document.getElementById('low-temp-putaway-close'),
                document.getElementById('low-temp-putaway-close-fallback'),
                document.getElementById('low-temp-putaway-close-secondary')
            ].filter(function (b) { return !!b; });

            buttons.forEach(function (btn) {
                btn.addEventListener('click', function (ev) {
                    ev.preventDefault();
                    if (modal) {
                        modal.parentNode.removeChild(modal);
                    }
                });
            });
        });
        </script>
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
                <div class="flex flex-col gap-2">
                    <div class="flex gap-2">
                        <input
                            type="text"
                            name="search_po_number"
                            list="po_number_list"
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

                    <!-- NEW: Order Date filter -->
                    <div class="flex gap-2 items-center">
                        <label class="text-xs font-medium text-slate-600 w-24">
                            Order Date
                        </label>
                        <input
                            type="date"
                            name="search_order_date"
                            value="<?= htmlspecialchars($search_order_date) ?>"
                            class="px-2 py-1 rounded-md border border-slate-300 bg-white text-sm
                                   focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800"
                        >
                    </div>

                    <p class="mt-1 text-xs text-slate-500">
                        Receiving will start with PO number and optional order date. Enter a PO and press Go.
                    </p>
                </div>

                <!-- datalist for PO suggestions -->
                <datalist id="po_number_list">
                    <?php foreach ($poListForSearch as $poRow): ?>
                        <option value="<?= htmlspecialchars($poRow['po_number']) ?>"></option>
                    <?php endforeach; ?>
                </datalist>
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
        $receipt_date_default      = $_POST['receipt_date'] ?? date('Y-m-d');
        $supplier_ref_default      = $_POST['supplier_ref'] ?? '';
        $overall_remark_default    = $_POST['overall_remark'] ?? '';

        // Food safety defaults for sticky form fields
        $fs_vehicle_id_default        = $_POST['fs_vehicle_id'] ?? '';
        $fs_driver_name_default       = $_POST['fs_driver_name'] ?? '';
        $fs_delivery_company_default  = $_POST['fs_delivery_company'] ?? '';
        $fs_vehicle_clean_default     = $_POST['fs_vehicle_clean'] ?? '';
        $fs_vehicle_clean_notes_default = $_POST['fs_vehicle_clean_notes'] ?? '';
        $fs_pest_evidence_default     = $_POST['fs_pest_evidence'] ?? '';
        $fs_pest_notes_default        = $_POST['fs_pest_notes'] ?? '';
        $fs_vehicle_temp_default      = $_POST['fs_vehicle_temp'] ?? '';
        $fs_vehicle_temp_unit_default = $_POST['fs_vehicle_temp_unit'] ?? 'C';
        $fs_vehicle_temp_method_default = $_POST['fs_vehicle_temp_method'] ?? '';
        $fs_product_temp_default      = $_POST['fs_product_temp'] ?? '';
        $fs_product_temp_unit_default = $_POST['fs_product_temp_unit'] ?? 'C';
        $fs_product_temp_items_default = $_POST['fs_product_temp_items'] ?? '';
        $fs_packaging_ok_default      = $_POST['fs_packaging_ok'] ?? 'ok';
        $fs_packaging_notes_default   = $_POST['fs_packaging_notes'] ?? '';
        $fs_labels_ok_default         = isset($_POST['fs_labels_ok']) ? 1 : 0;
        $fs_expiry_ok_default         = isset($_POST['fs_expiry_ok']) ? 1 : 0;
        $fs_overall_decision_default  = $_POST['fs_overall_decision'] ?? 'accepted';
        $fs_overall_notes_default     = $_POST['fs_overall_notes'] ?? '';
        $fs_receiver_name_default     = $_POST['fs_receiver_name'] ?? '';
        $fs_receiver_initials_default = $_POST['fs_receiver_initials'] ?? '';

        // Does this PO contain any eatable items?
        $poHasEatable = false;
        foreach ($selectedPoLines as $li) {
            if (!empty($li['eatable'])) {
                $poHasEatable = true;
                break;
            }
        }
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

                <?php if ($poHasEatable): ?>
                <!-- Receiving Food Safety Check (shown because this PO has eatable items) -->
                <div class="mt-6 border-t border-slate-200 pt-4">
                    <div class="flex items-center justify-between mb-3">
                        <h2 class="text-sm font-semibold text-slate-800 flex items-center gap-2">
                            <i data-lucide="thermometer" class="w-4 h-4"></i>
                            Receiving Food Safety Check
                        </h2>
                        <span class="text-[11px] font-medium text-rose-600 uppercase">
                            Required for eatable items
                        </span>
                    </div>

                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4 text-xs md:text-sm">
                        <div class="space-y-2">
                            <div>
                                <label class="block text-xs font-medium text-slate-600 mb-1">Vehicle / Truck ID</label>
                                <input type="text" name="fs_vehicle_id"
                                       value="<?= htmlspecialchars($fs_vehicle_id_default) ?>"
                                       class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white
                                              focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800">
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-600 mb-1">Driver Name</label>
                                <input type="text" name="fs_driver_name"
                                       value="<?= htmlspecialchars($fs_driver_name_default) ?>"
                                       class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white
                                              focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800">
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-600 mb-1">Delivery Company</label>
                                <input type="text" name="fs_delivery_company"
                                       value="<?= htmlspecialchars($fs_delivery_company_default) ?>"
                                       class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white
                                              focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800">
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-600 mb-1">Vehicle Clean?</label>
                                <select name="fs_vehicle_clean"
                                        class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white
                                               focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800">
                                    <option value="">-- Select --</option>
                                    <option value="yes" <?= $fs_vehicle_clean_default === 'yes' ? 'selected' : '' ?>>Yes</option>
                                    <option value="no"  <?= $fs_vehicle_clean_default === 'no'  ? 'selected' : '' ?>>No</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-600 mb-1">Vehicle Clean Notes</label>
                                <input type="text" name="fs_vehicle_clean_notes"
                                       value="<?= htmlspecialchars($fs_vehicle_clean_notes_default) ?>"
                                       class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white
                                              focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800">
                            </div>
                        </div>

                        <div class="space-y-2">
                            <div>
                                <label class="block text-xs font-medium text-slate-600 mb-1">Pest Evidence?</label>
                                <select name="fs_pest_evidence"
                                        class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white
                                               focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800">
                                    <option value="">-- Select --</option>
                                    <option value="yes" <?= $fs_pest_evidence_default === 'yes' ? 'selected' : '' ?>>Yes</option>
                                    <option value="no"  <?= $fs_pest_evidence_default === 'no'  ? 'selected' : '' ?>>No</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-600 mb-1">Pest Notes</label>
                                <input type="text" name="fs_pest_notes"
                                       value="<?= htmlspecialchars($fs_pest_notes_default) ?>"
                                       class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white
                                              focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800">
                            </div>

                            <div class="grid grid-cols-3 gap-2 items-end">
                                <div>
                                    <label class="block text-xs font-medium text-slate-600 mb-1">Vehicle Temp</label>
                                    <input type="number" step="0.01" name="fs_vehicle_temp"
                                           value="<?= htmlspecialchars($fs_vehicle_temp_default) ?>"
                                           class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white
                                                  focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800">
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-slate-600 mb-1">Unit</label>
                                    <select name="fs_vehicle_temp_unit"
                                            class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white
                                                   focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800">
                                        <option value="C" <?= $fs_vehicle_temp_unit_default === 'C' ? 'selected' : '' ?>>°C</option>
                                        <option value="F" <?= $fs_vehicle_temp_unit_default === 'F' ? 'selected' : '' ?>>°F</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-slate-600 mb-1">Method</label>
                                    <input type="text" name="fs_vehicle_temp_method"
                                           value="<?= htmlspecialchars($fs_vehicle_temp_method_default) ?>"
                                           class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white
                                                  focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800">
                                </div>
                            </div>

                            <div class="grid grid-cols-2 gap-2 items-end mt-2">
                                <div>
                                    <label class="block text-xs font-medium text-slate-600 mb-1">Product Temp</label>
                                    <input type="number" step="0.01" name="fs_product_temp"
                                           value="<?= htmlspecialchars($fs_product_temp_default) ?>"
                                           class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white
                                                  focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800">
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-slate-600 mb-1">Unit</label>
                                    <select name="fs_product_temp_unit"
                                            class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white
                                                   focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800">
                                        <option value="C" <?= $fs_product_temp_unit_default === 'C' ? 'selected' : '' ?>>°C</option>
                                        <option value="F" <?= $fs_product_temp_unit_default === 'F' ? 'selected' : '' ?>>°F</option>
                                    </select>
                                </div>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-600 mb-1">Items Checked for Temp</label>
                                <input type="text" name="fs_product_temp_items"
                                       value="<?= htmlspecialchars($fs_product_temp_items_default) ?>"
                                       class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white
                                              focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800">
                            </div>
                        </div>

                        <div class="space-y-2">
                            <div>
                                <label class="block text-xs font-medium text-slate-600 mb-1">Packaging Condition</label>
                                <select name="fs_packaging_ok"
                                        class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white
                                               focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800">
                                    <option value="ok" <?= $fs_packaging_ok_default === 'ok' ? 'selected' : '' ?>>OK</option>
                                    <option value="issue" <?= $fs_packaging_ok_default === 'issue' ? 'selected' : '' ?>>Issue</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-600 mb-1">Packaging Notes</label>
                                <input type="text" name="fs_packaging_notes"
                                       value="<?= htmlspecialchars($fs_packaging_notes_default) ?>"
                                       class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white
                                              focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800">
                            </div>

                            <div class="flex items-center gap-4 mt-2">
                                <label class="inline-flex items-center gap-2 text-xs text-slate-700">
                                    <input type="checkbox" name="fs_labels_ok" value="1"
                                           class="rounded border-slate-300 text-slate-900 focus:ring-slate-800"
                                           <?= $fs_labels_ok_default ? 'checked' : '' ?>>
                                    Labels OK
                                </label>
                                <label class="inline-flex items-center gap-2 text-xs text-slate-700">
                                    <input type="checkbox" name="fs_expiry_ok" value="1"
                                           class="rounded border-slate-300 text-slate-900 focus:ring-slate-800"
                                           <?= $fs_expiry_ok_default ? 'checked' : '' ?>>
                                    Expiry Dates OK
                                </label>
                            </div>

                            <div class="mt-2">
                                <label class="block text-xs font-medium text-slate-600 mb-1">Overall Decision</label>
                                <select name="fs_overall_decision"
                                        class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white
                                               focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800">
                                    <option value="accepted" <?= $fs_overall_decision_default === 'accepted' ? 'selected' : '' ?>>Accepted</option>
                                    <option value="accepted_with_notes" <?= $fs_overall_decision_default === 'accepted_with_notes' ? 'selected' : '' ?>>Accepted with Notes</option>
                                    <option value="rejected" <?= $fs_overall_decision_default === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-600 mb-1">Overall Notes</label>
                                <textarea name="fs_overall_notes" rows="3"
                                          class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white
                                                 focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800"><?= htmlspecialchars($fs_overall_notes_default) ?></textarea>
                            </div>

                            <div class="grid grid-cols-2 gap-2 mt-2">
                                <div>
                                    <label class="block text-xs font-medium text-slate-600 mb-1">Receiver Name</label>
                                    <input type="text" name="fs_receiver_name"
                                           value="<?= htmlspecialchars($fs_receiver_name_default) ?>"
                                           class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white
                                                  focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800">
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-slate-600 mb-1">Initials</label>
                                    <input type="text" name="fs_receiver_initials"
                                           value="<?= htmlspecialchars($fs_receiver_initials_default) ?>"
                                           class="block w-full px-2 py-1 rounded-md border border-slate-300 bg-white
                                                  focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800">
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <!-- Line items receiving -->
                <div class="overflow-x-auto">
                    <table class="min-w-full text-xs border border-slate-200 rounded-lg overflow-hidden">
                        <thead class="bg-slate-50 border-b border-slate-200">
                            <tr>
                                <th class="px-2 py-2 text-left font-semibold text-slate-600">Item</th>
                                <th class="px-2 py-2 text-right font-semibold text-slate-600">Ordered</th>
                                <th class="px-2 py-2 text-right font-semibold text-slate-600">Received</th>
                                <th class="px-2 py-2 text-right font-semibold text-slate-600">Remaining</th>
                                <th class="px-2 py-2 text-left font-semibold text-slate-600">Disposition</th>
                                <th class="px-2 py-2 text-right font-semibold text-slate-600">Accept Qty</th>
                                <th class="px-2 py-2 text-right font-semibold text-slate-600">Reject Qty</th>
                                <th class="px-2 py-2 text-left font-semibold text-slate-600">Reject Reason</th>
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
                                        <td class="px-2 py-2 align-top">
                                            <select
                                                name="line_disposition[]"
                                                class="w-28 px-2 py-1 rounded-md border border-slate-300 bg-white text-[11px]
                                                       focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800"
                                            >
                                                <option value="">-- Select --</option>
                                                <option value="accept">Accept</option>
                                                <option value="reject">Reject</option>
                                                <option value="both">Accept &amp; Reject</option>
                                            </select>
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
                                        <td class="px-2 py-2 align-top text-right">
                                            <input
                                                type="number"
                                                step="0.01"
                                                min="0"
                                                max="<?= htmlspecialchars($remaining) ?>"
                                                name="reject_qty[]"
                                                value="0.00"
                                                class="w-24 px-2 py-1 text-right rounded-md border border-slate-300 bg-white
                                                       focus:outline-none focus:ring-2 focus:ring-slate-800 focus:border-slate-800"
                                            >
                                        </td>
                                        <td class="px-2 py-2 align-top">
                                            <input
                                                type="text"
                                                name="reject_reason[]"
                                                value=""
                                                placeholder="Reason (packing, temp, quality...)"
                                                class="w-40 px-2 py-1 rounded-md border border-slate-300 bg-white text-[11px]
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
