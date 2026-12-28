<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_login();

$pdo = get_db();
$me = current_user();
$myId = (int) $me['id'];
$isKasir = ($me['role'] ?? '') === 'kasir';
$branchScope = !can('all_branches') && !empty($me['branch_id']) ? (int) $me['branch_id'] : 0;

$scopeSql = '';
$scopeParams = [];
if ($isKasir) {
    $scopeSql .= ' AND t.user_id = :scope_uid';
    $scopeParams['scope_uid'] = $myId;
}
if ($branchScope > 0) {
    $scopeSql .= ' AND t.branch_id = :scope_bid';
    $scopeParams['scope_bid'] = $branchScope;
}

$stmt = $pdo->prepare(
    "SELECT COUNT(*) AS jumlah_trx, COALESCE(SUM(t.total_belanja), 0) AS omzet
     FROM transactions t
     WHERE t.status = 'selesai' AND DATE(t.tanggal_transaksi) = CURDATE(){$scopeSql}"
);
$stmt->execute($scopeParams);
$today = $stmt->fetch() ?: ['jumlah_trx' => 0, 'omzet' => 0];
$todayTrx = (int) $today['jumlah_trx'];
$todayOmzet = (float) $today['omzet'];
$todayAvg = $todayTrx > 0 ? $todayOmzet / $todayTrx : 0.0;

$lowStock = $pdo->query(
    'SELECT id, kode_barang, nama_produk, stok, stok_minimum
     FROM products WHERE aktif = 1 AND stok <= stok_minimum
     ORDER BY (stok - stok_minimum) ASC, stok ASC, nama_produk ASC LIMIT 30'
)->fetchAll();
$lowStockCount = count($lowStock);
$lowStockList = array_slice($lowStock, 0, 8);

$openShift = get_open_shift($myId);
$expectedCash = $openShift ? shift_expected_cash($openShift) : 0.0;

$heldCount = 0;
$st = $pdo->prepare('SELECT COUNT(*) FROM held_transactions WHERE user_id = :uid');
$st->execute(['uid' => $myId]);
$heldCount = (int) $st->fetchColumn();

$stmt = $pdo->prepare(
    "SELECT t.id, t.kode_transaksi, t.tanggal_transaksi, t.total_belanja, t.status, t.metode_bayar, t.is_offline, u.nama_lengkap
     FROM transactions t JOIN users u ON u.id = t.user_id
     WHERE 1 = 1{$scopeSql}
     ORDER BY t.tanggal_transaksi DESC, t.id DESC LIMIT 8"
);
$stmt->execute($scopeParams);
$recentTransactions = $stmt->fetchAll();

$stmt = $pdo->prepare(
    "SELECT DATE(t.tanggal_transaksi) AS tgl, COUNT(*) AS jumlah_trx, COALESCE(SUM(t.total_belanja), 0) AS omzet
     FROM transactions t
     WHERE t.status = 'selesai' AND t.tanggal_transaksi >= (CURDATE() - INTERVAL 6 DAY){$scopeSql}
     GROUP BY DATE(t.tanggal_transaksi)"
);
$stmt->execute($scopeParams);
$dailyMap = [];
foreach ($stmt->fetchAll() as $d) { $dailyMap[(string) $d['tgl']] = $d; }
$weekRows = [];
$maxOmzet = 0.0;
for ($i = 6; $i >= 0; $i--) {
    $tgl = date('Y-m-d', strtotime("-{$i} day"));
    $row = [
        'tgl' => $tgl,
        'jumlah_trx' => isset($dailyMap[$tgl]) ? (int) $dailyMap[$tgl]['jumlah_trx'] : 0,
        'omzet' => isset($dailyMap[$tgl]) ? (float) $dailyMap[$tgl]['omzet'] : 0.0,
    ];
    if ($row['omzet'] > $maxOmzet) { $maxOmzet = $row['omzet']; }
    $weekRows[] = $row;
}

$pageTitle = 'Dashboard';
$activePage = 'dashboard';
include __DIR__ . '/../includes/header.php';
?>

<?php if ($openShift): ?>
  <div class="alert alert-info no-print">
    Shift Anda sedang terbuka sejak <?= e(format_tanggal((string) $openShift['opened_at'])) ?> dengan modal awal <?= e(format_rupiah((float) $openShift['modal_awal'])) ?>. Estimasi kas di laci: <strong><?= e(format_rupiah($expectedCash)) ?></strong>.
  </div>
<?php else: ?>
  <div class="alert alert-warning no-print">
    Shift Anda belum dibuka. <a href="/shift" class="btn btn-primary btn-sm" style="margin-left:8px;">Buka Shift Sekarang</a>
  </div>
<?php endif; ?>

<div class="summary-grid" style="margin-bottom:18px;">
  <div class="summary-card green">
    <div class="summary-label">Penjualan Hari Ini</div>
    <div class="summary-number"><?= e(format_rupiah($todayOmzet)) ?></div>
    <div class="summary-note"><?= e(format_tanggal_saja(date('Y-m-d'))) ?> · transaksi selesai</div>
  </div>
  <div class="summary-card">
    <div class="summary-label">Transaksi Hari Ini</div>
    <div class="summary-number"><?= $todayTrx ?></div>
    <div class="summary-note">Rata-rata <?= e(format_rupiah($todayAvg)) ?> per transaksi</div>
  </div>
  <div class="summary-card <?= $lowStockCount > 0 ? 'red' : '' ?>">
    <div class="summary-label">Stok Menipis</div>
    <div class="summary-number"><?= $lowStockCount ?></div>
    <div class="summary-note"><?= $lowStockCount > 0 ? 'Produk mencapai batas stok minimum' : 'Semua stok produk aman' ?></div>
  </div>
  <div class="summary-card purple">
    <div class="summary-label">Transaksi Ditahan</div>
    <div class="summary-number"><?= $heldCount ?></div>
    <div class="summary-note">Pesanan tersimpan yang belum dibayar</div>
  </div>
</div>

<div class="grid-2" style="margin-bottom:18px;">
  <div class="box">
    <div class="box-header">
      <div>
        <h2 class="box-title">Penjualan 7 Hari Terakhir</h2>
        <div class="box-subtitle"><?= $isKasir ? 'Penjualan Anda' : 'Seluruh kasir' ?> · hanya transaksi selesai</div>
      </div>
    </div>
    <div class="box-body flush">
      <div class="table-wrap">
        <table>
          <thead>
            <tr><th>Tanggal</th><th class="text-right">Transaksi</th><th class="text-right">Omzet</th><th style="width:35%;">Grafik</th></tr>
          </thead>
          <tbody>
            <?php foreach ($weekRows as $w): ?>
              <?php $pct = $maxOmzet > 0 ? max(($w['omzet'] / $maxOmzet) * 100, $w['omzet'] > 0 ? 3 : 0) : 0; ?>
              <tr>
                <td class="nowrap"><?= e(format_tanggal_saja($w['tgl'])) ?><?= $w['tgl'] === date('Y-m-d') ? ' <span class="badge badge-blue">Hari ini</span>' : '' ?></td>
                <td class="text-right"><?= (int) $w['jumlah_trx'] ?></td>
                <td class="text-right nowrap"><?= e(format_rupiah($w['omzet'])) ?></td>
                <td>
                  <div style="background:#e2e8f0; border-radius:999px; height:8px; overflow:hidden;">
                    <div style="height:100%; width:<?= e(number_format($pct, 1, '.', '')) ?>%; background:var(--primary, #2563eb); border-radius:999px;"></div>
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
      <div>
        <h2 class="box-title">Peringatan Stok Menipis</h2>
        <div class="box-subtitle">Produk aktif dengan stok &le; batas minimum (<?= $lowStockCount ?> produk)</div>
      </div>
      <?php if (can('stock')): ?><a href="/stok" class="btn btn-default btn-sm">Lihat Stok</a><?php endif; ?>
    </div>
    <div class="box-body flush">
      <div class="table-wrap">
        <table>
          <thead>
            <tr><th>Kode</th><th>Produk</th><th class="text-right">Stok</th><th class="text-right">Min.</th></tr>
          </thead>
          <tbody>
            <?php if (!$lowStockList): ?>
              <tr><td colspan="4"><div class="empty-state" style="padding:18px 8px;"><strong>Semua stok aman</strong>Tidak ada produk yang mencapai batas minimum.</div></td></tr>
            <?php endif; ?>
            <?php foreach ($lowStockList as $p): ?>
              <tr>
                <td><span class="text-muted"><?= e($p['kode_barang']) ?></span></td>
                <td><strong><?= e($p['nama_produk']) ?></strong></td>
                <td class="text-right">
                  <span class="badge <?= (int) $p['stok'] <= 0 ? 'badge-red' : 'badge-amber' ?>"><?= (int) $p['stok'] ?></span>
                </td>
                <td class="text-right"><?= (int) $p['stok_minimum'] ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<div class="box">
  <div class="box-header">
    <div>
      <h2 class="box-title">Transaksi Terbaru</h2>
      <div class="box-subtitle"><?= $isKasir ? 'Transaksi terakhir yang Anda layani' : 'Transaksi terakhir di toko' ?></div>
    </div>
    <a href="/riwayat" class="btn btn-default btn-sm">Lihat Semua</a>
  </div>
  <div class="box-body flush">
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Waktu</th>
            <th>Kode</th>
            <th>Kasir</th>
            <th>Metode</th>
            <th class="text-right">Total</th>
            <th>Status</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$recentTransactions): ?>
            <tr><td colspan="6"><div class="empty-state" style="padding:18px 8px;"><strong>Belum ada transaksi</strong>Transaksi yang disimpan akan tampil di sini.</div></td></tr>
          <?php endif; ?>
          <?php foreach ($recentTransactions as $t): ?>
            <?php
              $statusBadge = match ($t['status']) { 'selesai' => 'badge-green', 'void' => 'badge-red', 'retur' => 'badge-amber', default => 'badge-gray' };
            ?>
            <tr>
              <td class="nowrap"><?= e(format_tanggal((string) $t['tanggal_transaksi'])) ?></td>
              <td><a href="/riwayat"><strong><?= e($t['kode_transaksi']) ?></strong></a><?php if ((int) $t['is_offline'] === 1): ?> <span class="badge badge-amber">Offline</span><?php endif; ?></td>
              <td><?= e($t['nama_lengkap']) ?></td>
              <td><?= e(metode_bayar_label((string) $t['metode_bayar'])) ?></td>
              <td class="text-right nowrap"><strong><?= e(format_rupiah((float) $t['total_belanja'])) ?></strong></td>
              <td><span class="badge <?= $statusBadge ?>"><?= e(status_label((string) $t['status'])) ?></span></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
