<?php
declare(strict_types=1);

/**
 * Validasi voucher terhadap subtotal. Mengembalikan diskon terhitung (dibulatkan rupiah).
 */
function validate_voucher(PDO $pdo, string $code, float $subtotal): array
{
    $code = strtoupper(trim($code));
    if ($code === '') {
        return ['ok' => false, 'message' => 'Kode voucher kosong.'];
    }
    $stmt = $pdo->prepare('SELECT * FROM vouchers WHERE kode = :k AND aktif = 1 LIMIT 1');
    $stmt->execute(['k' => $code]);
    $v = $stmt->fetch();
    if (!$v) {
        return ['ok' => false, 'message' => 'Voucher tidak ditemukan atau tidak aktif.'];
    }
    if (!empty($v['berlaku_sampai']) && $v['berlaku_sampai'] < date('Y-m-d')) {
        return ['ok' => false, 'message' => 'Voucher sudah kedaluwarsa.'];
    }
    if ($subtotal < (float) $v['min_belanja']) {
        return ['ok' => false, 'message' => 'Minimal belanja untuk voucher ini ' . format_rupiah($v['min_belanja']) . '.'];
    }
    if ($v['tipe'] === 'persen') {
        $diskon = $subtotal * ((float) $v['nilai'] / 100);
        if ((float) $v['maks_diskon'] > 0) {
            $diskon = min($diskon, (float) $v['maks_diskon']);
        }
    } else {
        $diskon = (float) $v['nilai'];
    }
    $diskon = min($diskon, $subtotal);
    $diskon = (float) round($diskon);

    return [
        'ok'      => true,
        'voucher' => [
            'id'           => (int) $v['id'],
            'kode'         => (string) $v['kode'],
            'tipe'         => (string) $v['tipe'],
            'nilai'        => (float) $v['nilai'],
            'min_belanja'  => (float) $v['min_belanja'],
            'maks_diskon'  => (float) $v['maks_diskon'],
            'berlaku_sampai' => $v['berlaku_sampai'],
            'diskon'       => $diskon,
        ],
    ];
}

/**
 * Hitung diskon voucher di sisi Klien/server berdasarkan objek voucher.
 */
function compute_voucher_discount(array $voucher, float $subtotal): float
{
    if ($subtotal <= 0 || $subtotal < (float) ($voucher['min_belanja'] ?? 0)) {
        return 0.0;
    }
    if (($voucher['tipe'] ?? 'nominal') === 'persen') {
        $diskon = $subtotal * ((float) ($voucher['nilai'] ?? 0) / 100);
        $maks = (float) ($voucher['maks_diskon'] ?? 0);
        if ($maks > 0) {
            $diskon = min($diskon, $maks);
        }
    } else {
        $diskon = (float) ($voucher['nilai'] ?? 0);
    }
    return (float) round(min($diskon, $subtotal));
}

/**
 * Data transaksi lengkap untuk struk, detail, dan respons API.
 */
function build_transaction_data(PDO $pdo, int $transactionId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT t.*, u.nama_lengkap AS kasir, u.username AS kasir_username,
                c.nama AS customer_nama, c.telepon AS customer_telepon, c.email AS customer_email,
                v.kode AS voucher_kode,
                cu.nama_lengkap AS voided_by_nama, au.nama_lengkap AS approved_by_nama
         FROM transactions t
         JOIN users u ON u.id = t.user_id
         LEFT JOIN customers c ON c.id = t.customer_id
         LEFT JOIN vouchers v ON v.id = t.voucher_id
         LEFT JOIN users cu ON cu.id = t.voided_by
         LEFT JOIN users au ON au.id = t.approved_by
         WHERE t.id = :id LIMIT 1'
    );
    $stmt->execute(['id' => $transactionId]);
    $t = $stmt->fetch();
    if (!$t) {
        return null;
    }

    $det = $pdo->prepare(
        'SELECT id, product_id, variant_id, kode_barang, nama_produk, nama_variasi, harga_satuan, harga_modal, jumlah, subtotal
         FROM transaction_details WHERE transaction_id = :id ORDER BY id ASC'
    );
    $det->execute(['id' => $transactionId]);
    $items = $det->fetchAll();

    $pay = $pdo->prepare(
        'SELECT id, metode, jumlah, referensi, created_at FROM transaction_payments WHERE transaction_id = :id ORDER BY id ASC'
    );
    $pay->execute(['id' => $transactionId]);
    $payments = [];
    foreach ($pay->fetchAll() as $p) {
        $p['metode_label'] = metode_bayar_label((string) $p['metode']);
        $payments[] = $p;
    }

    $recStmt = $pdo->prepare(
        'SELECT r.*, (r.jumlah_awal - r.jumlah_dibayar) AS sisa
         FROM receivables r WHERE r.transaction_id = :id LIMIT 1'
    );
    $recStmt->execute(['id' => $transactionId]);
    $rec = $recStmt->fetch();
    $receivable = null;
    if ($rec) {
        $receivable = [
            'id'             => (int) $rec['id'],
            'jumlah_awal'    => (float) $rec['jumlah_awal'],
            'jumlah_dibayar' => (float) $rec['jumlah_dibayar'],
            'sisa'           => max(0.0, (float) $rec['sisa']),
            'status'         => (string) $rec['status'],
        ];
    }

    $customer = null;
    if (!empty($t['customer_id'])) {
        $customer = [
            'id'      => (int) $t['customer_id'],
            'nama'    => (string) ($t['customer_nama'] ?? ''),
            'telepon' => (string) ($t['customer_telepon'] ?? ''),
            'email'   => (string) ($t['customer_email'] ?? ''),
        ];
    }

    return [
        'id'                => (int) $t['id'],
        'kode_transaksi'    => (string) $t['kode_transaksi'],
        'tanggal_transaksi' => format_tanggal((string) $t['tanggal_transaksi']),
        'tanggal_iso'       => date('c', strtotime((string) $t['tanggal_transaksi']) ?: time()),
        'kasir'             => (string) $t['kasir'],
        'kasir_username'    => (string) $t['kasir_username'],
        'subtotal'          => (float) $t['subtotal'],
        'diskon'            => (float) $t['diskon'],
        'voucher_kode'      => $t['voucher_kode'] ?? null,
        'voucher_diskon'    => (float) $t['voucher_diskon'],
        'pajak_persen'      => (float) $t['pajak_persen'],
        'pajak_nominal'     => (float) $t['pajak_nominal'],
        'service_persen'    => (float) $t['service_persen'],
        'service_nominal'   => (float) $t['service_nominal'],
        'total_belanja'     => (float) $t['total_belanja'],
        'uang_bayar'        => (float) $t['uang_bayar'],
        'kembalian'         => (float) $t['kembalian'],
        'metode_bayar'      => (string) $t['metode_bayar'],
        'metode_label'      => metode_bayar_label((string) $t['metode_bayar']),
        'status'            => (string) $t['status'],
        'catatan'           => $t['catatan'],
        'is_offline'        => (int) $t['is_offline'],
        'poin_earned'       => (int) $t['poin_earned'],
        'void_type'         => $t['void_type'],
        'void_reason'       => $t['void_reason'],
        'voided_at'         => $t['voided_at'] ? format_tanggal((string) $t['voided_at']) : null,
        'voided_by_nama'    => $t['voided_by_nama'] ?? null,
        'approved_by_nama'  => $t['approved_by_nama'] ?? null,
        'customer'          => $customer,
        'items'             => $items,
        'payments'          => $payments,
        'receivable'        => $receivable,
    ];
}

/**
 * Data toko untuk struk (dikembalikan juga di respons transaksi).
 */
function store_receipt_info(): array
{
    return [
        'name'    => setting('store_name', 'Aplikasi Kasir'),
        'address' => setting('store_address', ''),
        'phone'   => setting('store_phone', ''),
        'footer'  => setting('receipt_footer', 'Terima kasih telah berbelanja'),
    ];
}
