<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_can('purchases');

$pdo = get_db();
$user = current_user();
$userId = (int) $user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        set_flash('danger', 'Token keamanan tidak valid.');
        header('Location: /pembelian');
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'create') {
        $supplierId = (int) ($_POST['supplier_id'] ?? 0);
        $tanggal = trim((string) ($_POST['tanggal'] ?? date('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) { $tanggal = date('Y-m-d'); }
        $catatan = trim((string) ($_POST['catatan'] ?? ''));
        $items = json_decode((string) ($_POST['items_json'] ?? '[]'), true);
        if (!is_array($items)) { $items = []; }

        $errors = [];
        if ($supplierId > 0) {
            $cek = $pdo->prepare('SELECT id FROM suppliers WHERE id = :id LIMIT 1');
            $cek->execute(['id' => $supplierId]);
            if (!$cek->fetch()) { $errors[] = 'Supplier tidak ditemukan.'; }
        } else {
            $supplierId = 0;
        }
        $clean = [];
        foreach ($items as $it) {
            if (!is_array($it)) { continue; }
            $pid = (int) ($it['product_id'] ?? 0);
            $qty = (int) ($it['jumlah'] ?? 0);
            $harga = round((float) ($it['harga_modal'] ?? 0), 2);
            if ($pid <= 0 && $qty <= 0) { continue; }
            if ($pid <= 0) { $errors[] = 'Pilih produk untuk setiap baris item.'; continue; }
            if ($qty <= 0) { $errors[] = 'Jumlah item harus lebih dari 0.'; continue; }
            if ($harga < 0) { $errors[] = 'Harga modal tidak boleh negatif.'; continue; }
            $clean[] = ['product_id' => $pid, 'jumlah' => $qty, 'harga_modal' => $harga];
        }
        if (!$clean) { $errors[] = 'Tambahkan minimal satu item pembelian.'; }
        if ($errors) {
            set_flash('danger', implode(' ', $errors));
            header('Location: /pembelian');
            exit;
        }
        $pdo->beginTransaction();
        try {
            $kode = 'PO-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(2)));
            $total = 0.0;
            $resolved = [];
            $selProd = $pdo->prepare('SELECT id, kode_barang, nama_produk FROM products WHERE id = :id');
            foreach ($clean as $c) {
                $selProd->execute(['id' => $c['product_id']]);
                $prod = $selProd->fetch();
                if (!$prod) { throw new RuntimeException('Produk tidak ditemukan.'); }
                $sub = round($c['jumlah'] * $c['harga_modal'], 2);
                $total += $sub;
                $resolved[] = [
                    'product_id' => (int) $prod['id'],
                    'nama_produk' => (string) $prod['nama_produk'],
                    'jumlah' => $c['jumlah'],
                    'harga_modal' => $c['harga_modal'],
                    'subtotal' => $sub,
                ];
            }
            $branchId = !empty($user['branch_id']) ? (int) $user['branch_id'] : null;
            $pdo->prepare(
                'INSERT INTO purchases (kode_purchase, supplier_id, user_id, branch_id, tanggal, status, total, catatan)
                 VALUES (:k, :sid, :uid, :bid, :tgl, :status, :total, :catatan)'
            )->execute([
                'k' => $kode,
                'sid' => $supplierId > 0 ? $supplierId : null,
                'uid' => $userId,
                'bid' => $branchId,
                'tgl' => $tanggal,
                'status' => 'draft',
                'total' => round($total, 2),
                'catatan' => $catatan !== '' ? mb_substr($catatan, 0, 255) : null,
            ]);
            $purchaseId = (int) $pdo->lastInsertId();
            $ins = $pdo->prepare(
                'INSERT INTO purchase_items (purchase_id, product_id, nama_produk, jumlah, harga_modal, subtotal)
                 VALUES (:pid, :prod, :nama, :jml, :hm, :sub)'
            );
            foreach ($resolved as $r) {
                $ins->execute([
                    'pid' => $purchaseId, 'prod' => $r['product_id'], 'nama' => $r['nama_produk'],
                    'jml' => $r['jumlah'], 'hm' => $r['harga_modal'], 'sub' => $r['subtotal'],
                ]);
            }
            audit_log('buat_pembelian', 'purchases', $purchaseId, ['kode_purchase' => $kode, 'total' => round($total, 2), 'items' => count($resolved)]);
            $pdo->commit();
            set_flash('success', 'Purchase order ' . $kode . ' dibuat (status draft). Terima barang untuk menambah stok.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            set_flash('danger', $e instanceof RuntimeException ? $e->getMessage() : 'Gagal membuat purchase order.');
        }
        header('Location: /pembelian');
        exit;
    }

    if ($action === 'receive') {
        $id = (int) ($_POST['id'] ?? 0);
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT * FROM purchases WHERE id = :id LIMIT 1 FOR UPDATE');
            $stmt->execute(['id' => $id]);
            $po = $stmt->fetch();
            if (!$po) { throw new RuntimeException('Purchase order tidak ditemukan.'); }
            if ($po['status'] !== 'draft') { throw new RuntimeException('Hanya pembelian berstatus draft yang bisa diterima.'); }
            $itemsStmt = $pdo->prepare('SELECT * FROM purchase_items WHERE purchase_id = :id ORDER BY id ASC');
            $itemsStmt->execute(['id' => $id]);
            $items = $itemsStmt->fetchAll();
            if (!$items) { throw new RuntimeException('Purchase order tidak memiliki item.'); }

            $supplierNama = '';
            if (!empty($po['supplier_id'])) {
                $ss = $pdo->prepare('SELECT nama FROM suppliers WHERE id = :id');
                $ss->execute(['id' => (int) $po['supplier_id']]);
                $supplierNama = (string) ($ss->fetchColumn() ?: '');
            }

            foreach ($items as $it) {
                $pid = (int) ($it['product_id'] ?? 0);
                if ($pid <= 0) { continue; }
                $ps = $pdo->prepare('SELECT id, stok FROM products WHERE id = :id LIMIT 1 FOR UPDATE');
                $ps->execute(['id' => $pid]);
                $prod = $ps->fetch();
                if (!$prod) { continue; }
                $before = (int) $prod['stok'];
                $qty = (int) $it['jumlah'];
                $after = $before + $qty;
                $hargaModal = (float) $it['harga_modal'];
                if ($hargaModal > 0) {
                    $pdo->prepare('UPDATE products SET stok = :s, harga_modal = :hm, updated_at = NOW() WHERE id = :id')
                        ->execute(['s' => $after, 'hm' => $hargaModal, 'id' => $pid]);
                } else {
                    $pdo->prepare('UPDATE products SET stok = :s, updated_at = NOW() WHERE id = :id')
                        ->execute(['s' => $after, 'id' => $pid]);
                }
                log_stock_movement(
                    $pdo, $pid, 'pembelian', $qty, $before,
                    (string) $po['kode_purchase'],
                    'Penerimaan barang' . ($supplierNama !== '' ? ' dari ' . $supplierNama : ''),
                    null, $userId
                );
            }
            $pdo->prepare("UPDATE purchases SET status = 'diterima', received_at = NOW(), received_by = :by WHERE id = :id")
                ->execute(['by' => $userId, 'id' => $id]);
            audit_log('terima_pembelian', 'purchases', $id, ['kode_purchase' => $po['kode_purchase'], 'items' => count($items), 'total' => (float) $po['total']]);
            $pdo->commit();
            set_flash('success', 'Barang dari ' . $po['kode_purchase'] . ' diterima. Stok produk telah bertambah.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            set_flash('danger', $e instanceof RuntimeException ? $e->getMessage() : 'Gagal menerima pembelian.');
        }
        header('Location: /pembelian');
        exit;
    }

    if ($action === 'cancel') {
        $id = (int) ($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT kode_purchase, status FROM purchases WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $po = $stmt->fetch();
        if (!$po || $po['status'] !== 'draft') {
            set_flash('danger', 'Hanya pembelian draft yang bisa dibatalkan.');
            header('Location: /pembelian');
            exit;
        }
        $pdo->prepare("UPDATE purchases SET status = 'dibatalkan' WHERE id = :id")->execute(['id' => $id]);
        audit_log('batalkan_pembelian', 'purchases', $id, ['kode_purchase' => $po['kode_purchase']]);
        set_flash('success', 'Purchase order ' . $po['kode_purchase'] . ' dibatalkan.');
        header('Location: /pembelian');
        exit;
    }
}

$suppliers = $pdo->query('SELECT id, nama FROM suppliers WHERE aktif = 1 ORDER BY nama ASC')->fetchAll();

$products = $pdo->query(
    'SELECT id, kode_barang, nama_produk, harga_modal, stok FROM products WHERE aktif = 1 ORDER BY nama_produk ASC'
)->fetchAll();
$productMap = [];
foreach ($products as $p) {
    $productMap[(int) $p['id']] = [
        'id' => (int) $p['id'],
        'kode_barang' => (string) $p['kode_barang'],
        'nama_produk' => (string) $p['nama_produk'],
        'harga_modal' => (float) $p['harga_modal'],
        'stok' => (int) $p['stok'],
    ];
}

$filterStatus = trim((string) ($_GET['status'] ?? ''));
$sql = 'SELECT pu.*, s.nama AS supplier_nama, u.nama_lengkap AS user_nama,
               (SELECT COUNT(*) FROM purchase_items pi WHERE pi.purchase_id = pu.id) AS jumlah_item
        FROM purchases pu
        LEFT JOIN suppliers s ON s.id = pu.supplier_id
        LEFT JOIN users u ON u.id = pu.user_id';
$params = [];
if (in_array($filterStatus, ['draft', 'diterima', 'dibatalkan'], true)) {
    $sql .= ' WHERE pu.status = :status';
    $params['status'] = $filterStatus;
}
$sql .= ' ORDER BY pu.id DESC LIMIT 100';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$purchases = $stmt->fetchAll();

$itemsByPurchase = [];
if ($purchases) {
    $ids = array_map(static fn($p) => (int) $p['id'], $purchases);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare('SELECT purchase_id, product_id, nama_produk, jumlah, harga_modal, subtotal FROM purchase_items WHERE purchase_id IN (' . $in . ') ORDER BY id ASC');
    $st->execute($ids);
    foreach ($st->fetchAll() as $it) {
        $itemsByPurchase[(int) $it['purchase_id']][] = [
            'nama_produk' => (string) $it['nama_produk'],
            'jumlah' => (int) $it['jumlah'],
            'harga_modal' => (float) $it['harga_modal'],
            'subtotal' => (float) $it['subtotal'],
        ];
    }
}

$purchasesJson = [];
foreach ($purchases as $po) {
    $purchasesJson[(int) $po['id']] = [
        'id' => (int) $po['id'],
        'kode_purchase' => (string) $po['kode_purchase'],
        'tanggal' => date('d/m/Y', strtotime((string) $po['tanggal']) ?: time()),
        'supplier' => (string) ($po['supplier_nama'] ?? '-'),
        'status' => (string) $po['status'],
        'total' => (float) $po['total'],
        'catatan' => (string) ($po['catatan'] ?? ''),
        'items' => $itemsByPurchase[(int) $po['id']] ?? [],
    ];
}

$statusBadge = static fn(string $s): string => match ($s) {
    'diterima' => 'badge-green',
    'dibatalkan' => 'badge-red',
    default => 'badge-gray',
};

$pageTitle = 'Pembelian';
$activePage = 'pembelian';
include __DIR__ . '/../includes/header.php';
?>

<div class="box">
  <div class="box-header">
    <div>
      <h2 class="box-title">Purchase Order / Pembelian Barang</h2>
      <div class="box-subtitle">Buat PO ke supplier, lalu terima barang agar stok bertambah otomatis</div>
    </div>
    <button type="button" class="btn btn-primary" onclick="openCreateModal()">+ Buat Pembelian</button>
  </div>
  <div class="box-body">
    <form method="GET" class="filter-bar" style="margin-bottom:0;">
      <div class="form-group">
        <label class="form-label">Status</label>
        <select name="status" class="form-control">
          <option value="">Semua Status</option>
          <option value="draft" <?= $filterStatus === 'draft' ? 'selected' : '' ?>>Draft</option>
          <option value="diterima" <?= $filterStatus === 'diterima' ? 'selected' : '' ?>>Diterima</option>
          <option value="dibatalkan" <?= $filterStatus === 'dibatalkan' ? 'selected' : '' ?>>Dibatalkan</option>
        </select>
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
            <th>Tanggal</th>
            <th>Kode PO</th>
            <th>Supplier</th>
            <th class="text-right">Item</th>
            <th class="text-right">Total</th>
            <th>Status</th>
            <th>Dibuat Oleh</th>
            <th class="text-right">Aksi</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$purchases): ?>
            <tr><td colspan="8"><div class="empty-state"><strong>Belum ada pembelian</strong>Klik "Buat Pembelian" untuk mencatat pembelian dari supplier.</div></td></tr>
          <?php endif; ?>
          <?php foreach ($purchases as $po): ?>
            <tr>
              <td class="nowrap"><?= e(format_tanggal_saja((string) $po['tanggal'])) ?></td>
              <td class="nowrap"><strong><?= e($po['kode_purchase']) ?></strong></td>
              <td><?= e($po['supplier_nama'] ?? '-') ?></td>
              <td class="text-right"><?= (int) $po['jumlah_item'] ?></td>
              <td class="text-right nowrap"><strong><?= e(format_rupiah((float) $po['total'])) ?></strong></td>
              <td><span class="badge <?= $statusBadge((string) $po['status']) ?>"><?= e(ucfirst((string) $po['status'])) ?></span></td>
              <td><?= e($po['user_nama']) ?></td>
              <td class="text-right nowrap">
                <div class="action-group" style="justify-content:flex-end;">
                  <button type="button" class="btn btn-default btn-sm" onclick="viewPurchase(<?= (int) $po['id'] ?>)">Detail</button>
                  <?php if ($po['status'] === 'draft'): ?>
                    <form method="POST" action="/pembelian/" style="display:inline;" onsubmit="return confirm('Terima barang dari PO ini? Stok produk akan bertambah.')">
                      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                      <input type="hidden" name="action" value="receive">
                      <input type="hidden" name="id" value="<?= (int) $po['id'] ?>">
                      <button type="submit" class="btn btn-success btn-sm">Terima Barang</button>
                    </form>
                    <form method="POST" action="/pembelian/" style="display:inline;" onsubmit="return confirm('Batalkan purchase order draft ini?')">
                      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                      <input type="hidden" name="action" value="cancel">
                      <input type="hidden" name="id" value="<?= (int) $po['id'] ?>">
                      <button type="submit" class="btn btn-danger btn-sm">Batalkan</button>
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

<!-- Modal Buat PO -->
<div class="modal-backdrop" id="createModal">
  <div class="modal modal-xl">
    <div class="modal-header">
      <h3 class="modal-title">Buat Purchase Order</h3>
      <button type="button" class="modal-close" onclick="closeModal('createModal')">&times;</button>
    </div>
    <form method="POST" action="/pembelian/" onsubmit="preparePoForm()">
      <div class="modal-body">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="create">
        <input type="hidden" name="items_json" id="po_items_json" value="[]">
        <div class="form-row-3">
          <div class="form-group">
            <label class="form-label" for="po_supplier">Supplier</label>
            <select id="po_supplier" name="supplier_id" class="form-control">
              <option value="0">Tanpa Supplier</option>
              <?php foreach ($suppliers as $s): ?>
                <option value="<?= (int) $s['id'] ?>"><?= e($s['nama']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group">
            <label class="form-label" for="po_tanggal">Tanggal Pembelian</label>
            <input type="date" id="po_tanggal" name="tanggal" class="form-control" value="<?= e(date('Y-m-d')) ?>">
          </div>
          <div class="form-group">
            <label class="form-label" for="po_catatan">Catatan</label>
            <input type="text" id="po_catatan" name="catatan" class="form-control" maxlength="255" placeholder="No. faktur / keterangan">
          </div>
        </div>

        <div class="box" style="margin-bottom:0;">
          <div class="box-header">
            <h3 class="box-title" style="font-size:14px;">Item Pembelian</h3>
            <button type="button" class="btn btn-default btn-sm" onclick="addPoRow()">+ Tambah Item</button>
          </div>
          <div class="box-body">
            <div id="poRows"></div>
            <div class="form-hint" id="poEmpty">Belum ada item. Klik "+ Tambah Item".</div>
          </div>
          <div class="box-body" style="border-top:1px solid var(--border); text-align:right;">
            Total PO: <strong id="poTotalPreview" style="font-size:18px;">Rp 0</strong>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-default" onclick="closeModal('createModal')">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan sebagai Draft</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Detail PO -->
<div class="modal-backdrop" id="detailModal">
  <div class="modal">
    <div class="modal-header">
      <h3 class="modal-title" id="detailTitle">Detail Pembelian</h3>
      <button type="button" class="modal-close" onclick="closeModal('detailModal')">&times;</button>
    </div>
    <div class="modal-body" id="detailBody"></div>
    <div class="modal-footer">
      <button type="button" class="btn btn-default" onclick="closeModal('detailModal')">Tutup</button>
    </div>
  </div>
</div>

<script>
const PRODUCT_MAP = <?= json_encode($productMap, JSON_UNESCAPED_UNICODE) ?>;
const PURCHASES_DATA = <?= json_encode($purchasesJson, JSON_UNESCAPED_UNICODE) ?>;

function openCreateModal() {
  document.getElementById('po_supplier').value = '0';
  document.getElementById('po_catatan').value = '';
  document.getElementById('poRows').innerHTML = '';
  addPoRow();
  openModal('createModal');
}

function productOptions(selectedId) {
  let html = '<option value="0">-- Pilih Produk --</option>';
  Object.values(PRODUCT_MAP).forEach((p) => {
    html += '<option value="' + p.id + '" ' + (p.id === selectedId ? 'selected' : '') + '>' +
      escapeHtml(p.nama_produk) + ' (' + escapeHtml(p.kode_barang) + ') · stok ' + p.stok + '</option>';
  });
  return html;
}

function addPoRow() {
  const div = document.createElement('div');
  div.className = 'po-row';
  div.style.cssText = 'display:grid; grid-template-columns: 1fr 90px 140px 110px 34px; gap:8px; margin-bottom:8px; align-items:center;';
  div.innerHTML =
    '<select class="form-control po-prod" onchange="onPoProductChange(this)">' + productOptions(0) + '</select>' +
    '<input type="number" class="form-control po-qty" min="1" step="1" value="1" placeholder="Qty" oninput="updatePoTotal()">' +
    '<input type="number" class="form-control po-harga" min="0" step="100" value="0" placeholder="Harga modal" oninput="updatePoTotal()">' +
    '<div class="po-sub text-right" style="font-weight:600;">Rp 0</div>' +
    '<button type="button" class="btn-remove" onclick="this.closest(\'.po-row\').remove(); updatePoTotal();">&times;</button>';
  document.getElementById('poRows').appendChild(div);
  updatePoTotal();
}

function onPoProductChange(sel) {
  const pid = parseInt(sel.value, 10) || 0;
  const row = sel.closest('.po-row');
  if (pid > 0 && PRODUCT_MAP[pid]) {
    row.querySelector('.po-harga').value = PRODUCT_MAP[pid].harga_modal || 0;
  }
  updatePoTotal();
}

function collectPoRows() {
  const out = [];
  document.querySelectorAll('#poRows .po-row').forEach((row) => {
    const pid = parseInt(row.querySelector('.po-prod').value, 10) || 0;
    const qty = parseInt(row.querySelector('.po-qty').value, 10) || 0;
    const harga = parseFloat(row.querySelector('.po-harga').value) || 0;
    const sub = qty * harga;
    row.querySelector('.po-sub').textContent = formatRupiah(sub);
    if (pid > 0 && qty > 0) {
      out.push({ product_id: pid, jumlah: qty, harga_modal: harga });
    }
  });
  return out;
}

function updatePoTotal() {
  const items = collectPoRows();
  const total = items.reduce((s, i) => s + i.jumlah * i.harga_modal, 0);
  document.getElementById('poTotalPreview').textContent = formatRupiah(total);
}

function preparePoForm() {
  document.getElementById('po_items_json').value = JSON.stringify(collectPoRows());
}

function viewPurchase(id) {
  const po = PURCHASES_DATA[id];
  if (!po) return;
  document.getElementById('detailTitle').textContent = 'Detail ' + po.kode_purchase;
  let html = '<table class="table-compact"><tbody>' +
    '<tr><th>Kode PO</th><td>' + escapeHtml(po.kode_purchase) + '</td></tr>' +
    '<tr><th>Tanggal</th><td>' + escapeHtml(po.tanggal) + '</td></tr>' +
    '<tr><th>Supplier</th><td>' + escapeHtml(po.supplier) + '</td></tr>' +
    '<tr><th>Status</th><td>' + escapeHtml(po.status.toUpperCase()) + '</td></tr>' +
    (po.catatan ? '<tr><th>Catatan</th><td>' + escapeHtml(po.catatan) + '</td></tr>' : '') +
    '</tbody></table>';
  html += '<h4 style="margin:14px 0 8px;">Item</h4><div class="table-wrap"><table class="table-compact"><thead><tr><th>Produk</th><th class="text-right">Qty</th><th class="text-right">Harga Modal</th><th class="text-right">Subtotal</th></tr></thead><tbody>';
  po.items.forEach((it) => {
    html += '<tr><td>' + escapeHtml(it.nama_produk) + '</td><td class="text-right">' + it.jumlah + '</td><td class="text-right">' + formatRupiah(it.harga_modal) + '</td><td class="text-right">' + formatRupiah(it.subtotal) + '</td></tr>';
  });
  html += '</tbody><tfoot><tr><th colspan="3" class="text-right">Total</th><th class="text-right">' + formatRupiah(po.total) + '</th></tr></tfoot></table></div>';
  document.getElementById('detailBody').innerHTML = html;
  openModal('detailModal');
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
