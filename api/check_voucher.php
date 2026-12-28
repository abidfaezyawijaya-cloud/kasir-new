<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/transaction.php';

require_can('pos', true);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_out(['success' => false, 'message' => 'Metode tidak diizinkan.'], 405);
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

$code = (string) ($payload['kode'] ?? '');
$subtotal = (float) ($payload['subtotal'] ?? 0);
if ($subtotal < 0) {
    $subtotal = 0;
}

$result = validate_voucher(get_db(), $code, $subtotal);
if (!$result['ok']) {
    json_out(['success' => false, 'message' => $result['message']], 422);
}

json_out(['success' => true, 'voucher' => $result['voucher']]);
