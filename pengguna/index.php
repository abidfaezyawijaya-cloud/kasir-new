<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_can('users');

$pdo = get_db();
$me = current_user();
$myId = (int) $me['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        set_flash('danger', 'Token keamanan tidak valid.');
        header('Location: /pengguna');
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save') {
        $id = (int) ($_POST['id'] ?? 0);
        $username = strtolower(trim((string) ($_POST['username'] ?? '')));
        $nama = trim((string) ($_POST['nama_lengkap'] ?? ''));
        $role = (string) ($_POST['role'] ?? 'kasir');
        $branchId = (int) ($_POST['branch_id'] ?? 0);
        $password = (string) ($_POST['password'] ?? '');
        $pin = preg_replace('/\D+/', '', (string) ($_POST['pin'] ?? '')) ?? '';
        $aktif = !empty($_POST['aktif']) ? 1 : 0;

        $errors = [];
        if (!preg_match('/^[a-z0-9._-]{3,50}$/', $username)) {
            $errors[] = 'Username wajib 3-50 karakter (huruf kecil, angka, titik, garis bawah, atau tanda hubung).';
        }
        if ($nama === '' || mb_strlen($nama) > 100) {
            $errors[] = 'Nama lengkap wajib diisi (maksimal 100 karakter).';
        }
        if (!array_key_exists($role, role_list())) {
            $errors[] = 'Peran tidak valid.';
        }
        $branchIdFinal = null;
        if ($branchId > 0) {
            $st = $pdo->prepare('SELECT id FROM branches WHERE id = :id LIMIT 1');
            $st->execute(['id' => $branchId]);
            if (!$st->fetch()) {
                $errors[] = 'Cabang tidak ditemukan.';
            } else {
                $branchIdFinal = $branchId;
            }
        }

        $existing = null;
        if ($id > 0) {
            $st = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
            $st->execute(['id' => $id]);
            $existing = $st->fetch();
            if (!$existing) {
                set_flash('danger', 'Pengguna tidak ditemukan.');
                header('Location: /pengguna');
                exit;
            }
            if ($id === $myId) {
                if ($aktif !== 1) {
                    $errors[] = 'Anda tidak dapat menonaktifkan akun sendiri.';
                }
                $role = (string) $existing['role'];
            }
            if ($aktif !== 1 || $role !== 'pemilik') {
                $isLastOwner = false;
                if ((string) $existing['role'] === 'pemilik' && (int) $existing['aktif'] === 1) {
                    $st = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'pemilik' AND aktif = 1 AND id <> :id");
                    $st->execute(['id' => $id]);
                    $isLastOwner = (int) $st->fetchColumn() === 0;
                }
                if ($isLastOwner) {
                    $errors[] = 'Harus ada minimal satu akun Pemilik yang aktif.';
                }
            }
        } else {
            if (strlen($password) < 6) {
                $errors[] = 'Password wajib diisi minimal 6 karakter untuk pengguna baru.';
            }
        }
        if ($password !== '' && strlen($password) < 6) {
            $errors[] = 'Password minimal 6 karakter.';
        }
        if ($pin !== '' && !preg_match('/^\d{4,6}$/', $pin)) {
            $errors[] = 'PIN harus 4-6 digit angka.';
        }

        $dup = $pdo->prepare('SELECT id FROM users WHERE username = :u AND id <> :id LIMIT 1');
        $dup->execute(['u' => $username, 'id' => $id]);
        if ($dup->fetch()) {
            $errors[] = 'Username sudah digunakan.';
        }

        if ($pin !== '') {
            $st = $pdo->query('SELECT id, pin_hash FROM users WHERE pin_hash IS NOT NULL');
            foreach ($st->fetchAll() as $row) {
                if ((int) $row['id'] !== $id && password_verify($pin, (string) $row['pin_hash'])) {
                    $errors[] = 'PIN sudah digunakan oleh pengguna lain. Gunakan PIN lain.';
                    break;
                }
            }
        }

        if ($errors) {
            set_flash('danger', implode(' ', $errors));
            header('Location: /pengguna');
            exit;
        }

        $data = [
            'username' => $username,
            'nama_lengkap' => mb_substr($nama, 0, 100),
            'role' => $role,
            'branch_id' => $branchIdFinal,
            'aktif' => $aktif,
        ];
        $detail = $data;
        $detail['password_diubah'] = false;
        $detail['pin_diubah'] = false;

        if ($id > 0) {
            $sql = 'UPDATE users SET username = :username, nama_lengkap = :nama_lengkap, role = :role,
                    branch_id = :branch_id, aktif = :aktif';
            if ($password !== '') {
                $data['password'] = password_hash($password, PASSWORD_DEFAULT);
                $sql .= ', password = :password';
                $detail['password_diubah'] = true;
            }
            if ($pin !== '') {
                $data['pin_hash'] = password_hash($pin, PASSWORD_DEFAULT);
                $sql .= ', pin_hash = :pin_hash';
                $detail['pin_diubah'] = true;
            }
            $data['id'] = $id;
            $sql .= ' WHERE id = :id';
            $pdo->prepare($sql)->execute($data);
            audit_log('ubah_pengguna', 'users', $id, $detail);
            set_flash('success', 'Data pengguna ' . $username . ' diperbarui.');
        } else {
            $data['password'] = password_hash($password, PASSWORD_DEFAULT);
            $data['pin_hash'] = $pin !== '' ? password_hash($pin, PASSWORD_DEFAULT) : null;
            $detail['pin_diubah'] = $pin !== '';
            $pdo->prepare(
                'INSERT INTO users (username, nama_lengkap, role, branch_id, aktif, password, pin_hash)
                 VALUES (:username, :nama_lengkap, :role, :branch_id, :aktif, :password, :pin_hash)'
            )->execute($data);
            $newId = (int) $pdo->lastInsertId();
            audit_log('tambah_pengguna', 'users', $newId, $detail);
            set_flash('success', 'Pengguna ' . $username . ' berhasil ditambahkan.');
        }
        header('Location: /pengguna');
        exit;
    }

    if ($action === 'toggle') {
        $id = (int) ($_POST['id'] ?? 0);
        $st = $pdo->prepare('SELECT id, username, role, aktif FROM users WHERE id = :id LIMIT 1');
        $st->execute(['id' => $id]);
        $row = $st->fetch();
        if (!$row) {
            set_flash('danger', 'Pengguna tidak ditemukan.');
            header('Location: /pengguna');
            exit;
        }
        if ($id === $myId) {
            set_flash('danger', 'Anda tidak dapat menonaktifkan akun sendiri.');
            header('Location: /pengguna');
            exit;
        }
        $newAktif = (int) $row['aktif'] === 1 ? 0 : 1;
        if ($newAktif === 0 && (string) $row['role'] === 'pemilik') {
            $st = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'pemilik' AND aktif = 1 AND id <> :id");
            $st->execute(['id' => $id]);
            if ((int) $st->fetchColumn() === 0) {
                set_flash('danger', 'Harus ada minimal satu akun Pemilik yang aktif.');
                header('Location: /pengguna');
                exit;
            }
        }
        $pdo->prepare('UPDATE users SET aktif = :a WHERE id = :id')->execute(['a' => $newAktif, 'id' => $id]);
        audit_log('ubah_status_pengguna', 'users', $id, ['username' => $row['username'], 'aktif' => $newAktif]);
        set_flash('success', 'Pengguna ' . $row['username'] . ($newAktif ? ' diaktifkan.' : ' dinonaktifkan.'));
        header('Location: /pengguna');
        exit;
    }
}

$branches = $pdo->query('SELECT id, nama, aktif FROM branches ORDER BY id ASC')->fetchAll();
$users = $pdo->query(
    'SELECT u.*, b.nama AS branch_nama,
            (SELECT COUNT(*) FROM transactions t WHERE t.user_id = u.id) AS jumlah_trx
     FROM users u LEFT JOIN branches b ON b.id = u.branch_id
     ORDER BY u.aktif DESC, FIELD(u.role, \'pemilik\', \'admin\', \'kasir\'), u.nama_lengkap ASC'
)->fetchAll();

$roleBadgeMap = ['pemilik' => 'badge-purple', 'admin' => 'badge-blue', 'kasir' => 'badge-green'];

$pageTitle = 'Pengguna';
$activePage = 'pengguna';
include __DIR__ . '/../includes/header.php';
?>

<div class="box">
  <div class="box-header">
    <div>
      <h2 class="box-title">Manajemen Pengguna</h2>
      <div class="box-subtitle">Kelola akun, peran, cabang, password, dan PIN login pengguna</div>
    </div>
    <button type="button" class="btn btn-primary" onclick="openUserModal()">+ Tambah Pengguna</button>
  </div>
  <div class="box-body flush">
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Nama &amp; Username</th>
            <th>Peran</th>
            <th>Cabang</th>
            <th>PIN</th>
            <th class="text-right">Transaksi</th>
            <th>Status</th>
            <th class="text-right">Aksi</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$users): ?>
            <tr><td colspan="7"><div class="empty-state"><strong>Belum ada pengguna</strong></div></td></tr>
          <?php endif; ?>
          <?php foreach ($users as $u): ?>
            <?php $isSelf = (int) $u['id'] === $myId; ?>
            <tr>
              <td>
                <strong><?= e($u['nama_lengkap']) ?></strong><?php if ($isSelf): ?> <span class="badge badge-gray">Anda</span><?php endif; ?>
                <div class="text-muted" style="font-size:12px;">@<?= e($u['username']) ?></div>
              </td>
              <td><span class="badge <?= e($roleBadgeMap[$u['role']] ?? 'badge-gray') ?>"><?= e(role_label($u['role'])) ?></span></td>
              <td><?= e($u['branch_nama'] ?? 'Semua Cabang') ?></td>
              <td>
                <?php if (!empty($u['pin_hash'])): ?>
                  <span class="badge badge-green">PIN aktif</span>
                <?php else: ?>
                  <span class="badge badge-gray">Belum ada PIN</span>
                <?php endif; ?>
              </td>
              <td class="text-right"><?= (int) $u['jumlah_trx'] ?></td>
              <td><span class="badge <?= (int) $u['aktif'] === 1 ? 'badge-green' : 'badge-gray' ?>"><?= (int) $u['aktif'] === 1 ? 'Aktif' : 'Nonaktif' ?></span></td>
              <td class="text-right nowrap">
                <div class="action-group" style="justify-content:flex-end;">
                  <button type="button" class="btn btn-default btn-sm"
                    onclick='openUserModal(<?= json_encode([
                        'id' => (int) $u['id'],
                        'username' => (string) $u['username'],
                        'nama_lengkap' => (string) $u['nama_lengkap'],
                        'role' => (string) $u['role'],
                        'branch_id' => (int) ($u['branch_id'] ?? 0),
                        'aktif' => (int) $u['aktif'],
                        'has_pin' => !empty($u['pin_hash']),
                        'is_self' => $isSelf,
                    ], JSON_HEX_APOS | JSON_UNESCAPED_UNICODE) ?>)'>Edit</button>
                  <?php if (!$isSelf): ?>
                    <form method="POST" action="/pengguna/" style="display:inline;" onsubmit="return confirm('Ubah status aktif pengguna <?= e($u['username']) ?>?')">
                      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                      <input type="hidden" name="action" value="toggle">
                      <input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                      <button type="submit" class="btn btn-default btn-sm"><?= (int) $u['aktif'] === 1 ? 'Nonaktifkan' : 'Aktifkan' ?></button>
                    </form>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<div class="modal-backdrop" id="userModal">
  <div class="modal">
    <div class="modal-header">
      <h3 class="modal-title" id="userModalTitle">Tambah Pengguna</h3>
      <button type="button" class="modal-close" onclick="closeModal('userModal')">&times;</button>
    </div>
    <form method="POST" action="/pengguna/">
      <div class="modal-body">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" id="uf_id" value="0">
        <div class="form-row">
          <div class="form-group">
            <label class="form-label" for="uf_username">Username <span class="text-danger">*</span></label>
            <input type="text" id="uf_username" name="username" class="form-control" maxlength="50" required autocomplete="off" placeholder="kasir2">
            <div class="form-hint">Huruf kecil, angka, titik, garis bawah, atau tanda hubung (3-50 karakter).</div>
          </div>
          <div class="form-group">
            <label class="form-label" for="uf_nama">Nama Lengkap <span class="text-danger">*</span></label>
            <input type="text" id="uf_nama" name="nama_lengkap" class="form-control" maxlength="100" required>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label" for="uf_role">Peran <span class="text-danger">*</span></label>
            <select id="uf_role" name="role" class="form-control" required>
              <option value="kasir">Kasir</option>
              <option value="admin">Admin/Supervisor</option>
              <option value="pemilik">Pemilik</option>
            </select>
            <input type="hidden" id="uf_role_hidden" disabled>
            <div class="form-hint" id="uf_self_hint" style="display:none;">Peran akun sendiri tidak dapat diubah.</div>
          </div>
          <div class="form-group">
            <label class="form-label" for="uf_branch">Cabang</label>
            <select id="uf_branch" name="branch_id" class="form-control">
              <option value="0">Semua Cabang</option>
              <?php foreach ($branches as $b): ?>
                <option value="<?= (int) $b['id'] ?>"><?= e($b['nama']) ?><?= (int) $b['aktif'] === 1 ? '' : ' (nonaktif)' ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label" for="uf_password" id="uf_password_label">Password <span class="text-danger">*</span></label>
            <input type="password" id="uf_password" name="password" class="form-control" minlength="6" autocomplete="new-password" placeholder="Minimal 6 karakter">
            <div class="form-hint" id="uf_password_hint">Wajib diisi untuk pengguna baru.</div>
          </div>
          <div class="form-group">
            <label class="form-label" for="uf_pin">PIN Login / Persetujuan</label>
            <input type="text" id="uf_pin" name="pin" class="form-control" inputmode="numeric" pattern="\d{4,6}" maxlength="6" autocomplete="off" placeholder="4-6 digit angka">
            <div class="form-hint" id="uf_pin_hint">Opsional. Kosongkan jika tidak diubah. PIN dipakai untuk login cepat dan persetujuan void/retur.</div>
          </div>
        </div>
        <label class="checkbox-line">
          <input type="checkbox" id="uf_aktif" name="aktif" value="1" checked>
          <span>Akun aktif</span>
        </label>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-default" onclick="closeModal('userModal')">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Pengguna</button>
      </div>
    </form>
  </div>
</div>

<script>
function openUserModal(data) {
  const d = data || {};
  const isEdit = !!d.id;
  document.getElementById('userModalTitle').textContent = isEdit ? 'Edit Pengguna' : 'Tambah Pengguna';
  document.getElementById('uf_id').value = d.id || 0;
  const uname = document.getElementById('uf_username');
  uname.value = d.username || '';
  document.getElementById('uf_nama').value = d.nama_lengkap || '';
  const role = document.getElementById('uf_role');
  role.value = d.role || 'kasir';
  role.disabled = !!d.is_self;
  document.getElementById('uf_self_hint').style.display = d.is_self ? '' : 'none';
  const roleHidden = document.getElementById('uf_role_hidden');
  if (d.is_self) {
    roleHidden.disabled = false;
    roleHidden.name = 'role';
    roleHidden.value = d.role || 'kasir';
  } else {
    roleHidden.disabled = true;
    roleHidden.removeAttribute('name');
    roleHidden.value = '';
  }
  document.getElementById('uf_branch').value = String(d.branch_id || 0);
  const pw = document.getElementById('uf_password');
  pw.value = '';
  pw.required = !isEdit;
  document.getElementById('uf_password_label').innerHTML = isEdit ? 'Password Baru' : 'Password <span class="text-danger">*</span>';
  document.getElementById('uf_password_hint').textContent = isEdit ? 'Kosongkan jika tidak ingin mengubah password.' : 'Wajib diisi untuk pengguna baru (minimal 6 karakter).';
  const pin = document.getElementById('uf_pin');
  pin.value = '';
  pin.placeholder = d.has_pin ? 'Sudah ada PIN — isi untuk mengganti' : '4-6 digit angka';
  const aktif = document.getElementById('uf_aktif');
  aktif.checked = isEdit ? d.aktif === 1 : true;
  aktif.disabled = !!d.is_self;
  openModal('userModal');
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
