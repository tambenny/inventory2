<?php
// modules/admin/users.php
// Simple user management: list, create, edit, activate/deactivate.

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// Ensure helpers exist (index.php includes config/config.php before routing).
if (!function_exists('g')) {
    function g(string $key, $default = null) { return $_GET[$key] ?? $default; }
}
if (!function_exists('p')) {
    function p(string $key, $default = null) { return $_POST[$key] ?? $default; }
}
if (!function_exists('bool01')) {
    function bool01($value): int
    {
        if (is_bool($value)) return $value ? 1 : 0;
        if (is_numeric($value)) return ((int)$value) ? 1 : 0;
        if (is_string($value)) {
            $v = strtolower(trim($value));
            return in_array($v, ['1', 'true', 'on', 'yes', 'y'], true) ? 1 : 0;
        }
        return 0;
    }
}
if (!function_exists('check_csrf')) {
    function check_csrf(): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
        $token = $_POST['csrf'] ?? ($_POST['csrf_token'] ?? '');
        $sessionToken = $_SESSION['csrf'] ?? ($_SESSION['csrf_token'] ?? '');
        if (empty($token) || empty($sessionToken) || !hash_equals($sessionToken, $token)) {
            http_response_code(400);
            die('Invalid CSRF token');
        }
    }
}
if (!function_exists('redirect')) {
    function redirect(string $url): void {
        if (!headers_sent()) {
            header("Location: " . $url);
            exit;
        }
        $escaped = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        echo '<script>window.location.href = ' . json_encode($url) . ';</script>';
        echo '<noscript><meta http-equiv="refresh" content="0;url=' . $escaped . '"></noscript>';
        exit;
    }
}

$CSRF = $_SESSION['csrf'] ?? ($_SESSION['csrf_token'] ?? bin2hex(random_bytes(16)));
$_SESSION['csrf'] = $_SESSION['csrf_token'] = $CSRF;

$ADM_BASE = ($SELF ?? 'index.php') . '?section=admin&sub=users';
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$sectionOptions = [
    'dashboard' => [
        'label' => 'Dashboard',
        'subs'  => [],
    ],
    'inventory' => [
        'label' => 'Inventory',
        'subs'  => [
            ['key' => 'movements', 'label' => 'Movements'],
            ['key' => 'relocations', 'label' => 'Relocations'],
            ['key' => 'pending_storage', 'label' => 'Pending Storage'],
            ['key' => 'reports', 'label' => 'Reports'],
        ],
    ],
    'procurement' => [
        'label' => 'Procurement',
        'subs'  => [
            ['key' => 'suppliers', 'label' => 'Suppliers'],
            ['key' => 'items', 'label' => 'Items'],
            ['key' => 'purchase_orders', 'label' => 'Purchase Orders'],
            ['key' => 'receiving', 'label' => 'Receiving'],
            ['key' => 'reports', 'label' => 'Reports'],
        ],
    ],
    'production' => [
        'label' => 'Production',
        'subs'  => [],
    ],
    'sales' => [
        'label' => 'Sales',
        'subs'  => [
            ['key' => 'handling', 'label' => 'Handling'],
        ],
    ],
    'logistics' => [
        'label' => 'Logistics',
        'subs'  => [],
    ],
    'accounting' => [
        'label' => 'Accounting',
        'subs'  => [],
    ],
    'admin' => [
        'label' => 'Admin',
        'subs'  => [
            ['key' => 'users', 'label' => 'Users'],
        ],
    ],
];

$mode = 'create';
$editId = 0;
$formState = [
    'username'         => '',
    'full_name'        => '',
    'email'            => '',
    'selected_sections'=> ['dashboard'],
    'selected_subs'    => [],
    'all_access'       => false,
    'is_active'        => 1,
];

// Handle GET edit mode
if (g('action') === 'edit') {
    $editId = (int) g('id', 0);
    if ($editId > 0) {
        $st = $pdo->prepare("SELECT * FROM users WHERE id = :id");
        $st->execute([':id' => $editId]);
        $rowEdit = $st->fetch(PDO::FETCH_ASSOC);
        if ($rowEdit) {
            $mode = 'edit';
            $rawAllowed = (string)($rowEdit['allowed_sections'] ?? 'dashboard');
            $tokens = array_filter(array_map('trim', explode(',', $rawAllowed)));
            $selectedSections = [];
            $selectedSubs = [];
            $allAccess = false;
            foreach ($tokens as $tok) {
                $t = strtolower($tok);
                if ($t === '*') {
                    $allAccess = true;
                    break;
                }
                if (strpos($t, ':') !== false) {
                    [$secTok, $subTok] = explode(':', $t, 2);
                    $secTok = trim($secTok);
                    $subTok = trim($subTok);
                    if ($secTok !== '' && $subTok !== '') {
                        $selectedSubs[$secTok] = $selectedSubs[$secTok] ?? [];
                        if (!in_array($subTok, $selectedSubs[$secTok], true)) {
                            $selectedSubs[$secTok][] = $subTok;
                        }
                    }
                } elseif ($t !== '') {
                    if (!in_array($t, $selectedSections, true)) {
                        $selectedSections[] = $t;
                    }
                }
            }
            if ($allAccess) {
                $selectedSections = array_keys($sectionOptions);
                $selectedSubs = [];
                foreach ($sectionOptions as $secKey => $def) {
                    foreach ($def['subs'] as $subDef) {
                        $selectedSubs[$secKey] = $selectedSubs[$secKey] ?? [];
                        $selectedSubs[$secKey][] = $subDef['key'];
                    }
                }
            }
            $formState = [
                'username'         => $rowEdit['username'] ?? '',
                'full_name'        => $rowEdit['full_name'] ?? '',
                'email'            => $rowEdit['email'] ?? '',
                'selected_sections'=> $selectedSections ?: ['dashboard'],
                'selected_subs'    => $selectedSubs,
                'all_access'       => $allAccess,
                'is_active'        => (int)($rowEdit['is_active'] ?? 1),
            ];
        } else {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'User not found.'];
            redirect($ADM_BASE);
            exit;
        }
    }
}

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $postAction = p('post_action', 'save');

    // Toggle active state
    if ($postAction === 'toggle_active') {
        $uid = (int) p('user_id', 0);
        $active = bool01(p('is_active', 0));
        if ($uid > 0) {
            $st = $pdo->prepare("UPDATE users SET is_active = :active WHERE id = :id");
            $st->execute([':active' => $active, ':id' => $uid]);
            $_SESSION['flash'] = ['type' => 'success', 'msg' => 'User status updated.'];
        }
        redirect($ADM_BASE);
        exit;
    }

    // Create or update
    $editId = (int) p('user_id', 0);
    $mode = $editId > 0 ? 'edit' : 'create';
    $username  = trim((string)p('username', ''));
    $fullName  = trim((string)p('full_name', ''));
    $email     = trim((string)p('email', ''));
    $isActive  = bool01(p('is_active', 0));
    $password  = (string)p('password', '');
    $allAccess = bool01(p('all_access', 0));

    $selectedSections = array_map(
        'strtolower',
        array_filter(array_map('trim', (array) p('sections', [])))
    );
    $selectedSubs = [];
    $subsRaw = p('subs', []);
    if (is_array($subsRaw)) {
        foreach ($subsRaw as $secKey => $subs) {
            $sec = strtolower(trim((string)$secKey));
            foreach ((array)$subs as $subVal) {
                $sub = strtolower(trim((string)$subVal));
                if ($sec !== '' && $sub !== '') {
                    $selectedSubs[$sec] = $selectedSubs[$sec] ?? [];
                    if (!in_array($sub, $selectedSubs[$sec], true)) {
                        $selectedSubs[$sec][] = $sub;
                    }
                }
            }
        }
    }

    if (!$allAccess && empty($selectedSections) && empty($selectedSubs)) {
        $selectedSections = ['dashboard'];
    }

    if ($allAccess) {
        $allowedSectionsStr = '*';
    } else {
        $tokens = [];
        foreach ($selectedSections as $sec) {
            $tokens[] = $sec;
        }
        foreach ($selectedSubs as $sec => $subs) {
            foreach ($subs as $sub) {
                $tokens[] = $sec . ':' . $sub;
            }
        }
        $tokens = array_values(array_unique(array_filter($tokens)));
        $allowedSectionsStr = $tokens ? implode(',', $tokens) : 'dashboard';
    }

    $formState = [
        'username'         => $username,
        'full_name'        => $fullName,
        'email'            => $email,
        'selected_sections'=> $selectedSections,
        'selected_subs'    => $selectedSubs,
        'all_access'       => $allAccess,
        'is_active'        => $isActive,
    ];

    $errors = [];
    if ($username === '') $errors[] = 'Username is required.';
    if ($fullName === '') $errors[] = 'Full name is required.';
    if ($mode === 'create' && $password === '') $errors[] = 'Password is required for new users.';

    // Unique username check
    if (!$errors) {
        $st = $pdo->prepare("SELECT id FROM users WHERE username = :u AND id <> :id");
        $st->execute([':u' => $username, ':id' => $editId]);
        if ($st->fetch(PDO::FETCH_ASSOC)) {
            $errors[] = 'Username already exists.';
        }
    }

    if ($errors) {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => implode(' ', $errors)];
        redirect($mode === 'edit' ? $ADM_BASE . '&action=edit&id=' . $editId : $ADM_BASE);
        exit;
    }

    if ($mode === 'edit') {
        $params = [
            ':username' => $username,
            ':full'     => $fullName,
            ':email'    => $email !== '' ? $email : null,
            ':sections' => $allowedSectionsStr,
            ':active'   => $isActive,
            ':id'       => $editId,
        ];
        if ($password !== '') {
            $sql = "UPDATE users
                    SET username = :username,
                        full_name = :full,
                        email = :email,
                        allowed_sections = :sections,
                        is_active = :active,
                        password_hash = :ph
                    WHERE id = :id";
            $params[':ph'] = password_hash($password, PASSWORD_DEFAULT);
        } else {
            $sql = "UPDATE users
                    SET username = :username,
                        full_name = :full,
                        email = :email,
                        allowed_sections = :sections,
                        is_active = :active
                    WHERE id = :id";
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'User updated.'];
        redirect($ADM_BASE);
        exit;
    } else {
        $st = $pdo->prepare(
            "INSERT INTO users (username, password_hash, full_name, email, allowed_sections, is_active, created_at)
             VALUES (:u, :ph, :full, :email, :sections, :active, NOW())"
        );
        $st->execute([
            ':u'        => $username,
            ':ph'       => password_hash($password, PASSWORD_DEFAULT),
            ':full'     => $fullName,
            ':email'    => $email !== '' ? $email : null,
            ':sections' => $allowedSectionsStr,
            ':active'   => $isActive,
        ]);
        $_SESSION['flash'] = ['type' => 'success', 'msg' => 'User created.'];
        redirect($ADM_BASE);
        exit;
    }
}

// Fetch all users
$stUsers = $pdo->query("SELECT * FROM users ORDER BY id DESC");
$users = $stUsers->fetchAll(PDO::FETCH_ASSOC);
?>

<style>
  /* Scoped borders for inputs on the admin users page */
  .admin-users-page input,
  .admin-users-page select,
  .admin-users-page textarea {
    border: 1px solid #cbd5e1;
  }
  .admin-users-page input:focus,
  .admin-users-page select:focus,
  .admin-users-page textarea:focus {
    outline: none;
    border-color: #94a3b8;
    box-shadow: 0 0 0 1px #e2e8f0;
  }
</style>

<div class="admin-users-page max-w-6xl mx-auto p-4 space-y-4">
  <div class="flex items-start justify-between gap-3">
    <div>
      <h1 class="text-2xl font-semibold text-slate-900">Admin · Users</h1>
      <p class="text-sm text-slate-500">Manage application users and their allowed sections.</p>
    </div>
  </div>

  <?php if (!empty($flash)): ?>
    <div class="rounded-lg border <?= ($flash['type'] ?? '') === 'success' ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-amber-200 bg-amber-50 text-amber-800' ?> px-4 py-3 text-sm">
      <?= htmlspecialchars($flash['msg'] ?? '', ENT_QUOTES, 'UTF-8') ?>
    </div>
  <?php endif; ?>

  <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
    <div class="bg-white border border-slate-200 rounded-xl shadow-sm p-4 space-y-4">
      <h2 class="text-lg font-semibold text-slate-900"><?= $mode === 'edit' ? 'Edit User' : 'Create User' ?></h2>
      <form method="post" action="<?= htmlspecialchars($ADM_BASE, ENT_QUOTES, 'UTF-8') ?>" class="space-y-4">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="post_action" value="save">
        <?php if ($mode === 'edit'): ?>
          <input type="hidden" name="user_id" value="<?= (int)$editId ?>">
        <?php endif; ?>

        <div class="space-y-2">
          <label class="text-sm font-semibold text-slate-700">Username</label>
          <input type="text" name="username" class="input input-sm w-full" required value="<?= htmlspecialchars($formState['username'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="space-y-2">
          <label class="text-sm font-semibold text-slate-700">Full Name</label>
          <input type="text" name="full_name" class="input input-sm w-full" required value="<?= htmlspecialchars($formState['full_name'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="space-y-2">
          <label class="text-sm font-semibold text-slate-700">Email</label>
          <input type="email" name="email" class="input input-sm w-full" value="<?= htmlspecialchars($formState['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="space-y-3">
          <div class="flex items-center gap-2">
            <input type="checkbox" name="all_access" id="all_access" class="h-4 w-4" value="1" <?= !empty($formState['all_access']) ? 'checked' : '' ?>>
            <label for="all_access" class="text-sm font-semibold text-slate-700">Full access to all departments and modules</label>
          </div>
          <div class="text-xs text-slate-500">Uncheck to pick departments/modules below. Dashboard is included by default if nothing is chosen.</div>
          <div class="space-y-3">
            <?php foreach ($sectionOptions as $secKey => $def): ?>
              <?php
                $secChecked = in_array($secKey, $formState['selected_sections'] ?? [], true);
                $subsChecked = $formState['selected_subs'][$secKey] ?? [];
                $isDisabled = !empty($formState['all_access']);
              ?>
              <div class="border border-slate-200 rounded-lg p-3 space-y-2">
                <label class="inline-flex items-center gap-2 text-slate-900">
                  <input type="checkbox" class="perm-checkbox h-4 w-4" name="sections[]" value="<?= htmlspecialchars($secKey, ENT_QUOTES, 'UTF-8') ?>" <?= $secChecked ? 'checked' : '' ?> <?= $isDisabled ? 'disabled' : '' ?>>
                  <span class="font-semibold"><?= htmlspecialchars($def['label'], ENT_QUOTES, 'UTF-8') ?></span>
                </label>
                <?php if (!empty($def['subs'])): ?>
                  <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 pl-6">
                    <?php foreach ($def['subs'] as $subDef): ?>
                      <?php
                        $subKey = $subDef['key'];
                        $subChecked = in_array($subKey, $subsChecked, true);
                      ?>
                      <label class="inline-flex items-center gap-2 text-slate-700">
                        <input type="checkbox" class="perm-checkbox h-4 w-4" name="subs[<?= htmlspecialchars($secKey, ENT_QUOTES, 'UTF-8') ?>][]" value="<?= htmlspecialchars($subKey, ENT_QUOTES, 'UTF-8') ?>" <?= $subChecked ? 'checked' : '' ?> <?= $isDisabled ? 'disabled' : '' ?>>
                        <span><?= htmlspecialchars($subDef['label'], ENT_QUOTES, 'UTF-8') ?></span>
                      </label>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="flex items-center gap-2">
          <input type="checkbox" name="is_active" id="is_active" class="h-4 w-4" <?= !empty($formState['is_active']) ? 'checked' : '' ?> value="1">
          <label for="is_active" class="text-sm text-slate-700">Active</label>
        </div>

        <div class="space-y-2">
          <label class="text-sm font-semibold text-slate-700"><?= $mode === 'edit' ? 'New Password (leave blank to keep)' : 'Password' ?></label>
          <input type="password" name="password" class="input input-sm w-full" <?= $mode === 'create' ? 'required' : '' ?>>
        </div>

        <div class="flex justify-end">
          <button type="submit" class="btn btn-primary btn-sm">
            <i data-lucide="save"></i>
            <span><?= $mode === 'edit' ? 'Update User' : 'Create User' ?></span>
          </button>
        </div>
      </form>
    </div>

    <div class="bg-white border border-slate-200 rounded-xl shadow-sm p-4 space-y-3">
      <div class="flex items-center justify-between">
        <h2 class="text-lg font-semibold text-slate-900">Users</h2>
      </div>
      <div class="overflow-x-auto">
        <table class="min-w-full text-sm">
          <thead class="text-xs uppercase text-slate-500 border-b">
            <tr>
              <th class="py-2 px-3 text-left">User</th>
              <th class="py-2 px-3 text-left">Email</th>
              <th class="py-2 px-3 text-left">Allowed Sections</th>
              <th class="py-2 px-3 text-left">Status</th>
              <th class="py-2 px-3 text-right">Actions</th>
            </tr>
          </thead>
          <tbody class="divide-y">
            <?php if (empty($users)): ?>
              <tr><td colspan="5" class="py-3 text-center text-slate-500">No users found.</td></tr>
            <?php else: ?>
              <?php foreach ($users as $u): ?>
                <tr>
                  <td class="py-2 px-3">
                    <div class="font-semibold text-slate-900"><?= htmlspecialchars($u['full_name'] ?? '', ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="text-xs text-slate-500">@<?= htmlspecialchars($u['username'] ?? '', ENT_QUOTES, 'UTF-8') ?></div>
                  </td>
                  <td class="py-2 px-3 text-slate-700"><?= htmlspecialchars($u['email'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
                  <td class="py-2 px-3 text-slate-700 text-xs whitespace-pre-wrap"><?= htmlspecialchars($u['allowed_sections'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
                  <td class="py-2 px-3">
                    <?php $active = (int)($u['is_active'] ?? 0) === 1; ?>
                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs <?= $active ? 'bg-emerald-50 text-emerald-700 border border-emerald-200' : 'bg-slate-100 text-slate-600 border border-slate-200' ?>">
                      <?= $active ? 'Active' : 'Inactive' ?>
                    </span>
                  </td>
                  <td class="py-2 px-3 text-right">
                    <div class="inline-flex items-center gap-2">
                      <a class="text-xs text-blue-600 hover:underline" href="<?= htmlspecialchars($ADM_BASE . '&action=edit&id=' . (int)($u['id'] ?? 0), ENT_QUOTES, 'UTF-8') ?>">Edit</a>
                      <form method="post" action="<?= htmlspecialchars($ADM_BASE, ENT_QUOTES, 'UTF-8') ?>" onsubmit="return confirm('Change status for this user?');" class="inline">
                        <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF, ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="post_action" value="toggle_active">
                        <input type="hidden" name="user_id" value="<?= (int)($u['id'] ?? 0) ?>">
                        <input type="hidden" name="is_active" value="<?= $active ? '0' : '1' ?>">
                        <button type="submit" class="text-xs <?= $active ? 'text-rose-600' : 'text-emerald-700' ?> hover:underline">
                          <?= $active ? 'Deactivate' : 'Activate' ?>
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
  </div>
</div>

<script>
(() => {
  const fullAccess = document.getElementById('all_access');
  if (!fullAccess) return;
  const permBoxes = Array.from(document.querySelectorAll('.admin-users-page .perm-checkbox'));

  function syncPerms() {
    const disabled = fullAccess.checked;
    permBoxes.forEach(box => {
      box.disabled = disabled;
      const label = box.parentElement;
      if (label) {
        label.classList.toggle('opacity-60', disabled);
      }
    });
  }

  fullAccess.addEventListener('change', syncPerms);
  syncPerms();
})();
</script>
