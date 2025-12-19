<?php
// Filters (similar to suppliers)
$searchQ        = trim(g('q', ''));
$statusFilter   = g('status', '');   // 'active' / 'inactive' / ''
$categoryFilter = trim(g('category', ''));

// Storage condition labels
$storageOptions = [
    ''         => '—',
    'frozen'   => 'Frozen',
    'chilled'  => 'Refrigerated',
    'dry'      => 'Dry',
    'no_limit' => 'No restriction',
];

// Items list
$where  = [];
$params = [];

// Search (bun, etc.)
if ($searchQ !== '') {
    $where[]  = "(CONCAT_WS(' ', sku, name, cn_name, barcode, category) LIKE ?)";
    $params[] = '%' . $searchQ . '%';
}

// Status filter
if ($statusFilter === 'active') {
    $where[] = "is_active = 1";
} elseif ($statusFilter === 'inactive') {
    $where[] = "is_active = 0";
}

// Category filter
if ($categoryFilter !== '') {
    $where[]  = "category = ?";
    $params[] = $categoryFilter;
}

// Build final SQL
$sql = "SELECT * FROM items";
if ($where) {
    $sql .= " WHERE " . implode(' AND ', $where);
}
$sql .= " ORDER BY sku ASC";

$st = $pdo->prepare($sql);
$st->execute($params);
$items = $st->fetchAll(PDO::FETCH_ASSOC);
