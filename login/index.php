<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

if (is_logged_in()) {
    header('Location: /dashboard');
    exit;
}

$error = '';
$username = '';
$mode = 'password';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $mode = ($_POST['mode'] ?? 'password') === 'pin' ? 'pin' : 'password';
    $token = $_POST['csrf_token'] ?? null;

    $lockedUntil = (int) ($_SESSION['login_locked_until'] ?? 0);
    if ($lockedUntil > time()) {
        $error = 'Terlalu banyak percobaan gagal. Coba lagi dalam ' . ($lockedUntil - time()) . ' detik.';
    } elseif (!verify_csrf(is_string($token) ? $token : null)) {
        $error = 'Sesi formulir tidak valid. Silakan muat ulang halaman dan coba lagi.';
    } else {
        $authenticated = null;
        if ($mode === 'pin') {
            $pin = preg_replace('/\D+/', '', (string) ($_POST['pin'] ?? '')) ?? '';
            if (strlen($pin) < 4) {
                $error = 'PIN minimal 4 digit.';
            } else {
                $authenticated = find_user_by_pin($pin);
                if (!$authenticated) {
                    $error = 'PIN tidak dikenali atau akun nonaktif.';
                }
            }
        } else {
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            if ($username === '' || $password === '') {
                $error = 'Username dan password wajib diisi.';
            } else {
                $stmt = get_db()->prepare(
                    'SELECT id, username, password, nama_lengkap, role, branch_id, aktif
                     FROM users WHERE username = :username LIMIT 1'
                );
                $stmt->execute(['username' => $username]);
                $row = $stmt->fetch();
                if ($row && (int) $row['aktif'] === 1 && password_verify($password, (string) $row['password'])) {
                    $authenticated = $row;
                } else {
                    $error = 'Username atau password salah, atau akun nonaktif.';
                }
            }
        }

        if ($authenticated) {
            unset($_SESSION['login_attempts'], $_SESSION['login_locked_until']);
            login_user($authenticated);
            header('Location: /dashboard');
            exit;
        }
        if ($error !== '' && !str_starts_with($error, 'Terlalu banyak')) {
            $_SESSION['login_attempts'] = (int) ($_SESSION['login_attempts'] ?? 0) + 1;
            if ($_SESSION['login_attempts'] >= 6) {
                $_SESSION['login_attempts'] = 0;
                $_SESSION['login_locked_until'] = time() + 30;
            }
        }
    }
}

$storeName = setting('store_name', 'Aplikasi Kasir');
$flash = get_flash();
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Login - <?= e($storeName) ?></title>
  <link rel="stylesheet" href="/assets/css/style.css?v=4">
</head>
<body>
  <div class="login-page">
    <div class="login-card">
      <div class="login-brand">
        <div class="brand-mark"><?= e(strtoupper(substr($storeName, 0, 1))) ?></div>
        <div>
          <h1 class="login-title"><?= e($storeName) ?></h1>
          <div class="login-subtitle">Masuk dengan akun atau PIN kasir</div>
        </div>
      </div>

      <?php if ($error !== ''): ?>
        <div class="login-alert"><?= e($error) ?></div>
      <?php elseif ($flash): ?>
        <div class="login-alert"><?= e($flash['message'] ?? '') ?></div>
      <?php endif; ?>

      <div class="login-tabs">
        <button type="button" class="login-tab <?= $mode === 'password' ? 'active' : '' ?>" onclick="switchLoginTab('password')">Akun</button>
        <button type="button" class="login-tab <?= $mode === 'pin' ? 'active' : '' ?>" onclick="switchLoginTab('pin')">PIN Kasir</button>
      </div>

      <div id="pane-password" class="login-pane <?= $mode === 'password' ? 'active' : '' ?>">
        <form method="POST" autocomplete="off">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="mode" value="password">
          <div class="form-group">
            <label class="form-label" for="username">Username</label>
            <input type="text" id="username" name="username" class="form-control" value="<?= e($username) ?>" required autofocus>
          </div>
          <div class="form-group">
            <label class="form-label" for="password">Password</label>
            <input type="password" id="password" name="password" class="form-control" required>
          </div>
          <button type="submit" class="btn btn-primary btn-lg btn-block">Masuk</button>
        </form>
      </div>

      <div id="pane-pin" class="login-pane <?= $mode === 'pin' ? 'active' : '' ?>">
        <form method="POST" id="pinForm" autocomplete="off">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="mode" value="pin">
          <div class="form-group">
            <label class="form-label" for="pinInput">PIN (4&ndash;6 digit)</label>
            <input
              type="password"
              id="pinInput"
              name="pin"
              class="pin-display"
              inputmode="numeric"
              pattern="[0-9]*"
              maxlength="6"
              placeholder="••••"
              autocomplete="off"
              <?= $mode === 'pin' ? 'autofocus' : '' ?>
            >
          </div>
          <div class="keypad" id="keypad">
            <?php foreach (['1', '2', '3', '4', '5', '6', '7', '8', '9'] as $digit): ?>
              <button type="button" class="key-btn" data-key="<?= $digit ?>"><?= $digit ?></button>
            <?php endforeach; ?>
            <button type="button" class="key-btn key-clear" data-key="clear">Hapus</button>
            <button type="button" class="key-btn" data-key="0">0</button>
            <button type="submit" class="key-btn key-enter">Masuk</button>
          </div>
        </form>
      </div>

      <div class="login-footer">
        Dilengkapi login akun &amp; PIN, pembagian peran, dan mode offline kasir.
      </div>
    </div>
  </div>

  <script>
  function switchLoginTab(tab) {
    document.querySelectorAll('.login-tab').forEach((el) => el.classList.remove('active'));
    document.querySelectorAll('.login-pane').forEach((el) => el.classList.remove('active'));
    document.getElementById('pane-' + tab).classList.add('active');
    const tabs = document.querySelectorAll('.login-tab');
    if (tab === 'password') {
      tabs[0].classList.add('active');
      document.getElementById('username').focus();
    } else {
      tabs[1].classList.add('active');
      document.getElementById('pinInput').focus();
    }
  }

  (function () {
    const pinInput = document.getElementById('pinInput');
    const keypad = document.getElementById('keypad');
    if (!pinInput || !keypad) return;
    pinInput.addEventListener('input', () => {
      pinInput.value = pinInput.value.replace(/\D+/g, '').slice(0, 6);
    });
    keypad.addEventListener('click', (e) => {
      const btn = e.target.closest('[data-key]');
      if (!btn) return;
      const key = btn.dataset.key;
      if (key === 'clear') {
        pinInput.value = '';
      } else {
        if (pinInput.value.length < 6) {
          pinInput.value += key;
        }
      }
      pinInput.focus();
    });
  })();
  </script>
</body>
</html>
