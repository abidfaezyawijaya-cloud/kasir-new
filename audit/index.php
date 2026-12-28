<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_can('audit');

$pdo = get_db();

$dari = trim((string) ($_GET['dari'] ?? date('Y-m-01')));
$sampai = trim((string) ($_GET['sampai'] ?? date('Y-m-d')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dari)) { $dari = date('Y-m-01'); }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $sampai)) { $sampai = date('Y-m-d'); }
if ($dari > $sampai) { [$dari, $sampai] = [$sampai, $dari]; }
$userId = (int) ($_GET['user'] ?? 0);
$entitas = trim((string) ($_GET['entitas'] ?? ''));
$q = trim((string) ($_GET['q'] ?? ''));

$where = ['DATE(a.created_at) BETWEEN :dari AND :sampai'];
$params = ['dari' => $dari, 'sampai' => $sampai];
if ($userId > 0) {
    $where[] = 'a.user_id = :uid';
    $params['uid'] = $userId;
}
if ($entitas !== '') {
    $where[] = 'a.entitas = :ent';
    $params['ent'] = $entitas;
}
if ($q !== '') {
    $where[] = '(a.aksi LIKE :q OR a.detail LIKE :q OR a.entitas LIKE :q)';
    $params['q'] = '%' . $q . '%';
}
$whereSql = implode(' AND ', $where);

$stmt = $pdo->prepare(
    "SELECT a.*, u.nama_lengkap, u.username, u.role
     FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
     WHERE {$whereSql}
     ORDER BY a.created_at DESC, a.id DESC LIMIT 300"
);
$stmt->execute($params);
$logs = $stmt->fetchAll();

$stmt = $pdo->prepare("SELECT COUNT(*) FROM audit_logs a WHERE {$whereSql}");
$stmt->execute($params);
$totalRows = (int) $stmt->fetchColumn();

$users = $pdo->query('SELECT id, nama_lengkap, username FROM users ORDER BY nama_lengkap ASC')->fetchAll();
$entitasList = $pdo->query('SELECT DISTINCT entitas FROM audit_logs ORDER BY entitas ASC')->fetchAll(PDO::FETCH_COLUMN);

$aksiLabel = [
    'login' => 'Login',
    'login_pin' => 'Login PIN',
    'logout' => 'Logout',
    'buka_shift' => 'Buka Shift',
    'tutup_shift' => 'Tutup Shift',
    'void_transaksi' => 'Void Transaksi',
    'retur_transaksi' => 'Retur Transaksi',
    'tambah_produk' => 'Tambah Produk',
    'ubah_produk' => 'Ubah Produk',
    'ubah_status_produk' => 'Ubah Status Produk',
    'tambah_kategori' => 'Tambah Kategori',
    'ubah_kategori' => 'Ubah Kategori',
    'ubah_status_kategori' => 'Ubah Status Kategori',
    'tambah_supplier' => 'Tambah Supplier',
    'ubah_supplier' => 'Ubah Supplier',
    'ubah_status_supplier' => 'Ubah Status Supplier',
    'buat_pembelian' => 'Buat Pembelian',
    'terima_pembelian' => 'Terima Pembelian',
    'batal_pembelian' => 'Batalkan Pembelian',
    'stok_opname' => 'Stok Opname',
    'tambah_pelanggan' => 'Tambah Pelanggan',
    'ubah_pelanggan' => 'Ubah Pelanggan',
    'ubah_status_pelanggan' => 'Ubah Status Pelanggan',
    'bayar_piutang' => 'Bayar Piutang',
    'tambah_voucher' => 'Tambah Voucher',
    'ubah_voucher' => 'Ubah Voucher',
    'ubah_status_voucher' => 'Ubah Status Voucher',
    'tambah_pengeluaran' => 'Tambah Pengeluaran',
    'ubah_pengeluaran' => 'Ubah Pengeluaran',
    'hapus_pengeluaran' => 'Hapus Pengeluaran',
    'tambah_pengguna' => 'Tambah Pengguna',
    'ubah_pengguna' => 'Ubah Pengguna',
    'ubah_status_pengguna' => 'Ubah Status Pengguna',
    'ubah_pengaturan' => 'Ubah Pengaturan',
    'tambah_cabang' => 'Tambah Cabang',
    'ubah_cabang' => 'Ubah Cabang',
    'ubah_status_cabang' => 'Ubah Status Cabang',
    'backup_database' => 'Backup Database',
    'ubah_akun' => 'Ubah Akun',
    'ubah_password' => 'Ubah Password',
    'ubah_pin' => 'Ubah PIN',
];

$queryBase = ['dari' => $dari, 'sampai' => $sampai, 'user' => $userId, 'entitas' => $entitas, 'q' => $q];

$pageTitle = 'Log Audit';
$activePage = 'audit';
include __DIR__ . '/../includes/header.php';
?>

<div class="box">
  <div class="box-body">
    <form method="GET" action="/audit/" class="filter-bar" style="margin-bottom:0;">
      <div class="form-group">
        <label class="form-label">Dari Tanggal</label>
        <input type="date" name="dari" class="form-control" value="<?= e($dari) ?>">
      </div>
      <div class="form-group">
        <label class="form-label">Sampai Tanggal</label>
        <input type="date" name="sampai" class="form-control" value="<?= e($sampai) ?>">
      </div>
      <div class="form-group">
        <label class="form-label">Pengguna</label>
        <select name="user" class="form-control">
          <option value="0">Semua Pengguna</option>
          <?php foreach ($users as $u): ?>
            <option value="<?= (int) $u['id'] ?>" <?= $userId === (int) $u['id'] ? 'selected' : '' ?>><?= e($u['nama_lengkap']) ?> (@<?= e($u['username']) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label class="form-label">Entitas</label>
        <select name="entitas" class="form-control">
          <option value="">Semua Entitas</option>
          <?php foreach ($entitasList as $en): ?>
            <option value="<?= e($en) ?>" <?= $entitas === (string) $en ? 'selected' : '' ?>><?= e($en) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="form-group">
        <label class="form-label">Cari Aksi / Detail</label>
        <input type="text" name="q" class="form-control" value="<?= e($q) ?>" placeholder="kata kunci...">
      </div>
      <div class="form-group" style="justify-content:flex-end;">
        <button type="submit" class="btn btn-primary">Filter</button>
        <a href="/audit/" class="btn btn-default">Reset</a>
      </div>
    </form>
  </div>
</div>

<div class="box">
  <div class="box-header">
    <div>
      <h2 class="box-title">Jejak Audit</h2>
      <div class="box-subtitle">Menampilkan <?= count($logs) ?> dari <?= $totalRows ?> catatan (maksimal 300 terbaru) · Periode <?= e(format_tanggal_saja($dari)) ?> s/d <?= e(format_tanggal_saja($sampai)) ?></div>
    </div>
  </div>
  <div class="box-body flush">
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Waktu</th>
            <th>Pengguna</th>
            <th>Aksi</th>
            <th>Entitas</th>
            <th>ID</th>
            <th>Detail</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$logs): ?>
            <tr><td colspan="6"><div class="empty-state"><strong>Tidak ada catatan audit</strong>Tidak ada aktivitas yang cocok dengan filter.</div></td></tr>
          <?php endif; ?>
          <?php foreach ($logs as $log): ?>
            <?php
              $detailRaw = (string) ($log['detail'] ?? '');
              $detailPreview = $detailRaw;
              if ($detailPreview !== '') {
                  $decoded = json_decode($detailRaw, true);
                  if (is_array($decoded)) {
                      $parts = [];
                      foreach ($decoded as $k => $v) {
                          if (is_array($v)) { $v = json_encode($v, JSON_UNESCAPED_UNICODE); }
                          elseif (is_bool($v)) { $v = $v ? 'ya' : 'tidak'; }
                          elseif ($v === null || $v === '') { $v = '-'; }
                          $parts[] = $k . ': ' . $v;
                      }
                      $detailPreview = implode(', ', $parts);
                  }
              }
            ?>
            <tr>
              <td class="nowrap"><?= e(format_tanggal((string) $log['created_at'])) ?></td>
              <td class="nowrap">
                <?php if ($log['nama_lengkap']): ?>
                  <strong><?= e($log['nama_lengkap']) ?></strong>
                  <div class="text-muted" style="font-size:12px;">@<?= e($log['username']) ?> · <?= e(role_label($log['role'])) ?></div>
                <?php else: ?>
                  <span class="text-muted">Sistem</span>
                <?php endif; ?>
              </td>
              <td><span class="badge badge-blue"><?= e($aksiLabel[$log['aksi']] ?? $log['aksi']) ?></span></td>
              <td><?= e($log['entitas']) ?></td>
              <td class="text-center"><?= $log['entitas_id'] !== null ? (int) $log['entitas_id'] : '-' ?></td>
              <td>
                <?php if ($detailPreview !== ''): ?>
                  <span class="text-muted" style="font-size:12.5px;"><?= e(mb_strimwidth($detailPreview, 0, 90, '…')) ?></span>
                  <button type="button" class="btn btn-default btn-sm" style="margin-left:6px;"
                    onclick='openAuditDetail(<?= json_encode([
                        'aksi' => (string) ($aksiLabel[$log['aksi']] ?? $log['aksi']),
                        'entitas' => (string) $log['entitas'],
                        'id' => $log['entitas_id'] !== null ? (int) $log['entitas_id'] : null,
                        'waktu' => (string) $log['created_at'],
                        'detail' => $detailRaw,
                    ], JSON_HEX_APOS | JSON_UNESCAPED_UNICODE) ?>)'>Lihat</button>
                <?php else: ?>
                  <span class="text-muted">-</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<div class="modal-backdrop" id="auditModal">
  <div class="modal">
    <div class="modal-header">
      <h3 class="modal-title" id="auditModalTitle">Detail Audit</h3>
      <button type="button" class="modal-close" onclick="closeModal('auditModal')">&times;</button>
    </div>
    <div class="modal-body">
      <div class="text-muted" id="auditModalMeta" style="font-size:12.5px; margin-bottom:10px;"></div>
      <pre id="auditModalDetail" style="white-space:pre-wrap; word-break:break-word; background:#0f172a; color:#e2e8f0; padding:14px; border-radius:10px; font-size:12.5px; max-height:55vh; overflow:auto; margin:0;"></pre>
    </div>
    <div class="modal-footer">
      <button type="button" class="btn btn-default" onclick="closeModal('auditModal')">Tutup</button>
    </div>
  </div>
</div>

<script>
function openAuditDetail(d) {
  document.getElementById('auditModalTitle').textContent = d.aksi;
  document.getElementById('auditModalMeta').textContent =
    'Entitas: ' + d.entitas + (d.id !== null ? ' #' + d.id : '') + ' · ' + d.waktu;
  let text = d.detail || '';
  try {
    text = JSON.stringify(JSON.parse(text), null, 2);
  } catch (e) { /* tampilkan teks apa adanya */ }
  document.getElementById('auditModalDetail').textContent = text;
  openModal('auditModal');
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
