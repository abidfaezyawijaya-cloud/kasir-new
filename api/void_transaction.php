<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/transaction.php';

require_can('riwayat', true);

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

$transactionId = (int) ($payload['id'] ?? 0);
$jenis = strtolower(trim((string) ($payload['jenis'] ?? '')));
$alasan = trim((string) ($payload['alasan'] ?? ''));
$supUsername = trim((string) ($payload['supervisor_username'] ?? ''));
$supPin = trim((string) ($payload['supervisor_pin'] ?? ''));

if ($transactionId <= 0) {
    json_out(['success' => false, 'message' => 'ID transaksi tidak valid.'], 422);
}
if (!in_array($jenis, ['void', 'retur'], true)) {
    json_out(['success' => false, 'message' => 'Jenis pembatalan tidak valid (void/retur).'], 422);
}
if (mb_strlen($alasan) < 3) {
    json_out(['success' => false, 'message' => 'Alasan void/retur wajib diisi (minimal 3 karakter).'], 422);
}
if ($supUsername === '' || $supPin === '') {
    json_out(['success' => false, 'message' => 'Persetujuan supervisor diperlukan: masukkan username dan PIN supervisor.'], 422);
}

$pdo = get_db();
$user = current_user();
$userId = (int) $user['id'];

$supervisor = verify_supervisor($supUsername, $supPin);
if (!$supervisor) {
    json_out(['success' => false, 'message' => 'Username atau PIN supervisor tidak valid.'], 403);
}

$fail = static function (string $message, int $status) use ($pdo): never {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    json_out(['success' => false, 'message' => $message], $status);
};

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare('SELECT * FROM transactions WHERE id = :id FOR UPDATE');
    $stmt->execute(['id' => $transactionId]);
    $trx = $stmt->fetch();
    if (!$trx) {
        $fail('Transaksi tidak ditemukan.', 404);
    }
    if ((string) $trx['status'] !== 'selesai') {
        $label = $trx['status'] === 'void' ? 'dibatalkan (void)' : 'diretur';
        $fail('Transaksi sudah ' . $label . ' sebelumnya.', 409);
    }

    $detailsStmt = $pdo->prepare('SELECT * FROM transaction_details WHERE transaction_id = :id ORDER BY id ASC');
    $detailsStmt->execute(['id' => $transactionId]);
    $details = $detailsStmt->fetchAll();
    if (!$details) {
        $fail('Rincian transaksi tidak ditemukan.', 404);
    }

    $tipeMovement = $jenis === 'void' ? 'pembatalan' : 'retur';
    $selectProduct = $pdo->prepare('SELECT id, nama_produk, stok FROM products WHERE id = :id FOR UPDATE');
    $updateProduct = $pdo->prepare('UPDATE products SET stok = :stok WHERE id = :id');
    $note = mb_substr(($jenis === 'void' ? 'Void: ' : 'Retur: ') . $alasan, 0, 255);

    foreach ($details as $d) {
        $pid = (int) $d['product_id'];
        $qty = (int) $d['jumlah'];
        if ($pid <= 0 || $qty <= 0) {
            continue;
        }
        $selectProduct->execute(['id' => $pid]);
        $product = $selectProduct->fetch();
        if (!$product) {
            continue;
        }
        $before = (int) $product['stok'];
        $after = $before + $qty;
        $updateProduct->execute(['stok' => $after, 'id' => $pid]);
        log_stock_movement(
            $pdo,
            $pid,
            $tipeMovement,
            $qty,
            $before,
            (string) $trx['kode_transaksi'],
            $note,
            !empty($d['variant_id']) ? (int) $d['variant_id'] : null,
            $userId
        );
    }

    // Batalkan piutang yang belum lunas
    $pdo->prepare("UPDATE receivables SET status = 'batal' WHERE transaction_id = :id AND status = 'belum_lunas'")
        ->execute(['id' => $transactionId]);

    // Tarik kembali poin pelanggan yang diperoleh dari transaksi ini
    if (!empty($trx['customer_id']) && (int) $trx['poin_earned'] > 0) {
        $pdo->prepare('UPDATE customers SET poin = GREATEST(0, poin - :p) WHERE id = :id')
            ->execute(['p' => (int) $trx['poin_earned'], 'id' => (int) $trx['customer_id']]);
    }

    $updateTrx = $pdo->prepare(
        'UPDATE transactions
         SET status = :status, void_type = :tipe, void_reason = :alasan,
             voided_at = NOW(), voided_by = :by, approved_by = :approved
         WHERE id = :id'
    );
    $updateTrx->execute([
        'status'   => $jenis,
        'tipe'     => $jenis,
        'alasan'   => mb_substr($alasan, 0, 255),
        'by'       => $userId,
        'approved' => (int) $supervisor['id'],
        'id'       => $transactionId,
    ]);

    audit_log(
        $jenis === 'void' ? 'void_transaksi' : 'retur_transaksi',
        'transactions',
        $transactionId,
        [
            'kode_transaksi'   => $trx['kode_transaksi'],
            'alasan'           => $alasan,
            'approved_by'      => $supervisor['username'] . ' (' . $supervisor['nama_lengkap'] . ')',
            'total_belanja'    => (float) $trx['total_belanja'],
            'metode_bayar'     => $trx['metode_bayar'],
        ]
    );

    $pdo->commit();

    $successMessage = $jenis === 'void'
        ? 'Transaksi ' . $trx['kode_transaksi'] . ' berhasil di-void. Stok telah dikembalikan.'
        : 'Retur transaksi ' . $trx['kode_transaksi'] . ' berhasil. Stok telah dikembalikan.';
    set_flash('success', $successMessage);

    json_out([
        'success'     => true,
        'message'     => $successMessage,
        'transaction' => build_transaction_data($pdo, $transactionId),
        'approved_by' => [
            'id'       => (int) $supervisor['id'],
            'username' => (string) $supervisor['username'],
            'nama'     => (string) $supervisor['nama_lengkap'],
            'role'     => (string) $supervisor['role'],
        ],
        'refund'      => (float) $trx['total_belanja'],
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    json_out(['success' => false, 'message' => 'Gagal memproses void/retur transaksi.'], 500);
}
