<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/transaction.php';

require_can('pos', true);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['success' => false, 'message' => 'Metode request tidak diizinkan.'], 405);
}

$raw = file_get_contents('php://input');
$payload = json_decode($raw ?: '', true);
if (!is_array($payload)) {
    $payload = $_POST;
}

$csrf = (string) ($payload['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (!verify_csrf($csrf)) {
    json_out(['success' => false, 'message' => 'Token keamanan tidak valid. Silakan muat ulang halaman.'], 403);
}

$pdo = get_db();
$user = current_user();
$userId = (int) $user['id'];

// Idempotensi transaksi offline: client_uuid unik mencegah transaksi ganda saat sinkronisasi
$clientUuid = trim((string) ($payload['client_uuid'] ?? ''));
if ($clientUuid !== '' && !preg_match('/^[A-Za-z0-9._-]{8,64}$/', $clientUuid)) {
    $clientUuid = '';
}
if ($clientUuid !== '') {
    $stmt = $pdo->prepare('SELECT id FROM transactions WHERE client_uuid = :u LIMIT 1');
    $stmt->execute(['u' => $clientUuid]);
    $existingId = (int) $stmt->fetchColumn();
    if ($existingId > 0) {
        json_out([
            'success'     => true,
            'duplicate'   => true,
            'message'     => 'Transaksi ini sudah tersimpan sebelumnya.',
            'transaction' => build_transaction_data($pdo, $existingId),
            'store'       => store_receipt_info(),
        ]);
    }
}

$itemsInput = $payload['items'] ?? [];
if (!is_array($itemsInput) || count($itemsInput) === 0) {
    json_out(['success' => false, 'message' => 'Keranjang belanja masih kosong.'], 422);
}

$grouped = [];
foreach ($itemsInput as $item) {
    $productId = (int) ($item['product_id'] ?? 0);
    $variantId = (int) ($item['variant_id'] ?? 0);
    $qty = (int) ($item['jumlah'] ?? 0);
    if ($productId <= 0 || $qty <= 0 || $qty > 100000) {
        json_out(['success' => false, 'message' => 'Data produk atau jumlah barang tidak valid.'], 422);
    }
    $key = $productId . ':' . $variantId;
    if (!isset($grouped[$key])) {
        $grouped[$key] = ['product_id' => $productId, 'variant_id' => $variantId, 'jumlah' => 0];
    }
    $grouped[$key]['jumlah'] += $qty;
}

$customerId = max(0, (int) ($payload['customer_id'] ?? 0));
$diskonInput = max(0.0, (float) ($payload['diskon'] ?? 0));
$voucherCode = trim((string) ($payload['voucher_code'] ?? ''));
$allowKasbon = !empty($payload['allow_kasbon']);
$catatan = trim((string) ($payload['catatan'] ?? ''));
$heldId = (int) ($payload['held_id'] ?? 0);
$isOffline = !empty($payload['is_offline']) ? 1 : 0;

$tanggalTransaksi = date('Y-m-d H:i:s');
if (!empty($payload['offline_created_at'])) {
    $ts = strtotime((string) $payload['offline_created_at']);
    if ($ts !== false && $ts <= time() + 300 && $ts > time() - 86400 * 30) {
        $tanggalTransaksi = date('Y-m-d H:i:s', $ts);
    }
}

$allowedMethods = array_keys(metode_bayar_list());
$payments = [];
$paymentsInput = $payload['payments'] ?? null;
if (is_array($paymentsInput)) {
    foreach ($paymentsInput as $p) {
        if (!is_array($p)) {
            continue;
        }
        $metode = (string) ($p['metode'] ?? '');
        if (!in_array($metode, $allowedMethods, true)) {
            json_out(['success' => false, 'message' => 'Metode pembayaran tidak valid.'], 422);
        }
        $jumlah = round((float) ($p['jumlah'] ?? 0), 2);
        if ($jumlah <= 0) {
            continue;
        }
        $ref = trim((string) ($p['referensi'] ?? ''));
        $payments[] = [
            'metode'    => $metode,
            'jumlah'    => $jumlah,
            'referensi' => $ref !== '' ? mb_substr($ref, 0, 100) : null,
        ];
    }
} elseif (isset($payload['uang_bayar'])) {
    // Kompatibilitas payload lama
    $uang = round((float) $payload['uang_bayar'], 2);
    if ($uang < 0) {
        json_out(['success' => false, 'message' => 'Nominal uang pembayaran tidak valid.'], 422);
    }
    if ($uang > 0) {
        $payments[] = ['metode' => 'tunai', 'jumlah' => $uang, 'referensi' => null];
    }
}

// Tentukan shift: dari payload (transaksi offline) atau shift aktif user saat ini
$shift = null;
$shiftIdInput = (int) ($payload['shift_id'] ?? 0);
if ($shiftIdInput > 0) {
    $stmt = $pdo->prepare('SELECT * FROM shifts WHERE id = :id AND user_id = :uid LIMIT 1');
    $stmt->execute(['id' => $shiftIdInput, 'uid' => $userId]);
    $shift = $stmt->fetch() ?: null;
}
if (!$shift) {
    $shift = get_open_shift($userId);
}
if (!$shift) {
    json_out(['success' => false, 'message' => 'Buka shift terlebih dahulu sebelum melakukan transaksi.'], 409);
}

$fail = static function (string $message, int $status) use ($pdo): never {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    json_out(['success' => false, 'message' => $message], $status);
};

try {
    $pdo->beginTransaction();

    $customer = null;
    if ($customerId > 0) {
        $stmt = $pdo->prepare('SELECT id, nama, telepon, email FROM customers WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $customerId]);
        $customer = $stmt->fetch() ?: null;
        if (!$customer) {
            $fail('Data pelanggan tidak ditemukan.', 422);
        }
    }

    $selectProduct = $pdo->prepare(
        'SELECT id, kode_barang, nama_produk, harga, harga_modal, stok, aktif
         FROM products WHERE id = :id FOR UPDATE'
    );
    $selectVariant = $pdo->prepare(
        'SELECT id, product_id, nama, harga, aktif FROM product_variants WHERE id = :id LIMIT 1'
    );

    $stockUsed = [];
    $stockBase = [];
    $resolved = [];
    $subtotal = 0.0;

    foreach ($grouped as $line) {
        $pid = $line['product_id'];
        $selectProduct->execute(['id' => $pid]);
        $product = $selectProduct->fetch();
        if (!$product) {
            $fail('Produk dengan ID ' . $pid . ' tidak ditemukan.', 404);
        }
        if (!(int) $product['aktif']) {
            $fail('Produk "' . $product['nama_produk'] . '" sudah nonaktif.', 422);
        }
        if (!isset($stockBase[$pid])) {
            $stockBase[$pid] = (int) $product['stok'];
            $stockUsed[$pid] = 0;
        }

        $price = (float) $product['harga'];
        $variantId = null;
        $variantName = null;
        if ($line['variant_id'] > 0) {
            $selectVariant->execute(['id' => $line['variant_id']]);
            $variant = $selectVariant->fetch();
            if (!$variant || (int) $variant['product_id'] !== $pid || !(int) $variant['aktif']) {
                $fail('Varian produk "' . $product['nama_produk'] . '" tidak valid.', 422);
            }
            $price = (float) $variant['harga'];
            $variantId = (int) $variant['id'];
            $variantName = (string) $variant['nama'];
        }

        $qty = (int) $line['jumlah'];
        $available = $stockBase[$pid] - $stockUsed[$pid];
        if ($available < $qty) {
            $fail('Stok "' . $product['nama_produk'] . '" tidak mencukupi (tersisa ' . $available . ').', 422);
        }
        $stockUsed[$pid] += $qty;
        $lineSubtotal = (float) round($price * $qty);
        $subtotal += $lineSubtotal;

        $resolved[] = [
            'product_id'   => $pid,
            'variant_id'   => $variantId,
            'kode_barang'  => (string) $product['kode_barang'],
            'nama_produk'  => (string) $product['nama_produk'],
            'nama_variasi' => $variantName,
            'harga_satuan' => $price,
            'harga_modal'  => (float) $product['harga_modal'],
            'jumlah'       => $qty,
            'subtotal'     => $lineSubtotal,
        ];
    }

    $subtotal = (float) round($subtotal);
    $diskon = (float) round(min($diskonInput, $subtotal));

    $voucherId = null;
    $voucherDiskon = 0.0;
    if ($voucherCode !== '') {
        $vr = validate_voucher($pdo, $voucherCode, $subtotal);
        if (!$vr['ok']) {
            $fail($vr['message'], 422);
        }
        $voucherId = (int) $vr['voucher']['id'];
        $voucherDiskon = min((float) $vr['voucher']['diskon'], max(0.0, $subtotal - $diskon));
        $voucherDiskon = (float) round($voucherDiskon);
    }

    $base = max(0.0, $subtotal - $diskon - $voucherDiskon);
    $taxPct = (float) setting('tax_percent', '0');
    $servicePct = (float) setting('service_percent', '0');
    $serviceNominal = (float) round($base * $servicePct / 100);
    $taxNominal = (float) round(($base + $serviceNominal) * $taxPct / 100);
    $total = (float) round($base + $serviceNominal + $taxNominal);

    $paidTotal = 0.0;
    foreach ($payments as $p) {
        $paidTotal += $p['jumlah'];
    }
    $paidTotal = (float) round($paidTotal, 2);
    $kembalian = 0.0;
    $sisaKasbon = 0.0;

    if ($paidTotal >= $total) {
        $kembalian = (float) round($paidTotal - $total, 2);
    } else {
        $sisa = (float) round($total - $paidTotal, 2);
        if ($allowKasbon && $customer) {
            $sisaKasbon = $sisa;
        } else {
            $fail('Uang pembayaran kurang ' . format_rupiah($sisa) . ' dari total belanja (' . format_rupiah($total) . ').', 422);
        }
    }

    $primaryMethod = $payments[0]['metode'] ?? 'kasbon';
    $kodeTransaksi = 'TRX-' . date('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(2)));
    $poinEarned = ($customer && $total > 0) ? (int) floor($total / 10000) : 0;
    $branchId = $shift['branch_id'] ?? $user['branch_id'] ?? null;
    $catatanDb = $catatan !== '' ? mb_substr($catatan, 0, 255) : null;

    $insertTrx = $pdo->prepare(
        'INSERT INTO transactions
            (kode_transaksi, client_uuid, user_id, shift_id, branch_id, customer_id, tanggal_transaksi,
             subtotal, diskon, voucher_id, voucher_diskon, pajak_persen, pajak_nominal,
             service_persen, service_nominal, total_belanja, uang_bayar, kembalian,
             metode_bayar, status, catatan, is_offline, poin_earned)
         VALUES
            (:kode_transaksi, :client_uuid, :user_id, :shift_id, :branch_id, :customer_id, :tanggal_transaksi,
             :subtotal, :diskon, :voucher_id, :voucher_diskon, :pajak_persen, :pajak_nominal,
             :service_persen, :service_nominal, :total_belanja, :uang_bayar, :kembalian,
             :metode_bayar, :status, :catatan, :is_offline, :poin_earned)'
    );
    $insertTrx->execute([
        'kode_transaksi'    => $kodeTransaksi,
        'client_uuid'       => $clientUuid !== '' ? $clientUuid : null,
        'user_id'           => $userId,
        'shift_id'          => (int) $shift['id'],
        'branch_id'         => $branchId !== null ? (int) $branchId : null,
        'customer_id'       => $customer ? (int) $customer['id'] : null,
        'tanggal_transaksi' => $tanggalTransaksi,
        'subtotal'          => $subtotal,
        'diskon'            => $diskon,
        'voucher_id'        => $voucherId,
        'voucher_diskon'    => $voucherDiskon,
        'pajak_persen'      => $taxPct,
        'pajak_nominal'     => $taxNominal,
        'service_persen'    => $servicePct,
        'service_nominal'   => $serviceNominal,
        'total_belanja'     => $total,
        'uang_bayar'        => $paidTotal,
        'kembalian'         => $kembalian,
        'metode_bayar'      => $primaryMethod,
        'status'            => 'selesai',
        'catatan'           => $catatanDb,
        'is_offline'        => $isOffline,
        'poin_earned'       => $poinEarned,
    ]);
    $transactionId = (int) $pdo->lastInsertId();

    $insertDetail = $pdo->prepare(
        'INSERT INTO transaction_details
            (transaction_id, product_id, variant_id, kode_barang, nama_produk, nama_variasi, harga_satuan, harga_modal, jumlah, subtotal)
         VALUES
            (:transaction_id, :product_id, :variant_id, :kode_barang, :nama_produk, :nama_variasi, :harga_satuan, :harga_modal, :jumlah, :subtotal)'
    );
    $updateStock = $pdo->prepare('UPDATE products SET stok = :stok WHERE id = :id');
    $runningStock = $stockBase;

    foreach ($resolved as $item) {
        $insertDetail->execute([
            'transaction_id' => $transactionId,
            'product_id'     => $item['product_id'],
            'variant_id'     => $item['variant_id'],
            'kode_barang'    => $item['kode_barang'],
            'nama_produk'    => $item['nama_produk'],
            'nama_variasi'   => $item['nama_variasi'],
            'harga_satuan'   => $item['harga_satuan'],
            'harga_modal'    => $item['harga_modal'],
            'jumlah'         => $item['jumlah'],
            'subtotal'       => $item['subtotal'],
        ]);

        $pid = $item['product_id'];
        $before = $runningStock[$pid];
        $after = $before - $item['jumlah'];
        $runningStock[$pid] = $after;
        $updateStock->execute(['stok' => $after, 'id' => $pid]);
        log_stock_movement(
            $pdo,
            $pid,
            'penjualan',
            -$item['jumlah'],
            $before,
            $kodeTransaksi,
            $item['nama_variasi'] ? 'Varian: ' . $item['nama_variasi'] : null,
            $item['variant_id'],
            $userId
        );
    }

    $insertPayment = $pdo->prepare(
        'INSERT INTO transaction_payments (transaction_id, metode, jumlah, referensi)
         VALUES (:transaction_id, :metode, :jumlah, :referensi)'
    );
    foreach ($payments as $p) {
        $insertPayment->execute([
            'transaction_id' => $transactionId,
            'metode'         => $p['metode'],
            'jumlah'         => $p['jumlah'],
            'referensi'      => $p['referensi'],
        ]);
    }

    if ($sisaKasbon > 0 && $customer) {
        $insRec = $pdo->prepare(
            "INSERT INTO receivables (transaction_id, customer_id, jumlah_awal, jumlah_dibayar, status)
             VALUES (:tid, :cid, :awal, 0, 'belum_lunas')"
        );
        $insRec->execute([
            'tid'  => $transactionId,
            'cid'  => (int) $customer['id'],
            'awal' => $sisaKasbon,
        ]);
    }

    if ($customer && $poinEarned > 0) {
        $pdo->prepare('UPDATE customers SET poin = poin + :p WHERE id = :id')
            ->execute(['p' => $poinEarned, 'id' => (int) $customer['id']]);
    }

    if ($heldId > 0) {
        $pdo->prepare('DELETE FROM held_transactions WHERE id = :id AND user_id = :uid')
            ->execute(['id' => $heldId, 'uid' => $userId]);
    }

    $pdo->commit();

    json_out([
        'success'     => true,
        'duplicate'   => false,
        'message'     => 'Transaksi berhasil disimpan.',
        'transaction' => build_transaction_data($pdo, $transactionId),
        'store'       => store_receipt_info(),
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    // Balapan idempotensi: client_uuid sudah tersimpan oleh request lain
    if ($clientUuid !== '' && $e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062) {
        $stmt = $pdo->prepare('SELECT id FROM transactions WHERE client_uuid = :u LIMIT 1');
        $stmt->execute(['u' => $clientUuid]);
        $existingId = (int) $stmt->fetchColumn();
        if ($existingId > 0) {
            json_out([
                'success'     => true,
                'duplicate'   => true,
                'message'     => 'Transaksi ini sudah tersimpan sebelumnya.',
                'transaction' => build_transaction_data($pdo, $existingId),
                'store'       => store_receipt_info(),
            ]);
        }
    }
    json_out(['success' => false, 'message' => 'Gagal menyimpan transaksi ke database.'], 500);
}
