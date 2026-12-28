<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/laporan.php';
require_can('reports');

$pdo = get_db();
$f = laporan_filters($_GET);
$jenis = (string) ($_GET['jenis'] ?? 'ringkasan');
if (!in_array($jenis, ['ringkasan', 'produk', 'kasir', 'metode', 'laba_rugi', 'pengeluaran'], true)) {
    $jenis = 'ringkasan';
}

$filename = 'laporan-' . str_replace('_', '-', $jenis) . '-' . $f['dari'] . '-sd-' . $f['sampai'] . '.csv';

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store, no-cache, must-revalidate');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");
fwrite($out, "sep=;\r\n");

$judul = [
    'ringkasan' => 'Laporan Penjualan Harian',
    'produk' => 'Laporan Penjualan per Produk',
    'kasir' => 'Laporan Penjualan per Kasir',
    'metode' => 'Laporan Penjualan per Metode Pembayaran',
    'laba_rugi' => 'Laporan Laba Rugi',
    'pengeluaran' => 'Laporan Pengeluaran',
][$jenis];

fputcsv($out, [$judul, setting('store_name', 'Aplikasi Kasir')], ';');
fputcsv($out, ['Periode', $f['dari'] . ' s/d ' . $f['sampai']], ';');
fputcsv($out, [], ';');

$money = static fn($v): string => number_format((float) $v, 0, ',', '.');

if ($jenis === 'ringkasan') {
    $data = laporan_ringkasan($pdo, $f);
    fputcsv($out, ['Tanggal', 'Jumlah Transaksi', 'Subtotal', 'Diskon', 'Omzet', 'HPP', 'Laba Kotor'], ';');
    foreach ($data['harian'] as $d) {
        fputcsv($out, [$d['tgl'], $d['jumlah_trx'], $money($d['subtotal']), $money($d['diskon']), $money($d['omzet']), $money($d['hpp']), $money($d['laba_kotor'])], ';');
    }
    fputcsv($out, ['TOTAL', $data['jumlah_trx'], $money($data['subtotal']), $money($data['diskon']), $money($data['omzet']), $money($data['hpp']), $money($data['laba_kotor'])], ';');
} elseif ($jenis === 'produk') {
    $rows = laporan_produk($pdo, $f);
    fputcsv($out, ['Produk', 'Varian', 'Qty Terjual', 'Omzet (Subtotal)', 'HPP', 'Laba Kotor'], ';');
    $tQty = 0; $tOmzet = 0.0; $tHpp = 0.0; $tLaba = 0.0;
    foreach ($rows as $r) {
        $tQty += (int) $r['qty'];
        $tOmzet += (float) $r['omzet'];
        $tHpp += (float) $r['hpp'];
        $tLaba += (float) $r['laba'];
        fputcsv($out, [$r['nama_produk'], $r['nama_variasi'] ?: '-', (int) $r['qty'], $money($r['omzet']), $money($r['hpp']), $money($r['laba'])], ';');
    }
    fputcsv($out, ['TOTAL', '', $tQty, $money($tOmzet), $money($tHpp), $money($tLaba)], ';');
} elseif ($jenis === 'kasir') {
    $rows = laporan_kasir($pdo, $f);
    fputcsv($out, ['Kasir', 'Username', 'Jumlah Transaksi', 'Subtotal', 'Diskon', 'Omzet', 'Rata-rata per Transaksi'], ';');
    foreach ($rows as $r) {
        fputcsv($out, [$r['nama_lengkap'], $r['username'], (int) $r['jumlah_trx'], $money($r['subtotal']), $money($r['diskon']), $money($r['omzet']), $money($r['rata_rata'])], ';');
    }
} elseif ($jenis === 'metode') {
    $rows = laporan_metode($pdo, $f);
    fputcsv($out, ['Metode Pembayaran', 'Jumlah Transaksi', 'Total Diterima'], ';');
    foreach ($rows as $r) {
        fputcsv($out, [metode_bayar_label((string) $r['metode']), (int) $r['jumlah_trx'], $money($r['total'])], ';');
    }
} elseif ($jenis === 'laba_rugi') {
    $lr = laporan_laba_rugi($pdo, $f);
    fputcsv($out, ['Keterangan', 'Jumlah (Rp)'], ';');
    fputcsv($out, ['Omzet Penjualan (termasuk pajak & service)', $money($lr['omzet'])], ';');
    fputcsv($out, ['Harga Pokok Penjualan (HPP)', $money($lr['hpp'])], ';');
    fputcsv($out, ['Laba Kotor', $money($lr['laba_kotor'])], ';');
    fputcsv($out, ['Pengeluaran Operasional', ''], ';');
    foreach ($lr['pengeluaran_per_kategori'] as $k) {
        fputcsv($out, ['  - ' . $k['kategori'], $money($k['total'])], ';');
    }
    fputcsv($out, ['Total Pengeluaran', $money($lr['pengeluaran'])], ';');
    fputcsv($out, ['Laba Bersih', $money($lr['laba_bersih'])], ';');
} elseif ($jenis === 'pengeluaran') {
    $exp = laporan_pengeluaran($pdo, $f);
    fputcsv($out, ['Tanggal', 'Kategori', 'Keterangan', 'Jumlah'], ';');
    foreach ($exp['rows'] as $e) {
        fputcsv($out, [$e['tanggal'], $e['kategori'], $e['keterangan'] ?: '-', $money($e['jumlah'])], ';');
    }
    fputcsv($out, ['TOTAL', '', '', $money($exp['total'])], ';');
}

fclose($out);
exit;
