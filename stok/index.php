<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_can('stock');

$pdo = get_db();
$user = current_user();
$userId = (int) $user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        set_flash('danger', 'Token keamanan tidak valid.');
        header('Location: /stok');
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'opname') {
        $stokInput = $_POST['stok'] ?? [];
        $catatan = trim((string) ($_POST['catatan'] ?? ''));
        if (!is_array($stokInput)) { $stokInput = []; }
        $produkAktif = $pdo->query('SELECT id, kode_barang, nama_produk, stok FROM products WHERE aktif = 1 ORDER BY nama_produk ASC')->fetchAll();
        $pdo->beginTransaction();
        try {
            $changed = [];
            foreach ($produkAktif as $p) {
                $pid = (int) $p['id'];
                if (!array_key_exists($pid, $stokInput)) { continue; }
                $raw = trim((string) $stokInput[$pid]);
                if ($raw === '' || !is_numeric($raw)) { continue; }
                $newStok = (int) $raw;
                if ($newStok < 0) { $newStok = 0; }
                $oldStok = (int) $p['stok'];
                if ($newStok === $oldStok) { continue; }
                $pdo->prepare('UPDATE products SET stok = :s, updated_at = NOW() WHERE id = :id')
                    ->execute(['s' => $newStok, 'id' => $pid]);
                log_stock_movement(
                    $pdo, $pid, 'opname', $newStok - $oldStok, $oldStok,
                    'OPNAME-' . date('YmdHis'),
                    $catatan !== '' ? $catatan : 'Stok opname', null, $userId
                );
                $changed[] = [
                    'kode' => $p['kode_barang'],
                    'nama' => $p['nama_produk'],
                    'lama' => $oldStok,
                    'baru' => $newStok,
                ];
            }
            if ($changed) {
                audit_log('stok_opname', 'stock', null, ['catatan' => $catatan, 'perubahan' => $changed]);
                $pdo->commit();
                set_flash('success', 'Stok opname disimpan. ' . count($changed) . ' produk disesuaikan.');
            } else {
                $pdo->commit();
                set_flash('success', 'Tidak ada perubahan stok pada opname ini.');
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            set_flash('danger', 'Gagal menyimpan stok opname.');
        }
        header('Location: /stok');
        exit;
    }
}

$products = $pdo->query(
    'SELECT p.id, p.kode_barang, p.nama_produk, p.stok, p.stok_minimum, p.harga, c.nama AS kategori_nama
     FROM products p LEFT JOIN categories c ON c.id = p.kategori_id
     WHERE p.aktif = 1 ORDER BY p.nama_produk ASC'
)->fetchAll();

$lowStock = array_values(array_filter($products, static fn($p) => (int) $p['stok'] <= (int) $p['stok_minimum']));

$filterTipe = trim((string) ($_GET['tipe'] ?? ''));
$filterProduk = trim((string) ($_GET['produk'] ?? ''));
$where = [];
$params = [];
if ($filterTipe !== '') {
    $where[] = 'm.tipe = :tipe';
    $params['tipe'] = $filterTipe;
}
if ($filterProduk !== '') {
    $where[] = '(p.kode_barang LIKE :q OR p.nama_produk LIKE :q OR m.referensi LIKE :q)';
    $params['q'] = '%' . $filterProduk . '%';
}
$sql = 'SELECT m.*, p.kode_barang, p.nama_produk, u.nama_lengkap AS user_nama
        FROM stock_movements m
        JOIN products p ON p.id = m.product_id
        LEFT JOIN users u ON u.id = m.user_id';
if ($where) { $sql .= ' WHERE ' . implode(' AND ', $where); }
$sql .= ' ORDER BY m.id DESC LIMIT 150';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$movements = $stmt->fetchAll();

$tipeLabels = [
    'penjualan'   => 'Penjualan',
    'pembelian'   => 'Pembelian',
    'retur'       => 'Retur',
    'pembatalan'  => 'Pembatalan (Void)',
    'opname'      => 'Stok Opname',
    'penyesuaian' => 'Penyesuaian',
    'stok_awal'   => 'Stok Awal',
];

$pageTitle = 'Stok & Opname';
$activePage = 'stok';
include __DIR__ . '/../includes/header.php';
?>

<?php if ($lowStock): ?>
  <div class="alert alert-warning">
    <strong>Peringatan Stok Menipis:</strong>
    <?= count($lowStock) ?> produk berada pada atau di bawah stok minimum:
    <?= e(implode(', ', array_map(static fn($p) => $p['nama_produk'] . ' (' . (int) $p['stok'] . ')', array_slice($lowStock, 0, 8)))) ?><?= count($lowStock) > 8 ? ', dan lainnya' : '' ?>.
  </div>
<?php endif; ?>

<div class="box">
  <div class="box-header">
    <div>
      <h2 class="box-title">Stok Opname</h2>
      <div class="box-subtitle">Masukkan jumlah stok fisik hasil hitung. Hanya baris yang berubah yang dicatat sebagai penyesuaian.</div>
    </div>
  </div>
  <form method="POST" action="/stok/" id="opnameForm">
    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="opname">
    <div class="box-body flush">
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Kode</th>
              <th>Produk</th>
              <th>Kategori</th>
              <th class="text-right">Stok Sistem</th>
              <th class="text-right" style="width:130px;">Stok Fisik</th>
              <th class="text-right">Selisih</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$products): ?>
              <tr><td colspan="6"><div class="empty-state"><strong>Belum ada produk aktif</strong>Tambahkan produk terlebih dahulu.</div></td></tr>
            <?php endif; ?>
            <?php foreach ($products as $p): ?>
              <tr>
                <td class="nowrap"><?= e($p['kode_barang']) ?></td>
                <td>
                  <?= e($p['nama_produk']) ?>
                  <?php if ((int) $p['stok'] <= (int) $p['stok_minimum']): ?><span class="badge badge-amber">Stok menipis</span><?php endif; ?>
                </td>
                <td><?= e($p['kategori_nama'] ?? '-') ?></td>
                <td class="text-right"><strong><?= (int) $p['stok'] ?></strong></td>
                <td class="text-right">
                  <input type="number" class="form-control sm opname-input" style="text-align:right;" min="0" step="1"
                         name="stok[<?= (int) $p['id'] ?>]" value="<?= (int) $p['stok'] ?>"
                         data-old="<?= (int) $p['stok'] ?>" oninput="updateSelisih(this)">
                </td>
                <td class="text-right opname-selisih">0</td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <div class="box-body" style="border-top:1px solid var(--border); display:flex; gap:12px; align-items:flex-end; flex-wrap:wrap;">
      <div class="form-group" style="flex:1; min-width:220px; margin:0;">
        <label class="form-label" for="opnameCatatan">Catatan Opname</label>
        <input type="text" id="opnameCatatan" name="catatan" class="form-control" maxlength="255" placeholder="Contoh: opname akhir bulan / barang rusak">
      </div>
      <button type="submit" class="btn btn-primary" <?= $products ? '' : 'disabled' ?>>Simpan Stok Opname</button>
    </div>
  </form>
</div>

<div class="box">
  <div class="box-header">
    <div>
      <h2 class="box-title">Riwayat Pergerakan Stok</h2>
      <div class="box-subtitle">150 pergerakan terakhir: penjualan, pembelian, opname, retur, void, dan penyesuaian</div>
    </div>
  </div>
  <div class="box-body">
    <form method="GET" class="filter-bar" style="margin-bottom:0;">
      <div class="form-group">
        <label class="form-label">Tipe</label>
        <select name="tipe" class="form-control">
          <option value="">Semua Tipe</option>
          <?php foreach ($tipeLabels as $k => $label): ?>
            <option value="<?= e($k) ?>" <?= $filterTipe === $k ? 'selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group" style="flex:1; min-width:200px;">
        <label class="form-label">Produk / Referensi</label>
        <input type="text" name="produk" class="form-control" placeholder="Nama produk / kode / referensi" value="<?= e($filterProduk) ?>">
      </div>
      <div class="form-group" style="justify-content:flex-end;">
        <button type="submit" class="btn btn-default">Filter</button>
      </div>
    </form>
  </div>
  <div class="box-body flush">
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Waktu</th>
            <th>Produk</th>
            <th>Tipe</th>
            <th class="text-right">Sebelum</th>
            <th class="text-right">Perubahan</th>
            <th class="text-right">Sesudah</th>
            <th>Referensi</th>
            <th>Catatan</th>
            <th>Petugas</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$movements): ?>
            <tr><td colspan="9"><div class="empty-state"><strong>Belum ada pergerakan stok</strong>Riwayat akan tercatat otomatis saat ada penjualan, pembelian, atau opname.</div></td></tr>
          <?php endif; ?>
          <?php foreach ($movements as $m): ?>
            <tr>
              <td class="nowrap"><?= e(format_tanggal((string) $m['created_at'])) ?></td>
              <td><?= e($m['nama_produk']) ?><div class="form-hint"><?= e($m['kode_barang'] ?? '') ?></div></td>
              <td><span class="badge <?= (int) $m['jumlah'] >= 0 ? 'badge-green' : 'badge-red' ?>"><?= e($tipeLabels[$m['tipe']] ?? $m['tipe']) ?></span></td>
              <td class="text-right"><?= (int) $m['stok_sebelum'] ?></td>
              <td class="text-right"><strong><?= (int) $m['jumlah'] > 0 ? '+' : '' ?><?= (int) $m['jumlah'] ?></strong></td>
              <td class="text-right"><?= (int) $m['stok_sesudah'] ?></td>
              <td class="nowrap"><?= e($m['referensi'] ?? '-') ?></td>
              <td class="text-muted"><?= e($m['catatan'] ?? '-') ?></td>
              <td><?= e($m['user_nama'] ?? '-') ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<script>
function updateSelisih(input) {
  const oldVal = parseInt(input.dataset.old || '0', 10);
  const newVal = parseInt(input.value || '0', 10);
  const cell = input.closest('tr').querySelector('.opname-selisih');
  if (isNaN(newVal)) { cell.textContent = '-'; return; }
  const diff = newVal - oldVal;
  cell.textContent = diff === 0 ? '0' : ((diff > 0 ? '+' : '') + diff);
  cell.className = 'text-right opname-selisih ' + (diff > 0 ? 'stok-aman' : (diff < 0 ? 'stok-habis' : ''));
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
