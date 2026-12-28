<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

require_can('pos', true);

$pdo = get_db();
$user = current_user();
$userId = (int) $user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $id = (int) ($_GET['id'] ?? 0);
    if ($id > 0) {
        $stmt = $pdo->prepare('SELECT * FROM held_transactions WHERE id = :id AND user_id = :uid LIMIT 1');
        $stmt->execute(['id' => $id, 'uid' => $userId]);
        $row = $stmt->fetch();
        if (!$row) {
            json_out(['success' => false, 'message' => 'Transaksi ditahan tidak ditemukan.'], 404);
        }
        $cart = json_decode((string) $row['cart_json'], true);
        json_out([
            'success' => true,
            'held' => [
                'id'    => (int) $row['id'],
                'label' => (string) ($row['label'] ?? ''),
                'cart'  => is_array($cart) ? $cart : [],
            ],
        ]);
    }

    $stmt = $pdo->prepare('SELECT id, label, cart_json, total_estimasi, created_at FROM held_transactions WHERE user_id = :uid ORDER BY id DESC');
    $stmt->execute(['uid' => $userId]);
    $list = [];
    foreach ($stmt->fetchAll() as $row) {
        $cart = json_decode((string) $row['cart_json'], true);
        $itemCount = 0;
        if (is_array($cart) && isset($cart['cart']) && is_array($cart['cart'])) {
            foreach ($cart['cart'] as $ci) {
                $itemCount += (int) ($ci['jumlah'] ?? 0);
            }
        }
        $list[] = [
            'id'             => (int) $row['id'],
            'label'          => (string) ($row['label'] ?? ''),
            'total_estimasi' => (float) $row['total_estimasi'],
            'item_count'     => $itemCount,
            'created_at'     => format_tanggal((string) $row['created_at']),
        ];
    }
    json_out(['success' => true, 'held' => $list]);
}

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
    json_out(['success' => false, 'message' => 'Token keamanan tidak valid.'], 403);
}

$action = (string) ($payload['action'] ?? '');

if ($action === 'save') {
    $cart = $payload['cart'] ?? null;
    if (!is_array($cart) || empty($cart['cart'])) {
        json_out(['success' => false, 'message' => 'Keranjang masih kosong.'], 422);
    }
    $label = trim((string) ($payload['label'] ?? ''));
    if ($label === '') {
        $label = 'Transaksi ' . date('d/m H:i');
    }
    $total = (float) ($payload['total_estimasi'] ?? 0);
    $shift = get_open_shift($userId);
    $branchId = $shift['branch_id'] ?? $user['branch_id'] ?? null;

    $stmt = $pdo->prepare(
        'INSERT INTO held_transactions (user_id, shift_id, branch_id, label, cart_json, total_estimasi)
         VALUES (:uid, :sid, :bid, :label, :cart, :total)'
    );
    $stmt->execute([
        'uid'   => $userId,
        'sid'   => $shift ? (int) $shift['id'] : null,
        'bid'   => $branchId !== null ? (int) $branchId : null,
        'label' => mb_substr($label, 0, 100),
        'cart'  => json_encode($cart, JSON_UNESCAPED_UNICODE),
        'total' => $total,
    ]);
    json_out(['success' => true, 'id' => (int) $pdo->lastInsertId(), 'label' => $label]);
}

if ($action === 'delete') {
    $id = (int) ($payload['id'] ?? 0);
    $stmt = $pdo->prepare('DELETE FROM held_transactions WHERE id = :id AND user_id = :uid');
    $stmt->execute(['id' => $id, 'uid' => $userId]);
    json_out(['success' => true]);
}

json_out(['success' => false, 'message' => 'Aksi tidak dikenali.'], 422);
