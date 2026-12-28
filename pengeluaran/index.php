<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_can('expenses');

$pdo = get_db();
$user = current_user();
$userId = (int) $user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        set_flash('danger', 'Token keamanan tidak valid.');
        header('Location: /pengeluaran');
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'save') {
        $id = (int) ($_POST['id'] ?? 0);
        $tanggal = trim((string) ($_POST['tanggal'] ?? date('Y-m-d')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) { $tanggal = date('Y-m-d'); }
        $kategori = trim((string) ($_POST['kategori'] ?? 'Umum'));
        if ($kategori === '') { $kategori = 'Umum'; }
        $keterangan = trim((string) ($_POST['keterangan'] ?? ''));
        $jumlah = round((float) ($_POST['jumlah'] ?? 0), 2);
        if ($jumlah <= 0) {
            set_flash('danger', 'Jumlah pengeluaran harus lebih dari 0.');
            header('Location: /pengeluaran');
            exit;
        }
        $data = [
            'tanggal' => $tanggal,
            'kategori' => mb_substr($kategori, 0, 60),
            'keterangan' => $keterangan !== '' ? mb_substr($keterangan, 0, 255) : null,
            'jumlah' => $jumlah,
        ];
        if ($id > 0) {
            $data['id'] = $id;
            $pdo->prepare('UPDATE expenses SET tanggal = :tanggal, kategori = :kategori, keterangan = :keterangan, jumlah = :jumlah WHERE id = :id')
                ->execute($data);
            audit_log('ubah_pengeluaran', 'expenses', $id, $data);
            set_flash('success', 'Pengeluaran diperbarui.');
        } else {
            $data['user_id'] = $userId;
            $data['branch_id'] = !empty($user['branch_id']) ? (int) $user['branch_id'] : null;
            $pdo->prepare('INSERT INTO expenses (tanggal, kategori, keterangan, jumlah, user_id, branch_id) VALUES (:tanggal, :kategori, :keterangan, :jumlah, :user_id, :branch_id)')
                ->execute($data);
            audit_log('tambah_pengeluaran', 'expenses', (int) $pdo->lastInsertId(), $data);
            set_flash('success', 'Pengeluaran dicatat.');
        }
        header('Location: /pengeluaran');
        exit;
    }
    if ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT kategori, keterangan, jumlah FROM expenses WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        if ($row) {
            $pdo->prepare('DELETE FROM expenses WHERE id = :id')->execute(['id' => $id]);
            audit_log('hapus_pengeluaran', 'expenses', $id, $row);
            set_flash('success', 'Pengeluaran dihapus.');
        }
        header('Location: /pengeluaran');
        exit;
    }
}

$dari = trim((string) ($_GET['dari'] ?? date('Y-m-01')));
$sampai = trim((string) ($_GET['sampai'] ?? date('Y-m-d')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dari)) { $dari = date('Y-m-01'); }
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $sampai)) { $sampai = date('Y-m-d'); }

$stmt = $pdo->prepare(
    'SELECT e.*, u.nama_lengkap AS user_nama, b.nama AS branch_nama
     FROM expenses e
     LEFT JOIN users u ON u.id = e.user_id
     LEFT JOIN branches b ON b.id = e.branch_id
     WHERE e.tanggal BETWEEN :dari AND :sampai
     ORDER BY e.tanggal DESC, e.id DESC LIMIT 300'
);
$stmt->execute(['dari' => $dari, 'sampai' => $sampai]);
$expenses = $stmt->fetchAll();
$total = 0.0;
foreach ($expenses as $e) { $total += (float) $e['jumlah']; }

$kategoriList = $pdo->query('SELECT DISTINCT kategori FROM expenses ORDER BY kategori ASC')->fetchAll(PDO::FETCH_COLUMN);

$pageTitle = 'Pengeluaran';
$activePage = 'pengeluaran';
include __DIR__ . '/../includes/header.php';
?>

<div class="box no-print">
  <div class="box-body">
    <form method="GET" class="filter-bar">
      <div class="form-group">
        <label class="form-label">Dari Tanggal</label>
        <input type="date" name="dari" class="form-control" value="<?= e($dari) ?>">
      </div>
      <div class="form-group">
        <label class="form-label">Sampai Tanggal</label>
        <input type="date" name="sampai" class="form-control" value="<?= e($sampai) ?>">
      </div>
      <div class="form-group" style="justify-content:flex-end;">
        <button type="submit" class="btn btn-default">Terapkan</button>
      </div>
    </form>
  </div>
</div>

<div class="summary-grid" style="margin-bottom:18px;">
  <div class="summary-card red">
    <div class="summary-label">Total Pengeluaran</div>
    <div class="summary-number"><?= e(format_rupiah($total)) ?></div>
    <div class="summary-note">Periode <?= e(format_tanggal_saja($dari)) ?> – <?= e(format_tanggal_saja($sampai)) ?></div>
  </div>
  <div class="summary-card">
    <div class="summary-label">Jumlah Transaksi</div>
    <div class="summary-number"><?= count($expenses) ?></div>
    <div class="summary-note">Catatan pengeluaran pada periode ini</div>
  </div>
</div>

<div class="box">
  <div class="box-header">
    <div>
      <h2 class="box-title">Catatan Pengeluaran</h2>
      <div class="box-subtitle">Pengeluaran operasional mengurangi laba pada laporan laba rugi</div>
    </div>
    <button type="button" class="btn btn-primary no-print" onclick="openExpenseModal()">+ Tambah Pengeluaran</button>
  </div>
  <div class="box-body flush">
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Tanggal</th>
            <th>Kategori</th>
            <th>Keterangan</th>
            <th class="text-right">Jumlah</th>
            <th>Dicatat Oleh</th>
            <th class="text-right no-print">Aksi</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$expenses): ?>
            <tr><td colspan="6"><div class="empty-state"><strong>Belum ada pengeluaran</strong>Catat pengeluaran operasional seperti listrik, sewa, atau gaji.</div></td></tr>
          <?php endif; ?>
          <?php foreach ($expenses as $e): ?>
            <tr>
              <td class="nowrap"><?= e(format_tanggal_saja((string) $e['tanggal'])) ?></td>
              <td><span class="badge badge-purple"><?= e($e['kategori']) ?></span></td>
              <td><?= e($e['keterangan'] ?: '-') ?></td>
              <td class="text-right nowrap"><strong><?= e(format_rupiah((float) $e['jumlah'])) ?></strong></td>
              <td><?= e($e['user_nama'] ?? '-') ?></td>
              <td class="text-right nowrap no-print">
                <div class="action-group" style="justify-content:flex-end;">
                  <button type="button" class="btn btn-default btn-sm"
                    onclick='openExpenseModal(<?= json_encode([
                        'id' => (int) $e['id'],
                        'tanggal' => (string) $e['tanggal'],
                        'kategori' => (string) $e['kategori'],
                        'keterangan' => (string) ($e['keterangan'] ?? ''),
                        'jumlah' => (float) $e['jumlah'],
                    ], JSON_HEX_APOS | JSON_UNESCAPED_UNICODE) ?>)'>Edit</button>
                  <form method="POST" action="/pengeluaran/" style="display:inline;" onsubmit="return confirm('Hapus catatan pengeluaran ini?')">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= (int) $e['id'] ?>">
                    <button type="submit" class="btn btn-danger btn-sm">Hapus</button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
        <?php if ($expenses): ?>
          <tfoot>
            <tr><th colspan="3" class="text-right">Total</th><th class="text-right"><?= e(format_rupiah($total)) ?></th><th colspan="2"></th></tr>
          </tfoot>
        <?php endif; ?>
      </table>
    </div>
  </div>
</div>

<div class="modal-backdrop" id="expenseModal">
  <div class="modal">
    <div class="modal-header">
      <h3 class="modal-title" id="expenseModalTitle">Tambah Pengeluaran</h3>
      <button type="button" class="modal-close" onclick="closeModal('expenseModal')">&times;</button>
    </div>
    <form method="POST" action="/pengeluaran/">
      <div class="modal-body">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" id="ef_id" value="0">
        <div class="form-row">
          <div class="form-group">
            <label class="form-label" for="ef_tanggal">Tanggal <span class="text-danger">*</span></label>
            <input type="date" id="ef_tanggal" name="tanggal" class="form-control" value="<?= e(date('Y-m-d')) ?>" required>
          </div>
          <div class="form-group">
            <label class="form-label" for="ef_kategori">Kategori</label>
            <input type="text" id="ef_kategori" name="kategori" class="form-control" list="kategoriExpenseList" maxlength="60" placeholder="Operasional / Listrik / Gaji">
            <datalist id="kategoriExpenseList">
              <?php foreach (['Operasional', 'Gaji', 'Sewa', 'Listrik & Air', 'Transport', 'Perlengkapan', 'Lainnya'] as $k): ?>
                <option value="<?= e($k) ?>"></option>
              <?php endforeach; ?>
              <?php foreach ($kategoriList as $k): ?>
                <option value="<?= e($k) ?>"></option>
              <?php endforeach; ?>
            </datalist>
          </div>
        </div>
        <div class="form-group">
          <label class="form-label" for="ef_keterangan">Keterangan</label>
          <input type="text" id="ef_keterangan" name="keterangan" class="form-control" maxlength="255">
        </div>
        <div class="form-group">
          <label class="form-label" for="ef_jumlah">Jumlah (Rp) <span class="text-danger">*</span></label>
          <input type="number" id="ef_jumlah" name="jumlah" class="form-control" min="1" step="100" required>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-default" onclick="closeModal('expenseModal')">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan</button>
      </div>
    </form>
  </div>
</div>

<script>
function openExpenseModal(data) {
  const d = data || {};
  document.getElementById('expenseModalTitle').textContent = d.id ? 'Edit Pengeluaran' : 'Tambah Pengeluaran';
  document.getElementById('ef_id').value = d.id || 0;
  document.getElementById('ef_tanggal').value = d.tanggal || '<?= e(date('Y-m-d')) ?>';
  document.getElementById('ef_kategori').value = d.kategori || 'Operasional';
  document.getElementById('ef_keterangan').value = d.keterangan || '';
  document.getElementById('ef_jumlah').value = d.jumlah || '';
  openModal('expenseModal');
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
