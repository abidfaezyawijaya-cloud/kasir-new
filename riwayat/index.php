<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_can('riwayat');

$pdo = get_db();
$user = current_user();
$isKasir = ($user['role'] ?? '') === 'kasir';

$dari = trim((string) ($_GET['dari'] ?? date('Y-m-01')));
$sampai = trim((string) ($_GET['sampai'] ?? date('Y-m-d')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dari)) { $dari = date('Y-m-01'); }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $sampai)) { $sampai = date('Y-m-d'); }
$q = trim((string) ($_GET['q'] ?? ''));
$statusFilter = trim((string) ($_GET['status'] ?? ''));
if (!in_array($statusFilter, ['', 'selesai', 'void', 'retur'], true)) { $statusFilter = ''; }
$kasirFilter = (int) ($_GET['kasir'] ?? 0);
$branchFilter = (int) ($_GET['cabang'] ?? 0);

$branches = accessible_branches();

$where = ['DATE(t.tanggal_transaksi) BETWEEN :dari AND :sampai'];
$params = ['dari' => $dari, 'sampai' => $sampai];

if ($isKasir) {
    $where[] = 't.user_id = :self_uid';
    $params['self_uid'] = (int) $user['id'];
} elseif ($kasirFilter > 0) {
    $where[] = 't.user_id = :uid';
    $params['uid'] = $kasirFilter;
}
if ($branchFilter > 0) {
    $where[] = 't.branch_id = :bid';
    $params['bid'] = $branchFilter;
} elseif (!$isKasir && !can('all_branches') && !empty($user['branch_id'])) {
    $where[] = 't.branch_id = :bid';
    $params['bid'] = (int) $user['branch_id'];
}
if ($statusFilter !== '') {
    $where[] = 't.status = :status';
    $params['status'] = $statusFilter;
}
if ($q !== '') {
    $where[] = '(t.kode_transaksi LIKE :q OR u.nama_lengkap LIKE :q OR c.nama LIKE :q OR t.catatan LIKE :q)';
    $params['q'] = '%' . $q . '%';
}

$sql = 'SELECT t.id, t.kode_transaksi, t.tanggal_transaksi, t.subtotal, t.total_belanja, t.uang_bayar, t.kembalian,
               t.metode_bayar, t.status, t.is_offline, t.void_type, t.void_reason, t.catatan,
               u.nama_lengkap AS kasir, c.nama AS pelanggan, b.nama AS cabang,
               (SELECT COUNT(*) FROM transaction_payments tp WHERE tp.transaction_id = t.id) AS jumlah_metode,
               (SELECT COALESCE(SUM(td.jumlah), 0) FROM transaction_details td WHERE td.transaction_id = t.id) AS jumlah_item
        FROM transactions t
        JOIN users u ON u.id = t.user_id
        LEFT JOIN customers c ON c.id = t.customer_id
        LEFT JOIN branches b ON b.id = t.branch_id
        WHERE ' . implode(' AND ', $where) . '
        ORDER BY t.tanggal_transaksi DESC, t.id DESC
        LIMIT 300';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$summary = ['jumlah' => count($rows), 'total_selesai' => 0.0, 'total_void' => 0.0, 'total_retur' => 0.0];
foreach ($rows as $r) {
    if ($r['status'] === 'selesai') { $summary['total_selesai'] += (float) $r['total_belanja']; }
    elseif ($r['status'] === 'void') { $summary['total_void'] += (float) $r['total_belanja']; }
    elseif ($r['status'] === 'retur') { $summary['total_retur'] += (float) $r['total_belanja']; }
}

$kasirList = $pdo->query("SELECT id, nama_lengkap FROM users ORDER BY nama_lengkap ASC")->fetchAll();

$statusBadge = static function (string $status): string {
    return match ($status) {
        'selesai' => 'badge-green',
        'void'    => 'badge-red',
        'retur'   => 'badge-amber',
        default   => 'badge-gray',
    };
};

$pageTitle = 'Riwayat Penjualan';
$activePage = 'riwayat';
include __DIR__ . '/../includes/header.php';
?>

<div class="box no-print">
  <div class="box-body">
    <form method="GET" class="filter-bar">
      <div class="form-group">
        <label class="form-label">Dari Tanggal</label>
        <input type="date" name="dari" class="form-control" value="<?= e($dari) ?>">
      </div>
      <div class="form-group">
        <label class="form-label">Sampai Tanggal</label>
        <input type="date" name="sampai" class="form-control" value="<?= e($sampai) ?>">
      </div>
      <div class="form-group">
        <label class="form-label">Status</label>
        <select name="status" class="form-control">
          <option value="">Semua Status</option>
          <option value="selesai" <?= $statusFilter === 'selesai' ? 'selected' : '' ?>>Selesai</option>
          <option value="void" <?= $statusFilter === 'void' ? 'selected' : '' ?>>Void</option>
          <option value="retur" <?= $statusFilter === 'retur' ? 'selected' : '' ?>>Retur</option>
        </select>
      </div>
      <?php if (!$isKasir): ?>
        <div class="form-group">
          <label class="form-label">Kasir</label>
          <select name="kasir" class="form-control">
            <option value="0">Semua Kasir</option>
            <?php foreach ($kasirList as $k): ?>
              <option value="<?= (int) $k['id'] ?>" <?= $kasirFilter === (int) $k['id'] ? 'selected' : '' ?>><?= e($k['nama_lengkap']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      <?php endif; ?>
      <?php if (count($branches) > 1): ?>
        <div class="form-group">
          <label class="form-label">Cabang</label>
          <select name="cabang" class="form-control">
            <option value="0">Semua Cabang</option>
            <?php foreach ($branches as $b): ?>
              <option value="<?= (int) $b['id'] ?>" <?= $branchFilter === (int) $b['id'] ? 'selected' : '' ?>><?= e($b['nama']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      <?php endif; ?>
      <div class="form-group" style="flex:1; min-width:180px;">
        <label class="form-label">Cari</label>
        <input type="text" name="q" class="form-control" placeholder="Kode transaksi / kasir / pelanggan" value="<?= e($q) ?>">
      </div>
      <div class="form-group" style="justify-content:flex-end;">
        <button type="submit" class="btn btn-primary">Terapkan</button>
      </div>
    </form>
  </div>
</div>

<div class="summary-grid" style="margin-bottom:18px;">
  <div class="summary-card">
    <div class="summary-label">Transaksi Ditemukan</div>
    <div class="summary-number"><?= number_format($summary['jumlah'], 0, ',', '.') ?></div>
    <div class="summary-note">Periode <?= e(format_tanggal_saja($dari)) ?> – <?= e(format_tanggal_saja($sampai)) ?></div>
  </div>
  <div class="summary-card green">
    <div class="summary-label">Total Penjualan (Selesai)</div>
    <div class="summary-number"><?= e(format_rupiah($summary['total_selesai'])) ?></div>
    <div class="summary-note">Hanya transaksi berstatus selesai</div>
  </div>
  <div class="summary-card red">
    <div class="summary-label">Nilai Void</div>
    <div class="summary-number"><?= e(format_rupiah($summary['total_void'])) ?></div>
    <div class="summary-note">Transaksi dibatalkan</div>
  </div>
  <div class="summary-card amber">
    <div class="summary-label">Nilai Retur</div>
    <div class="summary-number"><?= e(format_rupiah($summary['total_retur'])) ?></div>
    <div class="summary-note">Transaksi dikembalikan</div>
  </div>
</div>

<div class="box">
  <div class="box-header">
    <div>
      <h2 class="box-title">Daftar Transaksi</h2>
      <div class="box-subtitle">Menampilkan maksimal 300 transaksi terbaru sesuai filter</div>
    </div>
  </div>
  <div class="box-body flush">
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Waktu</th>
            <th>Kode</th>
            <th>Kasir</th>
            <th>Pelanggan</th>
            <th class="text-right">Item</th>
            <th class="text-right">Total</th>
            <th>Metode</th>
            <th>Status</th>
            <th class="text-right no-print">Aksi</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$rows): ?>
            <tr><td colspan="9"><div class="empty-state"><strong>Tidak ada transaksi</strong>Ubah filter tanggal atau kata kunci pencarian.</div></td></tr>
          <?php endif; ?>
          <?php foreach ($rows as $r): ?>
            <tr>
              <td class="nowrap"><?= e(format_tanggal((string) $r['tanggal_transaksi'])) ?></td>
              <td class="nowrap">
                <strong><?= e($r['kode_transaksi']) ?></strong>
                <?php if ((int) $r['is_offline'] === 1): ?><span class="badge badge-amber" title="Transaksi dibuat saat offline">Offline</span><?php endif; ?>
              </td>
              <td><?= e($r['kasir']) ?></td>
              <td><?= e($r['pelanggan'] ?? '-') ?></td>
              <td class="text-right"><?= (int) $r['jumlah_item'] ?></td>
              <td class="text-right nowrap"><strong><?= e(format_rupiah((float) $r['total_belanja'])) ?></strong></td>
              <td class="nowrap">
                <?= e(metode_bayar_label((string) $r['metode_bayar'])) ?>
                <?php if ((int) $r['jumlah_metode'] > 1): ?><span class="badge badge-blue">Split</span><?php endif; ?>
              </td>
              <td class="nowrap"><span class="badge <?= $statusBadge((string) $r['status']) ?>"><?= e(status_label((string) $r['status'])) ?></span></td>
              <td class="text-right nowrap no-print">
                <div class="action-group" style="justify-content:flex-end;">
                  <button type="button" class="btn btn-default btn-sm" onclick="openDetail(<?= (int) $r['id'] ?>)">Detail</button>
                  <?php if ($r['status'] === 'selesai'): ?>
                    <button type="button" class="btn btn-danger btn-sm" onclick="openVoidModal(<?= (int) $r['id'] ?>, '<?= e($r['kode_transaksi']) ?>')">Void / Retur</button>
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

<!-- Modal Detail Transaksi -->
<div class="modal-backdrop" id="detailModal">
  <div class="modal modal-lg">
    <div class="modal-header">
      <h3 class="modal-title" id="detailModalTitle">Detail Transaksi</h3>
      <button type="button" class="modal-close" onclick="closeModal('detailModal')">&times;</button>
    </div>
    <div class="modal-body" id="detailModalBody">
      <p class="text-muted">Memuat...</p>
    </div>
    <div class="modal-footer" id="detailModalFooter">
      <button type="button" class="btn btn-default" onclick="closeModal('detailModal')">Tutup</button>
    </div>
  </div>
</div>

<!-- Modal Struk (reprint) -->
<div class="modal-backdrop" id="receiptModal" data-print="receipt">
  <div class="modal" style="max-width:420px;">
    <div class="modal-header">
      <h3 class="modal-title">Struk Transaksi</h3>
      <button type="button" class="modal-close" onclick="closeModal('receiptModal')">&times;</button>
    </div>
    <div class="modal-body" id="receiptContent"></div>
    <div class="modal-footer no-print" style="justify-content:center;">
      <button type="button" class="btn btn-primary" onclick="window.print()">Cetak</button>
      <button type="button" class="btn btn-success" onclick="shareReceipt('wa')">WhatsApp</button>
      <button type="button" class="btn btn-default" onclick="shareReceipt('email')">Email</button>
      <button type="button" class="btn btn-default" onclick="closeModal('receiptModal')">Tutup</button>
    </div>
  </div>
</div>

<!-- Modal Void / Retur -->
<div class="modal-backdrop" id="voidModal">
  <div class="modal">
    <div class="modal-header">
      <h3 class="modal-title">Void / Retur Transaksi</h3>
      <button type="button" class="modal-close" onclick="closeModal('voidModal')">&times;</button>
    </div>
    <form id="voidForm" onsubmit="submitVoid(event)">
      <div class="modal-body">
        <div class="alert alert-warning">
          Transaksi <strong id="voidKode"></strong> akan dibatalkan/diretur. Stok barang otomatis dikembalikan dan piutang belum lunas dibatalkan. Tindakan ini butuh persetujuan supervisor dan tercatat di log audit.
        </div>
        <input type="hidden" id="voidId" value="">
        <div class="form-group">
          <label class="form-label" for="voidJenis">Jenis</label>
          <select id="voidJenis" class="form-control" required>
            <option value="void">Void (batalkan transaksi penuh)</option>
            <option value="retur">Retur (barang dikembalikan)</option>
          </select>
        </div>
        <div class="form-group">
          <label class="form-label" for="voidAlasan">Alasan <span class="text-danger">*</span></label>
          <textarea id="voidAlasan" class="form-control" rows="3" placeholder="Contoh: salah input produk / pelanggan batal beli" required></textarea>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label" for="supUsername">Username Supervisor <span class="text-danger">*</span></label>
            <input type="text" id="supUsername" class="form-control" placeholder="admin / supervisor" autocomplete="off" required>
          </div>
          <div class="form-group">
            <label class="form-label" for="supPin">PIN Supervisor <span class="text-danger">*</span></label>
            <input type="password" id="supPin" class="form-control" inputmode="numeric" maxlength="6" placeholder="••••" autocomplete="off" required>
          </div>
        </div>
        <div id="voidError" class="alert alert-danger" style="display:none;"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-default" onclick="closeModal('voidModal')">Batal</button>
        <button type="submit" class="btn btn-danger" id="btnVoidSubmit">Proses Void / Retur</button>
      </div>
    </form>
  </div>
</div>

<script>
let detailData = null;
let lastReceipt = null;

const METODE_LABELS = { tunai: 'Tunai', qris: 'QRIS', kartu: 'Kartu', e_wallet: 'E-Wallet', transfer: 'Transfer' };

function metodeLabel(m) { return METODE_LABELS[m] || m; }

function badgeForStatus(status) {
  if (status === 'selesai') return 'badge-green';
  if (status === 'void') return 'badge-red';
  if (status === 'retur') return 'badge-amber';
  return 'badge-gray';
}

async function openDetail(id) {
  const body = document.getElementById('detailModalBody');
  const footer = document.getElementById('detailModalFooter');
  body.innerHTML = '<p class="text-muted">Memuat...</p>';
  footer.innerHTML = '<button type="button" class="btn btn-default" onclick="closeModal(\'detailModal\')">Tutup</button>';
  document.getElementById('detailModalTitle').textContent = 'Detail Transaksi';
  openModal('detailModal');
  try {
    const res = await fetch('/api/transaction_detail.php?id=' + encodeURIComponent(id), { headers: { 'Accept': 'application/json' }, cache: 'no-store' });
    const data = await res.json();
    if (!res.ok || !data.success) throw new Error(data.message || 'Gagal memuat detail transaksi.');
    detailData = data;
    renderDetail(data.transaction);
  } catch (e) {
    body.innerHTML = '<div class="alert alert-danger">' + escapeHtml(e.message || 'Gagal memuat detail transaksi.') + '</div>';
  }
}

function renderDetail(t) {
  document.getElementById('detailModalTitle').textContent = 'Detail Transaksi ' + t.kode_transaksi;
  const rows = [];

  rows.push('<div class="grid-2" style="margin-bottom:14px;">');
  rows.push('<div><table class="table-compact"><tbody>');
  rows.push('<tr><th>Kode</th><td>' + escapeHtml(t.kode_transaksi) + '</td></tr>');
  rows.push('<tr><th>Tanggal</th><td>' + escapeHtml(t.tanggal_transaksi) + '</td></tr>');
  rows.push('<tr><th>Kasir</th><td>' + escapeHtml(t.kasir) + '</td></tr>');
  rows.push('<tr><th>Pelanggan</th><td>' + (t.customer ? escapeHtml(t.customer.nama) + (t.customer.telepon ? ' · ' + escapeHtml(t.customer.telepon) : '') : 'Pelanggan Umum') + '</td></tr>');
  rows.push('<tr><th>Status</th><td><span class="badge ' + badgeForStatus(t.status) + '">' + escapeHtml(t.status.toUpperCase()) + '</span>' + (t.is_offline ? ' <span class="badge badge-amber">Offline</span>' : '') + '</td></tr>');
  if (t.catatan) rows.push('<tr><th>Catatan</th><td>' + escapeHtml(t.catatan) + '</td></tr>');
  rows.push('</tbody></table></div>');

  rows.push('<div><table class="table-compact"><tbody>');
  rows.push('<tr><th>Subtotal</th><td class="text-right">' + formatRupiah(t.subtotal) + '</td></tr>');
  if (Number(t.diskon) > 0) rows.push('<tr><th>Diskon</th><td class="text-right">-' + formatRupiah(t.diskon) + '</td></tr>');
  if (Number(t.voucher_diskon) > 0) rows.push('<tr><th>Voucher ' + escapeHtml(t.voucher_kode || '') + '</th><td class="text-right">-' + formatRupiah(t.voucher_diskon) + '</td></tr>');
  if (Number(t.service_nominal) > 0) rows.push('<tr><th>Service (' + Number(t.service_persen) + '%)</th><td class="text-right">' + formatRupiah(t.service_nominal) + '</td></tr>');
  if (Number(t.pajak_nominal) > 0) rows.push('<tr><th>Pajak (' + Number(t.pajak_persen) + '%)</th><td class="text-right">' + formatRupiah(t.pajak_nominal) + '</td></tr>');
  rows.push('<tr><th>Total</th><td class="text-right"><strong>' + formatRupiah(t.total_belanja) + '</strong></td></tr>');
  rows.push('<tr><th>Dibayar</th><td class="text-right">' + formatRupiah(t.uang_bayar) + '</td></tr>');
  rows.push('<tr><th>Kembalian</th><td class="text-right">' + formatRupiah(t.kembalian) + '</td></tr>');
  rows.push('</tbody></table></div>');
  rows.push('</div>');

  rows.push('<h4 style="margin:0 0 8px;">Item Terjual</h4>');
  rows.push('<div class="table-wrap"><table class="table-compact"><thead><tr><th>Produk</th><th class="text-right">Harga</th><th class="text-right">Qty</th><th class="text-right">Subtotal</th></tr></thead><tbody>');
  (t.items || []).forEach((it) => {
    rows.push('<tr><td>' + escapeHtml(it.nama_produk) + (it.nama_variasi ? ' <span class="variant-tag">' + escapeHtml(it.nama_variasi) + '</span>' : '') + '<div class="form-hint">' + escapeHtml(it.kode_barang || '') + '</div></td>' +
      '<td class="text-right">' + formatRupiah(it.harga_satuan) + '</td>' +
      '<td class="text-right">' + Number(it.jumlah) + '</td>' +
      '<td class="text-right">' + formatRupiah(it.subtotal) + '</td></tr>');
  });
  rows.push('</tbody></table></div>');

  rows.push('<h4 style="margin:14px 0 8px;">Pembayaran</h4>');
  rows.push('<div class="table-wrap"><table class="table-compact"><thead><tr><th>Metode</th><th>Referensi</th><th class="text-right">Jumlah</th></tr></thead><tbody>');
  (t.payments || []).forEach((p) => {
    rows.push('<tr><td>' + escapeHtml(p.metode_label || metodeLabel(p.metode)) + '</td><td>' + escapeHtml(p.referensi || '-') + '</td><td class="text-right">' + formatRupiah(p.jumlah) + '</td></tr>');
  });
  if (!t.payments || t.payments.length === 0) {
    rows.push('<tr><td colspan="3" class="text-muted">Tidak ada data pembayaran.</td></tr>');
  }
  rows.push('</tbody></table></div>');

  if (t.receivable) {
    rows.push('<div class="alert ' + (t.receivable.status === 'lunas' ? 'alert-success' : (t.receivable.status === 'batal' ? 'alert-warning' : 'alert-danger')) + '" style="margin-top:12px;">');
    rows.push('<strong>Piutang / Kasbon:</strong> awal ' + formatRupiah(t.receivable.jumlah_awal) + ', dibayar ' + formatRupiah(t.receivable.jumlah_dibayar) + ', sisa <strong>' + formatRupiah(t.receivable.sisa) + '</strong> · status: ' + escapeHtml(t.receivable.status));
    rows.push('</div>');
  }

  if (t.status !== 'selesai') {
    rows.push('<div class="alert alert-danger" style="margin-top:12px;">');
    rows.push('<strong>' + (t.void_type === 'retur' ? 'Retur' : 'Void') + '</strong> · alasan: ' + escapeHtml(t.void_reason || '-') + '<br>');
    rows.push('Diproses: ' + escapeHtml(t.voided_by_nama || '-') + ' · Disetujui: ' + escapeHtml(t.approved_by_nama || '-') + ' · Waktu: ' + escapeHtml(t.voided_at || '-'));
    rows.push('</div>');
  }

  rows.push('<div class="form-hint" style="margin-top:12px;">Poin didapat: ' + Number(t.poin_earned || 0) + ' poin</div>');

  document.getElementById('detailModalBody').innerHTML = rows.join('');

  const footer = document.getElementById('detailModalFooter');
  let btns = '<button type="button" class="btn btn-primary" onclick="reprintReceipt()">Cetak / Kirim Struk</button>';
  if (t.status === 'selesai') {
    btns += '<button type="button" class="btn btn-danger" onclick="closeModal(\'detailModal\'); openVoidModal(' + Number(t.id) + ', ' + JSON.stringify(t.kode_transaksi).replace(/"/g, '&quot;') + ')">Void / Retur</button>';
  }
  btns += '<button type="button" class="btn btn-default" onclick="closeModal(\'detailModal\')">Tutup</button>';
  footer.innerHTML = btns;
}

function buildReceiptHtml(t, store) {
  const s = store || {};
  const rows = [];
  rows.push('<div class="r-center r-bold r-title">' + escapeHtml(s.name || 'Aplikasi Kasir') + '</div>');
  if (s.address) rows.push('<div class="r-center r-muted">' + escapeHtml(s.address) + '</div>');
  if (s.phone) rows.push('<div class="r-center r-muted">Telp: ' + escapeHtml(s.phone) + '</div>');
  rows.push('<div class="r-line"></div>');
  rows.push('<div class="r-row"><span>Kode</span><span>' + escapeHtml(t.kode_transaksi) + '</span></div>');
  rows.push('<div class="r-row"><span>Tanggal</span><span>' + escapeHtml(t.tanggal_transaksi) + '</span></div>');
  rows.push('<div class="r-row"><span>Kasir</span><span>' + escapeHtml(t.kasir || '') + '</span></div>');
  if (t.customer && t.customer.nama) rows.push('<div class="r-row"><span>Pelanggan</span><span>' + escapeHtml(t.customer.nama) + '</span></div>');
  rows.push('<div class="r-line"></div>');
  rows.push('<table class="r-items"><tbody>');
  (t.items || []).forEach((it) => {
    rows.push('<tr><td colspan="2">' + escapeHtml(it.nama_produk) + (it.nama_variasi ? ' (' + escapeHtml(it.nama_variasi) + ')' : '') + '</td></tr>');
    rows.push('<tr><td>' + Number(it.jumlah) + ' x ' + formatRupiah(it.harga_satuan) + '</td><td style="text-align:right; white-space:nowrap;">' + formatRupiah(it.subtotal) + '</td></tr>');
  });
  rows.push('</tbody></table>');
  rows.push('<div class="r-line"></div>');
  rows.push('<div class="r-row"><span>Subtotal</span><span>' + formatRupiah(t.subtotal) + '</span></div>');
  if (Number(t.diskon) > 0) rows.push('<div class="r-row"><span>Diskon</span><span>-' + formatRupiah(t.diskon) + '</span></div>');
  if (Number(t.voucher_diskon) > 0) rows.push('<div class="r-row"><span>Voucher ' + escapeHtml(t.voucher_kode || '') + '</span><span>-' + formatRupiah(t.voucher_diskon) + '</span></div>');
  if (Number(t.service_nominal) > 0) rows.push('<div class="r-row"><span>Service (' + Number(t.service_persen) + '%)</span><span>' + formatRupiah(t.service_nominal) + '</span></div>');
  if (Number(t.pajak_nominal) > 0) rows.push('<div class="r-row"><span>Pajak (' + Number(t.pajak_persen) + '%)</span><span>' + formatRupiah(t.pajak_nominal) + '</span></div>');
  rows.push('<div class="r-row r-bold" style="font-size:14px;"><span>TOTAL</span><span>' + formatRupiah(t.total_belanja) + '</span></div>');
  rows.push('<div class="r-line"></div>');
  (t.payments || []).forEach((p) => {
    rows.push('<div class="r-row"><span>' + escapeHtml(p.metode_label || metodeLabel(p.metode)) + '</span><span>' + formatRupiah(p.jumlah) + '</span></div>');
  });
  rows.push('<div class="r-row"><span>Dibayar</span><span>' + formatRupiah(t.uang_bayar) + '</span></div>');
  rows.push('<div class="r-row r-bold"><span>Kembalian</span><span>' + formatRupiah(t.kembalian) + '</span></div>');
  if (t.receivable && Number(t.receivable.sisa) > 0) rows.push('<div class="r-row r-bold"><span>Kasbon (sisa)</span><span>' + formatRupiah(t.receivable.sisa) + '</span></div>');
  if (t.status !== 'selesai') rows.push('<div class="r-center r-bold" style="margin-top:6px;">*** ' + escapeHtml(String(t.status).toUpperCase()) + ' ***</div>');
  rows.push('<div class="r-line"></div>');
  rows.push('<div class="r-center r-muted">' + escapeHtml(s.footer || 'Terima kasih telah berbelanja') + '</div>');
  return '<div class="receipt-paper">' + rows.join('') + '</div>';
}

function reprintReceipt() {
  if (!detailData) return;
  const t = detailData.transaction;
  const s = detailData.store || {};
  lastReceipt = { t: t, s: s };
  document.getElementById('receiptContent').innerHTML = buildReceiptHtml(t, s);
  openModal('receiptModal');
}

function shareReceipt(channel) {
  if (!lastReceipt) return;
  const t = lastReceipt.t;
  const s = lastReceipt.s;
  const lines = [];
  lines.push(s.name || 'Aplikasi Kasir');
  if (s.address) lines.push(s.address);
  if (s.phone) lines.push('Telp: ' + s.phone);
  lines.push('--------------------------------');
  lines.push('Kode   : ' + t.kode_transaksi);
  lines.push('Tanggal: ' + t.tanggal_transaksi);
  lines.push('Kasir  : ' + (t.kasir || ''));
  if (t.customer && t.customer.nama) lines.push('Pelanggan: ' + t.customer.nama);
  lines.push('--------------------------------');
  (t.items || []).forEach((it) => {
    lines.push(it.nama_produk + (it.nama_variasi ? ' (' + it.nama_variasi + ')' : ''));
    lines.push('  ' + it.jumlah + ' x ' + formatRupiah(it.harga_satuan) + ' = ' + formatRupiah(it.subtotal));
  });
  lines.push('--------------------------------');
  lines.push('Subtotal : ' + formatRupiah(t.subtotal));
  if (Number(t.diskon) > 0) lines.push('Diskon   : -' + formatRupiah(t.diskon));
  if (Number(t.voucher_diskon) > 0) lines.push('Voucher  : -' + formatRupiah(t.voucher_diskon));
  if (Number(t.service_nominal) > 0) lines.push('Service  : ' + formatRupiah(t.service_nominal));
  if (Number(t.pajak_nominal) > 0) lines.push('Pajak    : ' + formatRupiah(t.pajak_nominal));
  lines.push('TOTAL    : ' + formatRupiah(t.total_belanja));
  (t.payments || []).forEach((p) => lines.push((p.metode_label || metodeLabel(p.metode)) + ' : ' + formatRupiah(p.jumlah)));
  lines.push('Dibayar  : ' + formatRupiah(t.uang_bayar));
  lines.push('Kembalian: ' + formatRupiah(t.kembalian));
  if (t.status !== 'selesai') lines.push('*** ' + String(t.status).toUpperCase() + ' ***');
  lines.push('--------------------------------');
  lines.push(s.footer || 'Terima kasih telah berbelanja');
  const text = lines.join('\n');
  if (channel === 'wa') {
    let phone = (t.customer && t.customer.telepon ? t.customer.telepon : '').replace(/\D+/g, '');
    if (phone.startsWith('0')) phone = '62' + phone.slice(1);
    window.open(phone ? 'https://wa.me/' + phone + '?text=' + encodeURIComponent(text) : 'https://wa.me/?text=' + encodeURIComponent(text), '_blank');
  } else {
    const email = t.customer && t.customer.email ? t.customer.email : '';
    window.location.href = 'mailto:' + encodeURIComponent(email) + '?subject=' + encodeURIComponent('Struk ' + t.kode_transaksi) + '&body=' + encodeURIComponent(text);
  }
}

function openVoidModal(id, kode) {
  document.getElementById('voidId').value = id;
  document.getElementById('voidKode').textContent = kode;
  document.getElementById('voidAlasan').value = '';
  document.getElementById('supUsername').value = '';
  document.getElementById('supPin').value = '';
  document.getElementById('voidJenis').value = 'void';
  const err = document.getElementById('voidError');
  err.style.display = 'none';
  openModal('voidModal');
  setTimeout(() => document.getElementById('voidAlasan').focus(), 100);
}

async function submitVoid(ev) {
  ev.preventDefault();
  const err = document.getElementById('voidError');
  err.style.display = 'none';
  const btn = document.getElementById('btnVoidSubmit');
  const payload = {
    csrf_token: KasirQueue.csrf(),
    id: parseInt(document.getElementById('voidId').value, 10),
    jenis: document.getElementById('voidJenis').value,
    alasan: document.getElementById('voidAlasan').value.trim(),
    supervisor_username: document.getElementById('supUsername').value.trim(),
    supervisor_pin: document.getElementById('supPin').value.trim()
  };
  if (!payload.alasan) { err.textContent = 'Alasan wajib diisi.'; err.style.display = 'block'; return; }
  if (!payload.supervisor_username || !payload.supervisor_pin) {
    err.textContent = 'Username dan PIN supervisor wajib diisi.';
    err.style.display = 'block';
    return;
  }
  btn.disabled = true;
  btn.textContent = 'Memproses...';
  try {
    const res = await fetch('/api/void_transaction.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': payload.csrf_token },
      body: JSON.stringify(payload)
    });
    const data = await res.json();
    if (res.status === 401) { window.location.href = '/login'; return; }
    if (!res.ok || !data.success) {
      err.textContent = data.message || 'Gagal memproses void/retur.';
      err.style.display = 'block';
      return;
    }
    closeModal('voidModal');
    closeModal('detailModal');
    window.location.reload();
  } catch (e) {
    err.textContent = 'Terjadi gangguan koneksi. Coba lagi.';
    err.style.display = 'block';
  } finally {
    btn.disabled = false;
    btn.textContent = 'Proses Void / Retur';
  }
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
