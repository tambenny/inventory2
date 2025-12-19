<?php
// modules/sales/handling.php
// Capture handling events (inbound/outbound) for storage client billing.
// Reuses existing helpers (g(), p(), redirect(), check_csrf(), bool01()).

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (!function_exists('check_csrf')) {
    function check_csrf(): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            return;
        }
        $token = $_POST['csrf'] ?? '';
        if (empty($token) || empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
            http_response_code(400);
            die('Invalid CSRF token');
        }
    }
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$CSRF = $_SESSION['csrf_token'];

$SALES_BASE = $SELF . '?section=sales&sub=handling';
$flash      = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);
$viewParam      = g('view', '');
$isInvoiceView  = ($viewParam === 'invoice') || isset($_GET['invoice_id']);

// Hardcoded rates (before tax)
const HND_RATE_INBOUND_PALLET    = 10.0;
const HND_RATE_INBOUND_CASE      = 1.0;
const HND_RATE_OUT_DTC_CASE      = 3.0;
const HND_RATE_OUT_RETAIL_CASE   = 2.0;
const HND_RATE_OUT_WHOLESALE_PAL = 35.0;
const HND_RATE_DRY_STORAGE_PAL   = 50.0; // per pallet per month
const HND_MIN_OUT_DTC            = 50.0;
const HND_MIN_OUT_RETAIL         = 50.0;
const TAX_RATE_HST               = 0.13;

$eventTypes = [
    'INBOUND'            => 'Inbound (Pallet/Case)',
    'OUTBOUND_DTC'       => 'Outbound DTC',
    'OUTBOUND_RETAIL'    => 'Outbound Retail',
    'OUTBOUND_WHOLESALE' => 'Outbound Wholesale',
];

// -------------------------------------------------------------------------
// Helpers
// -------------------------------------------------------------------------
function compute_handling_charge(string $eventType, float $pallets, float $cases): float
{
    switch ($eventType) {
        case 'INBOUND':
            return ($pallets * HND_RATE_INBOUND_PALLET) + ($cases * HND_RATE_INBOUND_CASE);
        case 'OUTBOUND_DTC':
            if ($cases <= 0) return 0.0;
            return max($cases * HND_RATE_OUT_DTC_CASE, HND_MIN_OUT_DTC);
        case 'OUTBOUND_RETAIL':
            if ($cases <= 0) return 0.0;
            return max($cases * HND_RATE_OUT_RETAIL_CASE, HND_MIN_OUT_RETAIL);
        case 'OUTBOUND_WHOLESALE':
            return $pallets * HND_RATE_OUT_WHOLESALE_PAL;
        default:
            return 0.0;
    }
}

// -------------------------------------------------------------------------
// Fetch dropdown data
// -------------------------------------------------------------------------
// No supplier/warehouse/items needed for this simple capture screen.
$suppliers = [];
$items     = [];
$warehouses= [];

// -------------------------------------------------------------------------
// Invoice defaults (period)
// -------------------------------------------------------------------------
$today        = new DateTimeImmutable('today');
$firstOfMonth = $today->modify('first day of this month');
$prevMonthStart = $firstOfMonth->modify('-1 month')->format('Y-m-01');
$prevMonthEnd   = $firstOfMonth->format('Y-m-d');

// -------------------------------------------------------------------------
// Form state defaults
// -------------------------------------------------------------------------
$mode      = 'create';
$editId    = 0;
$formState = [
    'event_type'        => 'INBOUND',
    'cases_total'       => 0,
    'pallets_total'     => 0,
    'cases_inbound'     => 0,
    'pallets_wholesale' => 0,
    'event_at'          => date('Y-m-d\TH:i'),
];

// -------------------------------------------------------------------------
// Handle GET edit mode
// -------------------------------------------------------------------------
if (g('action', '') === 'edit') {
    $editId = (int) g('id', 0);
    if ($editId > 0) {
        $st = $pdo->prepare("SELECT * FROM handling_events WHERE id = :id");
        $st->execute([':id' => $editId]);
        $rowEdit = $st->fetch(PDO::FETCH_ASSOC);
        if ($rowEdit) {
            $mode = 'edit';
            $formState['event_type'] = $rowEdit['event_type'] ?? 'INBOUND';
            $formState['event_at']   = !empty($rowEdit['event_at']) ? date('Y-m-d\TH:i', strtotime($rowEdit['event_at'])) : date('Y-m-d\TH:i');
            if ($formState['event_type'] === 'OUTBOUND_DTC' || $formState['event_type'] === 'OUTBOUND_RETAIL') {
                $formState['cases_total'] = (int)($rowEdit['cases'] ?? 0);
            } elseif ($formState['event_type'] === 'OUTBOUND_WHOLESALE') {
                $formState['pallets_wholesale'] = (int)($rowEdit['pallets'] ?? 0);
            } else { // inbound
                $formState['pallets_total'] = (int)($rowEdit['pallets'] ?? 0);
                $formState['cases_inbound'] = (int)($rowEdit['cases'] ?? 0);
            }
        } else {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Event not found for edit.'];
            redirect($SALES_BASE);
            exit;
        }
    }
}

// -------------------------------------------------------------------------
// Handle POST
// -------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $postAction = p('post_action', 'save');

    // ---------------------- Generate Invoice -----------------------------
    if ($postAction === 'generate_invoice') {
        $start  = trim(p('period_start', ''));
        $end    = trim(p('period_end', ''));
        $dryStoragePallets = (int) p('dry_storage_pallets', 0);
        $errors = [];
        if ($start === '' || $end === '') $errors[] = 'Start and end dates are required.';
        if (!$errors && strtotime($start) === false) $errors[] = 'Invalid start date.';
        if (!$errors && strtotime($end) === false) $errors[] = 'Invalid end date.';
        if (!$errors && $start >= $end) $errors[] = 'End date must be after start date.';
        if ($dryStoragePallets < 0) $errors[] = 'Dry storage pallets cannot be negative.';

        if ($errors) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => implode(' ', $errors)];
            redirect($SALES_BASE);
            exit;
        }

        try {
            $pdo->beginTransaction();
            $stEv = $pdo->prepare(
                "SELECT * FROM handling_events
                 WHERE event_at >= :start AND event_at < :end
                   AND (invoiced_invoice_id IS NULL OR invoiced_invoice_id = 0)"
            );
            $stEv->execute([':start' => $start, ':end' => $end]);
            $events = $stEv->fetchAll(PDO::FETCH_ASSOC);

            if (empty($events) && $dryStoragePallets <= 0) {
                $pdo->rollBack();
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'No uninvoiced events in this period. Add dry storage pallets or pick another range.'];
                redirect($SALES_BASE);
                exit;
            }

            $lines = [];
            $subtotal = 0.0;
            foreach ($events as $ev) {
                $type = $ev['event_type'] ?? '';
                $pal  = (float)($ev['pallets'] ?? 0);
                $cas  = (float)($ev['cases'] ?? 0);
                $amt  = compute_handling_charge($type, $pal, $cas);
                $subtotal += $amt;
                $lines[] = [
                    'line_type'   => $type === 'INBOUND' ? 'INBOUND' :
                                    ($type === 'OUTBOUND_DTC' ? 'OUTBOUND_DTC' :
                                    ($type === 'OUTBOUND_RETAIL' ? 'OUTBOUND_RETAIL' : 'OUTBOUND_WHOLESALE')),
                    'description' => $type === 'INBOUND'
                        ? sprintf(
                            '%s on %s (%s pallets, %s cases)',
                            $eventTypes[$type] ?? $type,
                            substr($ev['event_at'] ?? '', 0, 10),
                            number_format($pal, 0),
                            number_format($cas, 0)
                        )
                        : sprintf('%s on %s', $eventTypes[$type] ?? $type, substr($ev['event_at'] ?? '', 0, 10)),
                    'quantity'    => $type === 'OUTBOUND_WHOLESALE' ? $pal : $cas,
                    'unit_price'  => $amt,
                    'line_amount' => $amt,
                    'event_id'    => (int)($ev['id'] ?? 0),
                ];
            }

            if ($dryStoragePallets > 0) {
                $amountStorage = $dryStoragePallets * HND_RATE_DRY_STORAGE_PAL;
                $subtotal += $amountStorage;
                $lines[] = [
                    'line_type'   => 'DRY_STORAGE',
                    'description' => sprintf('Dry storage for %s to %s', $start, $end),
                    'quantity'    => $dryStoragePallets,
                    'unit_price'  => HND_RATE_DRY_STORAGE_PAL,
                    'line_amount' => $amountStorage,
                    'event_id'    => 0,
                ];
            }

            $tax   = round($subtotal * TAX_RATE_HST, 2);
            $total = round($subtotal + $tax, 2);
            $invoiceNumber = 'INV-' . date('Ymd-His');

            $stInv = $pdo->prepare(
                "INSERT INTO invoices
                 (invoice_number, client_id, invoice_date, period_start, period_end, subtotal, tax_amount, total_amount, status)
                 VALUES (:num, NULL, :inv_date, :p_start, :p_end, :subtotal, :tax, :total, 'pending')"
            );
            $stInv->execute([
                ':num'      => $invoiceNumber,
                ':inv_date' => date('Y-m-d'),
                ':p_start'  => $start,
                ':p_end'    => $end,
                ':subtotal' => $subtotal,
                ':tax'      => $tax,
                ':total'    => $total,
            ]);
            $invoiceId = (int)$pdo->lastInsertId();

            $stLine = $pdo->prepare(
                "INSERT INTO invoice_lines
                 (invoice_id, line_type, description, quantity, unit_price, line_amount, created_at)
                 VALUES
                 (:inv_id, :line_type, :description, :quantity, :unit_price, :line_amount, NOW())"
            );
            foreach ($lines as $ln) {
                $stLine->execute([
                    ':inv_id'     => $invoiceId,
                    ':line_type'  => $ln['line_type'],
                    ':description'=> $ln['description'],
                    ':quantity'   => $ln['quantity'],
                    ':unit_price' => $ln['unit_price'],
                    ':line_amount'=> $ln['line_amount'],
                ]);
            }

            $ids = array_column($lines, 'event_id');
            if (!empty($ids)) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $sqlMark = "UPDATE handling_events
                            SET invoiced_invoice_id = ?, invoiced_at = NOW()
                            WHERE id IN ($placeholders)";
                $params = array_merge([$invoiceId], $ids);
                $stMark = $pdo->prepare($sqlMark);
                $stMark->execute($params);
            }

            $pdo->commit();
            $_SESSION['flash'] = [
                'type' => 'success',
                'msg'  => sprintf('Invoice %s created. Subtotal $%0.2f, Tax $%0.2f, Total $%0.2f.', $invoiceNumber, $subtotal, $tax, $total),
            ];
            redirect($SALES_BASE . '&view=invoice&invoice_id=' . $invoiceId);
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invoice generation failed: ' . $e->getMessage()];
            redirect($SALES_BASE);
            exit;
        }
    }

    // ---------------------- Update Invoice Lines -------------------------
    if ($postAction === 'update_invoice_lines') {
        $invoiceId = (int) p('invoice_id', 0);
        $lineIdsRaw = p('line_ids', []);
        $keepIds = array_values(array_filter(array_map('intval', (array)$lineIdsRaw), static fn($v) => $v > 0));

        if ($invoiceId <= 0) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Invalid invoice.'];
            redirect($SALES_BASE);
            exit;
        }

        try {
            $pdo->beginTransaction();
            $stLines = $pdo->prepare("SELECT id FROM invoice_lines WHERE invoice_id = :inv_id");
            $stLines->execute([':inv_id' => $invoiceId]);
            $existing = $stLines->fetchAll(PDO::FETCH_ASSOC);

            if (empty($existing)) {
                $pdo->rollBack();
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'No lines found for this invoice.'];
                redirect($SALES_BASE . '&view=invoice&invoice_id=' . $invoiceId);
                exit;
            }

            if (empty($keepIds)) {
                $pdo->rollBack();
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Select at least one line to keep.'];
                redirect($SALES_BASE . '&view=invoice&invoice_id=' . $invoiceId);
                exit;
            }

            $existingIds = array_map('intval', array_column($existing, 'id'));
            $keepIds = array_values(array_intersect($existingIds, $keepIds));
            $removeIds = array_values(array_diff($existingIds, $keepIds));

            if (!empty($removeIds)) {
                $ph = implode(',', array_fill(0, count($removeIds), '?'));
                $stDel = $pdo->prepare("DELETE FROM invoice_lines WHERE invoice_id = ? AND id IN ($ph)");
                $stDel->execute(array_merge([$invoiceId], $removeIds));

            }

            $stSum = $pdo->prepare("SELECT COALESCE(SUM(line_amount), 0) AS subtotal FROM invoice_lines WHERE invoice_id = :inv_id");
            $stSum->execute([':inv_id' => $invoiceId]);
            $subtotal = (float)($stSum->fetchColumn() ?: 0);
            $tax = round($subtotal * TAX_RATE_HST, 2);
            $total = round($subtotal + $tax, 2);

            $stUpd = $pdo->prepare(
                "UPDATE invoices
                 SET subtotal = :subtotal, tax_amount = :tax, total_amount = :total
                 WHERE id = :id"
            );
            $stUpd->execute([
                ':subtotal' => $subtotal,
                ':tax'      => $tax,
                ':total'    => $total,
                ':id'       => $invoiceId,
            ]);

            $pdo->commit();
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Invoice updated. Deselected lines were removed.'];
            redirect($SALES_BASE . '&view=invoice&invoice_id=' . $invoiceId);
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Failed to update invoice: ' . $e->getMessage()];
            redirect($SALES_BASE . '&view=invoice&invoice_id=' . $invoiceId);
            exit;
        }
    }

    // ---------------------- Delete event ------------------------------
    if ($postAction === 'delete') {
        $editId = (int)p('event_id', 0);
        if ($editId > 0) {
            try {
                $st = $pdo->prepare("DELETE FROM handling_events WHERE id = :id");
                $st->execute([':id' => $editId]);
                $_SESSION['flash'] = ['type' => 'success', 'msg' => 'Event deleted.'];
                redirect($SALES_BASE);
                exit;
            } catch (Exception $e) {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Delete failed: ' . $e->getMessage()];
                redirect($SALES_BASE);
                exit;
            }
        }
    }

    // ---------------------- Save / Update event -----------------------
    $editId           = (int)p('event_id', 0);
    $eventType        = trim(p('event_type', ''));
    $eventAt          = trim(p('event_at', date('Y-m-d\TH:i')));
    $casesTotal       = (int)p('cases_total', 0);          // DTC/Retail cases
    $palletsTotal     = (int)p('pallets_total', 0);        // Inbound pallets
    $casesInbound     = (int)p('cases_inbound', 0);        // Inbound cases
    $palletsWholesale = (int)p('pallets_total_wh', 0);     // Wholesale pallets

    $formState = [
        'event_type'        => $eventType,
        'cases_total'       => $casesTotal,
        'pallets_total'     => $palletsTotal,
        'cases_inbound'     => $casesInbound,
        'pallets_wholesale' => $palletsWholesale,
        'event_at'          => $eventAt,
    ];

    $errors = [];
    if (!array_key_exists($eventType, $eventTypes)) $errors[] = 'Invalid event type.';
    if ($eventAt === '') $errors[] = 'Event date/time is required.';

    if (in_array($eventType, ['OUTBOUND_DTC', 'OUTBOUND_RETAIL'], true)) {
        if ($casesTotal < 0) $errors[] = 'Cases cannot be negative.';
        if ($casesTotal === 0) $errors[] = 'Cases must be greater than zero.';
    } elseif ($eventType === 'OUTBOUND_WHOLESALE') {
        if ($palletsWholesale < 0) $errors[] = 'Pallets cannot be negative.';
        if ($palletsWholesale === 0) $errors[] = 'Pallets must be greater than zero.';
    } else { // INBOUND
        if ($palletsTotal < 0 || $casesInbound < 0) $errors[] = 'Pallets/Cases cannot be negative.';
        if ($palletsTotal === 0 && $casesInbound === 0) $errors[] = 'Please enter pallets or cases greater than zero.';
    }

    if (empty($errors)) {
        $chargeTotal = 0.0;
        if ($eventType === 'OUTBOUND_DTC') {
            $chargeTotal = $casesTotal > 0 ? max($casesTotal * HND_RATE_OUT_DTC_CASE, HND_MIN_OUT_DTC) : 0;
        } elseif ($eventType === 'OUTBOUND_RETAIL') {
            $chargeTotal = $casesTotal > 0 ? max($casesTotal * HND_RATE_OUT_RETAIL_CASE, HND_MIN_OUT_RETAIL) : 0;
        } elseif ($eventType === 'OUTBOUND_WHOLESALE') {
            $chargeTotal = $palletsWholesale * HND_RATE_OUT_WHOLESALE_PAL;
        } else { // INBOUND
            $chargeTotal = compute_handling_charge($eventType, $palletsTotal, $casesInbound);
        }
        $tax   = round($chargeTotal * TAX_RATE_HST, 2);
        $total = round($chargeTotal + $tax, 2);

        try {
            $pdo->beginTransaction();
            if ($postAction === 'update' && $editId > 0) {
                $st = $pdo->prepare(
                    "UPDATE handling_events
                     SET event_type = :event_type,
                         pallets    = :pallets,
                         cases      = :cases,
                         event_at   = :event_at,
                         ref_number = :ref_number
                     WHERE id = :id"
                );
                $st->execute([
                    ':event_type' => $eventType,
                    ':pallets'    => ($eventType === 'OUTBOUND_WHOLESALE') ? $palletsWholesale : ($eventType === 'INBOUND' ? $palletsTotal : 0),
                    ':cases'      => ($eventType === 'INBOUND') ? $casesInbound : ($eventType === 'OUTBOUND_DTC' || $eventType === 'OUTBOUND_RETAIL' ? $casesTotal : 0),
                    ':event_at'   => $eventAt,
                    ':ref_number' => null,
                    ':id'         => $editId,
                ]);
                $pdo->commit();
                $_SESSION['flash'] = [
                    'type' => 'success',
                    'msg'  => sprintf(
                        'Updated %s event. Charge: $%0.2f (HST $%0.2f, Total $%0.2f).',
                        $eventTypes[$eventType],
                        $chargeTotal,
                        $tax,
                        $total
                    ),
                ];
            } else {
                $st = $pdo->prepare(
                    "INSERT INTO handling_events
                        (event_type, pallets, cases, event_at, ref_number)
                     VALUES
                        (:event_type, :pallets, :cases, :event_at, :ref_number)"
                );

                $st->execute([
                    ':event_type'   => $eventType,
                    ':pallets'      => ($eventType === 'OUTBOUND_WHOLESALE') ? $palletsWholesale : ($eventType === 'INBOUND' ? $palletsTotal : 0),
                    ':cases'        => ($eventType === 'INBOUND') ? $casesInbound : ($eventType === 'OUTBOUND_DTC' || $eventType === 'OUTBOUND_RETAIL' ? $casesTotal : 0),
                    ':event_at'     => $eventAt,
                    ':ref_number'   => null,
                ]);
                $pdo->commit();

                $_SESSION['flash'] = [
                    'type' => 'success',
                    'msg'  => sprintf(
                        'Saved %s event. Charge: $%0.2f (HST $%0.2f, Total $%0.2f).',
                        $eventTypes[$eventType],
                        $chargeTotal,
                        $tax,
                        $total
                    ),
                ];
            }
            redirect($SALES_BASE);
            exit;
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $errors[] = 'Failed to save: ' . $e->getMessage();
        }
    }

    if (!empty($errors)) {
        $_SESSION['flash'] = [
            'type' => 'error',
            'msg'  => implode(' ', $errors),
        ];
        redirect($SALES_BASE);
        exit;
    }
}


// -------------------------------------------------------------------------
// Load recent events
// -------------------------------------------------------------------------
$recent = [];
try {
    $sqlRecent = "
        SELECT he.*
        FROM handling_events he
        ORDER BY he.event_at DESC
        LIMIT 30
    ";
    $stRecent = $pdo->query($sqlRecent);
    $recent   = $stRecent->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $recent = [];
}

$viewInvoice = null;
if ($isInvoiceView && isset($_GET['invoice_id']) && ctype_digit((string)$_GET['invoice_id'])) {
    $invId = (int) $_GET['invoice_id'];
    if ($invId > 0) {
        try {
            $stInv = $pdo->prepare("SELECT * FROM invoices WHERE id = :id");
            $stInv->execute([':id' => $invId]);
            $inv = $stInv->fetch(PDO::FETCH_ASSOC);
            if ($inv) {
                $stLines = $pdo->prepare("SELECT * FROM invoice_lines WHERE invoice_id = :id");
                $stLines->execute([':id' => $invId]);
                $viewInvoice = [
                    'header' => $inv,
                    'lines'  => $stLines->fetchAll(PDO::FETCH_ASSOC),
                ];
            }
        } catch (Exception $e) {
            $viewInvoice = null;
        }
    }
}

?>

<div class="max-w-6xl mx-auto px-4 md:px-6 py-6 space-y-6">
  <div class="flex items-center justify-between">
    <div>
      <h1 class="text-2xl font-semibold text-slate-900">Handling Events</h1>
    </div>
    <div class="flex items-center gap-2">
      <?php if ($isInvoiceView): ?>
        <a class="btn btn-ghost btn-sm" href="<?= htmlspecialchars($SALES_BASE, ENT_QUOTES, 'UTF-8') ?>">Back to Handling</a>
      <?php else: ?>
        <a class="btn btn-primary btn-sm" href="<?= htmlspecialchars($SALES_BASE . '&view=invoice', ENT_QUOTES, 'UTF-8') ?>">Invoice</a>
      <?php endif; ?>
    </div>
  </div>

  <?php if (!empty($flash)): ?>
    <div class="p-3 rounded-lg border <?= $flash['type'] === 'success' ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-rose-200 bg-rose-50 text-rose-800' ?>">
      <?= htmlspecialchars($flash['msg'] ?? '', ENT_QUOTES, 'UTF-8') ?>
    </div>
  <?php endif; ?>

  <?php if ($isInvoiceView): ?>
  <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
    <div class="bg-white border border-slate-200 rounded-xl shadow-sm p-4 space-y-4">
      <div class="flex items-start justify-between">
        <div>
          <h2 class="text-lg font-semibold text-slate-900">Generate Invoice</h2>
        </div>
      </div>
      <form method="post" action="<?= htmlspecialchars($SALES_BASE, ENT_QUOTES, 'UTF-8') ?>" class="space-y-3 max-w-xl">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="post_action" value="generate_invoice">
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div class="space-y-1">
            <label class="text-xs font-semibold text-slate-600 block">Period Start</label>
            <input type="date" name="period_start" class="input input-sm w-full" value="<?= htmlspecialchars($prevMonthStart, ENT_QUOTES, 'UTF-8') ?>" required>
          </div>
          <div class="space-y-1">
            <label class="text-xs font-semibold text-slate-600 block">Period End (exclusive)</label>
            <input type="date" name="period_end" class="input input-sm w-full" value="<?= htmlspecialchars($prevMonthEnd, ENT_QUOTES, 'UTF-8') ?>" required>
          </div>
          <div class="space-y-1 md:col-span-2">
            <label class="text-xs font-semibold text-slate-600 block">Dry Storage (pallets)</label>
            <input type="number" min="0" step="1" name="dry_storage_pallets" class="input input-sm w-full" value="<?= htmlspecialchars((string)($_POST['dry_storage_pallets'] ?? 0), ENT_QUOTES, 'UTF-8') ?>">
            <p class="text-[11px] text-slate-500">Billed at $50 per pallet per month for this period.</p>
          </div>
        </div>
        <p class="text-[11px] text-slate-500">Includes uninvoiced events between start (inclusive) and end (exclusive). Applies minimums per event.</p>
        <button class="btn btn-primary btn-sm px-4" type="submit">
          <i data-lucide="file-text"></i>
          <span>Generate Invoice</span>
        </button>
      </form>
    </div>

    <?php if ($viewInvoice): ?>
    <form id="invoice-section" class="bg-white border border-emerald-200 rounded-xl shadow-sm p-4 space-y-3" method="post" action="<?= htmlspecialchars($SALES_BASE, ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF, ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="post_action" value="update_invoice_lines">
      <input type="hidden" name="invoice_id" value="<?= (int)($viewInvoice['header']['id'] ?? 0) ?>">
      <div class="flex items-start justify-between">
        <div>
          <h2 class="text-lg font-semibold text-slate-900">Invoice <?= htmlspecialchars($viewInvoice['header']['invoice_number'] ?? ('#' . ($viewInvoice['header']['id'] ?? '')), ENT_QUOTES, 'UTF-8') ?></h2>
          <p class="text-sm text-slate-500">
            Period <?= htmlspecialchars($viewInvoice['header']['period_start'] ?? '', ENT_QUOTES, 'UTF-8') ?>
            to <?= htmlspecialchars($viewInvoice['header']['period_end'] ?? '', ENT_QUOTES, 'UTF-8') ?>
            Date <?= htmlspecialchars($viewInvoice['header']['invoice_date'] ?? '', ENT_QUOTES, 'UTF-8') ?>
          </p>
          <p class="text-[11px] text-slate-500 mt-1">Uncheck lines you don&rsquo;t want to bill now, then save.</p>
        </div>
      </div>
      <div class="border rounded-lg overflow-hidden">
        <table class="min-w-full text-sm">
          <thead class="bg-slate-50 text-xs uppercase text-slate-500 border-b">
            <tr>
              <th class="py-2 px-3 text-left">Bill</th>
              <th class="py-2 px-3 text-left">Description</th>
              <th class="py-2 px-3 text-right">Qty / Unit</th>
              <th class="py-2 px-3 text-right">Amount</th>
            </tr>
          </thead>
          <tbody class="divide-y" id="invoice-lines-body">
            <?php foreach ($viewInvoice['lines'] as $ln): ?>
              <tr class="invoice-line-row" data-line-id="<?= (int)($ln['id'] ?? 0) ?>" data-line-amount="<?= htmlspecialchars((string)($ln['line_amount'] ?? 0), ENT_QUOTES, 'UTF-8') ?>">
                <td class="py-2 px-3">
                  <input type="checkbox" name="line_ids[]" value="<?= (int)($ln['id'] ?? 0) ?>" class="h-4 w-4" checked>
                </td>
                <td class="py-2 px-3"><?= htmlspecialchars($ln['description'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
                <?php
                  $lt = $ln['line_type'] ?? '';
                  $unitLabel = ($lt === 'OUTBOUND_WHOLESALE' || $lt === 'DRY_STORAGE') ? 'pallets' : 'cases';
                  if ($lt === 'INBOUND') {
                    $unitLabel = 'cases (pallets noted in description)';
                  }
                ?>
                <td class="py-2 px-3 text-right">
                  <div class="inline-flex items-center gap-1 justify-end">
                    <span><?= number_format((float)($ln['quantity'] ?? 0), 2) ?></span>
                    <span class="text-[11px] px-2 py-0.5 rounded-full bg-slate-100 text-slate-600 border border-slate-200"><?= htmlspecialchars($unitLabel, ENT_QUOTES, 'UTF-8') ?></span>
                  </div>
                </td>
                <td class="py-2 px-3 text-right">$<?= number_format((float)($ln['line_amount'] ?? 0), 2) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
        <div class="text-right text-sm space-y-1">
          <div class="flex items-start justify-between gap-3">
            <div class="text-left text-xs text-slate-600">
              <label for="invoice-note" class="font-semibold">Note</label>
              <div id="invoice-note" class="mt-1 text-sm text-slate-800 whitespace-pre-wrap">
                <?= htmlspecialchars($viewInvoice['header']['note'] ?? '—', ENT_QUOTES, 'UTF-8') ?>
              </div>
            </div>
            <div class="text-right space-y-1">
              <div>Subtotal: $<span id="invoice-subtotal"><?= number_format((float)($viewInvoice['header']['subtotal'] ?? 0), 2) ?></span></div>
              <div>Tax: $<span id="invoice-tax"><?= number_format((float)($viewInvoice['header']['tax_amount'] ?? 0), 2) ?></span></div>
              <div class="font-semibold">Total: $<span id="invoice-total"><?= number_format((float)($viewInvoice['header']['total_amount'] ?? 0), 2) ?></span></div>
            </div>
          </div>
        </div>
      <div class="flex justify-end pt-1">
        <button type="submit" class="btn btn-primary btn-sm">
          <i data-lucide="save"></i>
          <span>Save Invoice</span>
        </button>
      </div>
    </form>
    <?php endif; ?>
  </div>
  <?php else: ?>
  <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
    <div class="bg-white border border-slate-200 rounded-xl shadow-sm p-4 space-y-4">
      <div class="flex items-start justify-between">
        <div>
          <h2 class="text-lg font-semibold text-slate-900"><?= $mode === 'edit' ? 'Edit Handling Event' : 'New Handling Entry' ?></h2>
        </div>
      </div>

      <form method="post" action="<?= htmlspecialchars($SALES_BASE, ENT_QUOTES, 'UTF-8') ?>" class="space-y-4">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="post_action" value="<?= $mode === 'edit' ? 'update' : 'save' ?>">
        <?php if ($mode === 'edit'): ?>
          <input type="hidden" name="event_id" value="<?= (int)$editId ?>">
        <?php endif; ?>

        <div class="space-y-3">
          <div class="space-y-2 p-3 border border-slate-200 rounded-lg">
            <label class="text-xs font-semibold text-slate-600">Event Type</label>
            <select name="event_type" id="event-type" class="select input-sm" required>
              <?php foreach ($eventTypes as $code => $label): ?>
                <option value="<?= htmlspecialchars($code, ENT_QUOTES, 'UTF-8') ?>" <?= ($formState['event_type'] ?? '') === $code ? 'selected' : '' ?>>
                  <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="space-y-2 hidden p-3 border border-blue-100 rounded-lg bg-blue-50/40 max-w-xs" id="cases-only-block">
            <div class="text-xs font-semibold text-slate-700">Cases (DTC / Retail)</div>
            <input type="number" step="1" min="0" name="cases_total" id="cases-total" class="input input-sm w-32" value="<?= htmlspecialchars((string)($formState['cases_total'] ?? 0), ENT_QUOTES, 'UTF-8') ?>">
          </div>

          <div class="space-y-2 hidden p-3 border border-emerald-100 rounded-lg bg-emerald-50/50 max-w-lg" id="inbound-block">
            <div class="text-xs font-semibold text-slate-700">Inbound Quantities</div>
            <div class="grid grid-cols-2 gap-3">
              <div>
                <label class="text-[11px] font-semibold text-slate-600">Pallets</label>
                <input type="number" step="1" min="0" name="pallets_total" id="pallets-total" class="input input-sm w-32" value="<?= htmlspecialchars((string)($formState['pallets_total'] ?? 0), ENT_QUOTES, 'UTF-8') ?>">
              </div>
              <div>
                <label class="text-[11px] font-semibold text-slate-600">Cases</label>
                <input type="number" step="1" min="0" name="cases_inbound" id="cases-inbound" class="input input-sm w-32" value="<?= htmlspecialchars((string)($formState['cases_inbound'] ?? 0), ENT_QUOTES, 'UTF-8') ?>">
              </div>
            </div>
          </div>

          <div class="space-y-2 hidden p-3 border border-amber-100 rounded-lg bg-amber-50/40 max-w-xs" id="wholesale-block">
            <div class="text-xs font-semibold text-slate-700">Wholesale Quantities</div>
            <div>
              <label class="text-[11px] font-semibold text-slate-600">Pallets</label>
              <input type="number" step="1" min="0" name="pallets_total_wh" id="pallets-total-wh" class="input input-sm w-32" value="<?= htmlspecialchars((string)($formState['pallets_wholesale'] ?? 0), ENT_QUOTES, 'UTF-8') ?>">
            </div>
          </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
          <div class="space-y-1">
            <label class="text-xs font-semibold text-slate-600">Event Date/Time</label>
            <input type="datetime-local" name="event_at" class="input input-sm" value="<?= htmlspecialchars($formState['event_at'] ?? date('Y-m-d\TH:i'), ENT_QUOTES, 'UTF-8') ?>" required>
          </div>
        </div>

        <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-3 border-t pt-3">
          <div class="text-sm text-slate-600 space-y-1">
            <div class="flex items-center gap-2">
              <span class="text-xs uppercase tracking-wide text-slate-500">Charge preview</span>
              <span class="text-base font-semibold text-slate-900" id="charge-preview">$0.00</span>
            </div>
            <div class="text-[11px] text-slate-500">Preview excludes HST; min charges applied where applicable.</div>
          </div>
          <button class="btn btn-primary btn-sm px-4 opacity-50 cursor-not-allowed" type="submit" id="save-btn" disabled>
            <i data-lucide="save"></i>
            <span><?= $mode === 'edit' ? 'Update Event' : 'Save Event' ?></span>
          </button>
        </div>
      </form>
    </div>

    <div class="bg-white border border-slate-200 rounded-xl shadow-sm p-4 space-y-3">
      <div class="flex items-center justify-between">
        <div>
          <h2 class="text-lg font-semibold text-slate-900">Recent Events</h2>
          <p class="text-sm text-slate-500">Last 30 entries with computed charge.</p>
        </div>
      </div>

      <div class="overflow-x-auto">
        <table class="min-w-full text-sm">
          <thead class="text-xs uppercase text-slate-500 border-b">
            <tr>
              <th class="py-2 pr-3 text-left">Date</th>
              <th class="py-2 pr-3 text-left">Type</th>
              <th class="py-2 pr-3 text-right">Pallets</th>
              <th class="py-2 pr-3 text-right">Cases</th>
              <th class="py-2 pr-3 text-right">Charge</th>
              <th class="py-2 pr-3 text-right">Actions</th>
            </tr>
          </thead>
          <tbody class="divide-y">
            <?php if (empty($recent)): ?>
              <tr><td colspan="6" class="py-4 text-center text-slate-500">No handling events yet.</td></tr>
            <?php else: ?>
              <?php foreach ($recent as $row): ?>
                <?php
                  $pal   = (float)($row['pallets'] ?? 0);
                  $cas   = (float)($row['cases'] ?? 0);
                  $type  = (string)($row['event_type'] ?? '');
                  $amt   = compute_handling_charge($type, $pal, $cas);
                ?>
                <tr>
                  <td class="py-2 pr-3 whitespace-nowrap"><?= htmlspecialchars(substr($row['event_at'], 0, 16), ENT_QUOTES, 'UTF-8') ?></td>
                  <td class="py-2 pr-3"><?= htmlspecialchars($eventTypes[$type] ?? $type, ENT_QUOTES, 'UTF-8') ?></td>
                  <td class="py-2 pr-3 text-right"><?= number_format($pal, 2) ?></td>
                  <td class="py-2 pr-3 text-right"><?= number_format($cas, 0) ?></td>
                  <td class="py-2 pr-3 text-right font-semibold">$<?= number_format($amt, 2) ?></td>
                  <td class="py-2 pr-3 text-right">
                    <div class="inline-flex items-center gap-2">
                      <a class="text-xs text-blue-600 hover:underline" href="<?= htmlspecialchars($SALES_BASE . '&action=edit&id=' . (int)$row['id'], ENT_QUOTES, 'UTF-8') ?>">Edit</a>
                      <form method="post" action="<?= htmlspecialchars($SALES_BASE, ENT_QUOTES, 'UTF-8') ?>" onsubmit="return confirm('Delete this event?');">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="post_action" value="delete">
                        <input type="hidden" name="event_id" value="<?= (int)$row['id'] ?>">
                        <button type="submit" class="text-xs text-rose-600 hover:underline">Delete</button>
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
  </div>
  <?php endif; ?>
</div>

<script>
(() => {
  const casesOnlyBlock = document.getElementById('cases-only-block');
  const inboundBlock = document.getElementById('inbound-block');
  const wholesaleBlock = document.getElementById('wholesale-block');
  const casesTotalInput = document.getElementById('cases-total');
  const palletsTotalInput = document.getElementById('pallets-total');
  const casesInboundInput = document.getElementById('cases-inbound');
  const palletsTotalWhInput = document.getElementById('pallets-total-wh');
  const eventTypeSelect = document.getElementById('event-type');
  const previewEl = document.getElementById('charge-preview');
  const saveBtn = document.getElementById('save-btn');

  if (!eventTypeSelect) return;

  function normalizeInt(el) {
    if (!el) return 0;
    const v = parseInt(el.value, 10);
    if (Number.isNaN(v) || v < 0) {
      el.value = '0';
      return 0;
    }
    el.value = String(v);
    return v;
  }

  function computePreview() {
    const type = eventTypeSelect.value;
    let total = 0;
    let canSave = true;
    if (type === 'OUTBOUND_DTC') {
      const sumCases = normalizeInt(casesTotalInput);
      total = sumCases > 0
        ? Math.max(sumCases * <?= HND_RATE_OUT_DTC_CASE ?>, <?= HND_MIN_OUT_DTC ?>)
        : 0;
      if (sumCases <= 0) canSave = false;
    } else if (type === 'OUTBOUND_RETAIL') {
      const sumCases = normalizeInt(casesTotalInput);
      total = sumCases > 0
        ? Math.max(sumCases * <?= HND_RATE_OUT_RETAIL_CASE ?>, <?= HND_MIN_OUT_RETAIL ?>)
        : 0;
      if (sumCases <= 0) canSave = false;
    } else if (type === 'OUTBOUND_WHOLESALE') {
      const pal = normalizeInt(palletsTotalWhInput);
      total = pal * <?= HND_RATE_OUT_WHOLESALE_PAL ?>;
      if (pal <= 0) canSave = false;
    } else { // INBOUND
      const pal = normalizeInt(palletsTotalInput);
      const cas = normalizeInt(casesInboundInput);
      total = (pal * <?= HND_RATE_INBOUND_PALLET ?>) + (cas * <?= HND_RATE_INBOUND_CASE ?>);
      if (pal <= 0 && cas <= 0) canSave = false;
    }
    if (total <= 0) canSave = false;
    previewEl.textContent = '$' + total.toFixed(2);
    if (saveBtn) {
      saveBtn.disabled = !canSave;
      if (canSave) {
        saveBtn.classList.remove('opacity-50', 'cursor-not-allowed');
      } else {
        saveBtn.classList.add('opacity-50', 'cursor-not-allowed');
      }
    }
  }

  function updateFieldVisibility() {
    const type = eventTypeSelect.value;
    if (type === 'OUTBOUND_DTC' || type === 'OUTBOUND_RETAIL') {
      casesOnlyBlock?.classList.remove('hidden');
      inboundBlock?.classList.add('hidden');
      wholesaleBlock?.classList.add('hidden');
    } else if (type === 'OUTBOUND_WHOLESALE') {
      casesOnlyBlock?.classList.add('hidden');
      inboundBlock?.classList.add('hidden');
      wholesaleBlock?.classList.remove('hidden');
    } else { // INBOUND
      casesOnlyBlock?.classList.add('hidden');
      inboundBlock?.classList.remove('hidden');
      wholesaleBlock?.classList.add('hidden');
    }
    computePreview();
  }

  [casesTotalInput, palletsTotalInput, casesInboundInput, palletsTotalWhInput, eventTypeSelect].forEach(el => {
    if (el) el.addEventListener('input', () => {
      if (el === eventTypeSelect) updateFieldVisibility();
      else computePreview();
    });
    if (el === eventTypeSelect) el.addEventListener('change', updateFieldVisibility);
  });

  updateFieldVisibility();
})();

// Invoice line toggle (enable/disable lines and recompute totals)
(() => {
  const linesBody = document.getElementById('invoice-lines-body');
  if (!linesBody) return;

  const taxRate = <?= json_encode(TAX_RATE_HST) ?>;
  const subtotalEl = document.getElementById('invoice-subtotal');
  const taxEl = document.getElementById('invoice-tax');
  const totalEl = document.getElementById('invoice-total');

  function recompute() {
    let subtotal = 0;
    const rows = linesBody.querySelectorAll('.invoice-line-row');
    rows.forEach(row => {
      const cb = row.querySelector('input[type="checkbox"]');
      const amt = parseFloat(row.dataset.lineAmount || '0');
      const isChecked = cb?.checked;
      if (isChecked) subtotal += amt;
      row.classList.toggle('opacity-60', !isChecked);
      row.classList.toggle('text-slate-400', !isChecked);
    });
    const tax = Math.round(subtotal * taxRate * 100) / 100;
    const total = Math.round((subtotal + tax) * 100) / 100;
    if (subtotalEl) subtotalEl.textContent = subtotal.toFixed(2);
    if (taxEl) taxEl.textContent = tax.toFixed(2);
    if (totalEl) totalEl.textContent = total.toFixed(2);
  }

  linesBody.addEventListener('change', (e) => {
    if (e.target && e.target.matches('input[type="checkbox"]')) {
      recompute();
    }
  });

  recompute();
})();
</script>

