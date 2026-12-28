<?php
declare(strict_types=1);

const SCHEMA_VERSION = 1;

function db_table_exists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t'
    );
    $stmt->execute(['t' => $table]);
    return (int) $stmt->fetchColumn() > 0;
}

function db_column_exists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE() AND table_name = :t AND column_name = :c'
    );
    $stmt->execute(['t' => $table, 'c' => $column]);
    return (int) $stmt->fetchColumn() > 0;
}

function db_index_exists(PDO $pdo, string $table, string $index): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.statistics
         WHERE table_schema = DATABASE() AND table_name = :t AND index_name = :i'
    );
    $stmt->execute(['t' => $table, 'i' => $index]);
    return (int) $stmt->fetchColumn() > 0;
}

function db_add_column(PDO $pdo, string $table, string $column, string $definition): void
{
    if (!db_column_exists($pdo, $table, $column)) {
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
    }
}

function db_add_index(PDO $pdo, string $table, string $index, string $columnsSql, bool $unique = false): void
{
    if (!db_index_exists($pdo, $table, $index)) {
        $kind = $unique ? 'UNIQUE KEY' : 'KEY';
        $pdo->exec("ALTER TABLE `{$table}` ADD {$kind} `{$index}` ({$columnsSql})");
    }
}

/**
 * Pastikan skema database sudah versi terbaru. Dipanggil sekali per request
 * dari get_db(), hanya satu query ringan jika sudah terbaru.
 */
function ensure_schema(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        if (db_table_exists($pdo, 'settings')) {
            $stmt = $pdo->query("SELECT v FROM settings WHERE k = 'schema_version' LIMIT 1");
            $version = $stmt ? (int) $stmt->fetchColumn() : 0;
            if ($version >= SCHEMA_VERSION) {
                return;
            }
        }
    } catch (Throwable $e) {
        // lanjut ke migrasi
    }

    run_migrations($pdo);
}

function run_migrations(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS `settings` (
        `k` VARCHAR(64) NOT NULL,
        `v` TEXT NULL,
        PRIMARY KEY (`k`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `branches` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `nama` VARCHAR(100) NOT NULL,
        `alamat` VARCHAR(255) NULL,
        `telepon` VARCHAR(40) NULL,
        `aktif` TINYINT(1) NOT NULL DEFAULT 1,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `users` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `username` VARCHAR(50) NOT NULL,
        `password` VARCHAR(255) NOT NULL,
        `nama_lengkap` VARCHAR(100) NOT NULL,
        `role` ENUM('pemilik','admin','kasir') NOT NULL DEFAULT 'kasir',
        `pin_hash` VARCHAR(255) NULL,
        `branch_id` INT UNSIGNED NULL,
        `aktif` TINYINT(1) NOT NULL DEFAULT 1,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_users_username` (`username`),
        KEY `idx_users_branch` (`branch_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `categories` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `nama` VARCHAR(100) NOT NULL,
        `aktif` TINYINT(1) NOT NULL DEFAULT 1,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_categories_nama` (`nama`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `products` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `kode_barang` VARCHAR(50) NOT NULL,
        `nama_produk` VARCHAR(150) NOT NULL,
        `kategori_id` INT UNSIGNED NULL,
        `harga` DECIMAL(15,2) NOT NULL,
        `harga_modal` DECIMAL(15,2) NOT NULL DEFAULT 0,
        `stok` INT NOT NULL DEFAULT 0,
        `stok_minimum` INT NOT NULL DEFAULT 10,
        `aktif` TINYINT(1) NOT NULL DEFAULT 1,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_products_kode_barang` (`kode_barang`),
        KEY `idx_products_kategori` (`kategori_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `product_variants` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `product_id` INT UNSIGNED NOT NULL,
        `nama` VARCHAR(100) NOT NULL,
        `harga` DECIMAL(15,2) NOT NULL,
        `aktif` TINYINT(1) NOT NULL DEFAULT 1,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_variants_product` (`product_id`),
        CONSTRAINT `fk_variants_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
            ON UPDATE CASCADE ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `suppliers` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `nama` VARCHAR(150) NOT NULL,
        `telepon` VARCHAR(40) NULL,
        `email` VARCHAR(120) NULL,
        `alamat` VARCHAR(255) NULL,
        `catatan` VARCHAR(255) NULL,
        `aktif` TINYINT(1) NOT NULL DEFAULT 1,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `customers` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `nama` VARCHAR(150) NOT NULL,
        `telepon` VARCHAR(40) NULL,
        `email` VARCHAR(120) NULL,
        `alamat` VARCHAR(255) NULL,
        `poin` INT NOT NULL DEFAULT 0,
        `aktif` TINYINT(1) NOT NULL DEFAULT 1,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_customers_telepon` (`telepon`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `shifts` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `user_id` INT UNSIGNED NOT NULL,
        `branch_id` INT UNSIGNED NULL,
        `opened_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `modal_awal` DECIMAL(15,2) NOT NULL DEFAULT 0,
        `closed_at` DATETIME NULL,
        `expected_cash` DECIMAL(15,2) NULL,
        `actual_cash` DECIMAL(15,2) NULL,
        `selisih` DECIMAL(15,2) NULL,
        `catatan` VARCHAR(255) NULL,
        `status` ENUM('buka','tutup') NOT NULL DEFAULT 'buka',
        PRIMARY KEY (`id`),
        KEY `idx_shifts_user_status` (`user_id`, `status`),
        KEY `idx_shifts_opened` (`opened_at`),
        CONSTRAINT `fk_shifts_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
            ON UPDATE CASCADE ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `transactions` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `kode_transaksi` VARCHAR(50) NOT NULL,
        `client_uuid` VARCHAR(64) NULL,
        `user_id` INT UNSIGNED NOT NULL,
        `shift_id` INT UNSIGNED NULL,
        `branch_id` INT UNSIGNED NULL,
        `customer_id` INT UNSIGNED NULL,
        `tanggal_transaksi` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `subtotal` DECIMAL(15,2) NOT NULL DEFAULT 0,
        `diskon` DECIMAL(15,2) NOT NULL DEFAULT 0,
        `voucher_id` INT UNSIGNED NULL,
        `voucher_diskon` DECIMAL(15,2) NOT NULL DEFAULT 0,
        `pajak_persen` DECIMAL(5,2) NOT NULL DEFAULT 0,
        `pajak_nominal` DECIMAL(15,2) NOT NULL DEFAULT 0,
        `service_persen` DECIMAL(5,2) NOT NULL DEFAULT 0,
        `service_nominal` DECIMAL(15,2) NOT NULL DEFAULT 0,
        `total_belanja` DECIMAL(15,2) NOT NULL,
        `uang_bayar` DECIMAL(15,2) NOT NULL,
        `kembalian` DECIMAL(15,2) NOT NULL,
        `metode_bayar` VARCHAR(20) NOT NULL DEFAULT 'tunai',
        `status` ENUM('selesai','void','retur') NOT NULL DEFAULT 'selesai',
        `catatan` VARCHAR(255) NULL,
        `is_offline` TINYINT(1) NOT NULL DEFAULT 0,
        `poin_earned` INT NOT NULL DEFAULT 0,
        `void_type` VARCHAR(20) NULL,
        `void_reason` VARCHAR(255) NULL,
        `voided_at` DATETIME NULL,
        `voided_by` INT UNSIGNED NULL,
        `approved_by` INT UNSIGNED NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_transactions_kode` (`kode_transaksi`),
        UNIQUE KEY `uq_transactions_client_uuid` (`client_uuid`),
        KEY `idx_transactions_tanggal` (`tanggal_transaksi`),
        KEY `idx_transactions_user` (`user_id`),
        KEY `idx_transactions_shift` (`shift_id`),
        KEY `idx_transactions_branch` (`branch_id`),
        KEY `idx_transactions_customer` (`customer_id`),
        KEY `idx_transactions_status` (`status`),
        CONSTRAINT `fk_transactions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`)
            ON UPDATE CASCADE ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `transaction_details` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `transaction_id` INT UNSIGNED NOT NULL,
        `product_id` INT UNSIGNED NULL,
        `variant_id` INT UNSIGNED NULL,
        `kode_barang` VARCHAR(50) NOT NULL,
        `nama_produk` VARCHAR(150) NOT NULL,
        `nama_variasi` VARCHAR(100) NULL,
        `harga_satuan` DECIMAL(15,2) NOT NULL,
        `harga_modal` DECIMAL(15,2) NOT NULL DEFAULT 0,
        `jumlah` INT NOT NULL,
        `subtotal` DECIMAL(15,2) NOT NULL,
        PRIMARY KEY (`id`),
        KEY `idx_details_transaction` (`transaction_id`),
        KEY `idx_details_product` (`product_id`),
        CONSTRAINT `fk_details_transaction` FOREIGN KEY (`transaction_id`) REFERENCES `transactions` (`id`)
            ON UPDATE CASCADE ON DELETE CASCADE,
        CONSTRAINT `fk_details_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
            ON UPDATE CASCADE ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `transaction_payments` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `transaction_id` INT UNSIGNED NOT NULL,
        `metode` VARCHAR(20) NOT NULL,
        `jumlah` DECIMAL(15,2) NOT NULL,
        `referensi` VARCHAR(100) NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_payments_transaction` (`transaction_id`),
        KEY `idx_payments_metode` (`metode`),
        CONSTRAINT `fk_payments_transaction` FOREIGN KEY (`transaction_id`) REFERENCES `transactions` (`id`)
            ON UPDATE CASCADE ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `receivables` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `transaction_id` INT UNSIGNED NOT NULL,
        `customer_id` INT UNSIGNED NOT NULL,
        `jumlah_awal` DECIMAL(15,2) NOT NULL,
        `jumlah_dibayar` DECIMAL(15,2) NOT NULL DEFAULT 0,
        `status` ENUM('belum_lunas','lunas','batal') NOT NULL DEFAULT 'belum_lunas',
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_receivables_transaction` (`transaction_id`),
        KEY `idx_receivables_customer` (`customer_id`),
        CONSTRAINT `fk_receivables_transaction` FOREIGN KEY (`transaction_id`) REFERENCES `transactions` (`id`)
            ON UPDATE CASCADE ON DELETE CASCADE,
        CONSTRAINT `fk_receivables_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`)
            ON UPDATE CASCADE ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `receivable_payments` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `receivable_id` INT UNSIGNED NOT NULL,
        `tanggal` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `jumlah` DECIMAL(15,2) NOT NULL,
        `user_id` INT UNSIGNED NULL,
        `catatan` VARCHAR(255) NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_rp_receivable` (`receivable_id`),
        CONSTRAINT `fk_rp_receivable` FOREIGN KEY (`receivable_id`) REFERENCES `receivables` (`id`)
            ON UPDATE CASCADE ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `purchases` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `kode_purchase` VARCHAR(50) NOT NULL,
        `supplier_id` INT UNSIGNED NULL,
        `user_id` INT UNSIGNED NOT NULL,
        `branch_id` INT UNSIGNED NULL,
        `tanggal` DATE NOT NULL,
        `status` ENUM('draft','diterima','dibatalkan') NOT NULL DEFAULT 'draft',
        `total` DECIMAL(15,2) NOT NULL DEFAULT 0,
        `catatan` VARCHAR(255) NULL,
        `received_at` DATETIME NULL,
        `received_by` INT UNSIGNED NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_purchases_kode` (`kode_purchase`),
        KEY `idx_purchases_status` (`status`),
        KEY `idx_purchases_tanggal` (`tanggal`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `purchase_items` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `purchase_id` INT UNSIGNED NOT NULL,
        `product_id` INT UNSIGNED NULL,
        `nama_produk` VARCHAR(150) NOT NULL,
        `jumlah` INT NOT NULL,
        `harga_modal` DECIMAL(15,2) NOT NULL DEFAULT 0,
        `subtotal` DECIMAL(15,2) NOT NULL DEFAULT 0,
        PRIMARY KEY (`id`),
        KEY `idx_purchase_items_purchase` (`purchase_id`),
        CONSTRAINT `fk_purchase_items_purchase` FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`)
            ON UPDATE CASCADE ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `stock_movements` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `product_id` INT UNSIGNED NOT NULL,
        `variant_id` INT UNSIGNED NULL,
        `tipe` VARCHAR(20) NOT NULL,
        `jumlah` INT NOT NULL,
        `stok_sebelum` INT NOT NULL,
        `stok_sesudah` INT NOT NULL,
        `referensi` VARCHAR(60) NULL,
        `user_id` INT UNSIGNED NULL,
        `catatan` VARCHAR(255) NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_movements_product` (`product_id`),
        KEY `idx_movements_tipe` (`tipe`),
        KEY `idx_movements_created` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `held_transactions` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `user_id` INT UNSIGNED NOT NULL,
        `shift_id` INT UNSIGNED NULL,
        `branch_id` INT UNSIGNED NULL,
        `label` VARCHAR(100) NULL,
        `cart_json` MEDIUMTEXT NOT NULL,
        `total_estimasi` DECIMAL(15,2) NOT NULL DEFAULT 0,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_held_user` (`user_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `expenses` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `tanggal` DATE NOT NULL,
        `kategori` VARCHAR(60) NOT NULL DEFAULT 'Umum',
        `keterangan` VARCHAR(255) NULL,
        `jumlah` DECIMAL(15,2) NOT NULL,
        `user_id` INT UNSIGNED NULL,
        `branch_id` INT UNSIGNED NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_expenses_tanggal` (`tanggal`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `vouchers` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `kode` VARCHAR(40) NOT NULL,
        `tipe` ENUM('nominal','persen') NOT NULL DEFAULT 'nominal',
        `nilai` DECIMAL(15,2) NOT NULL,
        `min_belanja` DECIMAL(15,2) NOT NULL DEFAULT 0,
        `maks_diskon` DECIMAL(15,2) NOT NULL DEFAULT 0,
        `aktif` TINYINT(1) NOT NULL DEFAULT 1,
        `berlaku_sampai` DATE NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_vouchers_kode` (`kode`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `audit_logs` (
        `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
        `user_id` INT UNSIGNED NULL,
        `aksi` VARCHAR(60) NOT NULL,
        `entitas` VARCHAR(40) NOT NULL,
        `entitas_id` INT UNSIGNED NULL,
        `detail` TEXT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_audit_created` (`created_at`),
        KEY `idx_audit_entitas` (`entitas`, `entitas_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // ---- Penyesuaian skema lama (jika ada) ----
    db_add_column($pdo, 'users', 'pin_hash', 'VARCHAR(255) NULL AFTER `role`');
    db_add_column($pdo, 'users', 'branch_id', 'INT UNSIGNED NULL AFTER `pin_hash`');
    db_add_column($pdo, 'users', 'aktif', 'TINYINT(1) NOT NULL DEFAULT 1 AFTER `branch_id`');
    db_add_column($pdo, 'users', 'updated_at', 'TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`');
    $pdo->exec("ALTER TABLE `users` MODIFY COLUMN `role` ENUM('pemilik','admin','kasir') NOT NULL DEFAULT 'kasir'");
    db_add_index($pdo, 'users', 'idx_users_branch', '`branch_id`');

    db_add_column($pdo, 'products', 'kategori_id', 'INT UNSIGNED NULL AFTER `nama_produk`');
    db_add_column($pdo, 'products', 'harga_modal', 'DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `harga`');
    db_add_column($pdo, 'products', 'stok_minimum', 'INT NOT NULL DEFAULT 10 AFTER `stok`');
    db_add_column($pdo, 'products', 'aktif', 'TINYINT(1) NOT NULL DEFAULT 1 AFTER `stok_minimum`');
    db_add_index($pdo, 'products', 'idx_products_kategori', '`kategori_id`');

    $trxColumns = [
        'client_uuid'    => 'VARCHAR(64) NULL AFTER `kode_transaksi`',
        'shift_id'       => 'INT UNSIGNED NULL AFTER `user_id`',
        'branch_id'      => 'INT UNSIGNED NULL AFTER `shift_id`',
        'customer_id'    => 'INT UNSIGNED NULL AFTER `branch_id`',
        'subtotal'       => 'DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `tanggal_transaksi`',
        'diskon'         => 'DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `subtotal`',
        'voucher_id'     => 'INT UNSIGNED NULL AFTER `diskon`',
        'voucher_diskon' => 'DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `voucher_id`',
        'pajak_persen'   => 'DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER `voucher_diskon`',
        'pajak_nominal'  => 'DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `pajak_persen`',
        'service_persen' => 'DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER `pajak_nominal`',
        'service_nominal'=> 'DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `service_persen`',
        'metode_bayar'   => "VARCHAR(20) NOT NULL DEFAULT 'tunai' AFTER `kembalian`",
        'status'         => "ENUM('selesai','void','retur') NOT NULL DEFAULT 'selesai' AFTER `metode_bayar`",
        'catatan'        => 'VARCHAR(255) NULL AFTER `status`',
        'is_offline'     => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER `catatan`',
        'poin_earned'    => 'INT NOT NULL DEFAULT 0 AFTER `is_offline`',
        'void_type'      => 'VARCHAR(20) NULL AFTER `poin_earned`',
        'void_reason'    => 'VARCHAR(255) NULL AFTER `void_type`',
        'voided_at'      => 'DATETIME NULL AFTER `void_reason`',
        'voided_by'      => 'INT UNSIGNED NULL AFTER `voided_at`',
        'approved_by'    => 'INT UNSIGNED NULL AFTER `voided_by`',
    ];
    foreach ($trxColumns as $col => $definition) {
        db_add_column($pdo, 'transactions', $col, $definition);
    }
    db_add_index($pdo, 'transactions', 'uq_transactions_client_uuid', '`client_uuid`', true);
    db_add_index($pdo, 'transactions', 'idx_transactions_shift', '`shift_id`');
    db_add_index($pdo, 'transactions', 'idx_transactions_branch', '`branch_id`');
    db_add_index($pdo, 'transactions', 'idx_transactions_customer', '`customer_id`');
    db_add_index($pdo, 'transactions', 'idx_transactions_status', '`status`');

    db_add_column($pdo, 'transaction_details', 'variant_id', 'INT UNSIGNED NULL AFTER `product_id`');
    db_add_column($pdo, 'transaction_details', 'nama_variasi', 'VARCHAR(100) NULL AFTER `nama_produk`');
    db_add_column($pdo, 'transaction_details', 'harga_modal', 'DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `harga_satuan`');

    // ---- Data awal & normalisasi ----
    $defaults = [
        'store_name'        => 'Aplikasi Kasir',
        'store_address'     => '',
        'store_phone'       => '',
        'tax_percent'       => '0',
        'service_percent'   => '0',
        'receipt_footer'    => 'Terima kasih telah berbelanja',
        'low_stock_default' => '10',
    ];
    $insSetting = $pdo->prepare('INSERT IGNORE INTO settings (k, v) VALUES (:k, :v)');
    foreach ($defaults as $k => $v) {
        $insSetting->execute(['k' => $k, 'v' => $v]);
    }

    $branchId = (int) $pdo->query('SELECT id FROM branches ORDER BY id ASC LIMIT 1')->fetchColumn();
    if ($branchId <= 0) {
        $pdo->exec("INSERT INTO branches (nama, alamat, telepon) VALUES ('Cabang Utama', '', '')");
        $branchId = (int) $pdo->lastInsertId();
    }

    $userCount = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    if ($userCount === 0) {
        $insUser = $pdo->prepare(
            'INSERT INTO users (username, password, nama_lengkap, role, pin_hash, branch_id, aktif)
             VALUES (:username, :password, :nama, :role, :pin, :branch, 1)'
        );
        $seeds = [
            ['admin', 'admin123', 'Pemilik', 'pemilik', '1234'],
            ['supervisor', 'supervisor123', 'Supervisor', 'admin', '2468'],
            ['kasir', 'kasir123', 'Kasir', 'kasir', '5678'],
        ];
        foreach ($seeds as $s) {
            $insUser->execute([
                'username' => $s[0],
                'password' => password_hash($s[1], PASSWORD_DEFAULT),
                'nama'     => $s[2],
                'role'     => $s[3],
                'pin'      => password_hash($s[4], PASSWORD_DEFAULT),
                'branch'   => $branchId,
            ]);
        }
    }

    // Akun admin lama menjadi Pemilik (jika belum ada pemilik sama sekali)
    $hasPemilik = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'pemilik'")->fetchColumn();
    if ($hasPemilik === 0) {
        $stmt = $pdo->prepare("UPDATE users SET role = 'pemilik' WHERE username = 'admin' AND role = 'admin'");
        $stmt->execute();
    }
    // Beri PIN default untuk pemilik lama yang belum punya PIN
    $pdo->prepare("UPDATE users SET pin_hash = :pin WHERE pin_hash IS NULL AND username = 'admin'")
        ->execute(['pin' => password_hash('1234', PASSWORD_DEFAULT)]);
    $pdo->prepare('UPDATE users SET branch_id = :branch WHERE branch_id IS NULL')
        ->execute(['branch' => $branchId]);

    // Transaksi lama: lengkapi kolom baru dan pembayaran tunai
    $pdo->exec('UPDATE transactions SET subtotal = total_belanja WHERE subtotal = 0 AND total_belanja > 0');
    $pdo->prepare('UPDATE transactions SET branch_id = :branch WHERE branch_id IS NULL')
        ->execute(['branch' => $branchId]);
    $pdo->exec("INSERT INTO transaction_payments (transaction_id, metode, jumlah, referensi)
                SELECT t.id, 'tunai', t.uang_bayar, 'migrasi'
                FROM transactions t
                WHERE NOT EXISTS (SELECT 1 FROM transaction_payments p WHERE p.transaction_id = t.id)");

    $pdo->prepare('INSERT INTO settings (k, v) VALUES (:k, :v) ON DUPLICATE KEY UPDATE v = VALUES(v)')
        ->execute(['k' => 'schema_version', 'v' => (string) SCHEMA_VERSION]);
}
