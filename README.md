# Aplikasi Kasir (POS)

Aplikasi kasir berbasis web (PHP + MySQL) yang direvisi mengikuti **Requirement Document - Aplikasi Kasir (v0.1)**.
Dirancang untuk usaha kecil/menengah dengan tampilan bahasa Indonesia, dukungan perangkat tablet/desktop, dan mode offline untuk transaksi tunai.

## Akun Demo

| Peran | Username | Password | PIN |
| --- | --- | --- | --- |
| Pemilik | `admin` | `admin123` | `1234` |
| Admin/Supervisor | `supervisor` | `supervisor123` | `2468` |
| Kasir | `kasir` | `kasir123` | `5678` |

PIN dapat digunakan untuk login cepat di halaman login dan sebagai persetujuan void/retur.
Segera ganti password & PIN melalui menu **Akun Saya** setelah instalasi.

## Hak Akses

| Modul | Pemilik | Admin/Supervisor | Kasir |
| --- | :-: | :-: | :-: |
| Kasir (POS), Shift, Riwayat, Pelanggan, Piutang | Ya | Ya | Ya |
| Produk & Kategori, Stok & Opname, Pembelian, Supplier | Ya | Ya | - |
| Voucher, Laporan, Pengeluaran | Ya | Ya | - |
| Persetujuan Void/Retur | Ya | Ya | Diajukan (butuh persetujuan) |
| Pengguna, Pengaturan, Log Audit, Backup, Semua Cabang | Ya | - | - |

## Fitur

- **Akun & Shift**: login username/password atau PIN, pembukaan shift dengan modal awal, penutupan shift dengan perhitungan selisih kas fisik vs tercatat.
- **Transaksi (POS)**: cari produk (nama/kode/barcode), filter kategori, varian produk, keranjang, diskon, voucher, pajak & service, tahan/lanjutkan pesanan (hold), catatan, pelanggan, kasbon.
- **Pembayaran & Struk**: tunai, QRIS, kartu, e-wallet, transfer; split bill/lebih dari satu metode; kembalian otomatis; cetak struk thermal 58mm; kirim struk via WhatsApp/Email; cetak ulang dari riwayat.
- **Void/Retur**: wajib persetujuan Admin/Supervisor/Pemilik (username + PIN) dan alasan; stok dikembalikan otomatis; piutang dan poin pelanggan disesuaikan; tercatat di audit.
- **Produk & Stok**: tambah/ubah/nonaktifkan produk, kategori, varian, harga jual & harga modal (HPP), stok minimum; stok berkurang otomatis saat penjualan; peringatan stok menipis; stok opname dengan riwayat penyesuaian; riwayat mutasi stok.
- **Pembelian**: data supplier, purchase order (PO), penerimaan barang menambah stok dan memperbarui harga modal.
- **Pelanggan**: data pelanggan, riwayat belanja, poin loyalitas, voucher diskon (nominal/persen, minimal belanja, maksimal diskon, masa berlaku), piutang/kasbon beserta pembayaran cicilan.
- **Laporan**: ringkasan penjualan harian, per produk, per kasir, per metode pembayaran, laba rugi (omzet - HPP - pengeluaran), rincian pengeluaran; filter tanggal & cabang; ekspor Excel (CSV) dan cetak/simpan PDF via browser.
- **Multi-cabang**: data cabang, pengguna terikat cabang, laporan per cabang; Pemilik dapat melihat semua cabang.
- **Offline**: transaksi tunai tetap dapat disimpan saat koneksi putus (disimpan di antrean lokal browser), lalu tersinkron otomatis saat online tanpa transaksi ganda (idempotensi `client_uuid`). Transaksi offline ditandai pada riwayat.
- **Keamanan & Audit**: password & PIN di-hash (`password_hash`), token CSRF pada semua form/API, pembatasan percobaan login, log audit untuk perubahan harga/stok/void/pengguna/pengaturan.

## Instalasi & Menjalankan

1. Salin folder proyek ke direktori web (mis. `C:\laragon\www\kasir`).
2. Pastikan PHP >= 8.1 dan MySQL >= 8.0 berjalan (Laragon/XAMPP).
3. Konfigurasi koneksi melalui environment variable (opsional): `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` (default: `127.0.0.1`, `3306`, `kasir_db`, `root`, kosong).
4. Buka aplikasi di browser (mis. `http://localhost/kasir/`). Database, tabel, dan akun demo dibuat otomatis saat koneksi pertama melalui `includes/migrate.php` (database lama ikut dimigrasikan tanpa menghapus data).
5. Untuk HTTPS di produksi, aktifkan SSL di web server dan arahkan pengguna ke `https://`.

## Mode Offline

- Service worker (`sw.js`) menyimpan aset aplikasi dan halaman POS.
- Saat offline, POS hanya mengizinkan pembayaran tunai; transaksi masuk antrean `localStorage` (`kasir_offline_queue_v1`).
- Saat koneksi kembali, antrean dikirim ke `/api/save_transaction.php`; `client_uuid` mencegah duplikasi.
- Untuk sinkronisasi ulang manual, muat ulang halaman POS saat sudah online.

## Backup

Pemilik dapat mengunduh backup database `.sql` melalui **Pengaturan → Backup Database**. Disarankan dilakukan rutin (harian) dan disimpan di lokasi terpisah.

## Struktur Folder

- `login/`, `logout/` — autentikasi akun & PIN
- `dashboard/` — ringkasan sesuai peran
- `transaksi/` — kasir (POS)
- `shift/` — buka/tutup shift
- `riwayat/` — riwayat penjualan, detail struk, void/retur
- `products/`, `stok/`, `pembelian/`, `supplier/` — inventori
- `pelanggan/`, `piutang/`, `voucher/` — pelanggan, kasbon, promo
- `laporan/`, `pengeluaran/` — laporan & laba rugi
- `pengguna/`, `pengaturan/`, `audit/`, `akun/` — administrasi
- `api/` — endpoint JSON (transaksi, voucher, held, detail, void, data POS)
- `includes/` — auth/RBAC, migrasi skema, helper transaksi & laporan, layout
- `assets/` — CSS & JS aplikasi, `sw.js` service worker

## Catatan Keputusan

- Jenis bisnis belum diputuskan, sehingga fitur vertikal (JU-01/02/03) tidak diimplementasikan.
- Multi-cabang (MC-01) diimplementasikan secara dasar: penandaan cabang pada transaksi, pengguna, shift, pengeluaran, dan filter cabang di laporan.
- Loyalty poin (1 poin per Rp 10.000 belanja) dan voucher tersedia sebagai fitur opsional.
- Ekspor "Excel" menggunakan CSV (kompatibel Excel dengan pemisah `;` dan BOM UTF-8); ekspor PDF menggunakan fitur cetak/simpan PDF browser.
