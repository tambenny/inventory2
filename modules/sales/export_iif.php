<?php
// modules/sales/export_iif.php
// Export a single invoice as IIF for QuickBooks.

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/../../config/config.php';

if (!is_logged_in() || !user_can_access_route('sales', 'handling')) {
    http_response_code(403);
    echo "Forbidden";
    exit;
}

$invoiceId = isset($_GET['invoice_id']) ? (int)$_GET['invoice_id'] : 0;
if ($invoiceId <= 0) {
    http_response_code(400);
    echo "Invalid invoice.";
    exit;
}

try {
    $stInv = $pdo->prepare("SELECT * FROM invoices WHERE id = :id");
    $stInv->execute([':id' => $invoiceId]);
    $inv = $stInv->fetch(PDO::FETCH_ASSOC);
    if (!$inv) {
        http_response_code(404);
        echo "Invoice not found.";
        exit;
    }

    $stLines = $pdo->prepare("SELECT * FROM invoice_lines WHERE invoice_id = :id");
    $stLines->execute([':id' => $invoiceId]);
    $lines = $stLines->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    http_response_code(500);
    echo "Failed to load invoice.";
    exit;
}

$docNum = $inv['invoice_number'] ?? ('INV-' . $invoiceId);
$dateStr = !empty($inv['invoice_date']) ? date('m/d/Y', strtotime($inv['invoice_date'])) : date('m/d/Y');
$periodStr = trim(($inv['period_start'] ?? '') . ' to ' . ($inv['period_end'] ?? ''));
$memo = trim(($inv['notes'] ?? ($inv['note'] ?? '')) ?: $periodStr);

$customer = 'Customer';
$arAccount = 'Accounts Receivable';
$incomeAccount = 'Sales';
$taxAccount = 'Sales Tax Payable';

$clean = static function ($val): string {
    $s = (string)$val;
    $s = str_replace(["\t", "\r", "\n"], ' ', $s);
    return $s;
};

$rows = [];
$rows[] = "!TRNS\tTRNSTYPE\tDATE\tACCNT\tNAME\tCLASS\tAMOUNT\tDOCNUM\tMEMO";
$rows[] = "!SPL\tTRNSTYPE\tDATE\tACCNT\tNAME\tCLASS\tAMOUNT\tMEMO\tINVITEM\tQNTY\tPRICE";
$rows[] = "!ENDTRNS";

$rows[] = implode("\t", [
    "TRNS",
    "INVOICE",
    $dateStr,
    $arAccount,
    $customer,
    "",
    number_format((float)($inv['total_amount'] ?? 0), 2, '.', ''),
    $clean($docNum),
    $clean($memo),
]);

foreach ($lines as $ln) {
    $amt = -1 * (float)($ln['line_amount'] ?? 0);
    $qty = (float)($ln['quantity'] ?? 0);
    $price = (float)($ln['unit_price'] ?? 0);
    $desc = $ln['description'] ?? '';
    $item = $ln['line_type'] ?? 'Service';
    $rows[] = implode("\t", [
        "SPL",
        "INVOICE",
        $dateStr,
        $incomeAccount,
        $customer,
        "",
        number_format($amt, 2, '.', ''),
        $clean($desc),
        $clean($item),
        $qty,
        number_format($price, 2, '.', ''),
    ]);
}

$taxAmt = (float)($inv['tax_amount'] ?? 0);
if ($taxAmt > 0) {
    $rows[] = implode("\t", [
        "SPL",
        "INVOICE",
        $dateStr,
        $taxAccount,
        $customer,
        "",
        number_format(-1 * $taxAmt, 2, '.', ''),
        "Sales Tax",
        "Sales Tax",
        1,
        number_format($taxAmt, 2, '.', ''),
    ]);
}

$rows[] = "ENDTRNS";

$iifContent = implode("\r\n", $rows) . "\r\n";

header('Content-Type: text/plain');
header('Content-Disposition: attachment; filename="invoice-' . $clean($docNum) . '.iif"');
echo $iifContent;
exit;
