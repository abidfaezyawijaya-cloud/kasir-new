<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_can('suppliers');

$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        set_flash('danger', 'Token keamanan tidak valid.');
        header('Location: /supplier');
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'save') {
        $id = (int) ($_POST['id'] ?? 0);
        $nama = trim((string) ($_POST['nama'] ?? ''));
        $telepon = trim((string) ($_POST['telepon'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $alamat = trim((string) ($_POST['alamat'] ?? ''));
        $catatan = trim((string) ($_POST['catatan'] ?? ''));
        $aktif = !empty($_POST['aktif']) ? 1 : 0;
        if ($nama === '') {
            set_flash('danger', 'Nama supplier wajib diisi.');
            header('Location: /supplier');
            exit;
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            set_flash('danger', 'Format email supplier tidak valid.');
            header('Location: /supplier');
            exit;
        }
        $data = [
            'nama' => mb_substr($nama, 0, 150),
            'telepon' => $telepon !== '' ? mb_substr($telepon, 0, 40) : null,
            'email' => $email !== '' ? mb_substr($email, 0, 120) : null,
            'alamat' => $alamat !== '' ? mb_substr($alamat, 0, 255) : null,
            'catatan' => $catatan !== '' ? mb_substr($catatan, 0, 255) : null,
            'aktif' => $aktif,
        ];
        if ($id > 0) {
            $data['id'] = $id;
            $pdo->prepare(
                'UPDATE suppliers SET nama = :nama, telepon = :telepon, email = :email, alamat = :alamat, catatan = :catatan, aktif = :aktif WHERE id = :id'
            )->execute($data);
            audit_log('ubah_supplier', 'suppliers', $id, ['nama' => $nama]);
            set_flash('success', 'Data supplier diperbarui.');
        } else {
            $pdo->prepare(
                'INSERT INTO suppliers (nama, telepon, email, alamat, catatan, aktif) VALUES (:nama, :telepon, :email, :alamat, :catatan, :aktif)'
            )->execute($data);
            audit_log('tambah_supplier', 'suppliers', (int) $pdo->lastInsertId(), ['nama' => $nama]);
            set_flash('success', 'Supplier ditambahkan.');
        }
        header('Location: /supplier');
        exit;
    }
    if ($action === 'toggle') {
        $id = (int) ($_POST['id'] ?? 0);
        $pdo->prepare('UPDATE suppliers SET aktif = 1 - aktif WHERE id = :id')->execute(['id' => $id]);
        $nama = (string) $pdo->query('SELECT nama FROM suppliers WHERE id = ' . $id)->fetchColumn();
        audit_log('ubah_status_supplier', 'suppliers', $id, ['nama' => $nama]);
        set_flash('success', 'Status supplier diubah.');
        header('Location: /supplier');
        exit;
    }
}

$suppliers = $pdo->query(
    'SELECT s.*, (SELECT COUNT(*) FROM purchases p WHERE p.supplier_id = s.id) AS jumlah_pembelian
     FROM suppliers s ORDER BY s.aktif DESC, s.nama ASC'
)->fetchAll();

$pageTitle = 'Supplier';
$activePage = 'supplier';
include __DIR__ . '/../includes/header.php';
?>

<div class="box">
  <div class="box-header">
    <div>
      <h2 class="box-title">Daftar Supplier</h2>
      <div class="box-subtitle">Pemasok barang untuk pembelian / purchase order</div>
    </div>
    <button type="button" class="btn btn-primary" onclick="openSupplierModal()">+ Tambah Supplier</button>
  </div>
  <div class="box-body flush">
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Nama Supplier</th>
            <th>Telepon</th>
            <th>Email</th>
            <th>Alamat</th>
            <th class="text-right">Pembelian</th>
            <th>Status</th>
            <th class="text-right">Aksi</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$suppliers): ?>
            <tr><td colspan="7"><div class="empty-state"><strong>Belum ada supplier</strong>Tambahkan supplier untuk mencatat pembelian barang.</div></td></tr>
          <?php endif; ?>
          <?php foreach ($suppliers as $s): ?>
            <tr>
              <td><strong><?= e($s['nama']) ?></strong><?php if (!empty($s['catatan'])): ?><div class="form-hint"><?= e($s['catatan']) ?></div><?php endif; ?></td>
              <td><?= e($s['telepon'] ?? '-') ?></td>
              <td><?= e($s['email'] ?? '-') ?></td>
              <td><?= e($s['alamat'] ?? '-') ?></td>
              <td class="text-right"><?= (int) $s['jumlah_pembelian'] ?></td>
              <td><span class="badge <?= (int) $s['aktif'] === 1 ? 'badge-green' : 'badge-gray' ?>"><?= (int) $s['aktif'] === 1 ? 'Aktif' : 'Nonaktif' ?></span></td>
              <td class="text-right nowrap">
                <div class="action-group" style="justify-content:flex-end;">
                  <button type="button" class="btn btn-default btn-sm"
                    onclick='openSupplierModal(<?= json_encode([
                        'id' => (int) $s['id'],
                        'nama' => (string) $s['nama'],
                        'telepon' => (string) ($s['telepon'] ?? ''),
                        'email' => (string) ($s['email'] ?? ''),
                        'alamat' => (string) ($s['alamat'] ?? ''),
                        'catatan' => (string) ($s['catatan'] ?? ''),
                        'aktif' => (int) $s['aktif'],
                    ], JSON_HEX_APOS | JSON_UNESCAPED_UNICODE) ?>)'>Edit</button>
                  <form method="POST" action="/supplier/" style="display:inline;">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="toggle">
                    <input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
                    <button type="submit" class="btn btn-default btn-sm"><?= (int) $s['aktif'] === 1 ? 'Nonaktifkan' : 'Aktifkan' ?></button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<div class="modal-backdrop" id="supplierModal">
  <div class="modal">
    <div class="modal-header">
      <h3 class="modal-title" id="supplierModalTitle">Tambah Supplier</h3>
      <button type="button" class="modal-close" onclick="closeModal('supplierModal')">&times;</button>
    </div>
    <form method="POST" action="/supplier/">
      <div class="modal-body">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" id="sf_id" value="0">
        <div class="form-group">
          <label class="form-label" for="sf_nama">Nama Supplier <span class="text-danger">*</span></label>
          <input type="text" id="sf_nama" name="nama" class="form-control" maxlength="150" required>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label" for="sf_telepon">Telepon</label>
            <input type="text" id="sf_telepon" name="telepon" class="form-control" maxlength="40">
          </div>
          <div class="form-group">
            <label class="form-label" for="sf_email">Email</label>
            <input type="email" id="sf_email" name="email" class="form-control" maxlength="120">
          </div>
        </div>
        <div class="form-group">
          <label class="form-label" for="sf_alamat">Alamat</label>
          <input type="text" id="sf_alamat" name="alamat" class="form-control" maxlength="255">
        </div>
        <div class="form-group">
          <label class="form-label" for="sf_catatan">Catatan</label>
          <input type="text" id="sf_catatan" name="catatan" class="form-control" maxlength="255">
        </div>
        <label class="checkbox-line">
          <input type="checkbox" id="sf_aktif" name="aktif" value="1" checked>
          <span>Supplier aktif</span>
        </label>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-default" onclick="closeModal('supplierModal')">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan</button>
      </div>
    </form>
  </div>
</div>

<script>
function openSupplierModal(data) {
  const d = data || {};
  document.getElementById('supplierModalTitle').textContent = d.id ? 'Edit Supplier' : 'Tambah Supplier';
  document.getElementById('sf_id').value = d.id || 0;
  document.getElementById('sf_nama').value = d.nama || '';
  document.getElementById('sf_telepon').value = d.telepon || '';
  document.getElementById('sf_email').value = d.email || '';
  document.getElementById('sf_alamat').value = d.alamat || '';
  document.getElementById('sf_catatan').value = d.catatan || '';
  document.getElementById('sf_aktif').checked = d.id ? d.aktif === 1 : true;
  openModal('supplierModal');
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
