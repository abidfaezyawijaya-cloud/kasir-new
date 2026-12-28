<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/**
 * Escape HTML output untuk mencegah XSS.
 */
function e(string|int|float|null $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Format angka menjadi Rupiah (contoh: Rp 45.000).
 */
function format_rupiah(float|int|string $amount): string
{
    $num = (float) $amount;
    $sign = $num < 0 ? '-' : '';
    return $sign . 'Rp ' . number_format(abs($num), 0, ',', '.');
}

/**
 * Parse input angka harga (mendukung format 15000, 15.000, atau 15.000,50).
 */
function parse_rupiah_input(string $raw): float
{
    $clean = trim(str_ireplace('rp', '', $raw));
    $clean = str_replace(' ', '', $clean);
    if ($clean === '') {
        return -1;
    }

    if (preg_match('/^\d{1,3}(\.\d{3})+$/', $clean)) {
        $clean = str_replace('.', '', $clean);
    } elseif (str_contains($clean, ',')) {
        $clean = str_replace('.', '', $clean);
        $clean = str_replace(',', '.', $clean);
    }

    return is_numeric($clean) ? (float) $clean : -1;
}

/**
 * Format datetime SQL menjadi tampilan tanggal Indonesia.
 */
function format_tanggal(string $datetime, bool $withTime = true): string
{
    $ts = strtotime($datetime);
    if ($ts === false) {
        return $datetime;
    }
    $bulan = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    $text = date('d', $ts) . ' ' . $bulan[(int) date('n', $ts) - 1] . ' ' . date('Y', $ts);
    if ($withTime) {
        $text .= ', ' . date('H:i', $ts);
    }
    return $text;
}

function format_tanggal_saja(string $date): string
{
    return format_tanggal($date, false);
}

function is_logged_in(): bool
{
    return !empty($_SESSION['user']['id']);
}

/**
 * Data user yang sedang login.
 */
function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function role_label(?string $role): string
{
    return match ($role) {
        'pemilik' => 'Pemilik',
        'admin'   => 'Admin/Supervisor',
        'kasir'   => 'Kasir',
        default   => (string) $role,
    };
}

function role_list(): array
{
    return [
        'pemilik' => 'Pemilik',
        'admin'   => 'Admin/Supervisor',
        'kasir'   => 'Kasir',
    ];
}

/**
 * Matriks hak akses modul berdasarkan peran.
 */
function can(string $permission): bool
{
    $role = (string) ($_SESSION['user']['role'] ?? '');
    $matrix = [
        'pos'           => ['pemilik', 'admin', 'kasir'],
        'shifts'        => ['pemilik', 'admin', 'kasir'],
        'riwayat'       => ['pemilik', 'admin', 'kasir'],
        'customers'     => ['pemilik', 'admin', 'kasir'],
        'receivables'   => ['pemilik', 'admin', 'kasir'],
        'products'      => ['pemilik', 'admin'],
        'categories'    => ['pemilik', 'admin'],
        'stock'         => ['pemilik', 'admin'],
        'purchases'     => ['pemilik', 'admin'],
        'suppliers'     => ['pemilik', 'admin'],
        'reports'       => ['pemilik', 'admin'],
        'expenses'      => ['pemilik', 'admin'],
        'vouchers'      => ['pemilik', 'admin'],
        'approve_void'  => ['pemilik', 'admin'],
        'users'         => ['pemilik'],
        'settings'      => ['pemilik'],
        'audit'         => ['pemilik'],
        'backup'        => ['pemilik'],
        'all_branches'  => ['pemilik'],
    ];
    return in_array($role, $matrix[$permission] ?? [], true);
}

function refresh_session_user(): ?array
{
    $id = (int) ($_SESSION['user']['id'] ?? 0);
    if ($id <= 0) {
        return null;
    }
    $stmt = get_db()->prepare(
        'SELECT u.id, u.username, u.nama_lengkap, u.role, u.branch_id, u.aktif, b.nama AS branch_nama
         FROM users u
         LEFT JOIN branches b ON b.id = u.branch_id
         WHERE u.id = :id LIMIT 1'
    );
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();
    if (!$row || !(int) $row['aktif']) {
        unset($_SESSION['user']);
        return null;
    }
    $_SESSION['user'] = [
        'id'           => (int) $row['id'],
        'username'     => (string) $row['username'],
        'nama_lengkap' => (string) $row['nama_lengkap'],
        'role'         => (string) $row['role'],
        'branch_id'    => $row['branch_id'] !== null ? (int) $row['branch_id'] : null,
        'branch_nama'  => $row['branch_nama'] ?? null,
    ];
    return $_SESSION['user'];
}

function deny_access(bool $isApi): never
{
    if ($isApi) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Anda tidak memiliki akses untuk aksi ini.']);
        exit;
    }
    set_flash('danger', 'Anda tidak memiliki akses ke halaman tersebut.');
    header('Location: /dashboard');
    exit;
}

/**
 * Memastikan halaman hanya bisa diakses setelah login dan akun masih aktif.
 */
function require_login(bool $isApi = false): void
{
    if (!is_logged_in() || refresh_session_user() === null) {
        if ($isApi) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['success' => false, 'message' => 'Sesi login telah berakhir. Silakan login ulang.']);
            exit;
        }
        header('Location: /login');
        exit;
    }
}

function require_can(string $permission, bool $isApi = false): void
{
    require_login($isApi);
    if (!can($permission)) {
        deny_access($isApi);
    }
}

function login_user(array $userRow): void
{
    session_regenerate_id(true);
    $_SESSION['user'] = [
        'id'           => (int) $userRow['id'],
        'username'     => (string) $userRow['username'],
        'nama_lengkap' => (string) $userRow['nama_lengkap'],
        'role'         => (string) $userRow['role'],
        'branch_id'    => isset($userRow['branch_id']) && $userRow['branch_id'] !== null ? (int) $userRow['branch_id'] : null,
    ];
}

/**
 * Cari user aktif yang PIN-nya cocok (login cepat kasir).
 */
function find_user_by_pin(string $pin): ?array
{
    $pin = preg_replace('/\D+/', '', $pin) ?? '';
    if (strlen($pin) < 4) {
        return null;
    }
    $stmt = get_db()->query(
        'SELECT id, username, nama_lengkap, role, branch_id, pin_hash
         FROM users WHERE aktif = 1 AND pin_hash IS NOT NULL ORDER BY id ASC'
    );
    foreach ($stmt->fetchAll() as $row) {
        if (password_verify($pin, (string) $row['pin_hash'])) {
            return $row;
        }
    }
    return null;
}

/**
 * Verifikasi PIN supervisor/admin untuk persetujuan void/retur.
 */
function verify_supervisor(string $username, string $pin): ?array
{
    $pin = preg_replace('/\D+/', '', $pin) ?? '';
    if ($username === '' || $pin === '') {
        return null;
    }
    $stmt = get_db()->prepare(
        'SELECT id, username, nama_lengkap, role, pin_hash
         FROM users WHERE username = :u AND aktif = 1 LIMIT 1'
    );
    $stmt->execute(['u' => $username]);
    $row = $stmt->fetch();
    if (!$row || !in_array($row['role'], ['admin', 'pemilik'], true)) {
        return null;
    }
    if (empty($row['pin_hash']) || !password_verify($pin, (string) $row['pin_hash'])) {
        return null;
    }
    return $row;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verify_csrf(?string $token): bool
{
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    if ($sessionToken === '' || $token === null || $token === '') {
        return false;
    }
    return hash_equals($sessionToken, $token);
}

function set_flash(string $type, string $message): void
{
    $_SESSION['flash'] = [
        'type'    => $type,
        'message' => $message,
    ];
}

function get_flash(): ?array
{
    if (empty($_SESSION['flash'])) {
        return null;
    }
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $flash;
}

function json_out(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------- Pengaturan toko ----------

function settings_all(bool $fresh = false): array
{
    static $cache = null;
    if ($cache === null || $fresh) {
        $rows = get_db()->query('SELECT k, v FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
        $cache = is_array($rows) ? $rows : [];
    }
    return $cache;
}

function setting(string $key, string $default = ''): string
{
    $all = settings_all();
    if (!array_key_exists($key, $all) || $all[$key] === null) {
        return $default;
    }
    return (string) $all[$key];
}

function set_setting(string $key, string $value): void
{
    $stmt = get_db()->prepare(
        'INSERT INTO settings (k, v) VALUES (:k, :v) ON DUPLICATE KEY UPDATE v = VALUES(v)'
    );
    $stmt->execute(['k' => $key, 'v' => $value]);
    settings_all(true);
}

// ---------- Audit & stok ----------

function audit_log(string $aksi, string $entitas, ?int $entitasId = null, mixed $detail = null): void
{
    try {
        if (is_array($detail)) {
            $detail = json_encode($detail, JSON_UNESCAPED_UNICODE);
        } elseif ($detail !== null) {
            $detail = (string) $detail;
        }
        $stmt = get_db()->prepare(
            'INSERT INTO audit_logs (user_id, aksi, entitas, entitas_id, detail)
             VALUES (:user_id, :aksi, :entitas, :entitas_id, :detail)'
        );
        $stmt->execute([
            'user_id'    => $_SESSION['user']['id'] ?? null,
            'aksi'       => $aksi,
            'entitas'    => $entitas,
            'entitas_id' => $entitasId,
            'detail'     => $detail,
        ]);
    } catch (Throwable $e) {
        // audit tidak boleh menghentikan transaksi bisnis
    }
}

function log_stock_movement(
    PDO $pdo,
    int $productId,
    string $tipe,
    int $qtyChange,
    int $stockBefore,
    string $reference,
    ?string $note = null,
    ?int $variantId = null,
    ?int $userId = null
): void {
    $stmt = $pdo->prepare(
        'INSERT INTO stock_movements
            (product_id, variant_id, tipe, jumlah, stok_sebelum, stok_sesudah, referensi, user_id, catatan)
         VALUES (:product_id, :variant_id, :tipe, :jumlah, :sebelum, :sesudah, :ref, :user_id, :catatan)'
    );
    $stmt->execute([
        'product_id' => $productId,
        'variant_id' => $variantId,
        'tipe'       => $tipe,
        'jumlah'     => $qtyChange,
        'sebelum'    => $stockBefore,
        'sesudah'    => $stockBefore + $qtyChange,
        'ref'        => $reference,
        'user_id'    => $userId ?? ($_SESSION['user']['id'] ?? null),
        'catatan'    => $note,
    ]);
}

// ---------- Shift ----------

function get_open_shift(int $userId): ?array
{
    $stmt = get_db()->prepare(
        "SELECT s.*, b.nama AS branch_nama
         FROM shifts s
         LEFT JOIN branches b ON b.id = s.branch_id
         WHERE s.user_id = :uid AND s.status = 'buka'
         ORDER BY s.id DESC LIMIT 1"
    );
    $stmt->execute(['uid' => $userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Uang tunai yang seharusnya ada di laci kasir:
 * modal awal + penjualan tunai shift ini - refund tunai (void/retur) pada periode shift.
 */
function shift_expected_cash(array $shift, ?string $until = null): float
{
    $pdo = get_db();
    $shiftId = (int) $shift['id'];
    $userId = (int) $shift['user_id'];

    // Kas bersih per transaksi = tunai yang benar-benar masuk laci (tidak melebihi total setelah pembayaran non-tunai)
    $cashNet = static function (array $row): float {
        $total = (float) $row['total_belanja'];
        $tunai = (float) $row['tunai'];
        $nonTunai = (float) $row['non_tunai'];
        return max(0.0, min($tunai, $total - $nonTunai));
    };

    $stmt = $pdo->prepare(
        "SELECT t.id, t.total_belanja,
                COALESCE(SUM(CASE WHEN p.metode = 'tunai' THEN p.jumlah ELSE 0 END), 0) AS tunai,
                COALESCE(SUM(CASE WHEN p.metode <> 'tunai' THEN p.jumlah ELSE 0 END), 0) AS non_tunai
         FROM transactions t
         LEFT JOIN transaction_payments p ON p.transaction_id = t.id
         WHERE t.shift_id = :sid
         GROUP BY t.id, t.total_belanja"
    );
    $stmt->execute(['sid' => $shiftId]);
    $cashSales = 0.0;
    foreach ($stmt->fetchAll() as $row) {
        $cashSales += $cashNet($row);
    }

    $sql = "SELECT t.id, t.total_belanja,
                   COALESCE(SUM(CASE WHEN p.metode = 'tunai' THEN p.jumlah ELSE 0 END), 0) AS tunai,
                   COALESCE(SUM(CASE WHEN p.metode <> 'tunai' THEN p.jumlah ELSE 0 END), 0) AS non_tunai
            FROM transactions t
            LEFT JOIN transaction_payments p ON p.transaction_id = t.id
            WHERE t.status IN ('void', 'retur') AND t.voided_by = :uid AND t.voided_at >= :opened";
    $params = ['uid' => $userId, 'opened' => $shift['opened_at']];
    if ($until !== null) {
        $sql .= ' AND t.voided_at <= :until';
        $params['until'] = $until;
    }
    $sql .= ' GROUP BY t.id, t.total_belanja';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $cashRefunds = 0.0;
    foreach ($stmt->fetchAll() as $row) {
        $cashRefunds += $cashNet($row);
    }

    return round((float) $shift['modal_awal'] + $cashSales - $cashRefunds, 2);
}

function metode_bayar_list(): array
{
    return [
        'tunai'    => 'Tunai',
        'qris'     => 'QRIS',
        'kartu'    => 'Kartu',
        'e_wallet' => 'E-Wallet',
        'transfer' => 'Transfer',
    ];
}

function metode_bayar_label(string $metode): string
{
    return metode_bayar_list()[$metode] ?? ucfirst($metode);
}

function status_label(string $status): string
{
    return match ($status) {
        'selesai' => 'Selesai',
        'void'    => 'Void',
        'retur'   => 'Retur',
        default   => ucfirst($status),
    };
}

/**
 * Ambil daftar cabang yang boleh diakses user (pemilik: semua).
 */
function accessible_branches(): array
{
    $pdo = get_db();
    if (can('all_branches')) {
        return $pdo->query('SELECT id, nama FROM branches ORDER BY id ASC')->fetchAll();
    }
    $user = current_user();
    if (!$user || empty($user['branch_id'])) {
        return [];
    }
    $stmt = $pdo->prepare('SELECT id, nama FROM branches WHERE id = :id');
    $stmt->execute(['id' => (int) $user['branch_id']]);
    return $stmt->fetchAll();
}
