<?php
// modules/procurement/items.php
// Items Management module (full-width list + popup form)
//
// Assumes:
// - config/config.php already required in index.php
// - $pdo (PDO connection) is available
// - helper functions: g(), p(), redirect(), bool01(), check_csrf()
// - $SELF is set in index.php (entry script name, e.g. 'index.php').

$ITEM_BASE = $SELF . '?section=procurement&sub=items';

$action = g('action', 'list');
$flash  = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// ---- Live search (AJAX JSON) ----
if ($action === 'live') {
    $term = trim(g('q', ''));

    header('Content-Type: application/json; charset=utf-8');

    if ($term === '') {
        echo json_encode([]);
        exit;
    }

    $sql = "SELECT id, sku, name, cn_name, category, barcode
            FROM items
            WHERE CONCAT_WS(' ', sku, name, cn_name, barcode, category) LIKE :q
            ORDER BY sku ASC
            LIMIT 10";

    $st = $pdo->prepare($sql);
    $st->execute([':q' => '%' . $term . '%']);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode($rows);
    exit;
}


// Ensure we have a CSRF token variable for forms
if (!isset($CSRF)) {
    $CSRF = $_SESSION['csrf'] ?? '';
}

// ---------------- POST HANDLING ----------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $postAction = p('post_action', '');

    // ---- Save item (create or update) ----
    if ($postAction === 'save_item') {
        $mode    = p('mode', 'create'); // 'create' or 'edit'
        $item_id = (int)p('item_id', 0);

        $fields = [
            'sku'               => trim(p('sku', '')),
            'name'              => trim(p('name', '')),
            'cn_name'           => trim(p('cn_name', '')),
            'uom'               => trim(p('uom', 'EA')),
            'barcode'           => trim(p('barcode', '')),
            'category'          => trim(p('category', '')),
            'cost'              => p('cost', '0'),
            'price'             => p('price', '0'),
            'eatable'           => bool01(p('eatable', 1)),
            'is_active'         => bool01(p('is_active', 1)),
            'track_lot'         => bool01(p('track_lot', 0)),
            'inventory_level'   => (int)p('inventory_level', 0),
            'storage_condition' => trim(p('storage_condition', '')),
            'track_expiry'      => bool01(p('track_expiry', 0)),
        ];

        // Basic validation
        $errors = [];
        if ($fields['sku'] === '') {
            $errors[] = 'SKU is required.';
        }
        if ($fields['name'] === '') {
            $errors[] = 'Name is required.';
        }

        if ($errors) {
            $_SESSION['flash'] = [
                'type' => 'error',
                'msg'  => implode(' ', $errors),
            ];
            if ($mode === 'edit' && $item_id) {
                redirect($ITEM_BASE . '&action=edit&id=' . $item_id);
            } else {
                redirect($ITEM_BASE . '&action=create');
            }
        }

        // Normalise nullables
        $cn_name           = $fields['cn_name']           !== '' ? $fields['cn_name']           : null;
        $barcode           = $fields['barcode']           !== '' ? $fields['barcode']           : null;
        $category          = $fields['category']          !== '' ? $fields['category']          : null;
        $storage_condition = $fields['storage_condition'] !== '' ? $fields['storage_condition'] : null;

        // Cost/price as numbers
        $cost  = $fields['cost']  === '' ? 0 : $fields['cost'];
        $price = $fields['price'] === '' ? 0 : $fields['price'];

        try {
            if ($mode === 'edit' && $item_id > 0) {
                $sql = "UPDATE items SET
                            sku = :sku,
                            name = :name,
                            cn_name = :cn_name,
                            uom = :uom,
                            barcode = :barcode,
                            category = :category,
                            cost = :cost,
                            price = :price,
                            eatable = :eatable,
                            is_active = :is_active,
                            track_lot = :track_lot,
                            inventory_level = :inventory_level,
                            storage_condition = :storage_condition,
                            track_expiry = :track_expiry,
                            updated_at = NOW()
                        WHERE id = :id";
                $st = $pdo->prepare($sql);
                $st->execute([
                    ':sku'               => $fields['sku'],
                    ':name'              => $fields['name'],
                    ':cn_name'           => $cn_name,
                    ':uom'               => $fields['uom'] ?: 'EA',
                    ':barcode'           => $barcode,
                    ':category'          => $category,
                    ':cost'              => $cost,
                    ':price'             => $price,
                    ':eatable'           => $fields['eatable'],
                    ':is_active'         => $fields['is_active'],
                    ':track_lot'         => $fields['track_lot'],
                    ':inventory_level'   => $fields['inventory_level'],
                    ':storage_condition' => $storage_condition,
                    ':track_expiry'      => $fields['track_expiry'],
                    ':id'                => $item_id,
                ]);

                $_SESSION['flash'] = ['type' => 'ok', 'msg' => 'Item updated'];
                redirect($ITEM_BASE . '&action=edit&id=' . $item_id);
            } else {
                $sql = "INSERT INTO items
                        (sku, name, cn_name, uom, barcode, category, cost, price,
                         eatable, is_active, track_lot, inventory_level, storage_condition, track_expiry,
                         created_at, updated_at)
                        VALUES
                        (:sku, :name, :cn_name, :uom, :barcode, :category, :cost, :price,
                         :eatable, :is_active, :track_lot, :inventory_level, :storage_condition, :track_expiry,
                         NOW(), NOW())";
                $st = $pdo->prepare($sql);
                $st->execute([
                    ':sku'               => $fields['sku'],
                    ':name'              => $fields['name'],
                    ':cn_name'           => $cn_name,
                    ':uom'               => $fields['uom'] ?: 'EA',
                    ':barcode'           => $barcode,
                    ':category'          => $category,
                    ':cost'              => $cost,
                    ':price'             => $price,
                    ':eatable'           => $fields['eatable'],
                    ':is_active'         => $fields['is_active'],
                    ':track_lot'         => $fields['track_lot'],
                    ':inventory_level'   => $fields['inventory_level'],
                    ':storage_condition' => $storage_condition,
                    ':track_expiry'      => $fields['track_expiry'],
                ]);

                $newId = (int)$pdo->lastInsertId();
                $_SESSION['flash'] = ['type' => 'ok', 'msg' => 'Item created'];
                redirect($ITEM_BASE . '&action=edit&id=' . $newId);
            }
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $_SESSION['flash'] = [
                    'type' => 'error',
                    'msg'  => 'Duplicate SKU or Barcode. Please adjust and try again.',
                ];
                if ($mode === 'edit' && $item_id) {
                    redirect($ITEM_BASE . '&action=edit&id=' . $item_id);
                } else {
                    redirect($ITEM_BASE . '&action=create');
                }
            }
            throw $e;
        }
    }

    // ---- Toggle active / inactive ----
    if ($postAction === 'toggle_status') {
        $item_id   = (int)p('item_id', 0);
        $is_active = bool01(p('is_active', 0));
        if ($item_id > 0) {
            $st = $pdo->prepare("UPDATE items SET is_active = :a, updated_at = NOW() WHERE id = :id");
            $st->execute([
                ':a'  => $is_active,
                ':id' => $item_id,
            ]);
            $_SESSION['flash'] = ['type' => 'ok', 'msg' => 'Item status updated'];
        }
        redirect($ITEM_BASE);
    }

    // ---- Delete item ----
    if ($postAction === 'delete_item') {
        $item_id = (int)p('item_id', 0);
        if ($item_id > 0) {
            $st = $pdo->prepare("DELETE FROM items WHERE id = ?");
            $st->execute([$item_id]);
            $_SESSION['flash'] = ['type' => 'ok', 'msg' => 'Item deleted'];
        }
        redirect($ITEM_BASE);
    }
}

// ---------------- LOAD DATA FOR GET ----------------

// Filters (similar to suppliers)
$searchQ        = g('q', '');
$statusFilter   = g('status', '');   // 'active' / 'inactive' / ''
$categoryFilter = g('category', '');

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

if ($searchQ !== '') {
    $where[]      = "(CONCAT_WS(' ', sku, name, cn_name, barcode, category) LIKE :q)";
    $params[':q'] = '%' . $searchQ . '%';
}

if ($statusFilter === 'active') {
    $where[] = "is_active = 1";
} elseif ($statusFilter === 'inactive') {
    $where[] = "is_active = 0";
}

if ($categoryFilter !== '') {
    $where[]             = "category = :category";
    $params[':category'] = $categoryFilter;
}

$sql = "SELECT * FROM items";
if ($where) {
    $sql .= " WHERE " . implode(' AND ', $where);
}
$sql .= " ORDER BY sku ASC";

$st = $pdo->prepare($sql);
$st->execute($params);
$items = $st->fetchAll(PDO::FETCH_ASSOC);

// Distinct categories for dropdown
$catStmt    = $pdo->query("SELECT DISTINCT category FROM items WHERE category IS NOT NULL AND category <> '' ORDER BY category");
$categories = $catStmt->fetchAll(PDO::FETCH_COLUMN);

// Current item for popup form
$currentItem = null;
if ($action === 'edit') {
    $id = (int)g('id', 0);
    if ($id > 0) {
        $st = $pdo->prepare("SELECT * FROM items WHERE id = :id");
        $st->execute([':id' => $id]);
        $currentItem = $st->fetch(PDO::FETCH_ASSOC);
        if (!$currentItem) {
            $flash = ['type' => 'error', 'msg' => 'Item not found.'];
            $action = 'list';
        }
    } else {
        $action = 'list';
    }
} elseif ($action === 'create') {
    $currentItem = [
        'id'               => null,
        'sku'              => '',
        'name'             => '',
        'cn_name'          => '',
        'uom'              => 'EA',
        'barcode'          => '',
        'category'         => '',
        'cost'             => '0.00',
        'price'            => '0.00',
        'eatable'          => 1,
        'is_active'        => 1,
        'track_lot'        => 0,
        'inventory_level'  => 0,
        'storage_condition'=> '',
        'track_expiry'     => 0,
    ];
}

$showModal = ($action === 'create') || ($action === 'edit' && $currentItem);

?>
<style>
/* Reuse the same look & feel as suppliers */
.glass{backdrop-filter:blur(10px);background:rgba(255,255,255,.7)}
.gradient-bar{background:linear-gradient(135deg,#3b82f6,#06b6d4);box-shadow:0 8px 20px rgba(2,6,23,.15)}
.card{background:#fff;border-radius:1rem;box-shadow:0 12px 24px rgba(2,6,23,.06),0 2px 8px rgba(2,6,23,.08)}
.btn{display:inline-flex;align-items:center;gap:.4rem;padding:.45rem .7rem;font-weight:600;border-radius:.75rem;border:1px solid #cbd5e1;background:#fff;font-size:.9rem}
.btn:hover{background:#e2e8f0}
.btn-primary{background:#0f172a;color:#fff;border-color:#0f172a}
.btn-primary:hover{opacity:.9}
.btn-xs{padding:.2rem .45rem;font-size:.75rem;border-radius:.5rem}
.btn-sm{padding:.35rem .6rem;font-size:.8rem}
.btn-ghost{background:transparent;border-color:transparent}
.btn-ghost:hover{background:#e2e8f0}
.chip{display:inline-flex;align-items:center;padding:0 .5rem;border-radius:999px;font-size:.7rem;font-weight:600;line-height:1.5}
.chip-status-active{background:#dcfce7;color:#166534}
.chip-status-inactive{background:#fee2e2;color:#b91c1c}
.chip-status-pending{background:#fef9c3;color:#854d0e}
.chip-status-suspended{background:#e0f2fe;color:#1d4ed8}
.tag{display:inline-flex;align-items:center;padding:0 .4rem;border-radius:.5rem;font-size:.7rem;background:#e5e7eb;color:#374151}
.tag-primary{background:#dbeafe;color:#1d4ed8}
.tag-soft{background:#e0f2fe;color:#1e3a8a}
.input{width:100%;border-radius:.75rem;border:1px solid #cbd5e1;padding:.4rem .7rem;font-size:.9rem}
.input:focus{outline:none;border-color:#0f172a;box-shadow:0 0 0 1px #0f172a33}
.input-sm{padding:.3rem .55rem;font-size:.8rem;border-radius:.6rem}
.select{width:100%;border-radius:.75rem;border:1px solid #cbd5e1;padding:.4rem .7rem;font-size:.9rem;background-color:#fff}
.table{width:100%;border-collapse:separate;border-spacing:0;border-radius:1rem;overflow:hidden}
.table thead th{background:#f1f5f9;font-size:.75rem;font-weight:600;text-transform:uppercase;letter-spacing:.05em;color:#64748b;padding:.5rem .75rem;border-bottom:1px solid #e5e7eb;white-space:nowrap}
.table tbody td{padding:.45rem .75rem;font-size:.85rem;color:#0f172a;border-bottom:1px solid #e5e7eb;vertical-align:top}
.table tbody tr:hover{background:#f9fafb}
.table tbody tr:last-child td{border-bottom:none}
.required:after{content:' *';color:#dc2626}
</style>

<section class="max-w-7xl mx-auto px-4 md:px-6 py-6">
  <?php if ($flash): ?>
    <div class="mb-4 card p-4 <?= $flash['type'] === 'ok' ? 'border-l-4 border-green-500' : 'border-l-4 border-rose-500' ?>">
      <div class="flex items-center gap-2">
        <i data-lucide="<?= $flash['type'] === 'ok' ? 'check-circle' : 'alert-triangle' ?>"></i>
        <div class="font-semibold"><?= htmlspecialchars($flash['type'] === 'ok' ? 'Success' : 'Error', ENT_QUOTES, 'UTF-8') ?></div>
      </div>
      <div class="mt-1 text-sm opacity-80"><?= htmlspecialchars($flash['msg'], ENT_QUOTES, 'UTF-8') ?></div>
    </div>
  <?php endif; ?>

  <!-- Full-width card: header + filters + table -->
  <div class="card p-4 lg:p-5 w-full">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between mb-3">
      <div>
        <div class="text-sm font-semibold text-slate-800 flex items-center gap-2">
          <i data-lucide="box"></i>
          <span>Items</span>
        </div>
        <div class="text-xs text-slate-500 mt-0.5">
          Manage item master data, barcode, cost/price, and storage rules.
        </div>
      </div>
      <div class="flex flex-wrap gap-2">
        <a class="btn btn-sm" href="<?= $ITEM_BASE ?>">
          <i data-lucide="rotate-ccw"></i>
          <span>Reset</span>
        </a>
        <a class="btn btn-primary btn-sm" href="<?= $ITEM_BASE ?>&action=create">
          <i data-lucide="plus-circle"></i>
          <span>New Item</span>
        </a>
      </div>
    </div>

    <!-- Filters -->
    <form method="get"
          action="<?= $ITEM_BASE ?>"
          class="grid grid-cols-1 md:grid-cols-3 gap-3 items-end">
      <input type="hidden" name="section" value="procurement">
      <input type="hidden" name="sub" value="items">

      <div class="relative">
        <label class="block text-xs font-semibold text-slate-500 mb-1">Search</label>
        <div class="relative">
          <input name="q"
                 id="item-search-input"
                 autocomplete="off"
                 class="input input-sm pl-9"
                 style="padding-left:2.5rem;"
                 placeholder="Search by SKU, name, barcode, category..."
                 value="<?= htmlspecialchars($searchQ, ENT_QUOTES, 'UTF-8') ?>">
          <div class="absolute inset-y-0 left-2 flex items-center pointer-events-none">
            <i data-lucide="search" class="w-3.5 h-3.5 text-slate-400"></i>
          </div>

          <!-- Live search suggestions -->
          <div id="item-search-suggestions"
               class="absolute z-20 mt-1 w-full bg-white border border-slate-200 rounded-md shadow-lg text-xs max-h-64 overflow-auto hidden">
          </div>
        </div>
      </div>

      <div>
        <label class="block text-xs font-semibold text-slate-500 mb-1">Category</label>
        <input list="itemCategories"
               name="category"
               class="input input-sm"
               value="<?= htmlspecialchars($categoryFilter, ENT_QUOTES, 'UTF-8') ?>"
               placeholder="Category">
        <datalist id="itemCategories">
          <?php foreach ($categories as $cat): ?>
            <option value="<?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>"></option>
          <?php endforeach; ?>
        </datalist>
      </div>

      <div>
        <label class="block text-xs font-semibold text-slate-500 mb-1">Status</label>
        <select name="status" class="select input-sm">
          <option value="">All</option>
          <option value="active"   <?= $statusFilter === 'active'   ? 'selected' : '' ?>>Active</option>
          <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
        </select>
      </div>
    </form>

    <!-- Filter footer (count + buttons) -->
    <div class="mt-4 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
      <div class="text-xs text-slate-500">
        <?= count($items) ?> item(s) found
      </div>
      <div class="flex flex-wrap gap-2 justify-end">
        <button class="btn btn-sm" type="submit" form="item-filter-form" onclick="document.forms[0].submit();">
          <i data-lucide="filter"></i><span>Filter</span>
        </button>
        <a class="btn btn-sm" href="<?= $ITEM_BASE ?>">
          <i data-lucide="x"></i> Clear
        </a>
      </div>
    </div>

    <!-- Items table -->
    <div class="mt-3 overflow-x-auto">
      <table class="table">
        <thead>
          <tr>
            <th>SKU</th>
            <th>Name</th>
            <th>中文名</th>
            <th>UOM</th>
            <th>Barcode</th>
            <th>Category</th>
            <th>Storage</th>
            <th class="text-right">Cost</th>
            <th class="text-right">Price</th>
            <th class="text-center">Eatable</th>
            <th class="text-center">Status</th>
            <th class="text-center">Lot</th>
            <th class="text-center">Expiry</th>
            <th class="text-right">On Hand</th>
            <th class="text-center">Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php if (!$items): ?>
          <tr>
            <td colspan="15" class="text-center text-sm text-slate-500 py-6">
              No items found. Try adjusting filters or create a new item.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($items as $row): ?>
            <?php
              $isActive    = !empty($row['is_active']);
              $isEatable   = !empty($row['eatable']);
              $trackLot    = !empty($row['track_lot']);
              $trackExpiry = !empty($row['track_expiry']);
            ?>
            <tr>
              <td class="font-mono text-xs"><?= htmlspecialchars($row['sku'], ENT_QUOTES, 'UTF-8') ?></td>
              <td><?= htmlspecialchars($row['name'], ENT_QUOTES, 'UTF-8') ?></td>
              <td><?= htmlspecialchars($row['cn_name'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
              <td><?= htmlspecialchars($row['uom'], ENT_QUOTES, 'UTF-8') ?></td>
              <td><?= htmlspecialchars($row['barcode'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
              <td>
                <?php if (!empty($row['category'])): ?>
                  <span class="tag tag-primary"><?= htmlspecialchars($row['category'], ENT_QUOTES, 'UTF-8') ?></span>
                <?php else: ?>
                  <span class="text-xs text-slate-400 italic">—</span>
                <?php endif; ?>
              </td>
              <td>
                <?php
                  $sc    = $row['storage_condition'] ?? '';
                  $label = $storageOptions[$sc] ?? $sc;
                  echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
                ?>
              </td>
              <td class="text-right">
                <?= number_format((float)$row['cost'], 2) ?>
              </td>
              <td class="text-right">
                <?= number_format((float)$row['price'], 2) ?>
              </td>
              <td class="text-center">
                <span class="chip <?= $isEatable ? 'chip-status-active' : 'chip-status-inactive' ?>">
                  <?= $isEatable ? 'Yes' : 'No' ?>
                </span>
              </td>
              <td class="text-center">
                <form method="post"
                      action="<?= $ITEM_BASE ?>"
                      class="inline-block">
                  <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF, ENT_QUOTES, 'UTF-8') ?>">
                  <input type="hidden" name="post_action" value="toggle_status">
                  <input type="hidden" name="item_id" value="<?= (int)$row['id'] ?>">
                  <input type="hidden" name="is_active" value="<?= $isActive ? 0 : 1 ?>">
                  <button class="chip <?= $isActive ? 'chip-status-active' : 'chip-status-inactive' ?>"
                          type="submit">
                    <?= $isActive ? 'Active' : 'Inactive' ?>
                  </button>
                </form>
              </td>
              <td class="text-center">
                <span class="chip <?= $trackLot ? 'chip-status-pending' : 'chip-status-inactive' ?>">
                  <?= $trackLot ? 'On' : 'Off' ?>
                </span>
              </td>
              <td class="text-center">
                <span class="chip <?= $trackExpiry ? 'chip-status-suspended' : 'chip-status-inactive' ?>">
                  <?= $trackExpiry ? 'On' : 'Off' ?>
                </span>
              </td>
              <td class="text-right">
                <?= (int)$row['inventory_level'] ?>
              </td>
              <td class="text-center">
                <div class="inline-flex gap-1">
                  <!-- Modify -->
                  <a class="btn btn-xs btn-ghost border border-slate-200"
                     href="<?= $ITEM_BASE ?>&action=edit&id=<?= (int)$row['id'] ?>#edit-core">
                    <i data-lucide="pencil"></i>
                    <span class="hidden sm:inline">Modify</span>
                  </a>

                  <!-- Delete -->
                  <form method="post"
                        action="<?= $ITEM_BASE ?>"
                        class="inline-block"
                        onsubmit="return confirm('Delete this item?');">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="post_action" value="delete_item">
                    <input type="hidden" name="item_id" value="<?= (int)$row['id'] ?>">
                    <button class="btn btn-xs btn-ghost text-rose-600 border border-transparent hover:border-rose-200"
                            type="submit">
                      <i data-lucide="trash-2"></i>
                      <span class="hidden sm:inline">Delete</span>
                    </button>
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

  <!-- POPUP FORM (Create/Edit) -->
  <?php if ($showModal): ?>
    <?php
      $it     = $currentItem;
      $isEdit = ($action === 'edit' && !empty($it['id']));
    ?>
    <div class="fixed inset-0 bg-black/40 flex items-start md:items-center justify-center p-4 z-50">
      <div class="card w-full max-w-3xl max-h-[90vh] overflow-y-auto p-4 lg:p-6 relative">
        <!-- Close button -->
        <button type="button"
                class="btn btn-ghost btn-sm absolute top-3 right-3"
                onclick="window.location.href='<?= $ITEM_BASE ?>'">
          <i data-lucide="x"></i>
        </button>

        <form method="post"
              action="<?= $ITEM_BASE ?>"
              class="grid grid-cols-1 md:grid-cols-3 gap-4 mt-4">
          <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF, ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="post_action" value="save_item">
          <input type="hidden" name="mode" value="<?= $isEdit ? 'edit' : 'create' ?>">
          <input type="hidden" name="item_id" value="<?= (int)($it['id'] ?? 0) ?>">

          <!-- Header row -->
          <div class="md:col-span-3 flex justify-between items-center mb-2" id="edit-core">
            <div class="flex items-center gap-2 text-xs text-slate-500">
              <a class="btn btn-sm" href="<?= $ITEM_BASE ?>">
                <i data-lucide="chevron-left"></i> Back
              </a>
              <?php if (!empty($it['id'])): ?>
                <span class="px-2 py-0.5 rounded-full bg-slate-100 text-slate-700 text-xs">
                  ID #<?= (int)$it['id'] ?> · SKU <?= htmlspecialchars($it['sku'], ENT_QUOTES, 'UTF-8') ?>
                </span>
              <?php else: ?>
                <span class="px-2 py-0.5 rounded-full bg-slate-100 text-slate-700 text-xs">
                  New Item
                </span>
              <?php endif; ?>
            </div>
          </div>

          <!-- LEFT: main fields -->
          <div class="space-y-3 md:col-span-2">
            <h2 class="text-lg font-semibold text-slate-900 mb-1">
              <?= $isEdit ? 'Edit Item' : 'Create Item' ?>
            </h2>
            <p class="text-xs text-slate-500 mb-2">
              Core item information, pricing, and categorisation.
            </p>

            <div>
              <label class="block text-xs font-semibold text-slate-500 mb-1 required">SKU</label>
              <input class="input input-sm"
                     name="sku"
                     value="<?= htmlspecialchars($it['sku'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                     required>
            </div>

            <div>
              <label class="block text-xs font-semibold text-slate-500 mb-1 required">Name</label>
              <input class="input input-sm"
                     name="name"
                     value="<?= htmlspecialchars($it['name'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                     required>
            </div>

            <div>
              <label class="block text-xs font-semibold text-slate-500 mb-1">中文名</label>
              <input class="input input-sm"
                     name="cn_name"
                     value="<?= htmlspecialchars($it['cn_name'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
            </div>

            <div class="grid grid-cols-2 gap-3">
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">UOM</label>
                <input class="input input-sm"
                       name="uom"
                       value="<?= htmlspecialchars($it['uom'] ?? 'EA', ENT_QUOTES, 'UTF-8') ?>"
                       placeholder="EA / CASE / PACK">
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Barcode</label>
                <input class="input input-sm"
                       name="barcode"
                       value="<?= htmlspecialchars($it['barcode'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
              </div>
            </div>

            <div>
              <label class="block text-xs font-semibold text-slate-500 mb-1">Category</label>
              <input class="input input-sm"
                     name="category"
                     value="<?= htmlspecialchars($it['category'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                     placeholder="Bakery / Sushi / Hot Food">
            </div>

            <div class="grid grid-cols-2 gap-3">
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Cost</label>
                <input class="input input-sm"
                       type="number"
                       step="0.01"
                       name="cost"
                       value="<?= htmlspecialchars($it['cost'] ?? '0.00', ENT_QUOTES, 'UTF-8') ?>">
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Price</label>
                <input class="input input-sm"
                       type="number"
                       step="0.01"
                       name="price"
                       value="<?= htmlspecialchars($it['price'] ?? '0.00', ENT_QUOTES, 'UTF-8') ?>">
              </div>
            </div>
          </div>

          <!-- RIGHT: storage + flags + inventory -->
          <div class="space-y-3">
            <div>
              <label class="block text-xs font-semibold text-slate-500 mb-1">Storage condition</label>
              <select name="storage_condition" class="select input-sm">
                <?php
                  $curSC = $it['storage_condition'] ?? '';
                  foreach ($storageOptions as $k => $label) {
                      $sel = ($k === $curSC) ? 'selected' : '';
                      echo '<option value="' . htmlspecialchars($k, ENT_QUOTES, 'UTF-8') . '" ' . $sel . '>' .
                           htmlspecialchars($label, ENT_QUOTES, 'UTF-8') .
                           '</option>';
                  }
                ?>
              </select>
            </div>

            <div>
              <label class="block text-xs font-semibold text-slate-500 mb-1">Inventory level (on hand)</label>
              <input class="input input-sm"
                     type="number"
                     name="inventory_level"
                     value="<?= (int)($it['inventory_level'] ?? 0) ?>">
            </div>

            <div>
              <label class="block text-xs font-semibold text-slate-500 mb-1">Flags</label>
              <div class="space-y-1 text-xs text-slate-600">
                <label class="inline-flex items-center gap-2">
                  <input type="checkbox"
                         name="eatable"
                         value="1"
                         <?= !empty($it['eatable']) ? 'checked' : '' ?>>
                  <span>Eatable (food item)</span>
                </label>
                <label class="inline-flex items-center gap-2">
                  <input type="checkbox"
                         name="is_active"
                         value="1"
                         <?= !empty($it['is_active']) ? 'checked' : '' ?>>
                  <span>Active</span>
                </label>
                <label class="inline-flex items-center gap-2">
                  <input type="checkbox"
                         name="track_lot"
                         value="1"
                         <?= !empty($it['track_lot']) ? 'checked' : '' ?>>
                  <span>Track Lot #</span>
                </label>
                <label class="inline-flex items-center gap-2">
                  <input type="checkbox"
                         name="track_expiry"
                         value="1"
                         <?= !empty($it['track_expiry']) ? 'checked' : '' ?>>
                  <span>Track Expiry Date</span>
                </label>
              </div>
            </div>
          </div>

          <!-- Footer buttons -->
          <div class="md:col-span-3 pt-3 border-t border-slate-200 mt-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <!-- Left: Save -->
              <div class="flex flex-wrap items-center gap-2">
                <button class="btn btn-primary btn-sm w-40" type="submit">
                  <i data-lucide="save"></i>
                  <span><?= $isEdit ? 'Save Changes' : 'Create Item' ?></span>
                </button>
              </div>

              <!-- Right: Delete (only in edit mode) -->
              <?php if ($isEdit && !empty($it['id'])): ?>
                <button class="btn btn-sm btn-ghost text-red-600 flex items-center gap-1 w-40"
                        type="button"
                        onclick="if(confirm('Delete this item?')) document.getElementById('delete-item-form').submit();">
                  <i data-lucide="trash-2"></i>
                  <span>Delete Item</span>
                </button>
              <?php endif; ?>
            </div>
          </div>
        </form>

        <?php if ($isEdit && !empty($it['id'])): ?>
          <form id="delete-item-form"
                method="post"
                action="<?= $ITEM_BASE ?>"
                class="hidden">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="post_action" value="delete_item">
            <input type="hidden" name="item_id" value="<?= (int)$it['id'] ?>">
          </form>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>


<script>
(function() {
  const input = document.getElementById('item-search-input');
  const box   = document.getElementById('item-search-suggestions');
  if (!input || !box) return;

  let debounceTimer = null;

  function hideBox() {
    box.classList.add('hidden');
    box.innerHTML = '';
  }

  input.addEventListener('input', function() {
    const term = this.value.trim();
    if (debounceTimer) {
      clearTimeout(debounceTimer);
    }

    if (term.length < 1) {
      hideBox();
      return;
    }

    debounceTimer = setTimeout(() => {
      const params = new URLSearchParams();
      params.set('section', 'procurement');
      params.set('sub', 'items');
      params.set('action', 'live');
      params.set('q', term);

      fetch('<?= htmlspecialchars($SELF, ENT_QUOTES, "UTF-8") ?>?' + params.toString(), {
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
      })
      .then(resp => {
        if (!resp.ok) throw new Error('HTTP ' + resp.status);
        return resp.json();
      })
      .then(rows => {
        if (!Array.isArray(rows) || rows.length === 0) {
          hideBox();
          return;
        }
        box.innerHTML = rows.map(row => {
          const sku  = row.sku  || '';
          const name = row.name || '';
          const cat  = row.category || '';
          const safeSku  = sku.replace(/"/g, '&quot;');
          const safeName = name.replace(/"/g, '&quot;');

          return `
            <button type="button"
                    class="block w-full text-left px-2.5 py-1.5 hover:bg-slate-100"
                    data-sku="${safeSku}"
                    data-name="${safeName}">
              <div class="text-xs">
                <span class="font-semibold">${sku}</span>${name ? ' — ' + name : ''}
              </div>
              ${cat ? `<div class="text-[11px] text-slate-500">Category: ${cat}</div>` : ''}
            </button>
          `;
        }).join('');
        box.classList.remove('hidden');
      })
      .catch(() => {
        hideBox();
      });
    }, 200);
  });

  box.addEventListener('click', function(ev) {
    const btn = ev.target.closest('button[data-sku]');
    if (!btn) return;
    const sku = btn.getAttribute('data-sku') || '';
    input.value = sku;
    hideBox();
    const form = input.closest('form');
    if (form) form.submit();
  });

  document.addEventListener('click', function(ev) {
    if (ev.target === input || box.contains(ev.target)) return;
    hideBox();
  });
})();
</script>

</section>
