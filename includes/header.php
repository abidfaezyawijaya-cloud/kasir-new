<?php
declare(strict_types=1);

$pageTitle = $pageTitle ?? 'Aplikasi Kasir';
$activePage = $activePage ?? '';
$bodyClass = $bodyClass ?? '';
$user = current_user();
$flash = get_flash();
$storeName = setting('store_name', 'Aplikasi Kasir');
$openShift = $user ? get_open_shift((int) $user['id']) : null;

if (!function_exists('nav_icon')) {
    function nav_icon(string $name): string
    {
        $paths = [
            'dashboard'   => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
            'pos'         => '<circle cx="9" cy="20" r="1.4"/><circle cx="18" cy="20" r="1.4"/><path d="M2.5 3.5h2.8l2.3 11.2a1.5 1.5 0 0 0 1.5 1.2h8.6a1.5 1.5 0 0 0 1.5-1.2l1.3-7.2H6"/>',
            'shift'       => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3.2 2"/>',
            'riwayat'     => '<path d="M5 3.5h14v17l-3-2-2 2-2-2-2 2-2-2-3 2z"/><path d="M9 8h6M9 12h6M9 16h3"/>',
            'products'    => '<path d="M21 8l-9-5-9 5 9 5 9-5z"/><path d="M3 8v8l9 5 9-5V8"/><path d="M12 13v8"/>',
            'stock'       => '<path d="M12 3l9 5-9 5-9-5 9-5z"/><path d="M3 12.5l9 5 9-5"/><path d="M3 17l9 5 9-5"/>',
            'purchases'   => '<path d="M3 5h2.2l2.1 9.6a1.5 1.5 0 0 0 1.5 1.2h8.4a1.5 1.5 0 0 0 1.5-1.2L20 7.5H6"/><circle cx="9.5" cy="19.5" r="1.3"/><circle cx="17" cy="19.5" r="1.3"/>',
            'suppliers'   => '<path d="M3 21V8l6-4 6 4v13"/><path d="M15 11h6v10"/><path d="M7 10h4M7 14h4M7 18h4M18 15h1M18 18h1"/>',
            'customers'   => '<circle cx="9" cy="8" r="3.2"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 5.5a3 3 0 0 1 0 5.6"/><path d="M18 14.5a5.5 5.5 0 0 1 3.5 5.5"/>',
            'receivables' => '<rect x="2.5" y="5" width="19" height="14" rx="2"/><path d="M2.5 10h19"/><path d="M6.5 15h4"/>',
            'voucher'     => '<path d="M3 8a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v2a2 2 0 0 0 0 4v2a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-2a2 2 0 0 0 0-4V8z"/><path d="M9 6v12" stroke-dasharray="2 2.5"/>',
            'reports'     => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2"/>',
            'expenses'    => '<path d="M3 7a2 2 0 0 1 2-2h13a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7z"/><path d="M16 12h4v3h-4a1.5 1.5 0 0 1 0-3z"/>',
            'users'       => '<circle cx="12" cy="8" r="3.4"/><path d="M4.5 20.5a7.5 7.5 0 0 1 15 0"/><path d="M19 8.5h2.5M20.2 7.2v2.6"/>',
            'settings'    => '<circle cx="12" cy="12" r="3.2"/><path d="M19.4 15a1.6 1.6 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.6 1.6 0 0 0-1.8-.3 1.6 1.6 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.6 1.6 0 0 0-1-1.5 1.6 1.6 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.6 1.6 0 0 0 .3-1.8 1.6 1.6 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.6 1.6 0 0 0 1.5-1 1.6 1.6 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.6 1.6 0 0 0 1.8.3h.1a1.6 1.6 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.6 1.6 0 0 0 1 1.5 1.6 1.6 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.6 1.6 0 0 0-.3 1.8v.1a1.6 1.6 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.6 1.6 0 0 0-1.5 1z"/>',
            'audit'       => '<path d="M12 3l8 3v6c0 4.5-3.2 7.8-8 9-4.8-1.2-8-4.5-8-9V6l8-3z"/><path d="M9 12l2.2 2.2L15.5 10"/>',
            'akun'        => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="9" r="3"/><path d="M6.5 18.5a6 6 0 0 1 11 0"/>',
            'menu'        => '<path d="M4 6h16M4 12h16M4 18h16"/>',
            'logout'      => '<path d="M10 4H5a1 1 0 0 0-1 1v14a1 1 0 0 0 1 1h5"/><path d="M15 8l4 4-4 4"/><path d="M19 12H9"/>',
            'offline'     => '<path d="M2 8.5a15.5 15.5 0 0 1 20 0"/><path d="M5.5 12a10.5 10.5 0 0 1 13 0"/><path d="M9 15.4a5.5 5.5 0 0 1 6 0"/><circle cx="12" cy="19" r="1" fill="currentColor" stroke="none"/>',
        ];
        $body = $paths[$name] ?? $paths['dashboard'];
        return '<svg class="ico" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $body . '</svg>';
    }
}

$navGroups = [
    'Operasional' => [
        ['dashboard', '/dashboard', 'Dashboard', 'dashboard'],
        ['transaksi', '/transaksi', 'Kasir (POS)', 'pos'],
        ['shift', '/shift', 'Shift Kasir', 'shift'],
        ['riwayat', '/riwayat', 'Riwayat Penjualan', 'riwayat'],
    ],
];

$inventori = [];
if (can('products')) {
    $inventori[] = ['products', '/products', 'Produk & Kategori', 'products'];
}
if (can('stock')) {
    $inventori[] = ['stok', '/stok', 'Stok & Opname', 'stock'];
}
if (can('purchases')) {
    $inventori[] = ['pembelian', '/pembelian', 'Pembelian', 'purchases'];
}
if (can('suppliers')) {
    $inventori[] = ['supplier', '/supplier', 'Supplier', 'suppliers'];
}
if ($inventori) {
    $navGroups['Inventori'] = $inventori;
}

$pelanggan = [];
if (can('customers')) {
    $pelanggan[] = ['pelanggan', '/pelanggan', 'Pelanggan', 'customers'];
}
if (can('receivables')) {
    $pelanggan[] = ['piutang', '/piutang', 'Piutang / Kasbon', 'receivables'];
}
if (can('vouchers')) {
    $pelanggan[] = ['voucher', '/voucher', 'Voucher', 'voucher'];
}
if ($pelanggan) {
    $navGroups['Pelanggan'] = $pelanggan;
}

$laporan = [];
if (can('reports')) {
    $laporan[] = ['laporan', '/laporan', 'Laporan', 'reports'];
}
if (can('expenses')) {
    $laporan[] = ['pengeluaran', '/pengeluaran', 'Pengeluaran', 'expenses'];
}
if ($laporan) {
    $navGroups['Laporan & Keuangan'] = $laporan;
}

$sistem = [];
if (can('users')) {
    $sistem[] = ['pengguna', '/pengguna', 'Pengguna', 'users'];
}
if (can('settings')) {
    $sistem[] = ['pengaturan', '/pengaturan', 'Pengaturan', 'settings'];
}
if (can('audit')) {
    $sistem[] = ['audit', '/audit', 'Log Audit', 'audit'];
}
if ($sistem) {
    $navGroups['Sistem'] = $sistem;
}

$roleBadge = match ($user['role'] ?? '') {
    'pemilik' => 'badge-purple',
    'admin'   => 'badge-blue',
    default   => 'badge-green',
};
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
  <title><?= e($pageTitle) ?> - <?= e($storeName) ?></title>
  <link rel="stylesheet" href="/assets/css/style.css?v=4">
  <script src="/assets/js/app.js?v=4"></script>
</head>
<body class="<?= e($bodyClass) ?>">
<div class="app-shell">
  <aside class="sidebar no-print" id="sidebar">
    <div class="sidebar-brand">
      <div class="brand-mark"><?= e(strtoupper(substr($storeName, 0, 1))) ?></div>
      <div class="brand-text">
        <strong><?= e($storeName) ?></strong>
        <span><?= e($user['branch_nama'] ?? 'Semua Cabang') ?></span>
      </div>
    </div>

    <nav class="sidebar-nav">
      <?php foreach ($navGroups as $groupLabel => $items): ?>
        <div class="nav-group">
          <div class="nav-group-label"><?= e($groupLabel) ?></div>
          <?php foreach ($items as [$key, $href, $label, $icon]): ?>
            <a href="<?= e($href) ?>" class="nav-link <?= $activePage === $key ? 'active' : '' ?>">
              <?= nav_icon($icon) ?>
              <span><?= e($label) ?></span>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
    </nav>

    <div class="sidebar-foot">
      <a href="/akun" class="nav-link <?= $activePage === 'akun' ? 'active' : '' ?>">
        <?= nav_icon('akun') ?>
        <span>Akun Saya</span>
      </a>
    </div>
  </aside>
  <div class="sidebar-backdrop" id="sidebarBackdrop" onclick="toggleSidebar(false)"></div>

  <div class="app-main">
    <header class="topbar no-print">
      <div class="topbar-left">
        <button type="button" class="icon-btn menu-toggle" onclick="toggleSidebar()" aria-label="Buka menu">
          <?= nav_icon('menu') ?>
        </button>
        <div>
          <h1 class="topbar-title"><?= e($pageTitle) ?></h1>
          <div class="topbar-date"><?= e(format_tanggal_saja(date('Y-m-d'))) ?></div>
        </div>
      </div>

      <div class="topbar-right">
        <span id="offlineIndicator" class="conn-badge" title="Status koneksi"></span>

        <a href="/shift" class="shift-chip <?= $openShift ? 'open' : 'closed' ?>" title="Status shift Anda">
          <span class="shift-dot"></span>
          <?php if ($openShift): ?>
            Shift buka &middot; Modal <?= e(format_rupiah($openShift['modal_awal'])) ?>
          <?php else: ?>
            Shift belum dibuka
          <?php endif; ?>
        </a>

        <div class="user-chip">
          <div class="user-meta">
            <strong><?= e($user['nama_lengkap'] ?? '') ?></strong>
            <span class="badge <?= $roleBadge ?>"><?= e(role_label($user['role'] ?? '')) ?></span>
          </div>
          <form action="/logout/" method="POST" class="logout-form">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <button type="submit" class="icon-btn logout-btn" title="Logout" aria-label="Logout">
              <?= nav_icon('logout') ?>
            </button>
          </form>
        </div>
      </div>
    </header>

    <main class="page-content">
      <?php if ($flash): ?>
        <div class="alert alert-<?= e($flash['type']) ?> no-print">
          <?= e($flash['message']) ?>
        </div>
      <?php endif; ?>
