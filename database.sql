-- Database: kasir_db
-- Skema lengkap (users, roles, shift, produk/varian, stok, pembelian, pelanggan,
-- piutang, voucher, laporan, audit, dll) dibuat otomatis oleh aplikasi
-- melalui includes/migrate.php saat koneksi pertama (dan otomatis dimigrasikan
-- untuk database versi lama tanpa menghapus data).

CREATE DATABASE IF NOT EXISTS `kasir_db`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `kasir_db`;
