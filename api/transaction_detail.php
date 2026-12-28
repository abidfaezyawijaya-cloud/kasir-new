<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/transaction.php';

require_can('riwayat', true);

$id = (int) ($_GET['id'] ?? 0);
if ($id <= 0) {
    json_out(['success' => false, 'message' => 'ID transaksi tidak valid.'], 422);
}

$pdo = get_db();

$data = build_transaction_data($pdo, $id);
if (!$data) {
    json_out(['success' => false, 'message' => 'Transaksi tidak ditemukan.'], 404);
}

json_out(['success' => true, 'transaction' => $data, 'store' => store_receipt_info(), 'can_approve' => can('approve_void')]);
