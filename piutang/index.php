<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_can('receivables');

$pdo = get_db();
$user = current_user();
$userId = (int) $user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        set_flash('danger', 'Token keamanan tidak valid.');
        header('Location: /piutang');
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'bayar') {
        $id = (int) ($_POST['id'] ?? 0);
        $jumlah = round((float) ($_POST['jumlah'] ?? 0), 2);
        $catatan = trim((string) ($_POST['catatan'] ?? ''));
        if ($id <= 0 || $jumlah <= 0) {
            set_flash('danger', 'Nominal pembayaran piutang tidak valid.');
            header('Location: /piutang');
            exit;
        }
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT r.*, t.kode_transaksi FROM receivables r JOIN transactions t ON t.id = r.transaction_id WHERE r.id = :id LIMIT 1 FOR UPDATE');
            $stmt->execute(['id' => $id]);
            $rec = $stmt->fetch();
            if (!$rec) { throw new RuntimeException('Data piutang tidak ditemukan.'); }
            if ($rec['status'] !== 'belum_lunas') {
                throw new RuntimeException('Piutang ini sudah lunas atau dibatalkan.');
            }
            $sisa = round((float) $rec['jumlah_awal'] - (float) $rec['jumlah_dibayar'], 2);
            if ($jumlah > $sisa + 0.001) {
                throw new RuntimeException('Nominal pembayaran melebihi sisa piutang (' . format_rupiah($sisa) . ').');
            }
            $pdo->prepare('INSERT INTO receivable_payments (receivable_id, tanggal, jumlah, user_id, catatan) VALUES (:rid, NOW(), :jml, :uid, :cat)')
                ->execute([
                    'rid' => $id,
                    'jml' => $jumlah,
                    'uid' => $userId,
                    'cat' => $catatan !== '' ? mb_substr($catatan, 0, 255) : null,
                ]);
            $newDibayar = round((float) $rec['jumlah_dibayar'] + $jumlah, 2);
            $newStatus = $newDibayar >= (float) $rec['jumlah_awal'] - 0.001 ? 'lunas' : 'belum_lunas';
            $pdo->prepare('UPDATE receivables SET jumlah_dibayar = :d, status = :s, updated_at = NOW() WHERE id = :id')
                ->execute(['d' => $newDibayar, 's' => $newStatus, 'id' => $id]);
            audit_log('bayar_piutang', 'receivables', $id, [
                'kode_transaksi' => $rec['kode_transaksi'],
                'bayar' => $jumlah,
                'sisa_sebelum' => $sisa,
                'sisa_sesudah' => max(0, round($sisa - $jumlah, 2)),
                'status' => $newStatus,
            ]);
            $pdo->commit();
            set_flash('success', 'Pembayaran piutang ' . format_rupiah($jumlah) . ' dicatat.' . ($newStatus === 'lunas' ? ' Piutang sekarang LUNAS.' : ' Sisa: ' . format_rupiah(max(0, $sisa - $jumlah)) . '.'));
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            set_flash('danger', $e instanceof RuntimeException ? $e->getMessage() : 'Gagal mencatat pembayaran piutang.');
        }
        header('Location: /piutang');
        exit;
    }
}

$statusFilter = trim((string) ($_GET['status'] ?? 'belum_lunas'));
if (!in_array($statusFilter, ['belum_lunas', 'lunas', 'batal', 'semua'], true)) { $statusFilter = 'belum_lunas'; }
$q = trim((string) ($_GET['q'] ?? ''));

$where = [];
$params = [];
if ($statusFilter !== 'semua') {
    $where[] = 'r.status = :status';
    $params['status'] = $statusFilter;
}
if ($q !== '') {
    $where[] = '(c.nama LIKE :q OR c.telepon LIKE :q OR t.kode_transaksi LIKE :q)';
    $params['q'] = '%' . $q . '%';
}
$sql = 'SELECT r.*, (r.jumlah_awal - r.jumlah_dibayar) AS sisa,
               c.nama AS customer_nama, c.telepon AS customer_telepon,
               t.kode_transaksi, t.tanggal_transaksi, t.status AS trx_status
        FROM receivables r
        JOIN customers c ON c.id = r.customer_id
        JOIN transactions t ON t.id = r.transaction_id';
if ($where) { $sql .= ' WHERE ' . implode(' AND ', $where); }
$sql .= " ORDER BY FIELD(r.status, 'belum_lunas', 'lunas', 'batal'), r.id DESC LIMIT 300";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$receivables = $stmt->fetchAll();

$summary = ['belum_lunas' => 0.0, 'lunas' => 0.0, 'count_belum' => 0];
foreach ($pdo->query("SELECT status, COUNT(*) jumlah, COALESCE(SUM(jumlah_awal - jumlah_dibayar), 0) sisa FROM receivables GROUP BY status")->fetchAll() as $s) {
    if ($s['status'] === 'belum_lunas') {
        $summary['belum_lunas'] = (float) $s['sisa'];
        $summary['count_belum'] = (int) $s['jumlah'];
    }
}

$paymentsByRec = [];
foreach ($pdo->query('SELECT rp.*, u.nama_lengkap AS user_nama FROM receivable_payments rp LEFT JOIN users u ON u.id = rp.user_id ORDER BY rp.id DESC')->fetchAll() as $p) {
    $paymentsByRec[(int) $p['receivable_id']][] = [
        'tanggal' => format_tanggal((string) $p['tanggal']),
        'jumlah' => (float) $p['jumlah'],
        'user' => (string) ($p['user_nama'] ?? '-'),
        'catatan' => (string) ($p['catatan'] ?? ''),
    ];
}

$pageTitle = 'Piutang / Kasbon';
$activePage = 'piutang';
include __DIR__ . '/../includes/header.php';
?>

<div class="summary-grid" style="margin-bottom:18px;">
  <div class="summary-card red">
    <div class="summary-label">Total Piutang Belum Lunas</div>
    <div class="summary-number"><?= e(format_rupiah($summary['belum_lunas'])) ?></div>
    <div class="summary-note">Sisa tagihan pelanggan (kasbon)</div>
  </div>
  <div class="summary-card amber">
    <div class="summary-label">Jumlah Piutang Aktif</div>
    <div class="summary-number"><?= (int) $summary['count_belum'] ?></div>
    <div class="summary-note">Transaksi dengan status belum lunas</div>
  </div>
</div>

<div class="box">
  <div class="box-header">
    <div>
      <h2 class="box-title">Daftar Piutang Pelanggan</h2>
      <div class="box-subtitle">Catat pembayaran cicilan/pelunasan kasbon pelanggan</div>
    </div>
  </div>
  <div class="box-body">
    <form method="GET" class="filter-bar" style="margin-bottom:0;">
      <div class="form-group">
        <label class="form-label">Status</label>
        <select name="status" class="form-control">
          <option value="belum_lunas" <?= $statusFilter === 'belum_lunas' ? 'selected' : '' ?>>Belum Lunas</option>
          <option value="lunas" <?= $statusFilter === 'lunas' ? 'selected' : '' ?>>Lunas</option>
          <option value="batal" <?= $statusFilter === 'batal' ? 'selected' : '' ?>>Batal</option>
          <option value="semua" <?= $statusFilter === 'semua' ? 'selected' : '' ?>>Semua</option>
        </select>
      </div>
      <div class="form-group" style="flex:1; min-width:200px;">
        <label class="form-label">Cari</label>
        <input type="text" name="q" class="form-control" placeholder="Nama pelanggan / telepon / kode transaksi" value="<?= e($q) ?>">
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
            <th>Transaksi</th>
            <th>Pelanggan</th>
            <th class="text-right">Jumlah Awal</th>
            <th class="text-right">Dibayar</th>
            <th class="text-right">Sisa</th>
            <th>Status</th>
            <th class="text-right">Aksi</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$receivables): ?>
            <tr><td colspan="8"><div class="empty-state"><strong>Tidak ada data piutang</strong>Piutang tercatat otomatis saat transaksi kasbon di kasir.</div></td></tr>
          <?php endif; ?>
          <?php foreach ($receivables as $r): ?>
            <tr>
              <td class="nowrap"><?= e(format_tanggal((string) $r['tanggal_transaksi'])) ?></td>
              <td class="nowrap"><strong><?= e($r['kode_transaksi']) ?></strong></td>
              <td><?= e($r['customer_nama']) ?><?php if (!empty($r['customer_telepon'])): ?><div class="form-hint"><?= e($r['customer_telepon']) ?></div><?php endif; ?></td>
              <td class="text-right nowrap"><?= e(format_rupiah((float) $r['jumlah_awal'])) ?></td>
              <td class="text-right nowrap"><?= e(format_rupiah((float) $r['jumlah_dibayar'])) ?></td>
              <td class="text-right nowrap"><strong><?= e(format_rupiah(max(0, (float) $r['sisa']))) ?></strong></td>
              <td>
                <?php if ($r['status'] === 'belum_lunas'): ?><span class="badge badge-red">Belum Lunas</span>
                <?php elseif ($r['status'] === 'lunas'): ?><span class="badge badge-green">Lunas</span>
                <?php else: ?><span class="badge badge-gray">Batal</span><?php endif; ?>
              </td>
              <td class="text-right nowrap">
                <div class="action-group" style="justify-content:flex-end;">
                  <button type="button" class="btn btn-default btn-sm" onclick='showPayments(<?= (int) $r['id'] ?>, <?= json_encode($r['customer_nama'], JSON_HEX_APOS | JSON_UNESCAPED_UNICODE) ?>)'>Riwayat</button>
                  <?php if ($r['status'] === 'belum_lunas'): ?>
                    <button type="button" class="btn btn-success btn-sm"
                      onclick="openPayModal(<?= (int) $r['id'] ?>, <?= json_encode($r['customer_nama'], JSON_HEX_APOS | JSON_UNESCAPED_UNICODE) ?>, <?= (float) $r['sisa'] ?>, <?= json_encode($r['kode_transaksi']) ?>)">Bayar</button>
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

<!-- Modal Bayar Piutang -->
<div class="modal-backdrop" id="payModal">
  <div class="modal modal-sm">
    <div class="modal-header">
      <h3 class="modal-title">Bayar Piutang</h3>
      <button type="button" class="modal-close" onclick="closeModal('payModal')">&times;</button>
    </div>
    <form method="POST" action="/piutang/">
      <div class="modal-body">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="bayar">
        <input type="hidden" name="id" id="pay_id" value="0">
        <div class="form-group">
          <label class="form-label">Pelanggan</label>
          <div><strong id="pay_customer"></strong></div>
          <div class="form-hint">Transaksi: <span id="pay_kode"></span></div>
        </div>
        <div class="form-group">
          <label class="form-label">Sisa Piutang</label>
          <div style="font-size:18px; font-weight:700; color:var(--danger);" id="pay_sisa"></div>
        </div>
        <div class="form-group">
          <label class="form-label" for="pay_jumlah">Nominal Pembayaran (Rp) <span class="text-danger">*</span></label>
          <input type="number" id="pay_jumlah" name="jumlah" class="form-control" min="1" step="100" required>
          <div class="form-hint">Boleh sebagian (cicilan) atau penuh.</div>
        </div>
        <div class="form-group">
          <label class="form-label" for="pay_catatan">Catatan</label>
          <input type="text" id="pay_catatan" name="catatan" class="form-control" maxlength="255" placeholder="Contoh: bayar tunai / transfer">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-default" onclick="closeModal('payModal')">Batal</button>
        <button type="submit" class="btn btn-success">Simpan Pembayaran</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Riwayat Pembayaran -->
<div class="modal-backdrop" id="historyModal">
  <div class="modal">
    <div class="modal-header">
      <h3 class="modal-title" id="historyTitle">Riwayat Pembayaran</h3>
      <button type="button" class="modal-close" onclick="closeModal('historyModal')">&times;</button>
    </div>
    <div class="modal-body" id="historyBody"></div>
    <div class="modal-footer">
      <button type="button" class="btn btn-default" onclick="closeModal('historyModal')">Tutup</button>
    </div>
  </div>
</div>

<script>
const PAYMENTS_BY_REC = <?= json_encode($paymentsByRec, JSON_UNESCAPED_UNICODE) ?>;

function openPayModal(id, customer, sisa, kode) {
  document.getElementById('pay_id').value = id;
  document.getElementById('pay_customer').textContent = customer;
  document.getElementById('pay_kode').textContent = kode;
  document.getElementById('pay_sisa').textContent = formatRupiah(sisa);
  const input = document.getElementById('pay_jumlah');
  input.max = Math.round(sisa);
  input.value = Math.round(sisa);
  document.getElementById('pay_catatan').value = '';
  openModal('payModal');
}

function showPayments(id, customer) {
  const list = PAYMENTS_BY_REC[id] || [];
  document.getElementById('historyTitle').textContent = 'Riwayat Pembayaran — ' + customer;
  let html = '';
  if (!list.length) {
    html = '<div class="empty-state"><strong>Belum ada pembayaran</strong>Piutang ini belum pernah dicicil.</div>';
  } else {
    html = '<div class="table-wrap"><table class="table-compact"><thead><tr><th>Tanggal</th><th class="text-right">Jumlah</th><th>Catatan</th><th>Petugas</th></tr></thead><tbody>';
    list.forEach((p) => {
      html += '<tr><td class="nowrap">' + escapeHtml(p.tanggal) + '</td><td class="text-right"><strong>' + formatRupiah(p.jumlah) + '</strong></td><td>' + escapeHtml(p.catatan || '-') + '</td><td>' + escapeHtml(p.user) + '</td></tr>';
    });
    html += '</tbody></table></div>';
  }
  document.getElementById('historyBody').innerHTML = html;
  openModal('historyModal');
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
