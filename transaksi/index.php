<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_can('pos');

$pageTitle = 'Kasir (POS)';
$activePage = 'transaksi';
include __DIR__ . '/../includes/header.php';
?>

<?php if (!$openShift): ?>
  <div class="alert alert-warning no-print" style="display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap;">
    <span><strong>Shift belum dibuka.</strong> Buka shift dengan mencatat modal awal sebelum mulai bertransaksi.</span>
    <a href="/shift" class="btn btn-warning btn-sm">Buka Shift</a>
  </div>
<?php endif; ?>

<div class="pos-layout">
  <!-- Panel produk -->
  <div class="box pos-panel">
    <div class="box-body">
      <div class="pos-search-row">
        <input
          type="text"
          id="productSearch"
          class="form-control"
          placeholder="Cari nama / kategori / scan barcode lalu Enter..."
          autocomplete="off"
          autofocus
        >
        <button type="button" class="btn btn-default nowrap" onclick="openHeldModal()">Ditahan (<span id="heldCount">0</span>)</button>
      </div>
      <div class="category-chips" id="categoryChips"></div>
      <div class="product-grid" id="productGrid">
        <div class="empty-state" style="grid-column: 1 / -1;">Memuat produk...</div>
      </div>
    </div>
  </div>

  <!-- Panel keranjang & pembayaran -->
  <div class="box pos-cart">
    <div class="box-header">
      <div>
        <h2 class="box-title">Keranjang</h2>
        <div class="box-subtitle" id="cartMeta">0 item</div>
      </div>
      <div class="action-group">
        <button type="button" class="btn btn-default btn-sm" onclick="holdTransaction()">Tahan</button>
        <button type="button" class="btn btn-default btn-sm" onclick="clearCart(true)">Reset</button>
      </div>
    </div>

    <div class="cart-list" id="cartList"></div>

    <div class="pos-summary">
      <div class="form-group" style="margin-bottom:10px;">
        <label class="form-label" for="customerSelect">Pelanggan</label>
        <select id="customerSelect" class="form-control" onchange="setCustomer(this.value)">
          <option value="0">Pelanggan Umum</option>
        </select>
        <div class="form-hint" id="customerPoints"></div>
      </div>

      <div class="form-group" style="margin-bottom:10px;">
        <label class="form-label" for="voucherCode">Voucher</label>
        <div class="voucher-row">
          <input type="text" id="voucherCode" class="form-control" placeholder="Kode voucher" autocomplete="off" style="text-transform:uppercase;">
          <button type="button" class="btn btn-default" onclick="applyVoucher()">Terapkan</button>
        </div>
        <div class="form-hint" id="voucherMsg"></div>
      </div>

      <div class="calc-row discount-row">
        <span>Diskon (Rp)</span>
        <input type="number" id="diskonInput" class="form-control" min="0" step="500" value="0" oninput="setDiscount(this.value)">
      </div>
      <div class="calc-row">
        <span>Subtotal</span>
        <strong id="sumSubtotal">Rp 0</strong>
      </div>
      <div class="calc-row" id="sumVoucherRow" style="display:none;">
        <span id="sumVoucherLabel">Voucher</span>
        <strong class="text-success" id="sumVoucher">-Rp 0</strong>
      </div>
      <div class="calc-row" id="sumServiceRow">
        <span id="sumServiceLabel">Service</span>
        <span id="sumService">Rp 0</span>
      </div>
      <div class="calc-row" id="sumTaxRow">
        <span id="sumTaxLabel">Pajak</span>
        <span id="sumTax">Rp 0</span>
      </div>
      <div class="calc-row grand">
        <span>Total</span>
        <span id="sumTotal">Rp 0</span>
      </div>
    </div>

    <div class="payment-area">
      <h3>Pembayaran</h3>
      <div class="payment-rows" id="paymentRows"></div>
      <button type="button" class="btn btn-default btn-sm" onclick="addPaymentRow()">+ Tambah Metode (Split)</button>

      <div class="cash-quick">
        <button type="button" onclick="setCashAmount('exact')">Uang Pas</button>
        <button type="button" onclick="setCashAmount(20000)">20.000</button>
        <button type="button" onclick="setCashAmount(50000)">50.000</button>
        <button type="button" onclick="setCashAmount(100000)">100.000</button>
        <button type="button" onclick="setCashAmount(200000)">200.000</button>
      </div>

      <div class="change-box" id="changeBox">
        <span id="changeLabel">Kembalian</span>
        <span id="changeValue">Rp 0</span>
      </div>

      <label class="checkbox-line" id="kasbonRow" style="display:none; margin-bottom:9px;">
        <input type="checkbox" id="allowKasbon" onchange="updateTotalsAndPayments()">
        <span>Jadikan sisanya kasbon / piutang pelanggan</span>
      </label>

      <div class="form-group" style="margin-bottom:10px;">
        <input type="text" id="catatanInput" class="form-control" placeholder="Catatan transaksi (opsional)" oninput="POS.catatan = this.value" maxlength="255">
      </div>

      <div id="posError" class="alert alert-danger" style="display:none; margin-bottom:10px;"></div>

      <div class="pos-actions">
        <button type="button" class="btn btn-default" onclick="holdTransaction()" title="Tahan transaksi">Tahan</button>
        <button type="button" class="btn btn-success btn-lg" id="btnSaveTransaction" onclick="submitTransaction()" disabled>
          Simpan &amp; Cetak
        </button>
      </div>
    </div>
  </div>
</div>

<!-- Modal Pilih Varian -->
<div class="modal-backdrop" id="variantModal">
  <div class="modal modal-sm">
    <div class="modal-header">
      <h3 class="modal-title" id="variantModalTitle">Pilih Varian</h3>
      <button type="button" class="modal-close" onclick="closeModal('variantModal')">&times;</button>
    </div>
    <div class="modal-body" id="variantModalBody"></div>
  </div>
</div>

<!-- Modal Transaksi Ditahan -->
<div class="modal-backdrop" id="heldModal">
  <div class="modal">
    <div class="modal-header">
      <h3 class="modal-title">Transaksi Ditahan</h3>
      <button type="button" class="modal-close" onclick="closeModal('heldModal')">&times;</button>
    </div>
    <div class="modal-body" id="heldListBody"></div>
    <div class="modal-footer">
      <button type="button" class="btn btn-default" onclick="closeModal('heldModal')">Tutup</button>
    </div>
  </div>
</div>

<!-- Modal Struk -->
<div class="modal-backdrop" id="receiptModal" data-print="receipt">
  <div class="modal" style="max-width: 420px;">
    <div class="modal-header">
      <h3 class="modal-title" id="receiptModalTitle">Struk Pembayaran</h3>
      <button type="button" class="modal-close" onclick="closeModal('receiptModal')">&times;</button>
    </div>
    <div class="modal-body" id="receiptContent"></div>
    <div class="modal-footer no-print" style="justify-content:center;">
      <button type="button" class="btn btn-primary" onclick="window.print()">Cetak Struk</button>
      <button type="button" class="btn btn-success" onclick="shareReceipt('wa')">WhatsApp</button>
      <button type="button" class="btn btn-default" onclick="shareReceipt('email')">Email</button>
      <button type="button" class="btn btn-default" onclick="closeModal('receiptModal')">Tutup</button>
    </div>
  </div>
</div>

<script>
const CURRENT_USER_NAME = <?= json_encode($user['nama_lengkap'] ?? 'Kasir') ?>;

const POS = {
  products: [],
  categories: [],
  customers: [],
  settings: {},
  shift: null,
  held: [],
  cart: [],
  diskon: 0,
  voucher: null,
  voucherError: '',
  customerId: 0,
  catatan: '',
  payments: [],
  nextPaymentId: 1,
  selectedCategory: 'all',
  searchQuery: '',
  heldId: 0,
  saving: false,
  lastTrx: null
};

const METODE_LABELS = {
  tunai: 'Tunai',
  qris: 'QRIS',
  kartu: 'Kartu',
  e_wallet: 'E-Wallet',
  transfer: 'Transfer'
};

function metodeLabel(m) { return METODE_LABELS[m] || m; }

function newPaymentRow(metode, jumlah, touched, referensi) {
  return {
    id: POS.nextPaymentId++,
    metode: metode || 'tunai',
    jumlah: jumlah || 0,
    touched: !!touched,
    referensi: referensi || ''
  };
}

function genUuid() {
  if (window.crypto && typeof window.crypto.randomUUID === 'function') {
    return window.crypto.randomUUID();
  }
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
    const r = Math.random() * 16 | 0;
    const v = c === 'x' ? r : (r & 0x3 | 0x8);
    return v.toString(16);
  });
}

/* ---------------- Data & render ---------------- */

async function loadPosData(allowFallback = true) {
  try {
    const res = await fetch('/api/pos_data.php', { headers: { 'Accept': 'application/json' }, cache: 'no-store' });
    if (res.status === 401) { window.location.href = '/login'; return; }
    if (!res.ok) throw new Error('HTTP ' + res.status);
    const data = await res.json();
    if (!data.success) throw new Error(data.message || 'Gagal memuat data POS.');
    applyPosData(data);
    try { localStorage.setItem(KasirQueue.POS_SNAPSHOT_KEY, JSON.stringify(data)); } catch (e) {}
  } catch (err) {
    if (!allowFallback) return;
    let usedSnapshot = false;
    try {
      const raw = localStorage.getItem(KasirQueue.POS_SNAPSHOT_KEY);
      if (raw) {
        const data = JSON.parse(raw);
        if (data && data.products) {
          applyPosData(data);
          usedSnapshot = true;
          showToast('Tidak ada koneksi. Menggunakan data produk tersimpan (mode offline).', 'warning');
        }
      }
    } catch (e) {}
    if (!usedSnapshot) {
      document.getElementById('productGrid').innerHTML = '<div class="empty-state" style="grid-column:1/-1;"><strong>Data produk tidak tersedia</strong>Buka halaman ini saat online untuk menyimpan data offline.</div>';
    }
  }
}

function applyPosData(data) {
  POS.settings = data.settings || {};
  POS.products = data.products || [];
  POS.categories = data.categories || [];
  POS.customers = data.customers || [];
  POS.shift = data.shift || null;
  POS.held = data.held || [];
  reconcileCart();
  renderCategoryChips();
  renderCustomerOptions();
  renderProducts();
  renderHeldCount();
  updateTotalsAndPayments();
}

function persistSnapshot() {
  try {
    localStorage.setItem(KasirQueue.POS_SNAPSHOT_KEY, JSON.stringify({
      success: true,
      settings: POS.settings,
      products: POS.products,
      categories: POS.categories,
      customers: POS.customers,
      shift: POS.shift,
      held: POS.held
    }));
  } catch (e) {}
}

function reconcileCart() {
  const next = [];
  POS.cart.forEach((item) => {
    const p = POS.products.find((x) => x.id === item.product_id);
    if (!p) return;
    let harga = p.harga;
    let namaVariant = item.nama_variasi;
    if (item.variant_id) {
      const v = (p.variants || []).find((vv) => vv.id === item.variant_id);
      if (!v) return;
      harga = v.harga;
      namaVariant = v.nama;
    }
    if (p.stok <= 0) return;
    item.harga = harga;
    item.stok = p.stok;
    item.nama_variasi = namaVariant;
    item.nama_produk = p.nama_produk;
    item.jumlah = Math.min(item.jumlah, p.stok);
    next.push(item);
  });
  POS.cart = next;
}

function renderCategoryChips() {
  const wrap = document.getElementById('categoryChips');
  const chips = [{ id: 'all', nama: 'Semua' }].concat(POS.categories);
  wrap.innerHTML = chips.map((c) => {
    const val = String(c.id);
    const active = String(POS.selectedCategory) === val ? 'active' : '';
    return `<button type="button" class="chip ${active}" onclick="selectCategory('${val}')">${escapeHtml(c.nama)}</button>`;
  }).join('');
}

function selectCategory(id) {
  POS.selectedCategory = id;
  renderCategoryChips();
  renderProducts();
}

function productDisplayPrice(p) {
  if (p.variants && p.variants.length > 0) {
    return Math.min.apply(null, p.variants.map((v) => v.harga));
  }
  return p.harga;
}

function renderProducts() {
  const grid = document.getElementById('productGrid');
  const q = POS.searchQuery.trim().toLowerCase();
  const list = POS.products.filter((p) => {
    if (POS.selectedCategory !== 'all' && String(p.kategori_id) !== String(POS.selectedCategory)) return false;
    if (q && !p.nama_produk.toLowerCase().includes(q) && !p.kode_barang.toLowerCase().includes(q)) return false;
    return true;
  });
  if (list.length === 0) {
    grid.innerHTML = '<div class="empty-state" style="grid-column:1/-1;"><strong>Produk tidak ditemukan</strong>Coba kata kunci atau kategori lain.</div>';
    return;
  }
  grid.innerHTML = list.map((p) => {
    const out = p.stok <= 0;
    const stockClass = out ? 'stok-habis' : (p.stok <= p.stok_minimum ? 'stok-tipis' : 'stok-aman');
    const stockText = out ? 'Habis' : ('Stok ' + p.stok);
    const varTag = (p.variants && p.variants.length) ? `<span class="variant-tag">${p.variants.length} varian</span>` : '';
    const pricePrefix = (p.variants && p.variants.length) ? 'Mulai ' : '';
    return `<button type="button" class="product-card" ${out ? 'disabled' : ''} onclick="handleProductClick(${p.id})">
      <span class="pc-code">${escapeHtml(p.kode_barang)}</span>
      <span class="pc-name">${escapeHtml(p.nama_produk)}</span>
      <span class="pc-meta">${varTag}<span class="${stockClass}">${stockText}</span></span>
      <span class="pc-price">${pricePrefix}${formatRupiah(productDisplayPrice(p))}</span>
    </button>`;
  }).join('');
}

function renderCustomerOptions() {
  const sel = document.getElementById('customerSelect');
  const current = POS.customerId || 0;
  sel.innerHTML = '<option value="0">Pelanggan Umum</option>' + POS.customers.map((c) => {
    return `<option value="${c.id}">${escapeHtml(c.nama)}${c.telepon ? ' · ' + escapeHtml(c.telepon) : ''}</option>`;
  }).join('');
  sel.value = String(current);
  updateCustomerPoints();
}

function updateCustomerPoints() {
  const el = document.getElementById('customerPoints');
  const c = POS.customers.find((x) => x.id === POS.customerId);
  if (!c) { el.textContent = ''; return; }
  el.textContent = 'Poin pelanggan: ' + c.poin + ' poin · Belanja Rp 10.000 = 1 poin';
}

function selectCustomer(id) {
  POS.customerId = Number(id) || 0;
  updateCustomerPoints();
  updateTotalsAndPayments();
}

function renderHeldCount() {
  document.getElementById('heldCount').textContent = POS.held.length;
}

/* ---------------- Produk -> keranjang ---------------- */

function handleProductClick(productId) {
  hidePosError();
  const p = POS.products.find((x) => x.id === productId);
  if (!p) return;
  if (p.stok <= 0) { showPosError('Stok "' + p.nama_produk + '" habis.'); return; }
  if (p.variants && p.variants.length > 0) {
    openVariantModal(p);
  } else {
    addToCart(p, null);
  }
}

function openVariantModal(product) {
  document.getElementById('variantModalTitle').textContent = product.nama_produk;
  const body = document.getElementById('variantModalBody');
  const available = product.stok - cartQtyForProduct(product.id);
  body.innerHTML = `<p class="text-muted" style="margin-top:0;">Stok tersedia: <strong>${Math.max(0, available)}</strong>. Pilih varian:</p>` +
    product.variants.map((v) => `
      <button type="button" class="btn btn-default btn-block" style="justify-content:space-between; margin-bottom:8px;" onclick="addVariant(${product.id}, ${v.id})">
        <span>${escapeHtml(v.nama)}</span>
        <strong>${formatRupiah(v.harga)}</strong>
      </button>
    `).join('');
  openModal('variantModal');
}

function addVariant(productId, variantId) {
  const p = POS.products.find((x) => x.id === productId);
  if (!p) return;
  const v = (p.variants || []).find((x) => x.id === variantId);
  if (!v) return;
  addToCart(p, v);
}

function cartQtyForProduct(productId) {
  return POS.cart.filter((i) => i.product_id === productId).reduce((s, i) => s + i.jumlah, 0);
}

function addToCart(product, variant) {
  hidePosError();
  const available = product.stok;
  if (available <= 0) { showPosError('Stok "' + product.nama_produk + '" habis.'); return; }
  if (cartQtyForProduct(product.id) + 1 > available) {
    showPosError('Stok "' + product.nama_produk + '" hanya tersisa ' + available + '.');
    return;
  }
  const variantId = variant ? variant.id : 0;
  const key = product.id + ':' + variantId;
  const existing = POS.cart.find((i) => i.key === key);
  if (existing) {
    existing.jumlah += 1;
    existing.stok = available;
  } else {
    POS.cart.push({
      key: key,
      product_id: product.id,
      variant_id: variantId,
      kode_barang: product.kode_barang,
      nama_produk: product.nama_produk,
      nama_variasi: variant ? variant.nama : null,
      harga: variant ? variant.harga : product.harga,
      stok: available,
      jumlah: 1
    });
  }
  closeModal('variantModal');
  renderCart();
}

function changeQty(key, delta) {
  hidePosError();
  const item = POS.cart.find((i) => i.key === key);
  if (!item) return;
  const p = POS.products.find((x) => x.id === item.product_id);
  const maxAllowed = p ? (p.stok - (cartQtyForProduct(item.product_id) - item.jumlah)) : item.jumlah;
  const newQty = item.jumlah + delta;
  if (newQty <= 0) {
    removeCartItem(key);
    return;
  }
  if (newQty > maxAllowed) {
    showPosError('Jumlah "' + item.nama_produk + '" maksimal ' + maxAllowed + ' sesuai stok.');
    item.jumlah = maxAllowed;
  } else {
    item.jumlah = newQty;
  }
  renderCart();
}

function setQty(key, rawVal) {
  hidePosError();
  const item = POS.cart.find((i) => i.key === key);
  if (!item) return;
  if (rawVal === '') return;
  const qty = parseInt(rawVal, 10);
  if (isNaN(qty) || qty < 1) return;
  const p = POS.products.find((x) => x.id === item.product_id);
  const maxAllowed = p ? (p.stok - (cartQtyForProduct(item.product_id) - item.jumlah)) : item.jumlah;
  if (qty > maxAllowed) {
    showPosError('Jumlah "' + item.nama_produk + '" maksimal ' + maxAllowed + ' sesuai stok.');
    item.jumlah = maxAllowed;
  } else {
    item.jumlah = qty;
  }
  renderCart();
}

function removeCartItem(key) {
  POS.cart = POS.cart.filter((i) => i.key !== key);
  renderCart();
}

function clearCart(askConfirm) {
  if (askConfirm && POS.cart.length > 0) {
    if (!window.confirm('Kosongkan keranjang belanja?')) return;
  }
  POS.cart = [];
  POS.diskon = 0;
  POS.voucher = null;
  POS.voucherError = '';
  POS.customerId = 0;
  POS.catatan = '';
  POS.heldId = 0;
  POS.payments = [newPaymentRow('tunai', 0, false, '')];
  document.getElementById('diskonInput').value = 0;
  document.getElementById('voucherCode').value = '';
  document.getElementById('voucherMsg').textContent = '';
  document.getElementById('catatanInput').value = '';
  document.getElementById('customerSelect').value = '0';
  document.getElementById('allowKasbon').checked = false;
  updateCustomerPoints();
  renderPaymentRows();
  renderCart();
  hidePosError();
}

function renderCart() {
  const wrap = document.getElementById('cartList');
  if (POS.cart.length === 0) {
    wrap.innerHTML = '<div class="cart-empty">Belum ada barang dipilih.</div>';
  } else {
    wrap.innerHTML = POS.cart.map((item) => `
      <div class="cart-item">
        <div class="cart-item-info">
          <div class="cart-item-name">${escapeHtml(item.nama_produk)}${item.nama_variasi ? ' <span class="variant-tag">' + escapeHtml(item.nama_variasi) + '</span>' : ''}</div>
          <div class="cart-item-sub">${formatRupiah(item.harga)} / pcs · Stok ${item.stok}</div>
        </div>
        <div class="qty-stepper">
          <button type="button" onclick="changeQty('${item.key}', -1)">-</button>
          <input type="number" class="qty-input" min="1" max="${item.stok}" value="${item.jumlah}" onchange="setQty('${item.key}', this.value)">
          <button type="button" onclick="changeQty('${item.key}', 1)">+</button>
        </div>
        <div class="cart-item-total">${formatRupiah(item.harga * item.jumlah)}</div>
        <button type="button" class="btn-remove" title="Hapus" onclick="removeCartItem('${item.key}')">&times;</button>
      </div>
    `).join('');
  }
  const count = POS.cart.reduce((s, i) => s + i.jumlah, 0);
  document.getElementById('cartMeta').textContent = count + ' item · ' + POS.cart.length + ' baris';
  updateTotalsAndPayments();
}

/* ---------------- Ringkasan & pembayaran ---------------- */

function computeVoucherDiscount(v, subtotal) {
  if (!v) return 0;
  if (subtotal <= 0 || subtotal < (Number(v.min_belanja) || 0)) return 0;
  let d;
  if (v.tipe === 'persen') {
    d = subtotal * ((Number(v.nilai) || 0) / 100);
    const maks = Number(v.maks_diskon) || 0;
    if (maks > 0) d = Math.min(d, maks);
  } else {
    d = Number(v.nilai) || 0;
  }
  return Math.min(Math.round(d), subtotal);
}

function calcTotals() {
  const subtotal = POS.cart.reduce((s, i) => s + Math.round(i.harga * i.jumlah), 0);
  const diskon = Math.min(Math.max(Number(POS.diskon) || 0, 0), subtotal);
  let voucherDiskon = 0;
  let voucherNote = '';
  if (POS.voucher) {
    if (subtotal < (Number(POS.voucher.min_belanja) || 0)) {
      voucherNote = 'Subtotal belum memenuhi minimal belanja voucher (' + formatRupiah(POS.voucher.min_belanja) + ').';
    } else {
      voucherDiskon = computeVoucherDiscount(POS.voucher, subtotal);
    }
  }
  const base = Math.max(0, subtotal - diskon - voucherDiskon);
  const servicePct = Number(POS.settings.service_percent) || 0;
  const taxPct = Number(POS.settings.tax_percent) || 0;
  const service = Math.round(base * servicePct / 100);
  const tax = Math.round((base + service) * taxPct / 100);
  const total = base + service + tax;
  return { subtotal, diskon, voucherDiskon, voucherNote, base, servicePct, taxPct, service, tax, total };
}

function renderPaymentRows() {
  const wrap = document.getElementById('paymentRows');
  wrap.innerHTML = POS.payments.map((p) => {
    const options = Object.keys(METODE_LABELS).map((m) =>
      `<option value="${m}" ${p.metode === m ? 'selected' : ''}>${METODE_LABELS[m]}</option>`
    ).join('');
    const val = Number(p.jumlah) > 0 ? Math.round(Number(p.jumlah)) : '';
    return `<div class="payment-row ${p.metode !== 'tunai' ? 'needs-ref' : ''}" data-id="${p.id}">
      <select class="form-control" onchange="setPaymentMethod(${p.id}, this.value)">${options}</select>
      <input type="number" class="form-control" min="0" step="100" placeholder="Nominal" value="${val}" oninput="setPaymentAmount(${p.id}, this.value)">
      <input type="text" class="form-control payment-ref" placeholder="No. ref / ket." value="${escapeHtml(p.referensi)}" oninput="setPaymentRef(${p.id}, this.value)">
      <button type="button" class="btn-remove" title="Hapus metode" onclick="removePaymentRow(${p.id})" ${POS.payments.length <= 1 ? 'disabled' : ''}>&times;</button>
    </div>`;
  }).join('');
}

function syncPayments(total) {
  const touchedSum = POS.payments.filter((p) => p.touched).reduce((s, p) => s + (parseFloat(p.jumlah) || 0), 0);
  let remaining = Math.max(0, total - touchedSum);
  POS.payments.forEach((p) => {
    if (!p.touched) {
      p.jumlah = remaining;
      remaining = 0;
    }
    if (!p.touched) {
      const input = document.querySelector('.payment-row[data-id="' + p.id + '"] input[type="number"]');
      if (input && document.activeElement !== input) {
        input.value = Number(p.jumlah) > 0 ? Math.round(Number(p.jumlah)) : '';
      }
    }
  });
  return POS.payments.reduce((s, p) => s + (parseFloat(p.jumlah) || 0), 0);
}

function updateSummaryDom(t) {
  document.getElementById('sumSubtotal').textContent = formatRupiah(t.subtotal);
  document.getElementById('sumVoucherRow').style.display = (POS.voucher && t.voucherDiskon > 0) ? 'flex' : 'none';
  document.getElementById('sumVoucherLabel').textContent = POS.voucher ? ('Voucher ' + POS.voucher.kode) : 'Voucher';
  document.getElementById('sumVoucher').textContent = '-' + formatRupiah(t.voucherDiskon);
  document.getElementById('sumServiceRow').style.display = t.servicePct > 0 ? 'flex' : 'none';
  document.getElementById('sumServiceLabel').textContent = 'Service (' + t.servicePct + '%)';
  document.getElementById('sumService').textContent = formatRupiah(t.service);
  document.getElementById('sumTaxRow').style.display = t.taxPct > 0 ? 'flex' : 'none';
  document.getElementById('sumTaxLabel').textContent = 'Pajak (' + t.taxPct + '%)';
  document.getElementById('sumTax').textContent = formatRupiah(t.tax);
  document.getElementById('sumTotal').textContent = formatRupiah(t.total);

  const msg = document.getElementById('voucherMsg');
  if (t.voucherNote) {
    msg.textContent = t.voucherNote;
    msg.style.color = 'var(--danger)';
  } else if (POS.voucher) {
    msg.textContent = 'Voucher ' + POS.voucher.kode + ' diterapkan' + (POS.voucher.tipe === 'persen' ? ' (' + POS.voucher.nilai + '%)' : '');
    msg.style.color = 'var(--success)';
  } else if (POS.voucherError) {
    msg.textContent = POS.voucherError;
    msg.style.color = 'var(--danger)';
  } else {
    msg.textContent = '';
  }
}

function updateTotalsAndPayments() {
  const t = calcTotals();
  updateSummaryDom(t);
  const paid = syncPayments(t.total);
  updateChangeDom(t, paid);
  return { t: t, paid: paid };
}

function updateChangeDom(t, paid) {
  const box = document.getElementById('changeBox');
  const label = document.getElementById('changeLabel');
  const val = document.getElementById('changeValue');
  const diff = Math.round(paid - t.total);
  const kasbonRow = document.getElementById('kasbonRow');
  const allowKasbonEl = document.getElementById('allowKasbon');
  const hasCustomer = POS.customerId > 0;
  const canKasbon = hasCustomer && t.total > 0 && diff < 0;
  kasbonRow.style.display = canKasbon ? 'flex' : 'none';
  if (!canKasbon) allowKasbonEl.checked = false;
  const useKasbon = canKasbon && allowKasbonEl.checked;

  if (diff >= 0) {
    box.classList.remove('kurang');
    label.textContent = 'Kembalian';
    val.textContent = formatRupiah(diff);
  } else if (useKasbon) {
    box.classList.add('kurang');
    label.textContent = 'Sisa jadi kasbon';
    val.textContent = formatRupiah(Math.abs(diff));
  } else {
    box.classList.add('kurang');
    label.textContent = 'Kurang';
    val.textContent = formatRupiah(Math.abs(diff));
  }

  const btn = document.getElementById('btnSaveTransaction');
  let ok = POS.cart.length > 0 && !!POS.shift && !POS.saving;
  if (diff < 0 && !useKasbon) ok = false;
  if (!navigator.onLine) {
    const activePayments = POS.payments.filter((p) => (parseFloat(p.jumlah) || 0) > 0);
    const nonCash = activePayments.some((p) => p.metode !== 'tunai');
    if (nonCash || useKasbon) ok = false;
  }
  btn.disabled = !ok;
}

function setDiscount(val) {
  POS.diskon = Math.max(parseFloat(val) || 0, 0);
  updateTotalsAndPayments();
}

function setCustomer(id) {
  POS.customerId = parseInt(id, 10) || 0;
  updateCustomerPoints();
  updateTotalsAndPayments();
}

function setPaymentMethod(id, metode) {
  const p = POS.payments.find((x) => x.id === id);
  if (!p) return;
  p.metode = metode;
  const row = document.querySelector('.payment-row[data-id="' + id + '"]');
  if (row) row.classList.toggle('needs-ref', metode !== 'tunai');
  updateTotalsAndPayments();
}

function setPaymentAmount(id, val) {
  const p = POS.payments.find((x) => x.id === id);
  if (!p) return;
  p.touched = true;
  p.jumlah = parseFloat(val) || 0;
  updateTotalsAndPayments();
}

function setPaymentRef(id, val) {
  const p = POS.payments.find((x) => x.id === id);
  if (p) p.referensi = val;
}

function addPaymentRow() {
  hidePosError();
  POS.payments.push(newPaymentRow('qris', 0, false, ''));
  renderPaymentRows();
  updateTotalsAndPayments();
}

function removePaymentRow(id) {
  if (POS.payments.length <= 1) return;
  POS.payments = POS.payments.filter((p) => p.id !== id);
  if (!POS.payments.some((p) => !p.touched)) {
    POS.payments[0].touched = false;
  }
  renderPaymentRows();
  updateTotalsAndPayments();
}

function setCashAmount(amount) {
  hidePosError();
  let row = POS.payments.find((p) => p.metode === 'tunai') || POS.payments[0];
  row.metode = 'tunai';
  row.touched = true;
  const t = calcTotals();
  row.jumlah = amount === 'exact' ? t.total : Number(amount);
  renderPaymentRows();
  updateTotalsAndPayments();
}

async function applyVoucher() {
  hidePosError();
  POS.voucherError = '';
  const code = document.getElementById('voucherCode').value.trim();
  if (!code) { POS.voucher = null; updateTotalsAndPayments(); return; }
  if (!navigator.onLine) {
    POS.voucherError = 'Voucher membutuhkan koneksi internet.';
    updateTotalsAndPayments();
    return;
  }
  const t = calcTotals();
  try {
    const res = await fetch('/api/check_voucher.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': KasirQueue.csrf() },
      body: JSON.stringify({ csrf_token: KasirQueue.csrf(), kode: code, subtotal: t.subtotal - t.diskon })
    });
    const data = await res.json();
    if (!res.ok || !data.success) {
      POS.voucher = null;
      POS.voucherError = data.message || 'Voucher tidak valid.';
      updateTotalsAndPayments();
      return;
    }
    POS.voucher = data.voucher;
    POS.voucherError = '';
    updateTotalsAndPayments();
    showToast('Voucher ' + data.voucher.kode + ' diterapkan.', 'success');
  } catch (e) {
    POS.voucher = null;
    POS.voucherError = 'Gagal memeriksa voucher.';
    updateTotalsAndPayments();
  }
}

/* ---------------- Tahan / lanjutkan transaksi ---------------- */

async function holdTransaction() {
  hidePosError();
  if (POS.cart.length === 0) { showPosError('Keranjang masih kosong.'); return; }
  if (!navigator.onLine) { showPosError('Menahan transaksi membutuhkan koneksi internet.'); return; }
  const label = window.prompt('Nama/label transaksi ditahan (opsional):', '');
  if (label === null) return;
  const t = calcTotals();
  const cartData = {
    cart: POS.cart,
    diskon: POS.diskon,
    voucher: POS.voucher,
    customer_id: POS.customerId,
    catatan: POS.catatan,
    allow_kasbon: document.getElementById('allowKasbon').checked,
    payments: POS.payments.map((p) => ({ metode: p.metode, jumlah: p.jumlah, referensi: p.referensi, touched: p.touched }))
  };
  try {
    const res = await fetch('/api/held_transactions.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': KasirQueue.csrf() },
      body: JSON.stringify({
        csrf_token: KasirQueue.csrf(),
        action: 'save',
        label: label,
        cart: cartData,
        total_estimasi: t.total
      })
    });
    const data = await res.json();
    if (!res.ok || !data.success) { showPosError(data.message || 'Gagal menahan transaksi.'); return; }
    POS.held.unshift({ id: data.id, label: data.label, total_estimasi: t.total, created_at: 'Baru saja' });
    renderHeldCount();
    clearCart(false);
    showToast('Transaksi ditahan: ' + data.label, 'success');
  } catch (e) {
    showPosError('Gagal menahan transaksi (gangguan koneksi).');
  }
}

async function openHeldModal() {
  hidePosError();
  const body = document.getElementById('heldListBody');
  body.innerHTML = '<p class="text-muted">Memuat...</p>';
  openModal('heldModal');
  if (!navigator.onLine) {
    body.innerHTML = '<div class="alert alert-warning">Daftar transaksi ditahan membutuhkan koneksi internet.</div>';
    return;
  }
  try {
    const res = await fetch('/api/held_transactions.php', { headers: { 'Accept': 'application/json' }, cache: 'no-store' });
    const data = await res.json();
    if (!res.ok || !data.success) throw new Error(data.message || 'Gagal memuat.');
    POS.held = data.held || [];
    renderHeldCount();
    if (POS.held.length === 0) {
      body.innerHTML = '<div class="empty-state"><strong>Belum ada transaksi ditahan</strong>Gunakan tombol Tahan saat ada pelanggan yang menunda pembayaran.</div>';
      return;
    }
    body.innerHTML = POS.held.map((h) => `
      <div class="cart-item" style="padding-left:0; padding-right:0;">
        <div class="cart-item-info">
          <div class="cart-item-name">${escapeHtml(h.label || ('Transaksi #' + h.id))}</div>
          <div class="cart-item-sub">${escapeHtml(h.created_at)} · ${h.item_count} item · ${formatRupiah(h.total_estimasi)}</div>
        </div>
        <div class="action-group">
          <button type="button" class="btn btn-primary btn-sm" onclick="resumeHeld(${h.id})">Lanjutkan</button>
          <button type="button" class="btn btn-danger btn-sm" onclick="deleteHeld(${h.id})">Hapus</button>
        </div>
      </div>
    `).join('');
  } catch (e) {
    body.innerHTML = '<div class="alert alert-danger">Gagal memuat transaksi ditahan.</div>';
  }
}

async function resumeHeld(id) {
  if (POS.cart.length > 0 && !window.confirm('Keranjang saat ini akan diganti dengan transaksi ditahan. Lanjutkan?')) return;
  try {
    const res = await fetch('/api/held_transactions.php?id=' + encodeURIComponent(id), { headers: { 'Accept': 'application/json' }, cache: 'no-store' });
    const data = await res.json();
    if (!res.ok || !data.success) { showToast(data.message || 'Gagal memuat transaksi ditahan.', 'danger'); return; }
    const c = data.held.cart || {};
    POS.cart = Array.isArray(c.cart) ? c.cart : [];
    POS.diskon = Number(c.diskon) || 0;
    POS.voucher = c.voucher || null;
    POS.customerId = parseInt(c.customer_id, 10) || 0;
    POS.catatan = c.catatan || '';
    POS.heldId = id;
    if (Array.isArray(c.payments) && c.payments.length > 0) {
      POS.payments = c.payments.map((p) => newPaymentRow(p.metode, p.jumlah, p.touched, p.referensi));
    } else {
      POS.payments = [newPaymentRow('tunai', 0, false, '')];
    }
    reconcileCart();
    POS.held = POS.held.filter((h) => h.id !== id);
    renderHeldCount();
    document.getElementById('diskonInput').value = POS.diskon;
    document.getElementById('voucherCode').value = POS.voucher ? POS.voucher.kode : '';
    document.getElementById('catatanInput').value = POS.catatan;
    document.getElementById('customerSelect').value = String(POS.customerId);
    updateCustomerPoints();
    renderPaymentRows();
    renderCart();
    closeModal('heldModal');
    // Hapus dari server karena sudah dilanjutkan (hindari duplikat)
    fetch('/api/held_transactions.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': KasirQueue.csrf() },
      body: JSON.stringify({ csrf_token: KasirQueue.csrf(), action: 'delete', id: id })
    }).catch(() => {});
    showToast('Transaksi ditahan dilanjutkan.', 'success');
  } catch (e) {
    showToast('Gagal melanjutkan transaksi ditahan.', 'danger');
  }
}

async function deleteHeld(id) {
  if (!window.confirm('Hapus transaksi ditahan ini?')) return;
  try {
    const res = await fetch('/api/held_transactions.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': KasirQueue.csrf() },
      body: JSON.stringify({ csrf_token: KasirQueue.csrf(), action: 'delete', id: id })
    });
    const data = await res.json();
    if (res.ok && data.success) {
      POS.held = POS.held.filter((h) => h.id !== id);
      renderHeldCount();
      openHeldModal();
    }
  } catch (e) {}
}

/* ---------------- Simpan transaksi ---------------- */

function showPosError(msg) {
  const el = document.getElementById('posError');
  el.textContent = msg;
  el.style.display = 'block';
}

function hidePosError() {
  document.getElementById('posError').style.display = 'none';
}

async function submitTransaction() {
  hidePosError();
  if (POS.saving) return;
  if (POS.cart.length === 0) { showPosError('Keranjang belanja masih kosong.'); return; }
  if (!POS.shift) { showPosError('Shift belum dibuka. Silakan buka shift terlebih dahulu.'); return; }

  const calc = updateTotalsAndPayments();
  const t = calc.t;
  const paid = calc.paid;
  const diff = Math.round(paid - t.total);
  const allowKasbonChecked = document.getElementById('allowKasbon').checked;
  const useKasbon = diff < 0 && POS.customerId > 0 && allowKasbonChecked;
  if (diff < 0 && !useKasbon) {
    showPosError('Pembayaran kurang ' + formatRupiah(Math.abs(diff)) + ' dari total belanja.');
    return;
  }

  const paymentsOut = POS.payments
    .filter((p) => (parseFloat(p.jumlah) || 0) > 0)
    .map((p) => ({ metode: p.metode, jumlah: Number(p.jumlah), referensi: p.referensi || '' }));

  const online = navigator.onLine;
  if (!online) {
    if (paymentsOut.some((p) => p.metode !== 'tunai')) {
      showPosError('Mode offline hanya mendukung pembayaran tunai.');
      return;
    }
    if (useKasbon) {
      showPosError('Kasbon membutuhkan koneksi internet.');
      return;
    }
  }

  const voucherCode = (POS.voucher && !t.voucherNote) ? POS.voucher.kode : null;
  const clientUuid = genUuid();
  const payload = {
    csrf_token: KasirQueue.csrf(),
    client_uuid: clientUuid,
    items: POS.cart.map((i) => ({ product_id: i.product_id, variant_id: i.variant_id || 0, jumlah: i.jumlah })),
    customer_id: POS.customerId || null,
    diskon: t.diskon,
    voucher_code: voucherCode,
    payments: paymentsOut,
    allow_kasbon: useKasbon,
    catatan: POS.catatan || '',
    shift_id: POS.shift.id,
    held_id: POS.heldId || 0,
    is_offline: !online,
    offline_created_at: online ? null : new Date().toISOString()
  };

  const btn = document.getElementById('btnSaveTransaction');
  POS.saving = true;
  btn.disabled = true;
  const oldLabel = btn.textContent;
  btn.textContent = 'Menyimpan...';

  let savedOnline = false;
  let networkError = false;
  let errorMessage = '';

  try {
    if (!online) throw new Error('offline');
    const res = await fetch('/api/save_transaction.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': payload.csrf_token },
      body: JSON.stringify(payload)
    });
    let data = null;
    try { data = await res.json(); } catch (e) {}
    if (res.status === 401) { window.location.href = '/login'; return; }
    if (!res.ok || !data || !data.success) {
      errorMessage = (data && data.message) || 'Gagal menyimpan transaksi.';
    } else {
      savedOnline = true;
      showReceipt(data.transaction, data.store || POS.settings, false);
      afterTransactionDone();
      loadPosData(false);
    }
  } catch (err) {
    networkError = true;
  }

  POS.saving = false;
  btn.textContent = oldLabel;

  if (savedOnline) {
    updateTotalsAndPayments();
    return;
  }

  if (!online || networkError) {
    // Simpan ke antrean offline (hanya tunai)
    payload._meta_total = t.total;
    payload._meta_label = POS.cart.slice(0, 3).map((i) => i.nama_produk).join(', ');
    KasirQueue.enqueue(payload);
    POS.cart.forEach((item) => {
      const p = POS.products.find((x) => x.id === item.product_id);
      if (p) p.stok = Math.max(0, p.stok - item.jumlah);
    });
    persistSnapshot();
    const localTrx = buildLocalTrx(payload, t, paymentsOut);
    showReceipt(localTrx, POS.settings, true);
    afterTransactionDone();
    renderProducts();
    renderCart();
    showToast('Transaksi tunai disimpan offline dan akan disinkronkan otomatis saat online.', 'warning');
  } else {
    showPosError(errorMessage || 'Gagal menyimpan transaksi.');
    updateTotalsAndPayments();
  }
}

function afterTransactionDone() {
  clearCart(false);
  POS.heldId = 0;
  setTimeout(() => document.getElementById('productSearch').focus(), 80);
}

function buildLocalTrx(payload, t, paymentsOut) {
  const now = new Date();
  const cust = POS.customers.find((c) => c.id === POS.customerId) || null;
  const paidTotal = paymentsOut.reduce((s, p) => s + p.jumlah, 0);
  const kembalian = Math.max(0, paidTotal - t.total);
  const items = POS.cart.map((i) => ({
    nama_produk: i.nama_produk,
    nama_variasi: i.nama_variasi,
    kode_barang: i.kode_barang,
    harga_satuan: i.harga,
    jumlah: i.jumlah,
    subtotal: Math.round(i.harga * i.jumlah)
  }));
  return {
    kode_transaksi: 'OFFLINE-' + payload.client_uuid.slice(0, 8).toUpperCase(),
    tanggal_transaksi: now.toLocaleString('id-ID'),
    kasir: CURRENT_USER_NAME,
    subtotal: t.subtotal,
    diskon: t.diskon,
    voucher_kode: payload.voucher_code,
    voucher_diskon: t.voucherDiskon,
    pajak_persen: t.taxPct,
    pajak_nominal: t.tax,
    service_persen: t.servicePct,
    service_nominal: t.service,
    total_belanja: t.total,
    uang_bayar: paidTotal,
    kembalian: kembalian,
    metode_bayar: paymentsOut[0] ? paymentsOut[0].metode : 'tunai',
    status: 'selesai',
    is_offline: 1,
    offline_pending: true,
    customer: cust ? { nama: cust.nama, telepon: cust.telepon, email: cust.email } : null,
    items: items,
    payments: paymentsOut.map((p) => ({ metode: p.metode, metode_label: metodeLabel(p.metode), jumlah: p.jumlah, referensi: p.referensi })),
    poin_earned: cust ? Math.floor(t.total / 10000) : 0,
    receivable: null
  };
}

/* ---------------- Struk, cetak, kirim ---------------- */

function receiptStoreInfo(store) {
  return {
    name: (store && (store.store_name || store.name)) || POS.settings.store_name || 'Aplikasi Kasir',
    address: (store && (store.store_address !== undefined ? store.store_address : store.address)) || POS.settings.store_address || '',
    phone: (store && (store.store_phone !== undefined ? store.store_phone : store.phone)) || POS.settings.store_phone || '',
    footer: (store && (store.receipt_footer !== undefined ? store.receipt_footer : store.footer)) || POS.settings.receipt_footer || 'Terima kasih telah berbelanja'
  };
}

function renderReceiptHtml(trx, store) {
  const s = receiptStoreInfo(store);
  const rows = [];
  rows.push('<div class="r-center r-bold r-title">' + escapeHtml(s.name) + '</div>');
  if (s.address) rows.push('<div class="r-center r-muted">' + escapeHtml(s.address) + '</div>');
  if (s.phone) rows.push('<div class="r-center r-muted">Telp: ' + escapeHtml(s.phone) + '</div>');
  rows.push('<div class="r-line"></div>');
  rows.push('<div class="r-row"><span>Kode</span><span>' + escapeHtml(trx.kode_transaksi) + '</span></div>');
  rows.push('<div class="r-row"><span>Tanggal</span><span>' + escapeHtml(trx.tanggal_transaksi) + '</span></div>');
  rows.push('<div class="r-row"><span>Kasir</span><span>' + escapeHtml(trx.kasir || '') + '</span></div>');
  if (trx.customer && trx.customer.nama) {
    rows.push('<div class="r-row"><span>Pelanggan</span><span>' + escapeHtml(trx.customer.nama) + '</span></div>');
  }
  rows.push('<div class="r-line"></div>');
  rows.push('<table class="r-items"><tbody>');
  (trx.items || []).forEach((item) => {
    const name = escapeHtml(item.nama_produk) + (item.nama_variasi ? ' (' + escapeHtml(item.nama_variasi) + ')' : '');
    rows.push('<tr><td colspan="2">' + name + '</td></tr>');
    rows.push('<tr><td>' + Number(item.jumlah) + ' x ' + formatRupiah(item.harga_satuan) + '</td><td class="r-center" style="text-align:right; white-space:nowrap;">' + formatRupiah(item.subtotal) + '</td></tr>');
  });
  rows.push('</tbody></table>');
  rows.push('<div class="r-line"></div>');
  rows.push('<div class="r-row"><span>Subtotal</span><span>' + formatRupiah(trx.subtotal) + '</span></div>');
  if (Number(trx.diskon) > 0) rows.push('<div class="r-row"><span>Diskon</span><span>-' + formatRupiah(trx.diskon) + '</span></div>');
  if (Number(trx.voucher_diskon) > 0) rows.push('<div class="r-row"><span>Voucher ' + escapeHtml(trx.voucher_kode || '') + '</span><span>-' + formatRupiah(trx.voucher_diskon) + '</span></div>');
  if (Number(trx.service_nominal) > 0) rows.push('<div class="r-row"><span>Service (' + Number(trx.service_persen) + '%)</span><span>' + formatRupiah(trx.service_nominal) + '</span></div>');
  if (Number(trx.pajak_nominal) > 0) rows.push('<div class="r-row"><span>Pajak (' + Number(trx.pajak_persen) + '%)</span><span>' + formatRupiah(trx.pajak_nominal) + '</span></div>');
  rows.push('<div class="r-row r-bold" style="font-size:14px;"><span>TOTAL</span><span>' + formatRupiah(trx.total_belanja) + '</span></div>');
  rows.push('<div class="r-line"></div>');
  (trx.payments || []).forEach((p) => {
    rows.push('<div class="r-row"><span>' + escapeHtml(p.metode_label || metodeLabel(p.metode)) + (p.referensi ? ' (' + escapeHtml(p.referensi) + ')' : '') + '</span><span>' + formatRupiah(p.jumlah) + '</span></div>');
  });
  rows.push('<div class="r-row"><span>Dibayar</span><span>' + formatRupiah(trx.uang_bayar) + '</span></div>');
  rows.push('<div class="r-row r-bold"><span>Kembalian</span><span>' + formatRupiah(trx.kembalian) + '</span></div>');
  if (trx.receivable && Number(trx.receivable.sisa) > 0) {
    rows.push('<div class="r-row r-bold"><span>Kasbon (sisa)</span><span>' + formatRupiah(trx.receivable.sisa) + '</span></div>');
  }
  if (Number(trx.poin_earned) > 0) {
    rows.push('<div class="r-line"></div>');
    rows.push('<div class="r-row"><span>Poin didapat</span><span>+' + Number(trx.poin_earned) + ' poin</span></div>');
  }
  if (trx.offline_pending || trx.is_offline) {
    rows.push('<div class="r-line"></div>');
    rows.push('<div class="r-center r-muted">' + (trx.offline_pending ? 'TRANSAKSI OFFLINE - MENUNGGU SINKRONISASI' : 'Transaksi disinkronkan dari mode offline') + '</div>');
  }
  if (trx.status && trx.status !== 'selesai') {
    rows.push('<div class="r-center r-bold" style="margin-top:6px;">*** ' + escapeHtml(String(trx.status).toUpperCase()) + ' ***</div>');
  }
  rows.push('<div class="r-line"></div>');
  rows.push('<div class="r-center r-muted">' + escapeHtml(s.footer) + '</div>');
  return '<div class="receipt-paper" id="receiptPaper">' + rows.join('') + '</div>';
}

function buildReceiptText(trx, store) {
  const s = receiptStoreInfo(store);
  const lines = [];
  lines.push(s.name);
  if (s.address) lines.push(s.address);
  if (s.phone) lines.push('Telp: ' + s.phone);
  lines.push('--------------------------------');
  lines.push('Kode   : ' + trx.kode_transaksi);
  lines.push('Tanggal: ' + trx.tanggal_transaksi);
  lines.push('Kasir  : ' + (trx.kasir || ''));
  if (trx.customer && trx.customer.nama) lines.push('Pelanggan: ' + trx.customer.nama);
  lines.push('--------------------------------');
  (trx.items || []).forEach((item) => {
    lines.push(item.nama_produk + (item.nama_variasi ? ' (' + item.nama_variasi + ')' : ''));
    lines.push('  ' + item.jumlah + ' x ' + formatRupiah(item.harga_satuan) + ' = ' + formatRupiah(item.subtotal));
  });
  lines.push('--------------------------------');
  lines.push('Subtotal : ' + formatRupiah(trx.subtotal));
  if (Number(trx.diskon) > 0) lines.push('Diskon   : -' + formatRupiah(trx.diskon));
  if (Number(trx.voucher_diskon) > 0) lines.push('Voucher  : -' + formatRupiah(trx.voucher_diskon));
  if (Number(trx.service_nominal) > 0) lines.push('Service  : ' + formatRupiah(trx.service_nominal));
  if (Number(trx.pajak_nominal) > 0) lines.push('Pajak    : ' + formatRupiah(trx.pajak_nominal));
  lines.push('TOTAL    : ' + formatRupiah(trx.total_belanja));
  (trx.payments || []).forEach((p) => {
    lines.push((p.metode_label || metodeLabel(p.metode)) + ' : ' + formatRupiah(p.jumlah));
  });
  lines.push('Dibayar  : ' + formatRupiah(trx.uang_bayar));
  lines.push('Kembalian: ' + formatRupiah(trx.kembalian));
  if (trx.receivable && Number(trx.receivable.sisa) > 0) lines.push('Kasbon   : ' + formatRupiah(trx.receivable.sisa));
  if (trx.offline_pending) lines.push('(Transaksi offline, menunggu sinkronisasi)');
  if (trx.status && trx.status !== 'selesai') lines.push('*** ' + String(trx.status).toUpperCase() + ' ***');
  lines.push('--------------------------------');
  lines.push(s.footer);
  return lines.join('\n');
}

function showReceipt(trx, store, offlinePending) {
  POS.lastTrx = { trx: trx, store: store };
  document.getElementById('receiptModalTitle').textContent = offlinePending ? 'Struk (Offline)' : (trx.status && trx.status !== 'selesai' ? 'Struk Transaksi' : 'Struk Pembayaran');
  document.getElementById('receiptContent').innerHTML = renderReceiptHtml(trx, store);
  openModal('receiptModal');
}

function shareReceipt(channel) {
  if (!POS.lastTrx) return;
  const trx = POS.lastTrx.trx;
  const store = POS.lastTrx.store;
  const text = buildReceiptText(trx, store);
  if (channel === 'wa') {
    let phone = (trx.customer && trx.customer.telepon ? trx.customer.telepon : '').replace(/\D+/g, '');
    if (phone.startsWith('0')) phone = '62' + phone.slice(1);
    const url = phone
      ? 'https://wa.me/' + phone + '?text=' + encodeURIComponent(text)
      : 'https://wa.me/?text=' + encodeURIComponent(text);
    window.open(url, '_blank');
  } else {
    const email = trx.customer && trx.customer.email ? trx.customer.email : '';
    const url = 'mailto:' + encodeURIComponent(email) +
      '?subject=' + encodeURIComponent('Struk ' + trx.kode_transaksi) +
      '&body=' + encodeURIComponent(text);
    window.location.href = url;
  }
}

/* ---------------- Event & inisialisasi ---------------- */

const searchEl = document.getElementById('productSearch');
searchEl.addEventListener('input', (e) => {
  POS.searchQuery = e.target.value;
  renderProducts();
});

searchEl.addEventListener('keydown', (e) => {
  if (e.key !== 'Enter') return;
  e.preventDefault();
  const q = searchEl.value.trim().toLowerCase();
  if (!q) return;
  let match = POS.products.find((p) => p.kode_barang.toLowerCase() === q || p.nama_produk.toLowerCase() === q);
  if (!match) {
    const filtered = POS.products.filter((p) => p.nama_produk.toLowerCase().includes(q) || p.kode_barang.toLowerCase().includes(q));
    if (filtered.length >= 1) match = filtered[0];
  }
  if (match) {
    handleProductClick(match.id);
    searchEl.value = '';
    POS.searchQuery = '';
    renderProducts();
  } else {
    showPosError('Produk / barcode "' + searchEl.value.trim() + '" tidak ditemukan.');
  }
});

searchEl.addEventListener('keydown', (e) => {
  if (e.key === 'Escape') {
    searchEl.value = '';
    POS.searchQuery = '';
    renderProducts();
  }
});

document.addEventListener('kasir:queue-changed', () => { loadPosData(false); });
document.addEventListener('kasir:synced', () => { loadPosData(false); });
window.addEventListener('online', () => { updateTotalsAndPayments(); });
window.addEventListener('offline', () => { updateTotalsAndPayments(); });

// Inisialisasi pembayaran default
POS.payments = [newPaymentRow('tunai', 0, false, '')];
renderPaymentRows();
loadPosData(true);
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
