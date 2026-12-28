<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_can('settings');

$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        set_flash('danger', 'Token keamanan tidak valid.');
        header('Location: /pengaturan');
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_settings') {
        $storeName = trim((string) ($_POST['store_name'] ?? ''));
        $storeAddress = trim((string) ($_POST['store_address'] ?? ''));
        $storePhone = trim((string) ($_POST['store_phone'] ?? ''));
        $taxPercent = round((float) ($_POST['tax_percent'] ?? 0), 2);
        $servicePercent = round((float) ($_POST['service_percent'] ?? 0), 2);
        $receiptFooter = trim((string) ($_POST['receipt_footer'] ?? ''));
        $lowStockDefault = (int) ($_POST['low_stock_default'] ?? 10);

        $errors = [];
        if ($storeName === '' || mb_strlen($storeName) > 100) { $errors[] = 'Nama toko wajib diisi (maksimal 100 karakter).'; }
        if (mb_strlen($storeAddress) > 255) { $errors[] = 'Alamat toko maksimal 255 karakter.'; }
        if (mb_strlen($storePhone) > 40) { $errors[] = 'Nomor telepon maksimal 40 karakter.'; }
        if ($taxPercent < 0 || $taxPercent > 100) { $errors[] = 'Persentase pajak harus antara 0 dan 100.'; }
        if ($servicePercent < 0 || $servicePercent > 100) { $errors[] = 'Persentase service harus antara 0 dan 100.'; }
        if (mb_strlen($receiptFooter) > 255) { $errors[] = 'Footer struk maksimal 255 karakter.'; }
        if ($lowStockDefault < 0 || $lowStockDefault > 1000000) { $errors[] = 'Batas stok minimum default tidak valid.'; }
        if ($errors) {
            set_flash('danger', implode(' ', $errors));
            header('Location: /pengaturan');
            exit;
        }
        $new = [
            'store_name' => mb_substr($storeName, 0, 100),
            'store_address' => mb_substr($storeAddress, 0, 255),
            'store_phone' => mb_substr($storePhone, 0, 40),
            'tax_percent' => rtrim(rtrim(number_format($taxPercent, 2, '.', ''), '0'), '.'),
            'service_percent' => rtrim(rtrim(number_format($servicePercent, 2, '.', ''), '0'), '.'),
            'receipt_footer' => mb_substr($receiptFooter, 0, 255),
            'low_stock_default' => (string) $lowStockDefault,
        ];
        $old = [];
        foreach ($new as $k => $v) { $old[$k] = setting($k, ''); }
        foreach ($new as $k => $v) { set_setting($k, $v); }
        audit_log('ubah_pengaturan', 'settings', null, ['lama' => $old, 'baru' => $new]);
        set_flash('success', 'Pengaturan toko berhasil disimpan.');
        header('Location: /pengaturan');
        exit;
    }

    if ($action === 'save_branch') {
        $id = (int) ($_POST['id'] ?? 0);
        $nama = trim((string) ($_POST['nama'] ?? ''));
        $alamat = trim((string) ($_POST['alamat'] ?? ''));
        $telepon = trim((string) ($_POST['telepon'] ?? ''));
        $aktif = !empty($_POST['aktif']) ? 1 : 0;
        if ($nama === '' || mb_strlen($nama) > 100) {
            set_flash('danger', 'Nama cabang wajib diisi (maksimal 100 karakter).');
            header('Location: /pengaturan');
            exit;
        }
        $data = [
            'nama' => mb_substr($nama, 0, 100),
            'alamat' => $alamat !== '' ? mb_substr($alamat, 0, 255) : null,
            'telepon' => $telepon !== '' ? mb_substr($telepon, 0, 40) : null,
            'aktif' => $aktif,
        ];
        if ($id > 0) {
            $data['id'] = $id;
            $pdo->prepare('UPDATE branches SET nama = :nama, alamat = :alamat, telepon = :telepon, aktif = :aktif WHERE id = :id')->execute($data);
            audit_log('ubah_cabang', 'branches', $id, $data);
            set_flash('success', 'Cabang ' . $data['nama'] . ' diperbarui.');
        } else {
            $pdo->prepare('INSERT INTO branches (nama, alamat, telepon, aktif) VALUES (:nama, :alamat, :telepon, :aktif)')->execute($data);
            audit_log('tambah_cabang', 'branches', (int) $pdo->lastInsertId(), $data);
            set_flash('success', 'Cabang ' . $data['nama'] . ' ditambahkan.');
        }
        header('Location: /pengaturan');
        exit;
    }

    if ($action === 'toggle_branch') {
        $id = (int) ($_POST['id'] ?? 0);
        $st = $pdo->prepare('SELECT id, nama, aktif FROM branches WHERE id = :id LIMIT 1');
        $st->execute(['id' => $id]);
        $row = $st->fetch();
        if (!$row) {
            set_flash('danger', 'Cabang tidak ditemukan.');
            header('Location: /pengaturan');
            exit;
        }
        $newAktif = (int) $row['aktif'] === 1 ? 0 : 1;
        if ($newAktif === 0) {
            $st = $pdo->prepare('SELECT COUNT(*) FROM branches WHERE aktif = 1 AND id <> :id');
            $st->execute(['id' => $id]);
            if ((int) $st->fetchColumn() === 0) {
                set_flash('danger', 'Harus ada minimal satu cabang aktif.');
                header('Location: /pengaturan');
                exit;
            }
        }
        $pdo->prepare('UPDATE branches SET aktif = :a WHERE id = :id')->execute(['a' => $newAktif, 'id' => $id]);
        audit_log('ubah_status_cabang', 'branches', $id, ['nama' => $row['nama'], 'aktif' => $newAktif]);
        set_flash('success', 'Cabang ' . $row['nama'] . ($newAktif ? ' diaktifkan.' : ' dinonaktifkan.'));
        header('Location: /pengaturan');
        exit;
    }
}

// Unduh backup database (SQL) untuk pemilik
if (!empty($_GET['backup']) && can('backup')) {
    $filename = 'backup-kasir-' . date('Ymd-His') . '.sql';
    header('Content-Type: application/sql; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $out = fopen('php://output', 'w');
    fwrite($out, "-- Backup database kasir\n-- Dibuat: " . date('Y-m-d H:i:s') . "\n\n");
    fwrite($out, "SET FOREIGN_KEY_CHECKS = 0;\nSET NAMES utf8mb4;\n\n");
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $create = $pdo->query('SHOW CREATE TABLE `' . str_replace('`', '', (string) $table) . '`')->fetch(PDO::FETCH_NUM);
        fwrite($out, "DROP TABLE IF EXISTS `{$table}`;\n" . $create[1] . ";\n\n");
        $rows = $pdo->query('SELECT * FROM `' . str_replace('`', '', (string) $table) . '`');
        $cols = null;
        while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
            if ($cols === null) {
                $cols = implode(', ', array_map(static fn($c) => '`' . $c . '`', array_keys($row)));
            }
            $vals = [];
            foreach ($row as $v) {
                if ($v === null) {
                    $vals[] = 'NULL';
                } elseif (is_int($v) || is_float($v)) {
                    $vals[] = (string) $v;
                } else {
                    $vals[] = $pdo->quote((string) $v);
                }
            }
            fwrite($out, "INSERT INTO `{$table}` ({$cols}) VALUES (" . implode(', ', $vals) . ");\n");
        }
        fwrite($out, "\n");
    }
    fwrite($out, "SET FOREIGN_KEY_CHECKS = 1;\n");
    fclose($out);
    audit_log('backup_database', 'settings', null, ['file' => $filename]);
    exit;
}

$branches = $pdo->query(
    'SELECT b.*, (SELECT COUNT(*) FROM users u WHERE u.branch_id = b.id) AS jumlah_user,
            (SELECT COUNT(*) FROM transactions t WHERE t.branch_id = b.id) AS jumlah_trx
     FROM branches b ORDER BY b.aktif DESC, b.id ASC'
)->fetchAll();

$s = settings_all(true);

$pageTitle = 'Pengaturan';
$activePage = 'pengaturan';
include __DIR__ . '/../includes/header.php';
?>

<div class="box">
  <div class="box-header">
    <div>
      <h2 class="box-title">Identitas Toko &amp; Struk</h2>
      <div class="box-subtitle">Informasi ini tampil pada struk, laporan, dan header aplikasi</div>
    </div>
  </div>
  <div class="box-body">
    <form method="POST" action="/pengaturan/">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="save_settings">
      <div class="form-row">
        <div class="form-group">
          <label class="form-label" for="sf_name">Nama Toko <span class="text-danger">*</span></label>
          <input type="text" id="sf_name" name="store_name" class="form-control" maxlength="100" required value="<?= e($s['store_name'] ?? '') ?>">
        </div>
        <div class="form-group">
          <label class="form-label" for="sf_phone">Nomor Telepon Toko</label>
          <input type="text" id="sf_phone" name="store_phone" class="form-control" maxlength="40" value="<?= e($s['store_phone'] ?? '') ?>" placeholder="08xxxxxxxxxx">
        </div>
      </div>
      <div class="form-group">
        <label class="form-label" for="sf_address">Alamat Toko</label>
        <input type="text" id="sf_address" name="store_address" class="form-control" maxlength="255" value="<?= e($s['store_address'] ?? '') ?>">
      </div>
      <div class="form-row-3">
        <div class="form-group">
          <label class="form-label" for="sf_tax">Pajak (%)</label>
          <input type="number" id="sf_tax" name="tax_percent" class="form-control" min="0" max="100" step="0.01" value="<?= e($s['tax_percent'] ?? '0') ?>">
          <div class="form-hint">Dihitung setelah diskon & service. Isi 0 jika tanpa pajak.</div>
        </div>
        <div class="form-group">
          <label class="form-label" for="sf_service">Service Charge (%)</label>
          <input type="number" id="sf_service" name="service_percent" class="form-control" min="0" max="100" step="0.01" value="<?= e($s['service_percent'] ?? '0') ?>">
          <div class="form-hint">Dihitung setelah diskon. Isi 0 jika tanpa service.</div>
        </div>
        <div class="form-group">
          <label class="form-label" for="sf_low">Batas Stok Minimum Default</label>
          <input type="number" id="sf_low" name="low_stock_default" class="form-control" min="0" step="1" value="<?= (int) ($s['low_stock_default'] ?? 10) ?>">
          <div class="form-hint">Dipakai saat menambah produk baru.</div>
        </div>
      </div>
      <div class="form-group">
        <label class="form-label" for="sf_footer">Pesan Footer Struk</label>
        <input type="text" id="sf_footer" name="receipt_footer" class="form-control" maxlength="255" value="<?= e($s['receipt_footer'] ?? '') ?>" placeholder="Terima kasih telah berbelanja">
      </div>
      <div class="action-group">
        <button type="submit" class="btn btn-primary">Simpan Pengaturan</button>
      </div>
    </form>
  </div>
</div>

<div class="box">
  <div class="box-header">
    <div>
      <h2 class="box-title">Cabang</h2>
      <div class="box-subtitle">Kelola cabang usaha. Pemilik dapat mengakses seluruh cabang; pengguna lain terikat pada cabangnya.</div>
    </div>
    <button type="button" class="btn btn-primary" onclick="openBranchModal()">+ Tambah Cabang</button>
  </div>
  <div class="box-body flush">
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Nama Cabang</th>
            <th>Alamat</th>
            <th>Telepon</th>
            <th class="text-right">Pengguna</th>
            <th class="text-right">Transaksi</th>
            <th>Status</th>
            <th class="text-right">Aksi</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$branches): ?>
            <tr><td colspan="7"><div class="empty-state"><strong>Belum ada cabang</strong></div></td></tr>
          <?php endif; ?>
          <?php foreach ($branches as $b): ?>
            <tr>
              <td><strong><?= e($b['nama']) ?></strong></td>
              <td><?= e($b['alamat'] ?: '-') ?></td>
              <td><?= e($b['telepon'] ?: '-') ?></td>
              <td class="text-right"><?= (int) $b['jumlah_user'] ?></td>
              <td class="text-right"><?= (int) $b['jumlah_trx'] ?></td>
              <td><span class="badge <?= (int) $b['aktif'] === 1 ? 'badge-green' : 'badge-gray' ?>"><?= (int) $b['aktif'] === 1 ? 'Aktif' : 'Nonaktif' ?></span></td>
              <td class="text-right nowrap">
                <div class="action-group" style="justify-content:flex-end;">
                  <button type="button" class="btn btn-default btn-sm"
                    onclick='openBranchModal(<?= json_encode([
                        'id' => (int) $b['id'],
                        'nama' => (string) $b['nama'],
                        'alamat' => (string) ($b['alamat'] ?? ''),
                        'telepon' => (string) ($b['telepon'] ?? ''),
                        'aktif' => (int) $b['aktif'],
                    ], JSON_HEX_APOS | JSON_UNESCAPED_UNICODE) ?>)'>Edit</button>
                  <form method="POST" action="/pengaturan/" style="display:inline;" onsubmit="return confirm('Ubah status cabang <?= e($b['nama']) ?>?')">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="toggle_branch">
                    <input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
                    <button type="submit" class="btn btn-default btn-sm"><?= (int) $b['aktif'] === 1 ? 'Nonaktifkan' : 'Aktifkan' ?></button>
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

<?php if (can('backup')): ?>
<div class="box">
  <div class="box-header">
    <div>
      <h2 class="box-title">Backup Database</h2>
      <div class="box-subtitle">Unduh salinan database (file .sql) untuk pencadangan harian. Simpan file di tempat aman.</div>
    </div>
    <a href="/pengaturan/?backup=1" class="btn btn-success">Unduh Backup (.sql)</a>
  </div>
</div>
<?php endif; ?>

<div class="modal-backdrop" id="branchModal">
  <div class="modal">
    <div class="modal-header">
      <h3 class="modal-title" id="branchModalTitle">Tambah Cabang</h3>
      <button type="button" class="modal-close" onclick="closeModal('branchModal')">&times;</button>
    </div>
    <form method="POST" action="/pengaturan/">
      <div class="modal-body">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save_branch">
        <input type="hidden" name="id" id="bf_id" value="0">
        <div class="form-group">
          <label class="form-label" for="bf_nama">Nama Cabang <span class="text-danger">*</span></label>
          <input type="text" id="bf_nama" name="nama" class="form-control" maxlength="100" required>
        </div>
        <div class="form-group">
          <label class="form-label" for="bf_alamat">Alamat</label>
          <input type="text" id="bf_alamat" name="alamat" class="form-control" maxlength="255">
        </div>
        <div class="form-group">
          <label class="form-label" for="bf_telepon">Telepon</label>
          <input type="text" id="bf_telepon" name="telepon" class="form-control" maxlength="40">
        </div>
        <label class="checkbox-line">
          <input type="checkbox" id="bf_aktif" name="aktif" value="1" checked>
          <span>Cabang aktif</span>
        </label>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-default" onclick="closeModal('branchModal')">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Cabang</button>
      </div>
    </form>
  </div>
</div>

<script>
function openBranchModal(data) {
  const d = data || {};
  document.getElementById('branchModalTitle').textContent = d.id ? 'Edit Cabang' : 'Tambah Cabang';
  document.getElementById('bf_id').value = d.id || 0;
  document.getElementById('bf_nama').value = d.nama || '';
  document.getElementById('bf_alamat').value = d.alamat || '';
  document.getElementById('bf_telepon').value = d.telepon || '';
  document.getElementById('bf_aktif').checked = d.id ? d.aktif === 1 : true;
  openModal('branchModal');
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
