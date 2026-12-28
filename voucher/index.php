<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_can('vouchers');

$pdo = get_db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf((string) ($_POST['csrf_token'] ?? ''))) {
        set_flash('danger', 'Token keamanan tidak valid.');
        header('Location: /voucher');
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'save') {
        $id = (int) ($_POST['id'] ?? 0);
        $kode = strtoupper(trim((string) ($_POST['kode'] ?? '')));
        $tipe = (string) ($_POST['tipe'] ?? 'nominal');
        $nilai = round((float) ($_POST['nilai'] ?? 0), 2);
        $minBelanja = round((float) ($_POST['min_belanja'] ?? 0), 2);
        $maksDiskon = round((float) ($_POST['maks_diskon'] ?? 0), 2);
        $berlakuSampai = trim((string) ($_POST['berlaku_sampai'] ?? ''));
        $aktif = !empty($_POST['aktif']) ? 1 : 0;

        $errors = [];
        if ($kode === '' || !preg_match('/^[A-Z0-9_-]{3,40}$/', $kode)) { $errors[] = 'Kode voucher wajib 3-40 karakter (huruf, angka, - atau _).'; }
        if (!in_array($tipe, ['nominal', 'persen'], true)) { $errors[] = 'Tipe voucher tidak valid.'; }
        if ($nilai <= 0) { $errors[] = 'Nilai voucher harus lebih dari 0.'; }
        if ($tipe === 'persen' && $nilai > 100) { $errors[] = 'Nilai persen maksimal 100.'; }
        if ($minBelanja < 0) { $errors[] = 'Minimal belanja tidak boleh negatif.'; }
        if ($maksDiskon < 0) { $errors[] = 'Maksimal diskon tidak boleh negatif.'; }
        if ($berlakuSampai !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $berlakuSampai)) { $errors[] = 'Tanggal berlaku tidak valid.'; }
        $dup = $pdo->prepare('SELECT id FROM vouchers WHERE kode = :k AND id <> :id LIMIT 1');
        $dup->execute(['k' => $kode, 'id' => $id]);
        if ($dup->fetch()) { $errors[] = 'Kode voucher sudah ada.'; }
        if ($errors) {
            set_flash('danger', implode(' ', $errors));
            header('Location: /voucher');
            exit;
        }
        $data = [
            'kode' => $kode,
            'tipe' => $tipe,
            'nilai' => $nilai,
            'min_belanja' => $minBelanja,
            'maks_diskon' => $tipe === 'persen' ? $maksDiskon : 0,
            'berlaku_sampai' => $berlakuSampai !== '' ? $berlakuSampai : null,
            'aktif' => $aktif,
        ];
        if ($id > 0) {
            $data['id'] = $id;
            $pdo->prepare(
                'UPDATE vouchers SET kode = :kode, tipe = :tipe, nilai = :nilai, min_belanja = :min_belanja,
                        maks_diskon = :maks_diskon, berlaku_sampai = :berlaku_sampai, aktif = :aktif WHERE id = :id'
            )->execute($data);
            audit_log('ubah_voucher', 'vouchers', $id, $data);
            set_flash('success', 'Voucher ' . $kode . ' diperbarui.');
        } else {
            $pdo->prepare(
                'INSERT INTO vouchers (kode, tipe, nilai, min_belanja, maks_diskon, berlaku_sampai, aktif)
                 VALUES (:kode, :tipe, :nilai, :min_belanja, :maks_diskon, :berlaku_sampai, :aktif)'
            )->execute($data);
            audit_log('tambah_voucher', 'vouchers', (int) $pdo->lastInsertId(), $data);
            set_flash('success', 'Voucher ' . $kode . ' ditambahkan.');
        }
        header('Location: /voucher');
        exit;
    }
    if ($action === 'toggle') {
        $id = (int) ($_POST['id'] ?? 0);
        $pdo->prepare('UPDATE vouchers SET aktif = 1 - aktif WHERE id = :id')->execute(['id' => $id]);
        $kode = (string) $pdo->query('SELECT kode FROM vouchers WHERE id = ' . $id)->fetchColumn();
        audit_log('ubah_status_voucher', 'vouchers', $id, ['kode' => $kode]);
        set_flash('success', 'Status voucher diubah.');
        header('Location: /voucher');
        exit;
    }
}

$vouchers = $pdo->query(
    'SELECT v.*, (SELECT COUNT(*) FROM transactions t WHERE t.voucher_id = v.id AND t.status = \'selesai\') AS jumlah_pakai
     FROM vouchers v ORDER BY v.aktif DESC, v.id DESC'
)->fetchAll();

$today = date('Y-m-d');

$pageTitle = 'Voucher & Promo';
$activePage = 'voucher';
include __DIR__ . '/../includes/header.php';
?>

<div class="box">
  <div class="box-header">
    <div>
      <h2 class="box-title">Voucher Diskon</h2>
      <div class="box-subtitle">Voucher nominal atau persen yang dapat digunakan di kasir (dengan minimal belanja dan masa berlaku)</div>
    </div>
    <button type="button" class="btn btn-primary" onclick="openVoucherModal()">+ Tambah Voucher</button>
  </div>
  <div class="box-body flush">
    <div class="table-wrap">
      <table>
        <thead>
          <tr>
            <th>Kode</th>
            <th>Tipe</th>
            <th class="text-right">Nilai</th>
            <th class="text-right">Min. Belanja</th>
            <th class="text-right">Maks. Diskon</th>
            <th>Berlaku Sampai</th>
            <th class="text-right">Dipakai</th>
            <th>Status</th>
            <th class="text-right">Aksi</th>
          </tr>
        </thead>
        <tbody>
          <?php if (!$vouchers): ?>
            <tr><td colspan="9"><div class="empty-state"><strong>Belum ada voucher</strong>Tambahkan voucher promo untuk digunakan di kasir.</div></td></tr>
          <?php endif; ?>
          <?php foreach ($vouchers as $v): ?>
            <?php $expired = !empty($v['berlaku_sampai']) && $v['berlaku_sampai'] < $today; ?>
            <tr>
              <td><strong><?= e($v['kode']) ?></strong></td>
              <td><?= $v['tipe'] === 'persen' ? 'Persen' : 'Nominal' ?></td>
              <td class="text-right nowrap"><?= $v['tipe'] === 'persen' ? e(rtrim(rtrim(number_format((float) $v['nilai'], 2, ',', '.'), '0'), ',')) . '%' : e(format_rupiah((float) $v['nilai'])) ?></td>
              <td class="text-right nowrap"><?= (float) $v['min_belanja'] > 0 ? e(format_rupiah((float) $v['min_belanja'])) : '-' ?></td>
              <td class="text-right nowrap"><?= $v['tipe'] === 'persen' && (float) $v['maks_diskon'] > 0 ? e(format_rupiah((float) $v['maks_diskon'])) : '-' ?></td>
              <td class="nowrap"><?= !empty($v['berlaku_sampai']) ? e(format_tanggal_saja((string) $v['berlaku_sampai'])) : 'Tanpa batas' ?><?php if ($expired): ?> <span class="badge badge-red">Kedaluwarsa</span><?php endif; ?></td>
              <td class="text-right"><?= (int) $v['jumlah_pakai'] ?>x</td>
              <td><span class="badge <?= (int) $v['aktif'] === 1 ? 'badge-green' : 'badge-gray' ?>"><?= (int) $v['aktif'] === 1 ? 'Aktif' : 'Nonaktif' ?></span></td>
              <td class="text-right nowrap">
                <div class="action-group" style="justify-content:flex-end;">
                  <button type="button" class="btn btn-default btn-sm"
                    onclick='openVoucherModal(<?= json_encode([
                        'id' => (int) $v['id'],
                        'kode' => (string) $v['kode'],
                        'tipe' => (string) $v['tipe'],
                        'nilai' => (float) $v['nilai'],
                        'min_belanja' => (float) $v['min_belanja'],
                        'maks_diskon' => (float) $v['maks_diskon'],
                        'berlaku_sampai' => (string) ($v['berlaku_sampai'] ?? ''),
                        'aktif' => (int) $v['aktif'],
                    ], JSON_HEX_APOS | JSON_UNESCAPED_UNICODE) ?>)'>Edit</button>
                  <form method="POST" action="/voucher/" style="display:inline;">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="toggle">
                    <input type="hidden" name="id" value="<?= (int) $v['id'] ?>">
                    <button type="submit" class="btn btn-default btn-sm"><?= (int) $v['aktif'] === 1 ? 'Nonaktifkan' : 'Aktifkan' ?></button>
                  </form>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<div class="modal-backdrop" id="voucherModal">
  <div class="modal">
    <div class="modal-header">
      <h3 class="modal-title" id="voucherModalTitle">Tambah Voucher</h3>
      <button type="button" class="modal-close" onclick="closeModal('voucherModal')">&times;</button>
    </div>
    <form method="POST" action="/voucher/">
      <div class="modal-body">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="id" id="vf_id" value="0">
        <div class="form-row">
          <div class="form-group">
            <label class="form-label" for="vf_kode">Kode Voucher <span class="text-danger">*</span></label>
            <input type="text" id="vf_kode" name="kode" class="form-control" maxlength="40" required style="text-transform:uppercase;" placeholder="HEMAT10">
          </div>
          <div class="form-group">
            <label class="form-label" for="vf_tipe">Tipe</label>
            <select id="vf_tipe" name="tipe" class="form-control" onchange="toggleMaksDiskon()">
              <option value="nominal">Nominal (potongan Rp)</option>
              <option value="persen">Persen (%)</option>
            </select>
          </div>
        </div>
        <div class="form-row">
          <div class="form-group">
            <label class="form-label" for="vf_nilai"><span id="vf_nilai_label">Nilai Potongan (Rp)</span> <span class="text-danger">*</span></label>
            <input type="number" id="vf_nilai" name="nilai" class="form-control" min="1" step="100" required>
          </div>
          <div class="form-group">
            <label class="form-label" for="vf_min">Minimal Belanja (Rp)</label>
            <input type="number" id="vf_min" name="min_belanja" class="form-control" min="0" step="1000" value="0">
          </div>
        </div>
        <div class="form-row">
          <div class="form-group conditional-field" id="vf_maks_wrap">
            <label class="form-label" for="vf_maks">Maksimal Diskon (Rp)</label>
            <input type="number" id="vf_maks" name="maks_diskon" class="form-control" min="0" step="1000" value="0">
            <div class="form-hint">Isi 0 jika tanpa batas maksimal.</div>
          </div>
          <div class="form-group">
            <label class="form-label" for="vf_exp">Berlaku Sampai</label>
            <input type="date" id="vf_exp" name="berlaku_sampai" class="form-control">
            <div class="form-hint">Kosongkan jika tanpa batas waktu.</div>
          </div>
        </div>
        <label class="checkbox-line">
          <input type="checkbox" id="vf_aktif" name="aktif" value="1" checked>
          <span>Voucher aktif</span>
        </label>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-default" onclick="closeModal('voucherModal')">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Voucher</button>
      </div>
    </form>
  </div>
</div>

<script>
function toggleMaksDiskon() {
  const tipe = document.getElementById('vf_tipe').value;
  document.getElementById('vf_maks_wrap').classList.toggle('show', tipe === 'persen');
  document.getElementById('vf_nilai_label').textContent = tipe === 'persen' ? 'Nilai Diskon (%)' : 'Nilai Potongan (Rp)';
  const nilai = document.getElementById('vf_nilai');
  if (tipe === 'persen') { nilai.max = 100; nilai.step = 1; } else { nilai.removeAttribute('max'); nilai.step = 100; }
}

function openVoucherModal(data) {
  const d = data || {};
  document.getElementById('voucherModalTitle').textContent = d.id ? 'Edit Voucher' : 'Tambah Voucher';
  document.getElementById('vf_id').value = d.id || 0;
  document.getElementById('vf_kode').value = d.kode || '';
  document.getElementById('vf_tipe').value = d.tipe || 'nominal';
  document.getElementById('vf_nilai').value = d.nilai || '';
  document.getElementById('vf_min').value = d.min_belanja || 0;
  document.getElementById('vf_maks').value = d.maks_diskon || 0;
  document.getElementById('vf_exp').value = d.berlaku_sampai || '';
  document.getElementById('vf_aktif').checked = d.id ? d.aktif === 1 : true;
  toggleMaksDiskon();
  openModal('voucherModal');
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
