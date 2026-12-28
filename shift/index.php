<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_can('shifts');

$pdo = get_db();
$user = current_user();
$userId = (int) $user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        set_flash('danger', 'Token keamanan tidak valid. Silakan muat ulang halaman.');
        header('Location: /shift');
        exit;
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'open_shift') {
        if (get_open_shift($userId)) {
            set_flash('warning', 'Anda masih memiliki shift yang terbuka.');
            header('Location: /shift');
            exit;
        }
        $modalAwal = parse_rupiah_input((string) ($_POST['modal_awal'] ?? ''));
        if ($modalAwal < 0) {
            set_flash('danger', 'Modal awal harus berupa angka valid minimal 0.');
            header('Location: /shift');
            exit;
        }
        $branchId = $user['branch_id'] ?? null;
        if ($branchId === null) {
            $branchId = (int) $pdo->query('SELECT id FROM branches ORDER BY id ASC LIMIT 1')->fetchColumn() ?: null;
        }
        $stmt = $pdo->prepare(
            "INSERT INTO shifts (user_id, branch_id, opened_at, modal_awal, status)
             VALUES (:uid, :bid, NOW(), :modal, 'buka')"
        );
        $stmt->execute(['uid' => $userId, 'bid' => $branchId, 'modal' => round($modalAwal, 2)]);
        audit_log('buka_shift', 'shift', (int) $pdo->lastInsertId(), ['modal_awal' => $modalAwal]);
        set_flash('success', 'Shift berhasil dibuka dengan modal awal ' . format_rupiah($modalAwal) . '.');
        header('Location: /shift');
        exit;
    }

    if ($action === 'close_shift') {
        $shift = get_open_shift($userId);
        if (!$shift) {
            set_flash('warning', 'Tidak ada shift terbuka untuk ditutup.');
            header('Location: /shift');
            exit;
        }
        $actual = parse_rupiah_input((string) ($_POST['actual_cash'] ?? ''));
        if ($actual < 0) {
            set_flash('danger', 'Uang fisik harus berupa angka valid minimal 0.');
            header('Location: /shift');
            exit;
        }
        $closedAt = date('Y-m-d H:i:s');
        $expected = shift_expected_cash($shift, $closedAt);
        $selisih = round($actual - $expected, 2);
        $catatan = trim((string) ($_POST['catatan'] ?? ''));

        $stmt = $pdo->prepare(
            "UPDATE shifts
             SET closed_at = :closed_at, expected_cash = :expected, actual_cash = :actual,
                 selisih = :selisih, catatan = :catatan, status = 'tutup'
             WHERE id = :id AND status = 'buka'"
        );
        $stmt->execute([
            'closed_at' => $closedAt,
            'expected'  => $expected,
            'actual'    => round($actual, 2),
            'selisih'   => $selisih,
            'catatan'   => $catatan !== '' ? $catatan : null,
            'id'        => (int) $shift['id'],
        ]);

        $statusText = $selisih === 0.0 ? 'pas' : ($selisih > 0 ? 'lebih ' . format_rupiah($selisih) : 'kurang ' . format_rupiah(abs($selisih)));
        audit_log('tutup_shift', 'shift', (int) $shift['id'], [
            'expected' => $expected,
            'actual'   => $actual,
            'selisih'  => $selisih,
        ]);
        set_flash('success', 'Shift ditutup. Uang tercatat ' . format_rupiah($expected) . ', uang fisik ' . format_rupiah($actual) . ' (' . $statusText . ').');
        header('Location: /shift');
        exit;
    }
}

$openShift = get_open_shift($userId);
$shiftSummary = ['trx_count' => 0, 'total_sales' => 0.0, 'expected' => 0.0];
if ($openShift) {
    $expectedNow = shift_expected_cash($openShift);
    $shiftSummary['expected'] = $expectedNow;
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) AS trx_count, COALESCE(SUM(total_belanja), 0) AS total_sales
         FROM transactions WHERE shift_id = :sid AND status = 'selesai'"
    );
    $stmt->execute(['sid' => (int) $openShift['id']]);
    $row = $stmt->fetch();
    $shiftSummary['trx_count'] = (int) ($row['trx_count'] ?? 0);
    $shiftSummary['total_sales'] = (float) ($row['total_sales'] ?? 0);
}

$showAll = in_array($user['role'], ['pemilik', 'admin'], true);
if ($showAll) {
    $history = $pdo->query(
        'SELECT s.*, u.nama_lengkap AS kasir, b.nama AS cabang
         FROM shifts s
         JOIN users u ON u.id = s.user_id
         LEFT JOIN branches b ON b.id = s.branch_id
         ORDER BY s.opened_at DESC, s.id DESC LIMIT 60'
    )->fetchAll();
} else {
    $stmt = $pdo->prepare(
        'SELECT s.*, u.nama_lengkap AS kasir, b.nama AS cabang
         FROM shifts s
         JOIN users u ON u.id = s.user_id
         LEFT JOIN branches b ON b.id = s.branch_id
         WHERE s.user_id = :uid
         ORDER BY s.opened_at DESC, s.id DESC LIMIT 30'
    );
    $stmt->execute(['uid' => $userId]);
    $history = $stmt->fetchAll();
}

$pageTitle = 'Shift Kasir';
$activePage = 'shift';
include __DIR__ . '/../includes/header.php';
?>

<?php if ($openShift): ?>
  <div class="shift-status-card open">
    <div class="box-header" style="background: transparent; border: none; padding: 0 0 12px;">
      <div>
        <h2 class="box-title">Shift Sedang Berjalan</h2>
        <div class="box-subtitle">Dibuka <?= e(format_tanggal($openShift['opened_at'])) ?> &middot; <?= e($openShift['branch_nama'] ?? 'Cabang') ?></div>
      </div>
      <span class="badge badge-green">Buka</span>
    </div>

    <div class="grid-4">
      <div>
        <div class="summary-label">Modal Awal</div>
        <div class="fw-bold" style="font-size: 17px;"><?= e(format_rupiah($openShift['modal_awal'])) ?></div>
      </div>
      <div>
        <div class="summary-label">Transaksi Shift</div>
        <div class="fw-bold" style="font-size: 17px;"><?= (int) $shiftSummary['trx_count'] ?> transaksi</div>
      </div>
      <div>
        <div class="summary-label">Penjualan Shift</div>
        <div class="fw-bold" style="font-size: 17px;"><?= e(format_rupiah($shiftSummary['total_sales'])) ?></div>
      </div>
      <div>
        <div class="summary-label">Kas Tunai Tercatat (estimasi)</div>
        <div class="fw-bold" style="font-size: 17px; color: var(--primary);"><?= e(format_rupiah($shiftSummary['expected'])) ?></div>
      </div>
    </div>

    <div class="mt-2" style="display: flex; gap: 8px; flex-wrap: wrap;">
      <a href="/transaksi" class="btn btn-primary">Buka Kasir (POS)</a>
      <button type="button" class="btn btn-warning" onclick="openCloseShiftModal()">Tutup Shift</button>
    </div>
  </div>
<?php else: ?>
  <div class="shift-status-card closed">
    <div class="box-header" style="background: transparent; border: none; padding: 0 0 12px;">
      <div>
        <h2 class="box-title">Shift Belum Dibuka</h2>
        <div class="box-subtitle">Buka shift terlebih dahulu sebelum melakukan transaksi di kasir.</div>
      </div>
      <span class="badge badge-amber">Tutup</span>
    </div>

    <form method="POST" style="max-width: 420px;">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="open_shift">
      <div class="form-group">
        <label for="modal_awal" class="form-label">Modal Awal (uang fisik di laci, Rp)</label>
        <input type="number" id="modal_awal" name="modal_awal" class="form-control" min="0" step="500" value="0" required>
        <div class="form-hint">Masukkan jumlah uang tunai yang ada di laci kasir saat shift dibuka.</div>
      </div>
      <button type="submit" class="btn btn-success btn-lg">Buka Shift</button>
    </form>
  </div>
<?php endif; ?>

<div class="box">
  <div class="box-header">
    <div>
      <h2 class="box-title">Riwayat Shift</h2>
      <div class="box-subtitle">Selisih = uang fisik saat tutup - (modal awal + penjualan tunai - refund tunai)</div>
    </div>
  </div>
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Buka</th>
          <th>Tutup</th>
          <th>Kasir</th>
          <th>Cabang</th>
          <th class="text-right">Modal</th>
          <th class="text-right">Tercatat</th>
          <th class="text-right">Fisik</th>
          <th class="text-right">Selisih</th>
          <th>Status</th>
          <th>Catatan</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$history): ?>
          <tr><td colspan="10" class="text-center text-muted">Belum ada riwayat shift.</td></tr>
        <?php else: ?>
          <?php foreach ($history as $s): ?>
            <tr>
              <td class="nowrap"><?= e(format_tanggal($s['opened_at'])) ?></td>
              <td class="nowrap"><?= $s['closed_at'] ? e(format_tanggal($s['closed_at'])) : '<span class="text-muted">-</span>' ?></td>
              <td><?= e($s['kasir']) ?></td>
              <td><?= e($s['cabang'] ?? '-') ?></td>
              <td class="text-right"><?= e(format_rupiah($s['modal_awal'])) ?></td>
              <td class="text-right"><?= $s['expected_cash'] !== null ? e(format_rupiah($s['expected_cash'])) : '<span class="text-muted">-</span>' ?></td>
              <td class="text-right"><?= $s['actual_cash'] !== null ? e(format_rupiah($s['actual_cash'])) : '<span class="text-muted">-</span>' ?></td>
              <td class="text-right">
                <?php if ($s['selisih'] === null): ?>
                  <span class="text-muted">-</span>
                <?php else: ?>
                  <?php $sel = (float) $s['selisih']; ?>
                  <span class="<?= $sel === 0.0 ? 'text-muted' : ($sel < 0 ? 'text-danger fw-bold' : 'text-success fw-bold') ?>">
                    <?= $sel > 0 ? '+' : '' ?><?= e(format_rupiah($sel)) ?>
                  </span>
                <?php endif; ?>
              </td>
              <td>
                <?php if ($s['status'] === 'buka'): ?>
                  <span class="badge badge-green">Buka</span>
                <?php else: ?>
                  <span class="badge badge-gray">Tutup</span>
                <?php endif; ?>
              </td>
              <td><?= e($s['catatan'] ?? '-') ?></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Modal Tutup Shift -->
<div class="modal-backdrop" id="closeShiftModal">
  <div class="modal modal-sm">
    <div class="modal-header">
      <h3 class="modal-title">Tutup Shift</h3>
      <button type="button" class="modal-close" onclick="closeModal('closeShiftModal')">&times;</button>
    </div>
    <form method="POST">
      <div class="modal-body">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="close_shift">

        <div class="calc-row">
          <span>Modal awal</span>
          <strong><?= e(format_rupiah($openShift['modal_awal'] ?? 0)) ?></strong>
        </div>
        <div class="calc-row">
          <span>Kas tunai tercatat (estimasi)</span>
          <strong><?= e(format_rupiah($shiftSummary['expected'])) ?></strong>
        </div>
        <div class="form-group mt-2">
          <label for="actual_cash" class="form-label">Uang Fisik di Laci (Rp)</label>
          <input type="number" id="actual_cash" name="actual_cash" class="form-control" min="0" step="500" value="<?= (int) round($shiftSummary['expected']) ?>" required oninput="updateClosePreview()">
        </div>
        <div class="change-box" id="closePreview">
          <span>Selisih</span>
          <span id="closePreviewValue">Rp 0</span>
        </div>
        <div class="form-group">
          <label for="catatan_shift" class="form-label">Catatan (opsional)</label>
          <input type="text" id="catatan_shift" name="catatan" class="form-control" placeholder="Contoh: selisih karena uang kembalian">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-default" onclick="closeModal('closeShiftModal')">Batal</button>
        <button type="submit" class="btn btn-warning">Tutup Shift</button>
      </div>
    </form>
  </div>
</div>

<script>
const SHIFT_EXPECTED = <?= json_encode((float) $shiftSummary['expected']) ?>;

function openCloseShiftModal() {
  updateClosePreview();
  openModal('closeShiftModal');
}

function updateClosePreview() {
  const actual = parseFloat(document.getElementById('actual_cash').value) || 0;
  const diff = actual - SHIFT_EXPECTED;
  const box = document.getElementById('closePreview');
  const label = document.getElementById('closePreviewValue');
  box.classList.toggle('kurang', diff < 0);
  label.textContent = (diff > 0 ? '+' : '') + formatRupiah(diff);
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
