<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

require_can('pos', true);

$pdo = get_db();
$user = current_user();
$userId = (int) $user['id'];

$productsRaw = $pdo->query(
    'SELECT id, kode_barang, nama_produk, kategori_id, harga, stok, stok_minimum
     FROM products WHERE aktif = 1 ORDER BY nama_produk ASC'
)->fetchAll();

$variantsByProduct = [];
$variants = $pdo->query(
    'SELECT id, product_id, nama, harga FROM product_variants WHERE aktif = 1 ORDER BY id ASC'
)->fetchAll();
foreach ($variants as $v) {
    $variantsByProduct[(int) $v['product_id']][] = [
        'id'    => (int) $v['id'],
        'nama'  => (string) $v['nama'],
        'harga' => (float) $v['harga'],
    ];
}

$products = [];
foreach ($productsRaw as $p) {
    $products[] = [
        'id'           => (int) $p['id'],
        'kode_barang'  => (string) $p['kode_barang'],
        'nama_produk'  => (string) $p['nama_produk'],
        'kategori_id'  => $p['kategori_id'] !== null ? (int) $p['kategori_id'] : null,
        'harga'        => (float) $p['harga'],
        'stok'         => (int) $p['stok'],
        'stok_minimum' => (int) $p['stok_minimum'],
        'variants'     => $variantsByProduct[(int) $p['id']] ?? [],
    ];
}

$categories = $pdo->query('SELECT id, nama FROM categories WHERE aktif = 1 ORDER BY nama ASC')->fetchAll();

$customers = $pdo->query(
    'SELECT id, nama, telepon, email, poin FROM customers WHERE aktif = 1 ORDER BY nama ASC'
)->fetchAll();

$openShift = get_open_shift($userId);

$heldStmt = $pdo->prepare(
    'SELECT id, label, total_estimasi, created_at FROM held_transactions WHERE user_id = :uid ORDER BY id DESC'
);
$heldStmt->execute(['uid' => $userId]);
$held = [];
foreach ($heldStmt->fetchAll() as $h) {
    $held[] = [
        'id'              => (int) $h['id'],
        'label'           => (string) ($h['label'] ?? ''),
        'total_estimasi'  => (float) $h['total_estimasi'],
        'created_at'      => format_tanggal((string) $h['created_at']),
    ];
}

json_out([
    'success'    => true,
    'server_time'=> date('c'),
    'settings'   => [
        'store_name'      => setting('store_name', 'Aplikasi Kasir'),
        'store_address'   => setting('store_address', ''),
        'store_phone'     => setting('store_phone', ''),
        'receipt_footer'  => setting('receipt_footer', 'Terima kasih telah berbelanja'),
        'tax_percent'     => (float) setting('tax_percent', '0'),
        'service_percent' => (float) setting('service_percent', '0'),
    ],
    'products'   => $products,
    'categories' => array_map(static fn($c) => ['id' => (int) $c['id'], 'nama' => (string) $c['nama']], $categories),
    'customers'  => array_map(static fn($c) => [
        'id'      => (int) $c['id'],
        'nama'    => (string) $c['nama'],
        'telepon' => (string) ($c['telepon'] ?? ''),
        'email'   => (string) ($c['email'] ?? ''),
        'poin'    => (int) $c['poin'],
    ], $customers),
    'shift'      => $openShift ? [
        'id'         => (int) $openShift['id'],
        'opened_at'  => format_tanggal((string) $openShift['opened_at']),
        'modal_awal' => (float) $openShift['modal_awal'],
        'branch_id'  => $openShift['branch_id'] !== null ? (int) $openShift['branch_id'] : null,
    ] : null,
    'held'       => $held,
]);
