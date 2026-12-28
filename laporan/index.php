<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/laporan.php';
require_can('reports');

$pdo = get_db();
$f = laporan_filters($_GET);
$tab = (string) ($_GET['tab'] ?? 'ringkasan');
if (!in_array($tab, ['ringkasan', 'produk', 'kasir', 'metode', 'laba_rugi'], true)) {
    $tab = 'ringkasan';
}
$isPrint = !empty($_GET['print']);
$branches = accessible_branches();
$branchNames = [];
foreach ($branches as $b) { $branchNames[(int) $b['id']] = (string) $b['nama']; }

$exportQuery = http_build_query([
    'jenis' => $tab,
    'dari' => $f['dari'],
    'sampai' => $f['sampai'],
    'cabang' => $f['branch_id'],
]);
$tabUrl = static function (string $t) use ($f): string {
    return '/laporan?' . http_build_query(['tab' => $t, 'dari' => $f['dari'], 'sampai' => $f['sampai'], 'cabang' => $f['branch_id']]);
};
$printUrl = '/laporan?' . http_build_query(['tab' => $tab, 'dari' => $f['dari'], 'sampai' => $f['sampai'], 'cabang' => $f['branch_id'], 'print' => 1]);

$ringkasan = null;
$produkRows = [];
$kasirRows = [];
$metodeRows = [];
$labaRugi = null;
$grand = [
    'produk' => ['qty' => 0, 'omzet' => 0.0, 'hpp' => 0.0, 'laba' => 0.0],
    'kasir' => ['trx' => 0, 'subtotal' => 0.0, 'diskon' => 0.0, 'omzet' => 0.0],
    'metode' => ['total' => 0.0, 'trx' => 0],
];

if ($tab === 'ringkasan') {
    $ringkasan = laporan_ringkasan($pdo, $f);
} elseif ($tab === 'produk') {
    $produkRows = laporan_produk($pdo, $f);
    foreach ($produkRows as $r) {
        $grand['produk']['qty'] += (int) $r['qty'];
        $grand['produk']['omzet'] += (float) $r['omzet'];
        $grand['produk']['hpp'] += (float) $r['hpp'];
        $grand['produk']['laba'] += (float) $r['laba'];
    }
} elseif ($tab === 'kasir') {
    $kasirRows = laporan_kasir($pdo, $f);
    foreach ($kasirRows as $r) {
        $grand['kasir']['trx'] += (int) $r['jumlah_trx'];
        $grand['kasir']['subtotal'] += (float) $r['subtotal'];
        $grand['kasir']['diskon'] += (float) $r['diskon'];
        $grand['kasir']['omzet'] += (float) $r['omzet'];
    }
} elseif ($tab === 'metode') {
    $metodeRows = laporan_metode($pdo, $f);
    foreach ($metodeRows as $r) {
        $grand['metode']['total'] += (float) $r['total'];
    }
} elseif ($tab === 'laba_rugi') {
    $labaRugi = laporan_laba_rugi($pdo, $f);
}

$tabLabels = [
    'ringkasan' => 'Ringkasan Harian',
    'produk' => 'Per Produk',
    'kasir' => 'Per Kasir',
    'metode' => 'Per Metode Bayar',
    'laba_rugi' => 'Laba Rugi',
];

$pageTitle = 'Laporan';
$activePage = 'laporan';
$bodyClass = $isPrint ? 'print-report' : '';
include __DIR__ . '/../includes/header.php';
?>

<?php if ($isPrint): ?>
  <div class="text-center" style="margin-bottom:14px;">
    <h2 style="margin:0;"><?= e(setting('store_name', 'Aplikasi Kasir')) ?></h2>
    <div style="font-size:18px; font-weight:700;">Laporan <?= e($tabLabels[$tab]) ?></div>
    <div class="text-muted">Periode <?= e(format_tanggal_saja($f['dari'])) ?> s/d <?= e(format_tanggal_saja($f['sampai'])) ?><?= $f['branch_id'] && isset($branchNames[$f['branch_id']]) ? ' · Cabang ' . e($branchNames[$f['branch_id']]) : '' ?></div>
    <div class="text-muted" style="font-size:12px;">Dicetak: <?= e(format_tanggal(date('Y-m-d H:i:s'))) ?> oleh <?= e($user['nama_lengkap'] ?? '') ?></div>
  </div>
<?php endif; ?>

<div class="box no-print">
  <div class="box-body">
    <form method="GET" action="/laporan/" class="filter-bar" style="margin-bottom:0;">
      <input type="hidden" name="tab" value="<?= e($tab) ?>">
      <div class="form-group">
        <label class="form-label">Dari Tanggal</label>
        <input type="date" name="dari" class="form-control" value="<?= e($f['dari']) ?>">
      </div>
      <div class="form-group">
        <label class="form-label">Sampai Tanggal</label>
        <input type="date" name="sampai" class="form-control" value="<?= e($f['sampai']) ?>">
      </div>
      <?php if (count($branches) > 1): ?>
        <div class="form-group">
          <label class="form-label">Cabang</label>
          <select name="cabang" class="form-control">
            <option value="0">Semua Cabang</option>
            <?php foreach ($branches as $b): ?>
              <option value="<?= (int) $b['id'] ?>" <?= (int) $f['branch_id'] === (int) $b['id'] ? 'selected' : '' ?>><?= e($b['nama']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
      <?php endif; ?>
      <div class="form-group" style="justify-content:flex-end;">
        <button type="submit" class="btn btn-primary">Tampilkan</button>
      </div>
    </form>
  </div>
</div>

<div class="tabs no-print">
  <?php foreach ($tabLabels as $key => $label): ?>
    <a href="<?= e($tabUrl($key)) ?>" class="tab-link <?= $tab === $key ? 'active' : '' ?>"><?= e($label) ?></a>
  <?php endforeach; ?>
</div>

<div class="action-group no-print" style="margin-bottom:14px; justify-content:flex-end;">
  <a href="/laporan/export.php?<?= e($exportQuery) ?>" class="btn btn-success btn-sm">Export Excel (CSV)</a>
  <a href="<?= e($printUrl) ?>" target="_blank" class="btn btn-default btn-sm">Cetak / Simpan PDF</a>
</div>

<?php if ($tab === 'ringkasan' && $ringkasan): ?>
  <div class="summary-grid" style="margin-bottom:18px;">
    <div class="summary-card green">
      <div class="summary-label">Omzet Penjualan</div>
      <div class="summary-number"><?= e(format_rupiah($ringkasan['omzet'])) ?></div>
      <div class="summary-note"><?= (int) $ringkasan['jumlah_trx'] ?> transaksi selesai</div>
    </div>
    <div class="summary-card">
      <div class="summary-label">Rata-rata per Transaksi</div>
      <div class="summary-number"><?= e(format_rupiah($ringkasan['rata_rata'])) ?></div>
      <div class="summary-note">Subtotal <?= e(format_rupiah($ringkasan['subtotal'])) ?> · Diskon <?= e(format_rupiah($ringkasan['diskon'])) ?></div>
    </div>
    <div class="summary-card amber">
      <div class="summary-label">Harga Pokok Penjualan (HPP)</div>
      <div class="summary-number"><?= e(format_rupiah($ringkasan['hpp'])) ?></div>
      <div class="summary-note">Pajak <?= e(format_rupiah($ringkasan['pajak'])) ?> · Service <?= e(format_rupiah($ringkasan['service'])) ?></div>
    </div>
    <div class="summary-card purple">
      <div class="summary-label">Laba Kotor</div>
      <div class="summary-number"><?= e(format_rupiah($ringkasan['laba_kotor'])) ?></div>
      <div class="summary-note">Omzet dikurangi HPP</div>
    </div>
  </div>

  <div class="box">
    <div class="box-header">
      <div>
        <h2 class="box-title">Penjualan Harian</h2>
        <div class="box-subtitle">Periode <?= e(format_tanggal_saja($f['dari'])) ?> s/d <?= e(format_tanggal_saja($f['sampai'])) ?></div>
      </div>
    </div>
    <div class="box-body flush">
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Tanggal</th>
              <th class="text-right">Transaksi</th>
              <th class="text-right">Subtotal</th>
              <th class="text-right">Diskon</th>
              <th class="text-right">Omzet</th>
              <th class="text-right">HPP</th>
              <th class="text-right">Laba Kotor</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$ringkasan['harian']): ?>
              <tr><td colspan="7"><div class="empty-state"><strong>Tidak ada penjualan</strong>Tidak ada transaksi selesai pada periode ini.</div></td></tr>
            <?php endif; ?>
            <?php foreach ($ringkasan['harian'] as $d): ?>
              <tr>
                <td class="nowrap"><?= e(format_tanggal_saja($d['tgl'])) ?></td>
                <td class="text-right"><?= (int) $d['jumlah_trx'] ?></td>
                <td class="text-right nowrap"><?= e(format_rupiah($d['subtotal'])) ?></td>
                <td class="text-right nowrap"><?= e(format_rupiah($d['diskon'])) ?></td>
                <td class="text-right nowrap"><strong><?= e(format_rupiah($d['omzet'])) ?></strong></td>
                <td class="text-right nowrap"><?= e(format_rupiah($d['hpp'])) ?></td>
                <td class="text-right nowrap"><?= e(format_rupiah($d['laba_kotor'])) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
          <?php if ($ringkasan['harian']): ?>
            <tfoot>
              <tr>
                <th>TOTAL</th>
                <th class="text-right"><?= (int) $ringkasan['jumlah_trx'] ?></th>
                <th class="text-right"><?= e(format_rupiah($ringkasan['subtotal'])) ?></th>
                <th class="text-right"><?= e(format_rupiah($ringkasan['diskon'])) ?></th>
                <th class="text-right"><?= e(format_rupiah($ringkasan['omzet'])) ?></th>
                <th class="text-right"><?= e(format_rupiah($ringkasan['hpp'])) ?></th>
                <th class="text-right"><?= e(format_rupiah($ringkasan['laba_kotor'])) ?></th>
              </tr>
            </tfoot>
          <?php endif; ?>
        </table>
      </div>
    </div>
  </div>

<?php elseif ($tab === 'produk'): ?>
  <div class="box">
    <div class="box-header">
      <div>
        <h2 class="box-title">Penjualan per Produk</h2>
        <div class="box-subtitle">Omzet dihitung dari subtotal item sebelum diskon & pajak</div>
      </div>
    </div>
    <div class="box-body flush">
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>#</th>
              <th>Produk</th>
              <th>Varian</th>
              <th class="text-right">Qty Terjual</th>
              <th class="text-right">Omzet</th>
              <th class="text-right">HPP</th>
              <th class="text-right">Laba Kotor</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$produkRows): ?>
              <tr><td colspan="7"><div class="empty-state"><strong>Tidak ada data</strong>Belum ada penjualan produk pada periode ini.</div></td></tr>
            <?php endif; ?>
            <?php foreach ($produkRows as $i => $r): ?>
              <tr>
                <td><?= $i + 1 ?></td>
                <td><strong><?= e($r['nama_produk']) ?></strong></td>
                <td><?= e($r['nama_variasi'] ?: '-') ?></td>
                <td class="text-right"><?= (int) $r['qty'] ?></td>
                <td class="text-right nowrap"><?= e(format_rupiah((float) $r['omzet'])) ?></td>
                <td class="text-right nowrap"><?= e(format_rupiah((float) $r['hpp'])) ?></td>
                <td class="text-right nowrap"><strong><?= e(format_rupiah((float) $r['laba'])) ?></strong></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
          <?php if ($produkRows): ?>
            <tfoot>
              <tr>
                <th colspan="3">TOTAL</th>
                <th class="text-right"><?= (int) $grand['produk']['qty'] ?></th>
                <th class="text-right"><?= e(format_rupiah($grand['produk']['omzet'])) ?></th>
                <th class="text-right"><?= e(format_rupiah($grand['produk']['hpp'])) ?></th>
                <th class="text-right"><?= e(format_rupiah($grand['produk']['laba'])) ?></th>
              </tr>
            </tfoot>
          <?php endif; ?>
        </table>
      </div>
    </div>
  </div>

<?php elseif ($tab === 'kasir'): ?>
  <div class="box">
    <div class="box-header">
      <div>
        <h2 class="box-title">Penjualan per Kasir</h2>
        <div class="box-subtitle">Kinerja penjualan masing-masing kasir</div>
      </div>
    </div>
    <div class="box-body flush">
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Kasir</th>
              <th>Username</th>
              <th class="text-right">Transaksi</th>
              <th class="text-right">Subtotal</th>
              <th class="text-right">Diskon</th>
              <th class="text-right">Omzet</th>
              <th class="text-right">Rata-rata / Transaksi</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$kasirRows): ?>
              <tr><td colspan="7"><div class="empty-state"><strong>Tidak ada data</strong>Belum ada transaksi selesai pada periode ini.</div></td></tr>
            <?php endif; ?>
            <?php foreach ($kasirRows as $r): ?>
              <tr>
                <td><strong><?= e($r['nama_lengkap']) ?></strong></td>
                <td><?= e($r['username']) ?></td>
                <td class="text-right"><?= (int) $r['jumlah_trx'] ?></td>
                <td class="text-right nowrap"><?= e(format_rupiah((float) $r['subtotal'])) ?></td>
                <td class="text-right nowrap"><?= e(format_rupiah((float) $r['diskon'])) ?></td>
                <td class="text-right nowrap"><strong><?= e(format_rupiah((float) $r['omzet'])) ?></strong></td>
                <td class="text-right nowrap"><?= e(format_rupiah((float) $r['rata_rata'])) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
          <?php if ($kasirRows): ?>
            <tfoot>
              <tr>
                <th colspan="2">TOTAL</th>
                <th class="text-right"><?= (int) $grand['kasir']['trx'] ?></th>
                <th class="text-right"><?= e(format_rupiah($grand['kasir']['subtotal'])) ?></th>
                <th class="text-right"><?= e(format_rupiah($grand['kasir']['diskon'])) ?></th>
                <th class="text-right"><?= e(format_rupiah($grand['kasir']['omzet'])) ?></th>
                <th class="text-right">-</th>
              </tr>
            </tfoot>
          <?php endif; ?>
        </table>
      </div>
    </div>
  </div>

<?php elseif ($tab === 'metode'): ?>
  <div class="box">
    <div class="box-header">
      <div>
        <h2 class="box-title">Penjualan per Metode Pembayaran</h2>
        <div class="box-subtitle">Termasuk transaksi split bill (satu transaksi bisa memakai lebih dari satu metode)</div>
      </div>
    </div>
    <div class="box-body flush">
      <div class="table-wrap">
        <table>
          <thead>
            <tr>
              <th>Metode Pembayaran</th>
              <th class="text-right">Jumlah Transaksi</th>
              <th class="text-right">Total Diterima</th>
              <th class="text-right">Porsi</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$metodeRows): ?>
              <tr><td colspan="4"><div class="empty-state"><strong>Tidak ada data</strong>Belum ada pembayaran pada periode ini.</div></td></tr>
            <?php endif; ?>
            <?php foreach ($metodeRows as $r): ?>
              <?php $porsi = $grand['metode']['total'] > 0 ? ((float) $r['total'] / $grand['metode']['total']) * 100 : 0; ?>
              <tr>
                <td><strong><?= e(metode_bayar_label((string) $r['metode'])) ?></strong></td>
                <td class="text-right"><?= (int) $r['jumlah_trx'] ?></td>
                <td class="text-right nowrap"><?= e(format_rupiah((float) $r['total'])) ?></td>
                <td class="text-right"><?= e(number_format($porsi, 1, ',', '.')) ?>%</td>
              </tr>
            <?php endforeach; ?>
          </tbody>
          <?php if ($metodeRows): ?>
            <tfoot>
              <tr>
                <th>TOTAL</th>
                <th class="text-right">-</th>
                <th class="text-right"><?= e(format_rupiah($grand['metode']['total'])) ?></th>
                <th class="text-right">100%</th>
              </tr>
            </tfoot>
          <?php endif; ?>
        </table>
      </div>
    </div>
  </div>

<?php elseif ($tab === 'laba_rugi' && $labaRugi): ?>
  <div class="summary-grid" style="margin-bottom:18px;">
    <div class="summary-card green">
      <div class="summary-label">Omzet Penjualan</div>
      <div class="summary-number"><?= e(format_rupiah($labaRugi['omzet'])) ?></div>
      <div class="summary-note">Total transaksi selesai (termasuk pajak & service)</div>
    </div>
    <div class="summary-card amber">
      <div class="summary-label">Laba Kotor</div>
      <div class="summary-number"><?= e(format_rupiah($labaRugi['laba_kotor'])) ?></div>
      <div class="summary-note">Omzet - HPP <?= e(format_rupiah($labaRugi['hpp'])) ?></div>
    </div>
    <div class="summary-card red">
      <div class="summary-label">Pengeluaran</div>
      <div class="summary-number"><?= e(format_rupiah($labaRugi['pengeluaran'])) ?></div>
      <div class="summary-note"><?= count($labaRugi['pengeluaran_per_kategori']) ?> kategori pengeluaran</div>
    </div>
    <div class="summary-card purple">
      <div class="summary-label">Laba Bersih</div>
      <div class="summary-number"><?= e(format_rupiah($labaRugi['laba_bersih'])) ?></div>
      <div class="summary-note">Laba kotor - pengeluaran</div>
    </div>
  </div>

  <div class="grid-2">
    <div class="box">
      <div class="box-header">
        <h2 class="box-title">Laporan Laba Rugi</h2>
      </div>
      <div class="box-body flush">
        <div class="table-wrap">
          <table>
            <tbody>
              <tr><th>Omzet Penjualan</th><td class="text-right nowrap"><strong><?= e(format_rupiah($labaRugi['omzet'])) ?></strong></td></tr>
              <tr><th>Harga Pokok Penjualan (HPP)</th><td class="text-right nowrap">(<?= e(format_rupiah($labaRugi['hpp'])) ?>)</td></tr>
              <tr><th>Laba Kotor</th><td class="text-right nowrap"><strong><?= e(format_rupiah($labaRugi['laba_kotor'])) ?></strong></td></tr>
              <?php foreach ($labaRugi['pengeluaran_per_kategori'] as $k): ?>
                <tr><th style="padding-left:24px; font-weight:400;">Pengeluaran: <?= e($k['kategori']) ?></th><td class="text-right nowrap">(<?= e(format_rupiah((float) $k['total'])) ?>)</td></tr>
              <?php endforeach; ?>
              <tr><th>Total Pengeluaran</th><td class="text-right nowrap">(<?= e(format_rupiah($labaRugi['pengeluaran'])) ?>)</td></tr>
            </tbody>
            <tfoot>
              <tr><th>LABA BERSIH</th><th class="text-right nowrap" style="font-size:16px;"><?= e(format_rupiah($labaRugi['laba_bersih'])) ?></th></tr>
            </tfoot>
          </table>
        </div>
      </div>
    </div>

    <div class="box">
      <div class="box-header">
        <div>
          <h2 class="box-title">Rincian Pengeluaran</h2>
          <div class="box-subtitle">Periode <?= e(format_tanggal_saja($f['dari'])) ?> s/d <?= e(format_tanggal_saja($f['sampai'])) ?></div>
        </div>
        <a href="/pengeluaran" class="btn btn-default btn-sm no-print">Kelola</a>
      </div>
      <div class="box-body flush">
        <div class="table-wrap">
          <table>
            <thead><tr><th>Tanggal</th><th>Kategori</th><th>Keterangan</th><th class="text-right">Jumlah</th></tr></thead>
            <tbody>
              <?php if (!$labaRugi['pengeluaran_rows']): ?>
                <tr><td colspan="4" class="text-muted">Belum ada pengeluaran pada periode ini.</td></tr>
              <?php endif; ?>
              <?php foreach (array_slice($labaRugi['pengeluaran_rows'], 0, 50) as $e): ?>
                <tr>
                  <td class="nowrap"><?= e(format_tanggal_saja((string) $e['tanggal'])) ?></td>
                  <td><?= e($e['kategori']) ?></td>
                  <td><?= e($e['keterangan'] ?: '-') ?></td>
                  <td class="text-right nowrap"><?= e(format_rupiah((float) $e['jumlah'])) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
<?php endif; ?>

<?php if ($isPrint): ?>
<script>
window.addEventListener('load', function () {
  setTimeout(function () { window.print(); }, 350);
});
</script>
<?php endif; ?>

<?php include __DIR__ . '/../includes/footer.php'; ?>
