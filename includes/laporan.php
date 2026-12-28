<?php
declare(strict_types=1);

/**
 * Helper laporan penjualan & laba rugi.
 * Semua laporan hanya menghitung transaksi berstatus 'selesai'.
 */

function laporan_filters(array $get): array
{
    $dari = trim((string) ($get['dari'] ?? date('Y-m-01')));
    $sampai = trim((string) ($get['sampai'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dari)) { $dari = date('Y-m-01'); }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $sampai)) { $sampai = date('Y-m-d'); }
    if ($dari > $sampai) { [$dari, $sampai] = [$sampai, $dari]; }

    $user = current_user();
    $branchId = 0;
    if (can('all_branches')) {
        $branchId = (int) ($get['cabang'] ?? 0);
        if ($branchId > 0) {
            $pdo = get_db();
            $st = $pdo->prepare('SELECT id FROM branches WHERE id = :id LIMIT 1');
            $st->execute(['id' => $branchId]);
            if (!$st->fetch()) { $branchId = 0; }
        }
    } elseif (!empty($user['branch_id'])) {
        $branchId = (int) $user['branch_id'];
    }

    return ['dari' => $dari, 'sampai' => $sampai, 'branch_id' => $branchId];
}

function laporan_trx_where(array $f, string $alias = 't'): array
{
    $where = ["{$alias}.status = 'selesai'", "DATE({$alias}.tanggal_transaksi) BETWEEN :dari AND :sampai"];
    $params = ['dari' => $f['dari'], 'sampai' => $f['sampai']];
    if (!empty($f['branch_id'])) {
        $where[] = "{$alias}.branch_id = :bid";
        $params['bid'] = (int) $f['branch_id'];
    }
    return [implode(' AND ', $where), $params];
}

function laporan_expense_where(array $f, string $alias = 'e'): array
{
    $where = ["{$alias}.tanggal BETWEEN :dari AND :sampai"];
    $params = ['dari' => $f['dari'], 'sampai' => $f['sampai']];
    if (!empty($f['branch_id'])) {
        $where[] = "{$alias}.branch_id = :bid";
        $params['bid'] = (int) $f['branch_id'];
    }
    return [implode(' AND ', $where), $params];
}

function laporan_ringkasan(PDO $pdo, array $f): array
{
    [$where, $params] = laporan_trx_where($f);
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) AS jumlah_trx,
                COALESCE(SUM(t.subtotal), 0) AS subtotal,
                COALESCE(SUM(t.diskon + t.voucher_diskon), 0) AS diskon,
                COALESCE(SUM(t.service_nominal), 0) AS service,
                COALESCE(SUM(t.pajak_nominal), 0) AS pajak,
                COALESCE(SUM(t.total_belanja), 0) AS omzet
         FROM transactions t WHERE {$where}"
    );
    $stmt->execute($params);
    $tot = $stmt->fetch() ?: [];
    $jumlahTrx = (int) ($tot['jumlah_trx'] ?? 0);
    $omzet = (float) ($tot['omzet'] ?? 0);

    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(td.harga_modal * td.jumlah), 0) AS hpp
         FROM transaction_details td JOIN transactions t ON t.id = td.transaction_id
         WHERE {$where}"
    );
    $stmt->execute($params);
    $hpp = (float) $stmt->fetchColumn();

    $stmt = $pdo->prepare(
        "SELECT DATE(t.tanggal_transaksi) AS tgl, COUNT(*) AS jumlah_trx,
                COALESCE(SUM(t.subtotal), 0) AS subtotal,
                COALESCE(SUM(t.diskon + t.voucher_diskon), 0) AS diskon,
                COALESCE(SUM(t.total_belanja), 0) AS omzet
         FROM transactions t WHERE {$where}
         GROUP BY DATE(t.tanggal_transaksi) ORDER BY tgl ASC"
    );
    $stmt->execute($params);
    $daily = [];
    foreach ($stmt->fetchAll() as $d) {
        $daily[$d['tgl']] = [
            'tgl' => (string) $d['tgl'],
            'jumlah_trx' => (int) $d['jumlah_trx'],
            'subtotal' => (float) $d['subtotal'],
            'diskon' => (float) $d['diskon'],
            'omzet' => (float) $d['omzet'],
            'hpp' => 0.0,
            'laba_kotor' => 0.0,
        ];
    }
    $stmt = $pdo->prepare(
        "SELECT DATE(t.tanggal_transaksi) AS tgl, COALESCE(SUM(td.harga_modal * td.jumlah), 0) AS hpp
         FROM transaction_details td JOIN transactions t ON t.id = td.transaction_id
         WHERE {$where} GROUP BY DATE(t.tanggal_transaksi)"
    );
    $stmt->execute($params);
    foreach ($stmt->fetchAll() as $d) {
        if (isset($daily[$d['tgl']])) {
            $daily[$d['tgl']]['hpp'] = (float) $d['hpp'];
        }
    }
    foreach ($daily as &$d) {
        $d['laba_kotor'] = $d['omzet'] - $d['hpp'];
    }
    unset($d);

    return [
        'jumlah_trx' => $jumlahTrx,
        'subtotal' => (float) ($tot['subtotal'] ?? 0),
        'diskon' => (float) ($tot['diskon'] ?? 0),
        'service' => (float) ($tot['service'] ?? 0),
        'pajak' => (float) ($tot['pajak'] ?? 0),
        'omzet' => $omzet,
        'hpp' => $hpp,
        'laba_kotor' => $omzet - $hpp,
        'rata_rata' => $jumlahTrx > 0 ? $omzet / $jumlahTrx : 0.0,
        'harian' => array_values($daily),
    ];
}

function laporan_produk(PDO $pdo, array $f): array
{
    [$where, $params] = laporan_trx_where($f);
    $stmt = $pdo->prepare(
        "SELECT td.product_id, td.nama_produk, td.nama_variasi,
                COALESCE(SUM(td.jumlah), 0) AS qty,
                COALESCE(SUM(td.subtotal), 0) AS omzet,
                COALESCE(SUM(td.harga_modal * td.jumlah), 0) AS hpp,
                COALESCE(SUM(td.subtotal - td.harga_modal * td.jumlah), 0) AS laba
         FROM transaction_details td
         JOIN transactions t ON t.id = td.transaction_id
         WHERE {$where}
         GROUP BY td.product_id, td.nama_produk, td.nama_variasi
         ORDER BY omzet DESC LIMIT 200"
    );
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function laporan_kasir(PDO $pdo, array $f): array
{
    [$where, $params] = laporan_trx_where($f);
    $stmt = $pdo->prepare(
        "SELECT u.id, u.username, u.nama_lengkap,
                COUNT(*) AS jumlah_trx,
                COALESCE(SUM(t.subtotal), 0) AS subtotal,
                COALESCE(SUM(t.diskon + t.voucher_diskon), 0) AS diskon,
                COALESCE(SUM(t.total_belanja), 0) AS omzet,
                COALESCE(AVG(t.total_belanja), 0) AS rata_rata
         FROM transactions t JOIN users u ON u.id = t.user_id
         WHERE {$where}
         GROUP BY u.id, u.username, u.nama_lengkap
         ORDER BY omzet DESC"
    );
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function laporan_metode(PDO $pdo, array $f): array
{
    [$where, $params] = laporan_trx_where($f);
    $stmt = $pdo->prepare(
        "SELECT p.metode, COUNT(DISTINCT t.id) AS jumlah_trx, COALESCE(SUM(p.jumlah), 0) AS total
         FROM transaction_payments p JOIN transactions t ON t.id = p.transaction_id
         WHERE {$where}
         GROUP BY p.metode ORDER BY total DESC"
    );
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function laporan_pengeluaran(PDO $pdo, array $f): array
{
    [$where, $params] = laporan_expense_where($f);
    $stmt = $pdo->prepare(
        "SELECT e.kategori, COUNT(*) AS jumlah_catatan, COALESCE(SUM(e.jumlah), 0) AS total
         FROM expenses e WHERE {$where}
         GROUP BY e.kategori ORDER BY total DESC"
    );
    $stmt->execute($params);
    $perKategori = $stmt->fetchAll();

    $stmt = $pdo->prepare("SELECT e.* FROM expenses e WHERE {$where} ORDER BY e.tanggal DESC, e.id DESC LIMIT 300");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $total = 0.0;
    foreach ($perKategori as $k) { $total += (float) $k['total']; }

    return ['total' => $total, 'per_kategori' => $perKategori, 'rows' => $rows];
}

function laporan_laba_rugi(PDO $pdo, array $f): array
{
    $ring = laporan_ringkasan($pdo, $f);
    $exp = laporan_pengeluaran($pdo, $f);
    return [
        'omzet' => $ring['omzet'],
        'hpp' => $ring['hpp'],
        'laba_kotor' => $ring['laba_kotor'],
        'pengeluaran' => $exp['total'],
        'pengeluaran_per_kategori' => $exp['per_kategori'],
        'pengeluaran_rows' => $exp['rows'],
        'laba_bersih' => $ring['laba_kotor'] - $exp['total'],
    ];
}
