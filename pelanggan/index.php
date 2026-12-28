<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_can('customers');

$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        set_flash('danger', 'Token keamanan tidak valid.');
        header('Location: /pelanggan');
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'save') {
        $id = (int) ($_POST['id'] ?? 0);
        $nama = trim((string) ($_POST['nama'] ?? ''));
        $telepon = trim((string) ($_POST['telepon'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $alamat = trim((string) ($_POST['alamat'] ?? ''));
        $aktif = !empty($_POST['aktif']) ? 1 : 0;
        if ($nama === '') {
            set_flash('danger', 'Nama pelanggan wajib diisi.');
            header('Location: /pelanggan');
            exit;
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            set_flash('danger', 'Format email pelanggan tidak valid.');
            header('Location: /pelanggan');
            exit;
        }
        $data = [
            'nama' => mb_substr($nama, 0, 150),
            'telepon' => $telepon !== '' ? mb_substr($telepon, 0, 40) : null,
            'email' => $email !== '' ? mb_substr($email, 0, 120) : null,
            'alamat' => $alamat !== '' ? mb_substr($alamat, 0, 255) : null,
            'aktif' => $aktif,
        ];
        if ($id > 0) {
            $data['id'] = $id;
            $pdo->prepare('UPDATE customers SET nama = :nama, telepon = :telepon, email = :email, alamat = :alamat, aktif = :aktif, updated_at = NOW() WHERE id = :id')
                ->execute($data);
            audit_log('ubah_pelanggan', 'customers', $id, ['nama' => $nama]);
            set_flash('success', 'Data pelanggan diperbarui.');
        } else {
            $pdo->prepare('INSERT INTO customers (nama, telepon, email, alamat, aktif) VALUES (:nama, :telepon, :email, :alamat, :aktif)')
                ->execute($data);
            audit_log('tambah_pelanggan', 'customers', (int) $pdo->lastInsertId(), ['nama' => $nama]);
            set_flash('success', 'Pelanggan ditambahkan.');
        }
        header('Location: /pelanggan');
        exit;
    }
    if ($action === 'toggle') {
        $id = (int) ($_POST['id'] ?? 0);
        $pdo->prepare('UPDATE customers SET aktif = 1 - aktif, updated_at = NOW() WHERE id = :id')->execute(['id' => $id]);
        $nama = (string) $pdo->query('SELECT nama FROM customers WHERE id = ' . $id)->fetchColumn();
        audit_log('ubah_status_pelanggan', 'customers', $id, ['nama' => $nama]);
        set_flash('success', 'Status pelanggan diubah.');
        header('Location: /pelanggan');
        exit;
    }
}

$q = trim((string) ($_GET['q'] ?? ''));
$sql = 'SELECT c.*,
               (SELECT COALESCE(SUM(r.jumlah_awal - r.jumlah_dibayar), 0) FROM receivables r WHERE r.customer_id = c.id AND r.status = \'belum_lunas\') AS sisa_piutang,
               (SELECT COUNT(*) FROM transactions t WHERE t.customer_id = c.id AND t.status = \'selesai\') AS jumlah_transaksi,
               (SELECT COALESCE(SUM(t.total_belanja), 0) FROM transactions t WHERE t.customer_id = c.id AND t.status = \'selesai\') AS total_belanja
        FROM customers c';
$params = [];
if ($q !== '') {
    $sql .= ' WHERE c.nama LIKE :q OR c.telepon LIKE :q OR c.email LIKE :q';
    $params['q'] = '%' . $q . '%';
}
$sql .= ' ORDER BY c.aktif DESC, c.nama ASC LIMIT 300';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$customers = $stmt->fetchAll();

$detailId = (int) ($_GET['detail'] ?? 0);
$detail = null;
$detailTransactions = [];
$detailReceivables = [];
if ($detailId > 0) {
    $st = $pdo->prepare('SELECT * FROM customers WHERE id = :id LIMIT 1');
    $st->execute(['id' => $detailId]);
    $detail = $st->fetch() ?: null;
    if ($detail) {
        $st = $pdo->prepare(
            'SELECT t.id, t.kode_transaksi, t.tanggal_transaksi, t.total_belanja, t.metode_bayar, t.status, t.uang_bayar,
                    (SELECT COUNT(*) FROM transaction_details td WHERE td.transaction_id = t.id) AS jumlah_item
             FROM transactions t WHERE t.customer_id = :id ORDER BY t.tanggal_transaksi DESC, t.id DESC LIMIT 50'
        );
        $st->execute(['id' => $detailId]);
        $detailTransactions = $st->fetchAll();

        $st = $pdo->prepare(
            'SELECT r.*, t.kode_transaksi, t.tanggal_transaksi
             FROM receivables r JOIN transactions t ON t.id = r.transaction_id
             WHERE r.customer_id = :id ORDER BY r.id DESC'
        );
        $st->execute(['id' => $detailId]);
        $detailReceivables = $st->fetchAll();
    }
}

$pageTitle = 'Pelanggan';
$activePage = 'pelanggan';
include __DIR__ . '/../includes/header.php';
?>

<?php if ($detail): ?>
  <div class="box">
    <div class="box-header">
      <div>
        <h2 class="box-title">Detail Pelanggan: <?= e($detail['nama']) ?></h2>
        <div class="box-subtitle">
          <?= e($detail['telepon'] ?: 'Tanpa telepon') ?> &middot; <?= e($detail['email'] ?: 'Tanpa email') ?>
          &middot; Poin: <strong><?= (int) $detail['poin'] ?></strong>
        </div>
      </div>
      <a href="/pelanggan" class="btn btn-default btn-sm">Kembali ke Daftar</a>
    </div>
    <div class="box-body">
      <?php if (!empty($detail['alamat'])): ?><p class="text-muted" style="margin-top:0;">Alamat: <?= e($detail['alamat']) ?></p><?php endif; ?>

      <h4 style="margin-bottom:8px;">Riwayat Piutang / Kasbon</h4>
      <div class="table-wrap" style="margin-bottom:18px;">
        <table class="table-compact">
          <thead><tr><th>Tanggal</th><th>Transaksi</th><th class="text-right">Awal</th><th class="text-right">Dibayar</th><th class="text-right">Sisa</th><th>Status</th></tr></thead>
          <tbody>
            <?php if (!$detailReceivables): ?>
              <tr><td colspan="6" class="text-muted">Tidak ada piutang.</td></tr>
            <?php endif; ?>
            <?php foreach ($detailReceivables as $r): ?>
              <tr>
                <td class="nowrap"><?= e(format_tanggal((string) $r['tanggal_transaksi'])) ?></td>
                <td><?= e($r['kode_transaksi']) ?></td>
                <td class="text-right"><?= e(format_rupiah((float) $r['jumlah_awal'])) ?></td>
                <td class="text-right"><?= e(format_rupiah((float) $r['jumlah_dibayar'])) ?></td>
                <td class="text-right"><strong><?= e(format_rupiah(max(0, (float) $r['jumlah_awal'] - (float) $r['jumlah_dibayar']))) ?></strong></td>
                <td><span class="badge <?= $r['status'] === 'lunas' ? 'badge-green' : ($r['status'] === 'batal' ? 'badge-gray' : 'badge-red') ?>"><?= e(ucfirst(str_replace('_', ' ', (string) $r['status']))) ?></span></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <h4 style="margin-bottom:8px;">Riwayat Pembelian (50 terakhir)</h4>
      <div class="table-wrap">
        <table class="table-compact">
          <thead><tr><th>Tanggal</th><th>Kode</th><th class="text-right">Item</th><th class="text-right">Total</th><th>Metode</th><th>Status</th></tr></thead>
          <tbody>
            <?php if (!$detailTransactions): ?>
              <tr><td colspan="6" class="text-muted">Belum ada transaksi.</td></tr>
            <?php endif; ?>
            <?php foreach ($detailTransactions as $t): ?>
              <tr>
                <td class="nowrap"><?= e(format_tanggal((string) $t['tanggal_transaksi'])) ?></td>
                <td><?= e($t['kode_transaksi']) ?></td>
                <td class="text-right"><?= (int) $t['jumlah_item'] ?></td>
                <td class="text-right"><?= e(format_rupiah((float) $t['total_belanja'])) ?></td>
                <td><?= e(metode_bayar_label((string) $t['metode_bayar'])) ?></td>
                <td><span class="badge <?= $t['status'] === 'selesai' ? 'badge-green' : ($t['status'] === 'void' ? 'badge-red' : 'badge-amber') ?>"><?= e(status_label((string) $t['status'])) ?></span></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
<?php endif; ?>

<div class="box">
  <div class="box-header">
    <div>
      <h2 class="box-title">Data Pelanggan</h2>
      <div class="box-subtitle">Riwayat pembelian, poin loyalitas (Rp 10.000 = 1 poin), dan kasbon pelanggan</div>
    </div>
    <button type="button" class="btn btn-primary" onclick="openCustomerModal()">+ Tambah Pelanggan</button>
  </div>
  <div class="box-body">
    <form method="GET" class="filter-bar" style="margin-bottom:0;">
      <div class="form-group" style="flex:1; min-width:200px;">
        <label class="form-label">Cari Pelanggan</label>
        <input type="text" name="q" class="form-control" placeholder="Nama / telepon / email" value="<?= e($q) ?>">
      </div>
      <div class="form-group" style="justify-content:flex-end;">
        <button type="submit" class="btn btn-default">Cari</button>
      </div>
    </form>
  </div>
  <div class="box-body flush">
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Nama</th>
            <th>Telepon</th>
            <th>Email</th>
            <th class="text-right">Poin</th>
            <th class="text-right">Transaksi</th>
            <th class="text-right">Total Belanja</th>
            <th class="text-right">Sisa Piutang</th>
            <th>Status</th>
            <th class="text-right">Aksi</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$customers): ?>
            <tr><td colspan="9"><div class="empty-state"><strong>Belum ada pelanggan</strong>Tambahkan pelanggan untuk mencatat riwayat pembelian, poin, dan kasbon.</div></td></tr>
          <?php endif; ?>
          <?php foreach ($customers as $c): ?>
            <tr>
              <td><strong><?= e($c['nama']) ?></strong><?php if (!empty($c['alamat'])): ?><div class="form-hint"><?= e($c['alamat']) ?></div><?php endif; ?></td>
              <td><?= e($c['telepon'] ?? '-') ?></td>
              <td><?= e($c['email'] ?? '-') ?></td>
              <td class="text-right"><?= (int) $c['poin'] ?></td>
              <td class="text-right"><?= (int) $c['jumlah_transaksi'] ?></td>
              <td class="text-right nowrap"><?= e(format_rupiah((float) $c['total_belanja'])) ?></td>
              <td class="text-right nowrap"><?= (float) $c['sisa_piutang'] > 0 ? '<span class="stok-habis">' . e(format_rupiah((float) $c['sisa_piutang'])) . '</span>' : '-' ?></td>
              <td><span class="badge <?= (int) $c['aktif'] === 1 ? 'badge-green' : 'badge-gray' ?>"><?= (int) $c['aktif'] === 1 ? 'Aktif' : 'Nonaktif' ?></span></td>
              <td class="text-right nowrap">
                <div class="action-group" style="justify-content:flex-end;">
                  <a href="/pelanggan?detail=<?= (int) $c['id'] ?>" class="btn btn-default btn-sm">Detail</a>
                  <button type="button" class="btn btn-default btn-sm"
                    onclick='openCustomerModal(<?= json_encode([
                        'id' => (int) $c['id'],
                        'nama' => (string) $c['nama'],
                        'telepon' => (string) ($c['telepon'] ?? ''),
                        'email' => (string) ($c['email'] ?? ''),
                        'alamat' => (string) ($c['alamat'] ?? ''),
                        'aktif' => (int) $c['aktif'],
                    ], JSON_HEX_APOS | JSON_UNESCAPED_UNICODE) ?>)'>Edit</button>
                  <form method="POST" action="/pelanggan/" style="display:inline;">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="toggle">
                    <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
                    <button type="submit" class="btn btn-default btn-sm"><?= (int) $c['aktif'] === 1 ? 'Nonaktifkan' : 'Aktifkan' ?></button>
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

<div class="modal-backdrop" id="customerModal">
  <div class="modal">
    <div class="modal-header">
      <h3 class="modal-title" id="customerModalTitle">Tambah Pelanggan</h3>
      <button type="button" class="modal-close" onclick="closeModal('customerModal')">&times;</button>
    </div>
    <form method="POST" action="/pelanggan/">
      <div class="modal-body">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" id="cf_id" value="0">
        <div class="form-group">
          <label class="form-label" for="cf_nama">Nama Pelanggan <span class="text-danger">*</span></label>
          <input type="text" id="cf_nama" name="nama" class="form-control" maxlength="150" required>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label" for="cf_telepon">Telepon (untuk kirim struk WA)</label>
            <input type="text" id="cf_telepon" name="telepon" class="form-control" maxlength="40" placeholder="08xxxxxxxxxx">
          </div>
          <div class="form-group">
            <label class="form-label" for="cf_email">Email (untuk kirim struk email)</label>
            <input type="email" id="cf_email" name="email" class="form-control" maxlength="120">
          </div>
        </div>
        <div class="form-group">
          <label class="form-label" for="cf_alamat">Alamat</label>
          <input type="text" id="cf_alamat" name="alamat" class="form-control" maxlength="255">
        </div>
        <label class="checkbox-line">
          <input type="checkbox" id="cf_aktif" name="aktif" value="1" checked>
          <span>Pelanggan aktif</span>
        </label>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-default" onclick="closeModal('customerModal')">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan</button>
      </div>
    </form>
  </div>
</div>

<script>
function openCustomerModal(data) {
  const d = data || {};
  document.getElementById('customerModalTitle').textContent = d.id ? 'Edit Pelanggan' : 'Tambah Pelanggan';
  document.getElementById('cf_id').value = d.id || 0;
  document.getElementById('cf_nama').value = d.nama || '';
  document.getElementById('cf_telepon').value = d.telepon || '';
  document.getElementById('cf_email').value = d.email || '';
  document.getElementById('cf_alamat').value = d.alamat || '';
  document.getElementById('cf_aktif').checked = d.id ? d.aktif === 1 : true;
  openModal('customerModal');
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
