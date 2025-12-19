<?php
// modules/auth/login.php
// Very simple login form + processing.

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    global $pdo;

    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    $st = $pdo->prepare("SELECT * FROM users WHERE username = :u AND is_active = 1");
    $st->execute([':u' => $username]);
    $user = $st->fetch(PDO::FETCH_ASSOC);

    if ($user && password_verify($password, $user['password_hash'])) {
        // Login success
        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['user'] = [
            'id'              => (int)$user['id'],
            'username'        => $user['username'],
            'full_name'       => $user['full_name'],
            'email'           => $user['email'],
            'allowed_sections'=> $user['allowed_sections'],
        ];

        // Optional flash
        $_SESSION['flash'] = ['type' => 'ok', 'msg' => 'Welcome, ' . $user['full_name'] . '!'];

        redirect('index.php?section=dashboard');
        exit;
    } else {
        $error = 'Invalid username or password.';
    }
}
?>
<div class="max-w-md mx-auto mt-10 p-6 bg-white shadow rounded-xl">
  <h1 class="text-xl font-semibold mb-4">Login</h1>
  <?php if (!empty($error)): ?>
    <div class="mb-3 text-sm text-red-600"><?= htmlspecialchars($error) ?></div>
  <?php endif; ?>
  <form method="post" class="space-y-4">
    <div>
      <label class="block text-sm font-medium mb-1">Username</label>
      <input type="text" name="username" class="w-full border rounded px-3 py-2" required>
    </div>
    <div>
      <label class="block text-sm font-medium mb-1">Password</label>
      <input type="password" name="password" class="w-full border rounded px-3 py-2" required>
    </div>
    <div class="flex justify-end">
      <button type="submit" class="px-4 py-2 rounded bg-slate-900 text-white hover:bg-slate-700">
        Login
      </button>
    </div>
  </form>
</div>
