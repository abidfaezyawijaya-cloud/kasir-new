<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_login();

$pdo = get_db();
$me = current_user();
$myId = (int) $me['id'];

$st = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
$st->execute(['id' => $myId]);
$row = $st->fetch();
if (!$row) {
    header('Location: /logout/');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        set_flash('danger', 'Token keamanan tidak valid.');
        header('Location: /akun');
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_profile') {
        $nama = trim((string) ($_POST['nama_lengkap'] ?? ''));
        if ($nama === '' || mb_strlen($nama) > 100) {
            set_flash('danger', 'Nama lengkap wajib diisi (maksimal 100 karakter).');
            header('Location: /akun');
            exit;
        }
        $pdo->prepare('UPDATE users SET nama_lengkap = :n WHERE id = :id')
            ->execute(['n' => mb_substr($nama, 0, 100), 'id' => $myId]);
        audit_log('ubah_akun', 'users', $myId, ['nama_lengkap' => ['lama' => $row['nama_lengkap'], 'baru' => $nama]]);
        refresh_session_user();
        set_flash('success', 'Profil berhasil diperbarui.');
        header('Location: /akun');
        exit;
    }

    if ($action === 'change_password') {
        $current = (string) ($_POST['current_password'] ?? '');
        $new = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['confirm_password'] ?? '');
        $errors = [];
        if (!password_verify($current, (string) $row['password'])) {
            $errors[] = 'Password saat ini salah.';
        }
        if (strlen($new) < 6) {
            $errors[] = 'Password baru minimal 6 karakter.';
        }
        if ($new !== $confirm) {
            $errors[] = 'Konfirmasi password baru tidak cocok.';
        }
        if (!$errors && password_verify($new, (string) $row['password'])) {
            $errors[] = 'Password baru harus berbeda dari password saat ini.';
        }
        if ($errors) {
            set_flash('danger', implode(' ', $errors));
            header('Location: /akun');
            exit;
        }
        $pdo->prepare('UPDATE users SET password = :p WHERE id = :id')
            ->execute(['p' => password_hash($new, PASSWORD_DEFAULT), 'id' => $myId]);
        audit_log('ubah_password', 'users', $myId, ['username' => $row['username']]);
        set_flash('success', 'Password berhasil diubah.');
        header('Location: /akun');
        exit;
    }

    if ($action === 'change_pin') {
        $current = (string) ($_POST['current_password'] ?? '');
        $pin = preg_replace('/\D+/', '', (string) ($_POST['pin'] ?? '')) ?? '';
        $pinConfirm = preg_replace('/\D+/', '', (string) ($_POST['pin_confirm'] ?? '')) ?? '';
        $errors = [];
        if (!password_verify($current, (string) $row['password'])) {
            $errors[] = 'Password saat ini salah.';
        }
        if (!preg_match('/^\d{4,6}$/', $pin)) {
            $errors[] = 'PIN harus 4-6 digit angka.';
        }
        if ($pin !== $pinConfirm) {
            $errors[] = 'Konfirmasi PIN tidak cocok.';
        }
        if (!$errors) {
            $all = $pdo->query('SELECT id, pin_hash FROM users WHERE pin_hash IS NOT NULL');
            foreach ($all->fetchAll() as $other) {
                if ((int) $other['id'] !== $myId && password_verify($pin, (string) $other['pin_hash'])) {
                    $errors[] = 'PIN sudah digunakan pengguna lain. Gunakan PIN lain.';
                    break;
                }
            }
        }
        if ($errors) {
            set_flash('danger', implode(' ', $errors));
            header('Location: /akun');
            exit;
        }
        $pdo->prepare('UPDATE users SET pin_hash = :p WHERE id = :id')
            ->execute(['p' => password_hash($pin, PASSWORD_DEFAULT), 'id' => $myId]);
        audit_log('ubah_pin', 'users', $myId, ['username' => $row['username']]);
        set_flash('success', 'PIN berhasil ' . (!empty($row['pin_hash']) ? 'diubah' : 'dibuat') . '.');
        header('Location: /akun');
        exit;
    }
}

$hasPin = !empty($row['pin_hash']);

$pageTitle = 'Akun Saya';
$activePage = 'akun';
include __DIR__ . '/../includes/header.php';
?>

<div class="grid-2">
  <div class="box">
    <div class="box-header">
      <h2 class="box-title">Profil Akun</h2>
    </div>
    <div class="box-body">
      <div class="summary-grid" style="grid-template-columns:repeat(2,minmax(0,1fr)); margin-bottom:16px;">
        <div class="summary-card">
          <div class="summary-label">Username</div>
          <div class="summary-number" style="font-size:16px;">@<?= e($row['username']) ?></div>
        </div>
        <div class="summary-card">
          <div class="summary-label">Peran</div>
          <div class="summary-number" style="font-size:16px;"><?= e(role_label($row['role'])) ?></div>
        </div>
      </div>
      <form method="POST" action="/akun/">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save_profile">
        <div class="form-group">
          <label class="form-label" for="af_nama">Nama Lengkap <span class="text-danger">*</span></label>
          <input type="text" id="af_nama" name="nama_lengkap" class="form-control" maxlength="100" required value="<?= e($row['nama_lengkap']) ?>">
        </div>
        <div class="form-hint" style="margin-bottom:12px;">Cabang: <?= e($me['branch_nama'] ?? 'Semua Cabang') ?></div>
        <button type="submit" class="btn btn-primary">Simpan Profil</button>
      </form>
    </div>
  </div>

  <div class="box">
    <div class="box-header">
      <h2 class="box-title">Ubah Password</h2>
    </div>
    <div class="box-body">
      <form method="POST" action="/akun/">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="change_password">
        <div class="form-group">
          <label class="form-label" for="ap_current">Password Saat Ini <span class="text-danger">*</span></label>
          <input type="password" id="ap_current" name="current_password" class="form-control" required autocomplete="current-password">
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label" for="ap_new">Password Baru <span class="text-danger">*</span></label>
            <input type="password" id="ap_new" name="new_password" class="form-control" minlength="6" required autocomplete="new-password">
          </div>
          <div class="form-group">
            <label class="form-label" for="ap_confirm">Ulangi Password Baru <span class="text-danger">*</span></label>
            <input type="password" id="ap_confirm" name="confirm_password" class="form-control" minlength="6" required autocomplete="new-password">
          </div>
        </div>
        <div class="form-hint" style="margin-bottom:12px;">Minimal 6 karakter. Gunakan kombinasi yang sulit ditebak.</div>
        <button type="submit" class="btn btn-primary">Ubah Password</button>
      </form>
    </div>
  </div>
</div>

<div class="box">
  <div class="box-header">
    <div>
      <h2 class="box-title">PIN Login &amp; Persetujuan</h2>
      <div class="box-subtitle">
        <?= $hasPin ? 'PIN Anda sudah aktif. Anda dapat login cepat dengan PIN dan digunakan untuk persetujuan void/retur (Admin/Supervisor/Pemilik).' : 'Anda belum memiliki PIN. Buat PIN 4-6 digit untuk login cepat dan persetujuan void/retur.' ?>
      </div>
    </div>
  </div>
  <div class="box-body">
    <form method="POST" action="/akun/" style="max-width:720px;">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="change_pin">
      <div class="form-row-3">
        <div class="form-group">
          <label class="form-label" for="af_pin_current">Password Saat Ini <span class="text-danger">*</span></label>
          <input type="password" id="af_pin_current" name="current_password" class="form-control" required autocomplete="current-password">
          <div class="form-hint">Konfirmasi identitas sebelum mengubah PIN.</div>
        </div>
        <div class="form-group">
          <label class="form-label" for="af_pin">PIN Baru (4-6 digit) <span class="text-danger">*</span></label>
          <input type="text" id="af_pin" name="pin" class="form-control" inputmode="numeric" pattern="\d{4,6}" maxlength="6" required autocomplete="off" placeholder="••••">
        </div>
        <div class="form-group">
          <label class="form-label" for="af_pin_confirm">Ulangi PIN Baru <span class="text-danger">*</span></label>
          <input type="text" id="af_pin_confirm" name="pin_confirm" class="form-control" inputmode="numeric" pattern="\d{4,6}" maxlength="6" required autocomplete="off" placeholder="••••">
        </div>
      </div>
      <button type="submit" class="btn btn-primary"><?= $hasPin ? 'Ubah PIN' : 'Buat PIN' ?></button>
    </form>
  </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
