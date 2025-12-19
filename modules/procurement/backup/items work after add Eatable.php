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

    $sql = "SELECT id, sku, name, cn_name, barcode
            FROM items
            WHERE deleted_at IS NULL
              AND CONCAT_WS(' ', sku, name, cn_name, barcode, category) LIKE :q
            ORDER BY name
            LIMIT 15";
    $st = $pdo->prepare($sql);
    $st->execute([':q' => "%{$term}%"]);

    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode($rows);
    exit;
}

// ---- Handle POST (create/update/toggle/delete) ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();

    $postAction = p('post_action', '');

    // ---- Save item (create/edit) ----
    if ($postAction === 'save_item') {
        $mode    = p('mode', 'create');         // 'create' or 'edit'
        $item_id = (int)p('item_id', 0);

        $fields = [
            'supplier_id'       => (int)p('supplier_id', 0),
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
            'ingredient_list'   => bool01(p('ingredient_list', 0)),
            'allergen'          => trim(p('allergen', '')),
            'shelf_life'        => bool01(p('shelf_life', 0)),
            'qa_approval'       => bool01(p('qa_approval', 0)),
            'qa_approval_date'  => trim(p('qa_approval_date', '')),
        ];

        // Basic validation
        $errors = [];
        if ($fields['sku'] === '') {
            $errors[] = 'SKU is required.';
        }
        if ($fields['name'] === '') {
            $errors[] = 'Name is required.';
        }
        if ($fields['supplier_id'] <= 0) {
            $errors[] = 'Supplier is required.';
        }

        if ($errors) {
            $_SESSION['flash'] = [
                'type' => 'error',
                'msg'  => implode(' ', $errors),
            ];
            if ($mode === 'edit' && $item_id > 0) {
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
        $supplier_id       = $fields['supplier_id'] > 0 ? $fields['supplier_id'] : null;
        $ingredient_list   = $fields['ingredient_list'];   // 0 or 1 flag
        $allergen          = $fields['allergen']        !== '' ? $fields['allergen']        : null;
        $shelf_life        = $fields['shelf_life'];        // 0 or 1 flag

// QA approval + date logic
        $qa_approval = $fields['qa_approval']; // 0 or 1

        if ($mode === 'create') {
            // New item: if QA is checked, stamp today; otherwise null
            $qa_approval_date = $qa_approval ? date('Y-m-d') : null;
        } else {
            // Edit existing item: keep original date if already approved, otherwise set/clear
            $qa_approval_date = null;
            if ($item_id > 0) {
                $stPrev = $pdo->prepare("SELECT qa_approval, qa_approval_date FROM items WHERE id = :id");
                $stPrev->execute([':id' => $item_id]);
                $prevQa = $stPrev->fetch(PDO::FETCH_ASSOC) ?: null;
            } else {
                $prevQa = null;
            }

            if ($qa_approval) {
                if (!empty($prevQa) && !empty($prevQa['qa_approval']) && !empty($prevQa['qa_approval_date'])) {
                    // Already approved before, keep existing date
                    $qa_approval_date = $prevQa['qa_approval_date'];
                } else {
                    // Newly approved
                    $qa_approval_date = date('Y-m-d');
                }
            } else {
                // QA unchecked now: clear date
                $qa_approval_date = null;
            }
        }

        // Cost/price as numbers
        $cost  = $fields['cost']  === '' ? 0 : $fields['cost'];
        $price = $fields['price'] === '' ? 0 : $fields['price'];

        try {
            if ($mode === 'edit' && $item_id > 0) {
                $sql = "UPDATE items SET
                            supplier_id       = :supplier_id,
                            sku               = :sku,
                            name              = :name,
                            cn_name           = :cn_name,
                            uom               = :uom,
                            barcode           = :barcode,
                            category          = :category,
                            cost              = :cost,
                            price             = :price,
                            eatable           = :eatable,
                            is_active         = :is_active,
                            track_lot         = :track_lot,
                            inventory_level   = :inventory_level,
                            storage_condition = :storage_condition,
                            track_expiry      = :track_expiry,
                            ingredient_list   = :ingredient_list,
                            allergen          = :allergen,
                            shelf_life        = :shelf_life,
                            qa_approval       = :qa_approval,
                            qa_approval_date  = :qa_approval_date,
                            updated_at        = NOW()
                        WHERE id = :id";
                $st = $pdo->prepare($sql);
                $st->execute([
                    ':supplier_id'       => $supplier_id,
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
                    ':ingredient_list'   => $ingredient_list,
                    ':allergen'          => $allergen,
                    ':shelf_life'        => $shelf_life,
                    ':qa_approval'       => $qa_approval,
                    ':qa_approval_date'  => $qa_approval_date,
                    ':id'                => $item_id,
                ]);

                $_SESSION['flash'] = ['type' => 'ok', 'msg' => 'Item updated'];
                redirect($ITEM_BASE . '&action=edit&id=' . $item_id);
            } else {
                $sql = "INSERT INTO items
                        (supplier_id, sku, name, cn_name, uom, barcode, category, cost, price,
                         eatable, is_active, track_lot, inventory_level, storage_condition, track_expiry,
                         ingredient_list, allergen, shelf_life, qa_approval, qa_approval_date,
                         created_at, updated_at)
                        VALUES
                        (:supplier_id, :sku, :name, :cn_name, :uom, :barcode, :category, :cost, :price,
                         :eatable, :is_active, :track_lot, :inventory_level, :storage_condition, :track_expiry,
                         :ingredient_list, :allergen, :shelf_life, :qa_approval, :qa_approval_date,
                         NOW(), NOW())";
                $st = $pdo->prepare($sql);
                $st->execute([
                    ':supplier_id'       => $supplier_id,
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
                    ':ingredient_list'   => $ingredient_list,
                    ':allergen'          => $allergen,
                    ':shelf_life'        => $shelf_life,
                    ':qa_approval'       => $qa_approval,
                    ':qa_approval_date'  => $qa_approval_date,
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
            $st = $pdo->prepare("UPDATE items SET deleted_at = NOW() WHERE id = :id");
            $st->execute([':id' => $item_id]);
            $_SESSION['flash'] = ['type' => 'ok', 'msg' => 'Item deleted'];
        }
        redirect($ITEM_BASE);
    }

    // Fallback
    redirect($ITEM_BASE);
    exit;
}

// ---- GET: listing + (optional) edit/create popup ----

// Filters
$searchQ   = trim(g('q', ''));
$filterCat = trim(g('filter_cat', ''));
$filterAct = g('filter_active', 'all'); // all, active, inactive

// Base query
$sql = "SELECT *
        FROM items
        WHERE deleted_at IS NULL";

$params = [];

// Apply filters
// Apply filters
if ($searchQ !== '') {
    $sql .= " AND (CONCAT_WS(' ', sku, name, cn_name, barcode, category) LIKE :q)";
    $params[':q'] = "%{$searchQ}%";
}


if ($filterCat !== '') {
    $sql .= " AND category = :c";
    $params[':c'] = $filterCat;
}

if ($filterAct === 'active') {
    $sql .= " AND is_active = 1";
} elseif ($filterAct === 'inactive') {
    $sql .= " AND is_active = 0";
}

$sql .= " ORDER BY name";

$st = $pdo->prepare($sql);
$st->execute($params);
$items = $st->fetchAll(PDO::FETCH_ASSOC);

// Distinct categories for dropdown
$catStmt    = $pdo->query("SELECT DISTINCT category FROM items WHERE category IS NOT NULL AND category <> '' ORDER BY category");
$categories = $catStmt->fetchAll(PDO::FETCH_COLUMN);

// Suppliers for dropdown (company name)
$suppStmt = $pdo->query("
    SELECT id, company_name
    FROM suppliers
    WHERE deleted_at IS NULL
    ORDER BY company_name
");
$suppliersList = $suppStmt->fetchAll(PDO::FETCH_ASSOC);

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
        'supplier_id'      => null,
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
.btn{display:inline-flex;align-items:center;gap:.4rem;padding:.4rem .9rem;border-radius:.75rem;border:1px solid #cbd5e1;background:#fff;font-size:.9rem}
.btn:hover{background:#e5e7eb}
.btn-primary{background:#0f172a;color:#f9fafb;border-color:#0f172a}
.btn-primary:hover{background:#111827}
.btn-outline{background:transparent;border-style:dashed}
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
.select{border-radius:.6rem;border:1px solid #cbd5e1;padding:.3rem .55rem;font-size:.8rem;width:100%}
.table{width:100%;border-collapse:collapse;font-size:.85rem}
.table thead{background:#f8fafc}
.table th,.table td{padding:.45rem .6rem;border-bottom:1px solid #e5e7eb;white-space:nowrap}
.table th{font-size:.7rem;font-weight:600;text-transform:uppercase;letter-spacing:.05em;color:#6b7280}
.badge-eatable{background:#dcfce7;color:#166534}
.badge-noneatable{background:#fee2e2;color:#b91c1c}
.badge-storage{background:#e0f2fe;color:#1d4ed8}
.badge-lot{background:#fef9c3;color:#854d0e}
.required::after{content:" *";color:#b91c1c}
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
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between mb-4">
      <div>
        <div class="inline-flex items-center gap-2 text-xs font-semibold tracking-wide text-slate-500 uppercase">
          <span class="inline-flex w-8 h-8 rounded-full glass items-center justify-center gradient-bar text-white">
            <i data-lucide="boxes"></i>
          </span>
          <span>Procurement · Items</span>
        </div>
        <h1 class="text-xl font-semibold text-slate-900 mt-1">Items Management</h1>
        <p class="text-xs text-slate-500">Maintain your master list of ingredients, packaging, and finished products.</p>
      </div>

      <div class="flex flex-wrap gap-2 justify-end">
        <a href="<?= $ITEM_BASE ?>&action=create"
           class="btn btn-primary btn-sm">
          <i data-lucide="plus"></i> New Item
        </a>
      </div>
    </div>

    <!-- Filters -->
    <form method="get"
          action="<?= $SELF ?>"
          class="mb-3 bg-slate-50/80 rounded-xl px-3 py-3 flex flex-col md:flex-row gap-3">
      <input type="hidden" name="section" value="procurement">
      <input type="hidden" name="sub" value="items">

      <div class="relative flex-1 min-w-[180px]">
        <label class="block text-xs font-semibold text-slate-500 mb-1">Search</label>
        <div class="relative">
          <input name="q"
                 id="item-search-input"
                 autocomplete="off"
                 class="input input-sm pl-9"
                 style="padding-left:2.5rem;"
                 placeholder="Search by SKU, name, barcode, category..."
                 value="<?= htmlspecialchars($searchQ, ENT_QUOTES, 'UTF-8') ?>">
          <span class="absolute left-2 top-1.5 text-slate-400">
            <i data-lucide="search" class="w-4 h-4"></i>
          </span>
        </div>
        <!-- Live suggestions box -->
        <div id="item-search-suggestions"
             class="absolute z-10 mt-1 w-full bg-white border border-slate-200 rounded-lg shadow-lg text-xs hidden max-h-60 overflow-y-auto">
          <!-- Filled by JS -->
        </div>
      </div>

      <div class="flex flex-row gap-3 md:w-[360px]">
        <div class="flex-1 min-w-[120px]">
          <label class="block text-xs font-semibold text-slate-500 mb-1">Category</label>
          <select name="filter_cat" class="select input-sm">
            <option value="">All</option>
            <?php foreach ($categories as $cat): ?>
              <option value="<?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>"
                      <?= $filterCat === $cat ? 'selected' : '' ?>>
                <?= htmlspecialchars($cat, ENT_QUOTES, 'UTF-8') ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="flex-1 min-w-[120px]">
          <label class="block text-xs font-semibold text-slate-500 mb-1">Status</label>
          <select name="filter_active" class="select input-sm">
            <option value="all"      <?= $filterAct === 'all' ? 'selected' : '' ?>>All</option>
            <option value="active"   <?= $filterAct === 'active' ? 'selected' : '' ?>>Active</option>
            <option value="inactive" <?= $filterAct === 'inactive' ? 'selected' : '' ?>>Inactive</option>
          </select>
        </div>
      </div>

      <div class="flex items-end gap-2">
        <button class="btn btn-sm btn-primary" type="submit">
          <i data-lucide="filter"></i> Apply
        </button>
        <a href="<?= $ITEM_BASE ?>" class="btn btn-sm btn-ghost text-slate-600">
          <i data-lucide="x"></i> Clear
        </a>
      </div>
    </form>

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
            <th>Cost</th>
            <th>Price</th>
            <th>Eatable</th>
            <th>Status</th>
            <th>Track Lot</th>
            <th>Track Expiry</th>
            <th>Inventory</th>
            <th class="text-center">Actions</th>
          </tr>
        </thead>
        <tbody>
        <?php if (!$items): ?>
          <tr>
            <td colspan="14" class="text-center text-slate-400 py-6">
              No items found.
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
              <td class="font-medium text-slate-900"><?= htmlspecialchars($row['name'], ENT_QUOTES, 'UTF-8') ?></td>
              <td class="text-slate-600"><?= htmlspecialchars($row['cn_name'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
              <td><?= htmlspecialchars($row['uom'] ?? 'EA', ENT_QUOTES, 'UTF-8') ?></td>
              <td><?= htmlspecialchars($row['barcode'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
              <td><?= htmlspecialchars($row['category'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
              <td class="text-right"><?= number_format((float)$row['cost'], 2) ?></td>
              <td class="text-right"><?= number_format((float)$row['price'], 2) ?></td>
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
                     href="<?= $ITEM_BASE ?>&action=edit&id=<?= (int)$row['id'] ?>">
                    <i data-lucide="pencil"></i> Edit
                  </a>
    <!-- Find supplier for this item -->
    <?php if (!empty($row['supplier_id'])): ?>
      <a class="btn btn-xs btn-ghost border border-slate-200"
         href="<?= $SELF ?>?section=procurement&sub=suppliers&action=edit&id=<?= (int)$row['supplier_id'] ?>#edit-core">
        <i data-lucide="truck"></i>
        <span class="hidden sm:inline">Find</span>
      </a>
    <?php endif; ?>
                  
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
      $hasSupplier = !empty($it['supplier_id']);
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

          <!-- Supplier selection -->
          <div class="md:col-span-3">
            <label class="block text-xs font-semibold text-slate-500 mb-1 required">
              Supplier
            </label>
            <select name="supplier_id"
                    id="supplier-select"
                    class="select input-sm"
                    required>
              <option value="">Select supplier...</option>
              <?php foreach ($suppliersList as $sup): ?>
                <?php $sel = ((int)($it['supplier_id'] ?? 0) === (int)$sup['id']) ? 'selected' : ''; ?>
                <option value="<?= (int)$sup['id'] ?>" <?= $sel ?>>
                  <?= htmlspecialchars($sup['company_name'], ENT_QUOTES, 'UTF-8') ?>
                </option>
              <?php endforeach; ?>
            </select>
            <p class="text-[11px] text-slate-500 mt-1">
              Please select the supplier first, then fill in the item details.
            </p>
          </div>

          <!-- LEFT: main fields -->
          <div class="space-y-3 md:col-span-2 <?= $hasSupplier ? '' : 'hidden' ?>" id="item-fields-left">
            <h2 class="text-lg font-semibold text-slate-900 mb-1">
              <?= $isEdit ? 'Edit Item' : 'Create Item' ?>
            </h2>
            <p class="text-xs text-slate-500 mb-2">
              Core item information
            </p>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1 required">SKU</label>
                <input class="input input-sm"
                       name="sku"
                       value="<?= htmlspecialchars($it['sku'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                       required>
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Barcode</label>
                <input class="input input-sm"
                       name="barcode"
                       value="<?= htmlspecialchars($it['barcode'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
              </div>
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

            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">UOM</label>
                <input class="input input-sm"
                       name="uom"
                       value="<?= htmlspecialchars($it['uom'] ?? 'EA', ENT_QUOTES, 'UTF-8') ?>"
                       placeholder="EA / CASE / PACK">
              </div>
              <div>
                <label class="block text-xs font-semibold text-slate-500 mb-1">Category</label>
                <input class="input input-sm"
                       name="category"
                       value="<?= htmlspecialchars($it['category'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                       placeholder="Bakery / Sushi / Hot Food">
              </div>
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

            <!-- Eatable checkbox -->
            <div class="pt-2">
              <label class="inline-flex items-center gap-2 text-xs text-slate-700">
                <input type="checkbox"
                       name="eatable"
                       value="1"
                       id="eatable-checkbox"
                       <?= !empty($it['eatable']) ? 'checked' : '' ?>>
                <span>Eatable (food item)</span>
              </label>
            </div>
          </div>

          <!-- RIGHT: storage + flags + inventory -->
          <div class="space-y-3 <?= $hasSupplier ? '' : 'hidden' ?>" id="item-fields-right">
            <div>
              <h3 class="text-sm font-semibold text-slate-900 mb-1">Storage & Inventory</h3>
              <p class="text-[11px] text-slate-500 mb-2">
                Define storage condition and stock tracking.
              </p>

              <!-- Storage Condition (only for eatable items) -->
              <div id="storage-condition-section">
                <label class="block text-xs font-semibold text-slate-500 mb-1">Storage Condition</label>
                <select name="storage_condition" class="select input-sm">
                  <option value="">No restriction</option>
                  <option value="frozen"       <?= (!empty($it['storage_condition']) && $it['storage_condition'] === 'frozen') ? 'selected' : '' ?>>Frozen</option>
                  <option value="refrigerated" <?= (!empty($it['storage_condition']) && $it['storage_condition'] === 'refrigerated') ? 'selected' : '' ?>>Refrigerated</option>
                  <option value="dry"          <?= (!empty($it['storage_condition']) && $it['storage_condition'] === 'dry') ? 'selected' : '' ?>>Dry</option>
                </select>
              </div>
            </div>

            <div>
              <label class="block text-xs font-semibold text-slate-500 mb-1">Inventory Level</label>
              <input class="input input-sm"
                     type="number"
                     step="1"
                     name="inventory_level"
                     value="<?= htmlspecialchars((string)($it['inventory_level'] ?? 0), ENT_QUOTES, 'UTF-8') ?>">
            </div>

            <div class="space-y-2">
              <label class="inline-flex items-center gap-2 text-xs text-slate-700">
                <input type="checkbox"
                       name="track_lot"
                       value="1"
                       <?= !empty($it['track_lot']) ? 'checked' : '' ?>>
                <span>Track Lot / Batch Number</span>
              </label>
              <label class="inline-flex items-center gap-2 text-xs text-slate-700">
                <input type="checkbox"
                       name="track_expiry"
                       value="1"
                       <?= !empty($it['track_expiry']) ? 'checked' : '' ?>>
                <span>Track Expiry Date</span>
              </label>
            </div>

            <!-- Ingredients & QA section (only for eatable items) -->
            <div id="ingredients-qa-section" class="mt-4 space-y-2">
              <h3 class="text-sm font-semibold text-slate-900 mb-1">Ingredients &amp; QA</h3>
              <p class="text-[11px] text-slate-500 mb-2">
                Record ingredient list, allergens, and QA approval details.
              </p>

              <label class="inline-flex items-center gap-2 text-xs text-slate-700">
                <input type="checkbox"
                       name="ingredient_list"
                       value="1"
                       <?= !empty($it['ingredient_list']) ? 'checked' : '' ?>>
                <span>Ingredient Tracking Needed</span>
              </label>

              <label class="inline-flex items-center gap-2 text-xs text-slate-700">
                <input type="checkbox"
                       id="allergen-flag"
                       value="1"
                       <?= !empty($it['allergen']) ? 'checked' : '' ?>>
                <span>Allergen Tracking Needed</span>
              </label>

              <input type="hidden"
                     name="allergen"
                     id="allergen-hidden"
                     value="<?= htmlspecialchars($it['allergen'] ?? '', ENT_QUOTES, 'UTF-8') ?>">

              <label class="inline-flex items-center gap-2 text-xs text-slate-700 mt-2">
                <input type="checkbox"
                       name="shelf_life"
                       value="1"
                       <?= !empty($it['shelf_life']) ? 'checked' : '' ?>>
                <span>Shelf Life Tracking Needed</span>
              </label>

              <div class="mt-2 space-y-2">
                <label class="inline-flex items-center gap-2 text-xs text-slate-700">
                  <input type="checkbox"
                         name="qa_approval"
                         value="1"
                         <?= !empty($it['qa_approval']) ? 'checked' : '' ?>>
                  <span>QA Approved</span>
                </label>

                <div>
                  <label class="block text-xs font-semibold text-slate-500 mb-1">QA Approval Date</label>
                  <input class="input input-sm"
                         type="date"
                         name="qa_approval_date"
                         value="<?= htmlspecialchars($it['qa_approval_date'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                </div>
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

        <!-- Hidden delete form -->
        <?php if ($isEdit && !empty($it['id'])): ?>
          <form id="delete-item-form" method="post" action="<?= $ITEM_BASE ?>" class="hidden">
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

  function showSuggestions(items) {
    if (!items.length) {
      hideBox();
      return;
    }
    const html = items.map(function(it) {
      const sku = it.sku || '';
      const nm  = it.name || '';
      const cn  = it.cn_name || '';
      const bc  = it.barcode || '';
      return `
        <button type="button"
                class="w-full text-left px-3 py-2 text-xs hover:bg-slate-100 flex flex-col"
                data-sku="${sku.replace(/"/g,'&quot;')}">
          <div class="flex justify-between gap-2">
            <span class="font-medium text-slate-900">${sku}</span>
            <span class="text-slate-500">${bc}</span>
          </div>
          <div class="flex justify-between gap-2">
            <span class="text-slate-700">${nm}</span>
            <span class="text-slate-500">${cn}</span>
          </div>
        </button>
      `;
    }).join('');
    box.innerHTML = html;
    box.classList.remove('hidden');
  }

  input.addEventListener('input', function() {
    const term = input.value.trim();
    if (!term) {
      hideBox();
      return;
    }
    clearTimeout(debounceTimer);
    debounceTimer = setTimeout(function() {
      const url = '<?= $ITEM_BASE ?>&action=live&q=' + encodeURIComponent(term);
      fetch(url, {headers: {'X-Requested-With':'XMLHttpRequest'}})
        .then(r => r.ok ? r.json() : [])
        .then(showSuggestions)
        .catch(() => hideBox());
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


<!-- Allergen selection modal -->
<div id="allergen-modal" class="fixed inset-0 z-[9999] hidden items-center justify-center bg-black/50">
  <div class="bg-white rounded-xl shadow-lg max-w-lg w-full mx-4 p-4">
    <h3 class="text-sm font-semibold text-slate-900 mb-2">Select Allergens</h3>
    <p class="text-[11px] text-slate-500 mb-3">Check all allergens that apply to this item.</p>
    <div class="    <div class="max-h-64 overflow-y-auto space-y-1 text-xs text-slate-700" id="allergen-list">
      <label class="flex items-center gap-2">
        <input type="checkbox" data-allergen="Barley">
        <span>Barley</span>
      </label>
      <label class="flex items-center gap-2">
        <input type="checkbox" data-allergen="Crustacean shellfish">
        <span>Crustacean shellfish</span>
      </label>
      <label class="flex items-center gap-2">
        <input type="checkbox" data-allergen="Egg">
        <span>Egg</span>
      </label>
      <label class="flex items-center gap-2">
        <input type="checkbox" data-allergen="Fish">
        <span>Fish</span>
      </label>
      <label class="flex items-center gap-2">
        <input type="checkbox" data-allergen="Gluten">
        <span>Gluten</span>
      </label>
      <label class="flex items-center gap-2">
        <input type="checkbox" data-allergen="Milk">
        <span>Milk</span>
      </label>
      <label class="flex items-center gap-2">
        <input type="checkbox" data-allergen="Molluscs">
        <span>Molluscs</span>
      </label>
      <label class="flex items-center gap-2">
        <input type="checkbox" data-allergen="Mustard">
        <span>Mustard</span>
      </label>
      <label class="flex items-center gap-2">
        <input type="checkbox" data-allergen="Oats">
        <span>Oats</span>
      </label>
      <label class="flex items-center gap-2">
        <input type="checkbox" data-allergen="Peanuts">
        <span>Peanuts</span>
      </label>
      <label class="flex items-center gap-2">
        <input type="checkbox" data-allergen="Rye">
        <span>Rye</span>
      </label>
      <label class="flex items-center gap-2">
        <input type="checkbox" data-allergen="Sesame">
        <span>Sesame</span>
      </label>
      <label class="flex items-center gap-2">
        <input type="checkbox" data-allergen="Soy">
        <span>Soy</span>
      </label>
      <label class="flex items-center gap-2">
        <input type="checkbox" data-allergen="Sulphites">
        <span>Sulphites</span>
      </label>
      <label class="flex items-center gap-2">
        <input type="checkbox" data-allergen="Tree nuts">
        <span>Tree nuts</span>
      </label>
      <label class="flex items-center gap-2">
        <input type="checkbox" data-allergen="Triticale">
        <span>Triticale</span>
      </label>
      <label class="flex items-center gap-2">
        <input type="checkbox" data-allergen="Wheat">
        <span>Wheat</span>
      </label>
    </div>
    <div class="mt-4 flex justify-end gap-2">
      <button type="button" id="allergen-cancel" class="px-3 py-1.5 text-xs rounded border border-slate-300 text-slate-700">
        Cancel
      </button>
      <button type="button" id="allergen-apply" class="px-3 py-1.5 text-xs rounded bg-slate-800 text-white">
        Apply
      </button>
    </div>
  </div>
</div>

<script>
(function() {
  // Toggle left/right item fields based on supplier selection
  const supplierSelect = document.getElementById('supplier-select');
  const left  = document.getElementById('item-fields-left');
  const right = document.getElementById('item-fields-right');

  function toggleItemFields() {
    if (!supplierSelect) return;
    const hasVal = supplierSelect.value !== '';
    if (left)  left.classList.toggle('hidden', !hasVal);
    if (right) right.classList.toggle('hidden', !hasVal);
  }

  if (supplierSelect) {
    supplierSelect.addEventListener('change', toggleItemFields);
    toggleItemFields();
  }

  // Toggle food-related fields based on eatable checkbox
  const eatableCheckbox = document.getElementById('eatable-checkbox');
  const storageSection = document.getElementById('storage-condition-section');
  const ingredientsSection = document.getElementById('ingredients-qa-section');

  function toggleFoodFields() {
    if (!eatableCheckbox || !storageSection || !ingredientsSection) return;
    
    const isEatable = eatableCheckbox.checked;
    
    // Show/hide storage condition
    storageSection.style.display = isEatable ? 'block' : 'none';
    
    // Show/hide ingredients & QA section
    ingredientsSection.style.display = isEatable ? 'block' : 'none';
    
    // If not eatable, clear allergen values
    if (!isEatable) {
      const allergenFlag = document.getElementById('allergen-flag');
      const allergenHidden = document.getElementById('allergen-hidden');
      if (allergenFlag) allergenFlag.checked = false;
      if (allergenHidden) allergenHidden.value = '';
    }
  }

  if (eatableCheckbox && storageSection && ingredientsSection) {
    eatableCheckbox.addEventListener('change', toggleFoodFields);
    // Initialize on page load
    toggleFoodFields();
  }

  // --- Allergen popup logic ---
  const allergenFlag   = document.getElementById('allergen-flag');
  const allergenHidden = document.getElementById('allergen-hidden');
  const allergenModal  = document.getElementById('allergen-modal');
  const allergenApply  = document.getElementById('allergen-apply');
  const allergenCancel = document.getElementById('allergen-cancel');

  if (allergenFlag && allergenHidden && allergenModal && allergenApply && allergenCancel) {
    const checkboxSelector = '#allergen-modal input[type="checkbox"][data-allergen]';

    function openAllergenModal() {
      const current = (allergenHidden.value || '')
        .split(',')
        .map(function(s) { return s.trim(); })
        .filter(function(s) { return s.length > 0; });

      const boxes = allergenModal.querySelectorAll(checkboxSelector);
      boxes.forEach(function(box) {
        const val = box.getAttribute('data-allergen') || '';
        box.checked = current.indexOf(val) !== -1;
      });

      allergenModal.classList.remove('hidden');
      allergenModal.classList.add('flex');
    }

    function closeAllergenModal() {
      allergenModal.classList.add('hidden');
      allergenModal.classList.remove('flex');
    }

    allergenFlag.addEventListener('change', function() {
      if (this.checked) {
        openAllergenModal();
      } else {
        // If user unchecks main flag, clear allergens string
        allergenHidden.value = '';
      }
    });

    allergenApply.addEventListener('click', function() {
      const boxes = allergenModal.querySelectorAll(checkboxSelector);
      const selected = [];
      boxes.forEach(function(box) {
        if (box.checked) {
          const val = box.getAttribute('data-allergen') || '';
          if (val) selected.push(val);
        }
      });

      allergenHidden.value = selected.join(', ');

      if (selected.length > 0) {
        if (!allergenFlag.checked) allergenFlag.checked = true;
      } else {
        allergenFlag.checked = false;
      }

      closeAllergenModal();
    });

    function handleCancelOrBackdrop() {
      if (!allergenHidden.value.trim()) {
        allergenFlag.checked = false;
      }
      closeAllergenModal();
    }

    allergenCancel.addEventListener('click', function() {
      handleCancelOrBackdrop();
    });

    allergenModal.addEventListener('click', function(ev) {
      if (ev.target === allergenModal) {
        handleCancelOrBackdrop();
      }
    });

    // If there is already allergen string when loading, keep flag checked
    if (allergenHidden.value.trim()) {
      allergenFlag.checked = true;
    }
  }
})();
</script>

</section>