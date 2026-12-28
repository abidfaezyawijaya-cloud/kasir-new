<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_can('products');

$pdo = get_db();
$user = current_user();
$userId = (int) $user['id'];
$tab = ($_GET['tab'] ?? 'produk') === 'kategori' ? 'kategori' : 'produk';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        set_flash('danger', 'Token keamanan tidak valid.');
        header('Location: /products?tab=' . $tab);
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_category') {
        $id = (int) ($_POST['id'] ?? 0);
        $nama = trim((string) ($_POST['nama'] ?? ''));
        $aktif = !empty($_POST['aktif']) ? 1 : 0;
        if ($nama === '') {
            set_flash('danger', 'Nama kategori wajib diisi.');
            header('Location: /products?tab=kategori');
            exit;
        }
        $dup = $pdo->prepare('SELECT id FROM categories WHERE nama = :n AND id <> :id LIMIT 1');
        $dup->execute(['n' => $nama, 'id' => $id]);
        if ($dup->fetch()) {
            set_flash('danger', 'Nama kategori sudah dipakai.');
            header('Location: /products?tab=kategori');
            exit;
        }
        if ($id > 0) {
            $pdo->prepare('UPDATE categories SET nama = :n, aktif = :a WHERE id = :id')
                ->execute(['n' => $nama, 'a' => $aktif, 'id' => $id]);
            audit_log('ubah_kategori', 'categories', $id, ['nama' => $nama, 'aktif' => $aktif]);
            set_flash('success', 'Kategori diperbarui.');
        } else {
            $pdo->prepare('INSERT INTO categories (nama, aktif) VALUES (:n, :a)')
                ->execute(['n' => $nama, 'a' => $aktif]);
            audit_log('tambah_kategori', 'categories', (int) $pdo->lastInsertId(), ['nama' => $nama]);
            set_flash('success', 'Kategori ditambahkan.');
        }
        header('Location: /products?tab=kategori');
        exit;
    }

    if ($action === 'toggle_category') {
        $id = (int) ($_POST['id'] ?? 0);
        $pdo->prepare('UPDATE categories SET aktif = 1 - aktif WHERE id = :id')->execute(['id' => $id]);
        $nama = (string) $pdo->query('SELECT nama FROM categories WHERE id = ' . $id)->fetchColumn();
        audit_log('ubah_status_kategori', 'categories', $id, ['nama' => $nama]);
        set_flash('success', 'Status kategori diubah.');
        header('Location: /products?tab=kategori');
        exit;
    }

    if ($action === 'toggle_product') {
        $id = (int) ($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT kode_barang, nama_produk, aktif FROM products WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $prod = $stmt->fetch();
        if (!$prod) {
            set_flash('danger', 'Produk tidak ditemukan.');
            header('Location: /products');
            exit;
        }
        $newAktif = (int) $prod['aktif'] === 1 ? 0 : 1;
        $pdo->prepare('UPDATE products SET aktif = :a, updated_at = NOW() WHERE id = :id')
            ->execute(['a' => $newAktif, 'id' => $id]);
        audit_log($newAktif ? 'aktifkan_produk' : 'nonaktifkan_produk', 'products', $id, [
            'kode_barang' => $prod['kode_barang'],
            'nama_produk' => $prod['nama_produk'],
        ]);
        set_flash('success', 'Produk "' . $prod['nama_produk'] . '" ' . ($newAktif ? 'diaktifkan' : 'dinonaktifkan') . '.');
        header('Location: /products');
        exit;
    }

    if ($action === 'save_product') {
        $id = (int) ($_POST['id'] ?? 0);
        $kode = strtoupper(trim((string) ($_POST['kode_barang'] ?? '')));
        $nama = trim((string) ($_POST['nama_produk'] ?? ''));
        $kategoriId = (int) ($_POST['kategori_id'] ?? 0);
        $harga = round((float) ($_POST['harga'] ?? 0), 2);
        $hargaModal = round((float) ($_POST['harga_modal'] ?? 0), 2);
        $stokMin = max(0, (int) ($_POST['stok_minimum'] ?? 0));
        $stokInput = max(0, (int) ($_POST['stok'] ?? 0));
        $catatanStok = trim((string) ($_POST['catatan_stok'] ?? ''));
        $aktif = !empty($_POST['aktif']) ? 1 : 0;
        $variantsInput = json_decode((string) ($_POST['variants_json'] ?? '[]'), true);
        if (!is_array($variantsInput)) { $variantsInput = []; }

        $errors = [];
        if ($kode === '') { $errors[] = 'Kode barang wajib diisi.'; }
        if ($nama === '') { $errors[] = 'Nama produk wajib diisi.'; }
        if ($harga < 0) { $errors[] = 'Harga jual tidak boleh negatif.'; }
        if ($hargaModal < 0) { $errors[] = 'Harga modal tidak boleh negatif.'; }
        if ($kategoriId > 0) {
            $cek = $pdo->prepare('SELECT id FROM categories WHERE id = :id LIMIT 1');
            $cek->execute(['id' => $kategoriId]);
            if (!$cek->fetch()) { $kategoriId = 0; }
        }
        $dup = $pdo->prepare('SELECT id FROM products WHERE kode_barang = :k AND id <> :id LIMIT 1');
        $dup->execute(['k' => $kode, 'id' => $id]);
        if ($dup->fetch()) { $errors[] = 'Kode barang "' . $kode . '" sudah digunakan produk lain.'; }

        $cleanVariants = [];
        $variantNames = [];
        foreach ($variantsInput as $v) {
            if (!is_array($v)) { continue; }
            $vNama = trim((string) ($v['nama'] ?? ''));
            if ($vNama === '') { continue; }
            $vHarga = round((float) ($v['harga'] ?? 0), 2);
            if ($vHarga < 0) { $errors[] = 'Harga varian "' . $vNama . '" tidak valid.'; }
            $vKey = mb_strtolower($vNama);
            if (isset($variantNames[$vKey])) { $errors[] = 'Nama varian "' . $vNama . '" duplikat.'; continue; }
            $variantNames[$vKey] = true;
            $cleanVariants[] = [
                'id'    => (int) ($v['id'] ?? 0),
                'nama'  => mb_substr($vNama, 0, 100),
                'harga' => $vHarga,
                'aktif' => array_key_exists('aktif', $v) ? (!empty($v['aktif']) ? 1 : 0) : 1,
            ];
        }

        if ($errors) {
            set_flash('danger', implode(' ', $errors));
            header('Location: /products');
            exit;
        }

        $kategoriValue = $kategoriId > 0 ? $kategoriId : null;
        $pdo->beginTransaction();
        try {
            if ($id > 0) {
                $stmt = $pdo->prepare('SELECT * FROM products WHERE id = :id LIMIT 1 FOR UPDATE');
                $stmt->execute(['id' => $id]);
                $old = $stmt->fetch();
                if (!$old) {
                    $pdo->rollBack();
                    set_flash('danger', 'Produk tidak ditemukan.');
                    header('Location: /products');
                    exit;
                }
                $oldStok = (int) $old['stok'];
                $newStok = $stokInput;
                $pdo->prepare(
                    'UPDATE products SET kode_barang = :k, nama_produk = :n, kategori_id = :kat, harga = :h,
                            harga_modal = :hm, stok = :stok, stok_minimum = :smin, aktif = :aktif, updated_at = NOW()
                     WHERE id = :id'
                )->execute([
                    'k' => $kode, 'n' => $nama, 'kat' => $kategoriValue, 'h' => $harga,
                    'hm' => $hargaModal, 'stok' => $newStok, 'smin' => $stokMin, 'aktif' => $aktif, 'id' => $id,
                ]);
                if ($newStok !== $oldStok) {
                    log_stock_movement(
                        $pdo, $id, 'penyesuaian', $newStok - $oldStok, $oldStok,
                        'EDIT-PRODUK', $catatanStok !== '' ? $catatanStok : 'Penyesuaian stok saat edit produk', null, $userId
                    );
                }
                $changes = [];
                if ((string) $old['nama_produk'] !== $nama) { $changes['nama'] = [$old['nama_produk'], $nama]; }
                if ((float) $old['harga'] !== $harga) { $changes['harga'] = [(float) $old['harga'], $harga]; }
                if ((float) $old['harga_modal'] !== $hargaModal) { $changes['harga_modal'] = [(float) $old['harga_modal'], $hargaModal]; }
                if ((int) $old['stok'] !== $newStok) { $changes['stok'] = [$oldStok, $newStok]; }
                if ((int) $old['stok_minimum'] !== $stokMin) { $changes['stok_minimum'] = [(int) $old['stok_minimum'], $stokMin]; }
                if ((int) $old['aktif'] !== $aktif) { $changes['aktif'] = [(int) $old['aktif'], $aktif]; }
                if (($old['kode_barang'] ?? '') !== $kode) { $changes['kode_barang'] = [$old['kode_barang'], $kode]; }
                audit_log('ubah_produk', 'products', $id, [
                    'kode_barang' => $kode,
                    'nama_produk' => $nama,
                    'perubahan'   => $changes,
                ]);

                // Sinkronkan varian
                $keepIds = [];
                foreach ($cleanVariants as $cv) {
                    if ($cv['id'] > 0) {
                        $own = $pdo->prepare('SELECT id FROM product_variants WHERE id = :id AND product_id = :pid LIMIT 1');
                        $own->execute(['id' => $cv['id'], 'pid' => $id]);
                        if ($own->fetch()) {
                            $pdo->prepare('UPDATE product_variants SET nama = :n, harga = :h, aktif = :a WHERE id = :id')
                                ->execute(['n' => $cv['nama'], 'h' => $cv['harga'], 'a' => $cv['aktif'], 'id' => $cv['id']]);
                            $keepIds[] = $cv['id'];
                            continue;
                        }
                    }
                    $pdo->prepare('INSERT INTO product_variants (product_id, nama, harga, aktif) VALUES (:pid, :n, :h, :a)')
                        ->execute(['pid' => $id, 'n' => $cv['nama'], 'h' => $cv['harga'], 'a' => $cv['aktif']]);
                    $keepIds[] = (int) $pdo->lastInsertId();
                }
                if ($keepIds) {
                    $in = implode(',', array_fill(0, count($keepIds), '?'));
                    $pdo->prepare('UPDATE product_variants SET aktif = 0 WHERE product_id = ? AND id NOT IN (' . $in . ')')
                        ->execute(array_merge([$id], $keepIds));
                } else {
                    $pdo->prepare('UPDATE product_variants SET aktif = 0 WHERE product_id = ?')->execute([$id]);
                }
                $message = 'Produk "' . $nama . '" diperbarui.';
            } else {
                $pdo->prepare(
                    'INSERT INTO products (kode_barang, nama_produk, kategori_id, harga, harga_modal, stok, stok_minimum, aktif)
                     VALUES (:k, :n, :kat, :h, :hm, :stok, :smin, :aktif)'
                )->execute([
                    'k' => $kode, 'n' => $nama, 'kat' => $kategoriValue, 'h' => $harga,
                    'hm' => $hargaModal, 'stok' => $stokInput, 'smin' => $stokMin, 'aktif' => $aktif,
                ]);
                $id = (int) $pdo->lastInsertId();
                if ($stokInput > 0) {
                    log_stock_movement(
                        $pdo, $id, 'stok_awal', $stokInput, 0, 'PRODUK-BARU',
                        $catatanStok !== '' ? $catatanStok : 'Stok awal produk baru', null, $userId
                    );
                }
                foreach ($cleanVariants as $cv) {
                    $pdo->prepare('INSERT INTO product_variants (product_id, nama, harga, aktif) VALUES (:pid, :n, :h, :a)')
                        ->execute(['pid' => $id, 'n' => $cv['nama'], 'h' => $cv['harga'], 'a' => $cv['aktif']]);
                }
                audit_log('tambah_produk', 'products', $id, [
                    'kode_barang' => $kode,
                    'nama_produk' => $nama,
                    'harga'       => $harga,
                    'harga_modal' => $hargaModal,
                    'stok'        => $stokInput,
                    'varian'      => count($cleanVariants),
                ]);
                $message = 'Produk "' . $nama . '" ditambahkan.';
            }
            $pdo->commit();
            set_flash('success', $message);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            set_flash('danger', 'Gagal menyimpan produk.');
        }
        header('Location: /products');
        exit;
    }
}

$categories = $pdo->query(
    'SELECT c.*, (SELECT COUNT(*) FROM products p WHERE p.kategori_id = c.id) AS jumlah_produk
     FROM categories c ORDER BY c.nama ASC'
)->fetchAll();

$filterQ = trim((string) ($_GET['q'] ?? ''));
$filterKat = (int) ($_GET['kategori'] ?? 0);
$filterStatus = (string) ($_GET['status'] ?? '');
$where = [];
$params = [];
if ($filterQ !== '') {
    $where[] = '(p.kode_barang LIKE :q OR p.nama_produk LIKE :q)';
    $params['q'] = '%' . $filterQ . '%';
}
if ($filterKat > 0) {
    $where[] = 'p.kategori_id = :kat';
    $params['kat'] = $filterKat;
}
if ($filterStatus === 'aktif') { $where[] = 'p.aktif = 1'; }
elseif ($filterStatus === 'nonaktif') { $where[] = 'p.aktif = 0'; }

$sql = 'SELECT p.*, c.nama AS kategori_nama,
               (SELECT COUNT(*) FROM product_variants v WHERE v.product_id = p.id AND v.aktif = 1) AS jumlah_varian
        FROM products p
        LEFT JOIN categories c ON c.id = p.kategori_id';
if ($where) { $sql .= ' WHERE ' . implode(' AND ', $where); }
$sql .= ' ORDER BY p.aktif DESC, p.nama_produk ASC LIMIT 500';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll();

$variantsByProduct = [];
foreach ($pdo->query('SELECT * FROM product_variants ORDER BY id ASC')->fetchAll() as $v) {
    $variantsByProduct[(int) $v['product_id']][] = [
        'id'    => (int) $v['id'],
        'nama'  => (string) $v['nama'],
        'harga' => (float) $v['harga'],
        'aktif' => (int) $v['aktif'],
    ];
}

$productsJson = [];
foreach ($products as $p) {
    $productsJson[(int) $p['id']] = [
        'id'           => (int) $p['id'],
        'kode_barang'  => (string) $p['kode_barang'],
        'nama_produk'  => (string) $p['nama_produk'],
        'kategori_id'  => $p['kategori_id'] !== null ? (int) $p['kategori_id'] : 0,
        'harga'        => (float) $p['harga'],
        'harga_modal'  => (float) $p['harga_modal'],
        'stok'         => (int) $p['stok'],
        'stok_minimum' => (int) $p['stok_minimum'],
        'aktif'        => (int) $p['aktif'],
        'variants'     => $variantsByProduct[(int) $p['id']] ?? [],
    ];
}

$pageTitle = 'Produk & Kategori';
$activePage = 'products';
include __DIR__ . '/../includes/header.php';
?>

<div class="tabs no-print">
  <a href="/products?tab=produk" class="tab-link <?= $tab === 'produk' ? 'active' : '' ?>">Produk (<?= count($products) ?>)</a>
  <a href="/products?tab=kategori" class="tab-link <?= $tab === 'kategori' ? 'active' : '' ?>">Kategori (<?= count($categories) ?>)</a>
</div>

<?php if ($tab === 'produk'): ?>
  <div class="box no-print">
    <div class="box-body">
      <form method="GET" class="filter-bar">
        <input type="hidden" name="tab" value="produk">
        <div class="form-group" style="flex:1; min-width:200px;">
          <label class="form-label">Cari Produk</label>
          <input type="text" name="q" class="form-control" placeholder="Kode barang / nama produk" value="<?= e($filterQ) ?>">
        </div>
        <div class="form-group">
          <label class="form-label">Kategori</label>
          <select name="kategori" class="form-control">
            <option value="0">Semua Kategori</option>
            <?php foreach ($categories as $c): ?>
              <option value="<?= (int) $c['id'] ?>" <?= $filterKat === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['nama']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label">Status</label>
          <select name="status" class="form-control">
            <option value="">Semua Status</option>
            <option value="aktif" <?= $filterStatus === 'aktif' ? 'selected' : '' ?>>Aktif</option>
            <option value="nonaktif" <?= $filterStatus === 'nonaktif' ? 'selected' : '' ?>>Nonaktif</option>
          </select>
        </div>
        <div class="form-group" style="justify-content:flex-end;">
          <button type="submit" class="btn btn-default">Filter</button>
        </div>
      </form>
    </div>
  </div>

  <div class="box">
    <div class="box-header">
      <div>
        <h2 class="box-title">Daftar Produk</h2>
        <div class="box-subtitle">Kelola produk, harga, varian, dan status aktif</div>
      </div>
      <button type="button" class="btn btn-primary no-print" onclick="openProductModal(0)">+ Tambah Produk</button>
    </div>
    <div class="box-body flush">
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Kode</th>
              <th>Nama Produk</th>
              <th>Kategori</th>
              <th class="text-right">Harga Jual</th>
              <th class="text-right">Harga Modal</th>
              <th class="text-right">Stok</th>
              <th>Varian</th>
              <th>Status</th>
              <th class="text-right no-print">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$products): ?>
              <tr><td colspan="9"><div class="empty-state"><strong>Belum ada produk</strong>Klik "Tambah Produk" untuk mulai menambahkan barang.</div></td></tr>
            <?php endif; ?>
            <?php foreach ($products as $p): ?>
              <tr>
                <td class="nowrap"><strong><?= e($p['kode_barang']) ?></strong></td>
                <td><?= e($p['nama_produk']) ?></td>
                <td><?= e($p['kategori_nama'] ?? '-') ?></td>
                <td class="text-right nowrap"><?= e(format_rupiah((float) $p['harga'])) ?></td>
                <td class="text-right nowrap"><?= e(format_rupiah((float) $p['harga_modal'])) ?></td>
                <td class="text-right">
                  <span class="<?= (int) $p['stok'] <= 0 ? 'stok-habis' : ((int) $p['stok'] <= (int) $p['stok_minimum'] ? 'stok-tipis' : 'stok-aman') ?>">
                    <?= (int) $p['stok'] ?>
                  </span>
                  <div class="form-hint">min <?= (int) $p['stok_minimum'] ?></div>
                </td>
                <td><?= (int) $p['jumlah_varian'] > 0 ? (int) $p['jumlah_varian'] . ' varian' : '-' ?></td>
                <td><span class="badge <?= (int) $p['aktif'] === 1 ? 'badge-green' : 'badge-gray' ?>"><?= (int) $p['aktif'] === 1 ? 'Aktif' : 'Nonaktif' ?></span></td>
                <td class="text-right nowrap no-print">
                  <div class="action-group" style="justify-content:flex-end;">
                    <button type="button" class="btn btn-default btn-sm" onclick="openProductModal(<?= (int) $p['id'] ?>)">Edit</button>
                    <form method="POST" action="/products/" style="display:inline;" onsubmit="return confirm('<?= (int) $p['aktif'] === 1 ? 'Nonaktifkan' : 'Aktifkan' ?> produk ini?')">
                      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                      <input type="hidden" name="action" value="toggle_product">
                      <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
                      <button type="submit" class="btn btn-<?= (int) $p['aktif'] === 1 ? 'danger' : 'success' ?> btn-sm"><?= (int) $p['aktif'] === 1 ? 'Nonaktifkan' : 'Aktifkan' ?></button>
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

  <!-- Modal Produk -->
  <div class="modal-backdrop" id="productModal">
    <div class="modal modal-lg">
      <div class="modal-header">
        <h3 class="modal-title" id="productModalTitle">Tambah Produk</h3>
        <button type="button" class="modal-close" onclick="closeModal('productModal')">&times;</button>
      </div>
      <form method="POST" action="/products/" id="productForm" onsubmit="prepareProductForm()">
        <div class="modal-body">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="save_product">
          <input type="hidden" name="id" id="pf_id" value="0">
          <input type="hidden" name="variants_json" id="pf_variants_json" value="[]">

          <div class="form-row">
            <div class="form-group">
              <label class="form-label" for="pf_kode">Kode Barang / Barcode <span class="text-danger">*</span></label>
              <input type="text" id="pf_kode" name="kode_barang" class="form-control" maxlength="50" required style="text-transform:uppercase;">
            </div>
            <div class="form-group">
              <label class="form-label" for="pf_kategori">Kategori</label>
              <select id="pf_kategori" name="kategori_id" class="form-control">
                <option value="0">Tanpa Kategori</option>
                <?php foreach ($categories as $c): ?>
                  <option value="<?= (int) $c['id'] ?>"><?= e($c['nama']) ?><?= (int) $c['aktif'] === 0 ? ' (nonaktif)' : '' ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>
          <div class="form-group">
            <label class="form-label" for="pf_nama">Nama Produk <span class="text-danger">*</span></label>
            <input type="text" id="pf_nama" name="nama_produk" class="form-control" maxlength="150" required>
          </div>
          <div class="form-row-3">
            <div class="form-group">
              <label class="form-label" for="pf_harga">Harga Jual (Rp) <span class="text-danger">*</span></label>
              <input type="number" id="pf_harga" name="harga" class="form-control" min="0" step="100" required>
            </div>
            <div class="form-group">
              <label class="form-label" for="pf_modal">Harga Modal (Rp)</label>
              <input type="number" id="pf_modal" name="harga_modal" class="form-control" min="0" step="100" value="0">
            </div>
            <div class="form-group">
              <label class="form-label" for="pf_smin">Stok Minimum</label>
              <input type="number" id="pf_smin" name="stok_minimum" class="form-control" min="0" step="1" value="<?= (int) setting('low_stock_default', '10') ?>">
            </div>
          </div>
          <div class="form-row">
            <div class="form-group">
              <label class="form-label" for="pf_stok">Stok</label>
              <input type="number" id="pf_stok" name="stok" class="form-control" min="0" step="1" value="0">
              <div class="form-hint" id="pf_stok_hint">Stok awal produk baru.</div>
            </div>
            <div class="form-group">
              <label class="form-label" for="pf_catatan_stok">Catatan Perubahan Stok</label>
              <input type="text" id="pf_catatan_stok" name="catatan_stok" class="form-control" maxlength="255" placeholder="Wajib jika mengubah stok (opsional)">
            </div>
          </div>
          <label class="checkbox-line" style="margin-bottom:12px;">
            <input type="checkbox" id="pf_aktif" name="aktif" value="1" checked>
            <span>Produk aktif (tampil di kasir)</span>
          </label>

          <div class="box" style="margin-bottom:0;">
            <div class="box-header">
              <div>
                <h3 class="box-title" style="font-size:14px;">Varian Produk (opsional)</h3>
                <div class="box-subtitle">Contoh: Ukuran (Kecil/Besar) atau Rasa. Jika ada varian, harga & pemilihan varian dilakukan di kasir.</div>
              </div>
              <button type="button" class="btn btn-default btn-sm" onclick="addVariantRow()">+ Varian</button>
            </div>
            <div class="box-body">
              <div id="variantRows"></div>
              <div class="form-hint" id="variantEmpty">Belum ada varian.</div>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-default" onclick="closeModal('productModal')">Batal</button>
          <button type="submit" class="btn btn-primary">Simpan Produk</button>
        </div>
      </form>
    </div>
  </div>

<script>
const PRODUCTS_DATA = <?= json_encode($productsJson, JSON_UNESCAPED_UNICODE) ?>;
let variantCounter = 0;

function openProductModal(id) {
  const p = id > 0 ? PRODUCTS_DATA[id] : null;
  document.getElementById('productModalTitle').textContent = p ? 'Edit Produk' : 'Tambah Produk';
  document.getElementById('pf_id').value = p ? p.id : 0;
  document.getElementById('pf_kode').value = p ? p.kode_barang : '';
  document.getElementById('pf_nama').value = p ? p.nama_produk : '';
  document.getElementById('pf_kategori').value = p ? String(p.kategori_id) : '0';
  document.getElementById('pf_harga').value = p ? p.harga : '';
  document.getElementById('pf_modal').value = p ? p.harga_modal : 0;
  document.getElementById('pf_smin').value = p ? p.stok_minimum : <?= (int) setting('low_stock_default', '10') ?>;
  document.getElementById('pf_stok').value = p ? p.stok : 0;
  document.getElementById('pf_catatan_stok').value = '';
  document.getElementById('pf_aktif').checked = p ? p.aktif === 1 : true;
  document.getElementById('pf_stok_hint').textContent = p
    ? 'Mengubah stok di sini akan dicatat sebagai penyesuaian stok. Untuk opname massal gunakan menu Stok & Opname.'
    : 'Stok awal produk baru.';
  document.getElementById('variantRows').innerHTML = '';
  if (p && p.variants) {
    p.variants.forEach((v) => addVariantRow(v));
  }
  refreshVariantEmpty();
  openModal('productModal');
}

function addVariantRow(v) {
  variantCounter++;
  const idx = variantCounter;
  const wrap = document.getElementById('variantRows');
  const div = document.createElement('div');
  div.className = 'variant-row';
  div.dataset.vid = v && v.id ? v.id : 0;
  div.innerHTML =
    '<input type="text" class="form-control v-nama" placeholder="Nama varian" maxlength="100" value="' + escapeHtml(v && v.nama ? v.nama : '') + '">' +
    '<input type="number" class="form-control v-harga" min="0" step="100" placeholder="Harga" value="' + (v && v.harga != null ? v.harga : '') + '">' +
    '<label class="checkbox-line" style="margin:0; white-space:nowrap;"><input type="checkbox" class="v-aktif" ' + (!v || v.aktif !== 0 ? 'checked' : '') + '><span>Aktif</span></label>' +
    '<button type="button" class="btn-remove" title="Hapus baris" onclick="this.closest(\'.variant-row\').remove(); refreshVariantEmpty();">&times;</button>';
  wrap.appendChild(div);
  refreshVariantEmpty();
}

function refreshVariantEmpty() {
  const rows = document.querySelectorAll('#variantRows .variant-row');
  document.getElementById('variantEmpty').style.display = rows.length ? 'none' : 'block';
}

function prepareProductForm() {
  const out = [];
  document.querySelectorAll('#variantRows .variant-row').forEach((row) => {
    const nama = row.querySelector('.v-nama').value.trim();
    const hargaRaw = row.querySelector('.v-harga').value;
    const harga = parseFloat(hargaRaw);
    if (nama === '' && !hargaRaw) return;
    out.push({
      id: parseInt(row.dataset.vid || '0', 10) || 0,
      nama: nama,
      harga: isNaN(harga) ? 0 : harga,
      aktif: row.querySelector('.v-aktif').checked ? 1 : 0
    });
  });
  document.getElementById('pf_variants_json').value = JSON.stringify(out);
}
</script>

<?php else: ?>
  <div class="grid-2">
    <div class="box">
      <div class="box-header">
        <div>
          <h2 class="box-title">Daftar Kategori</h2>
          <div class="box-subtitle">Kategori membantu pencarian produk di kasir</div>
        </div>
      </div>
      <div class="box-body flush">
        <div class="table-wrap">
          <table>
            <thead>
              <tr><th>Nama Kategori</th><th class="text-right">Produk</th><th>Status</th><th class="text-right">Aksi</th></tr>
            </thead>
            <tbody>
              <?php if (!$categories): ?>
                <tr><td colspan="4"><div class="empty-state"><strong>Belum ada kategori</strong>Tambahkan kategori di form samping.</div></td></tr>
              <?php endif; ?>
              <?php foreach ($categories as $c): ?>
                <tr>
                  <td><strong><?= e($c['nama']) ?></strong></td>
                  <td class="text-right"><?= (int) $c['jumlah_produk'] ?></td>
                  <td><span class="badge <?= (int) $c['aktif'] === 1 ? 'badge-green' : 'badge-gray' ?>"><?= (int) $c['aktif'] === 1 ? 'Aktif' : 'Nonaktif' ?></span></td>
                  <td class="text-right nowrap">
                    <div class="action-group" style="justify-content:flex-end;">
                      <button type="button" class="btn btn-default btn-sm" onclick="editCategory(<?= (int) $c['id'] ?>, <?= e(json_encode($c['nama'])) ?>, <?= (int) $c['aktif'] ?>)">Edit</button>
                      <form method="POST" action="/products/?tab=kategori" style="display:inline;">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="toggle_category">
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

    <div class="box">
      <div class="box-header">
        <h2 class="box-title" id="catFormTitle">Tambah Kategori</h2>
      </div>
      <div class="box-body">
        <form method="POST" action="/products/?tab=kategori">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="save_category">
          <input type="hidden" name="id" id="cat_id" value="0">
          <div class="form-group">
            <label class="form-label" for="cat_nama">Nama Kategori <span class="text-danger">*</span></label>
            <input type="text" id="cat_nama" name="nama" class="form-control" maxlength="100" required>
          </div>
          <div class="form-group">
            <label class="checkbox-line">
              <input type="checkbox" id="cat_aktif" name="aktif" value="1" checked>
              <span>Aktif</span>
            </label>
          </div>
          <div class="action-group">
            <button type="submit" class="btn btn-primary">Simpan Kategori</button>
            <button type="button" class="btn btn-default" onclick="resetCategoryForm()">Batal Edit</button>
          </div>
        </form>
      </div>
    </div>
  </div>
  <script>
  function editCategory(id, nama, aktif) {
    document.getElementById('catFormTitle').textContent = 'Edit Kategori';
    document.getElementById('cat_id').value = id;
    document.getElementById('cat_nama').value = nama;
    document.getElementById('cat_aktif').checked = aktif === 1;
    document.getElementById('cat_nama').focus();
  }
  function resetCategoryForm() {
    document.getElementById('catFormTitle').textContent = 'Tambah Kategori';
    document.getElementById('cat_id').value = 0;
    document.getElementById('cat_nama').value = '';
    document.getElementById('cat_aktif').checked = true;
  }
  </script>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
