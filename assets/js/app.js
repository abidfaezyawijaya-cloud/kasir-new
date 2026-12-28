function formatRupiah(amount) {
  const num = Number(amount) || 0;
  const sign = num < 0 ? '-' : '';
  return sign + 'Rp ' + Math.round(Math.abs(num)).toLocaleString('id-ID');
}

function escapeHtml(str) {
  const div = document.createElement('div');
  div.textContent = str == null ? '' : String(str);
  return div.innerHTML;
}

function openModal(id) {
  const el = document.getElementById(id);
  if (!el) return;
  el.classList.add('open');
  if (el.dataset.print === 'receipt') {
    document.body.classList.add('printing-receipt');
  }
}

function closeModal(id) {
  const el = document.getElementById(id);
  if (!el) return;
  el.classList.remove('open');
  if (el.dataset.print === 'receipt') {
    document.body.classList.remove('printing-receipt');
  }
}

function toggleSidebar(force) {
  const sidebar = document.getElementById('sidebar');
  const backdrop = document.getElementById('sidebarBackdrop');
  if (!sidebar) return;
  const open = typeof force === 'boolean' ? force : !sidebar.classList.contains('open');
  sidebar.classList.toggle('open', open);
  if (backdrop) backdrop.classList.toggle('open', open);
}

function showToast(message, type = 'info') {
  let container = document.getElementById('toastContainer');
  if (!container) {
    container = document.createElement('div');
    container.id = 'toastContainer';
    container.className = 'toast-container';
    document.body.appendChild(container);
  }
  const toast = document.createElement('div');
  toast.className = 'toast toast-' + type;
  toast.textContent = message;
  container.appendChild(toast);
  setTimeout(() => {
    toast.classList.add('hide');
    setTimeout(() => toast.remove(), 300);
  }, 4200);
}

/* ================= Offline queue & sinkronisasi otomatis ================= */
(function () {
  const QUEUE_KEY = 'kasir_offline_queue_v1';
  const FAILED_KEY = 'kasir_offline_failed_v1';
  const POS_SNAPSHOT_KEY = 'kasir_pos_snapshot_v1';
  let syncing = false;

  function csrf() {
    const meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.content : '';
  }

  function getQueue() {
    try {
      const raw = localStorage.getItem(QUEUE_KEY);
      const arr = raw ? JSON.parse(raw) : [];
      return Array.isArray(arr) ? arr : [];
    } catch (e) {
      return [];
    }
  }

  function saveQueue(queue) {
    localStorage.setItem(QUEUE_KEY, JSON.stringify(queue));
    updateIndicators();
  }

  function getFailed() {
    try {
      const raw = localStorage.getItem(FAILED_KEY);
      const arr = raw ? JSON.parse(raw) : [];
      return Array.isArray(arr) ? arr : [];
    } catch (e) {
      return [];
    }
  }

  function clearFailed() {
    localStorage.removeItem(FAILED_KEY);
    updateIndicators();
  }

  function enqueue(payload) {
    const queue = getQueue();
    if (!queue.some((q) => q.client_uuid === payload.client_uuid)) {
      queue.push({
        client_uuid: payload.client_uuid,
        payload: payload,
        created_at: new Date().toISOString(),
        total: payload._meta_total || 0,
        label: payload._meta_label || ''
      });
      saveQueue(queue);
    }
    return queue.length;
  }

  function updateIndicators() {
    const el = document.getElementById('offlineIndicator');
    if (!el) return;
    const pending = getQueue().length;
    const failed = getFailed().length;
    const online = navigator.onLine;
    el.classList.toggle('offline', !online || pending > 0);
    el.classList.toggle('online', online && pending === 0);
    if (!online) {
      el.textContent = pending > 0 ? 'Offline · ' + pending + ' antrean' : 'Offline';
    } else if (pending > 0) {
      el.textContent = 'Sinkron ' + pending + ' transaksi...';
    } else {
      el.textContent = 'Online';
    }
    el.title = failed > 0 ? failed + ' transaksi gagal sinkron. Buka halaman riwayat untuk detail.' : 'Status koneksi';
  }

  async function syncQueue() {
    if (syncing || !navigator.onLine) {
      return { synced: 0, stopped: !navigator.onLine };
    }
    let queue = getQueue();
    if (queue.length === 0) {
      updateIndicators();
      return { synced: 0 };
    }
    syncing = true;
    let synced = 0;
    for (const item of [...queue]) {
      try {
        const res = await fetch('/api/save_transaction.php', {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': csrf()
          },
          body: JSON.stringify(item.payload)
        });
        let data = null;
        try { data = await res.json(); } catch (e) { data = null; }

        if (res.ok && data && data.success) {
          queue = getQueue().filter((q) => q.client_uuid !== item.client_uuid);
          saveQueue(queue);
          synced++;
          document.dispatchEvent(new CustomEvent('kasir:synced', {
            detail: { item: item, transaction: data.transaction, duplicate: !!data.duplicate }
          }));
        } else if (res.status === 401 || res.status === 403) {
          break;
        } else if (res.status >= 400 && res.status < 500) {
          queue = getQueue().filter((q) => q.client_uuid !== item.client_uuid);
          saveQueue(queue);
          const failed = getFailed();
          failed.push({
            client_uuid: item.client_uuid,
            label: item.label,
            total: item.total,
            error: (data && data.message) || 'Ditolak server saat sinkronisasi.',
            failed_at: new Date().toISOString()
          });
          localStorage.setItem(FAILED_KEY, JSON.stringify(failed));
          updateIndicators();
          document.dispatchEvent(new CustomEvent('kasir:sync-failed', {
            detail: { item: item, message: (data && data.message) || 'Gagal sinkronisasi' }
          }));
        } else {
          break;
        }
      } catch (err) {
        break;
      }
    }
    syncing = false;
    updateIndicators();
    if (synced > 0) {
      document.dispatchEvent(new CustomEvent('kasir:queue-changed', { detail: { synced: synced } }));
    }
    return { synced: synced };
  }

  window.KasirQueue = {
    getQueue: getQueue,
    enqueue: enqueue,
    sync: syncQueue,
    getFailed: getFailed,
    clearFailed: clearFailed,
    updateIndicators: updateIndicators,
    csrf: csrf,
    POS_SNAPSHOT_KEY: POS_SNAPSHOT_KEY
  };
})();

document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('.modal-backdrop').forEach((backdrop) => {
    backdrop.addEventListener('click', (e) => {
      if (e.target === backdrop) {
        closeModal(backdrop.id);
      }
    });
  });

  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      document.querySelectorAll('.modal-backdrop.open').forEach((m) => closeModal(m.id));
    }
  });

  window.KasirQueue.updateIndicators();
  if (navigator.onLine) {
    window.KasirQueue.sync();
  }
  setInterval(() => window.KasirQueue.sync(), 15000);

  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('/sw.js').catch(() => {});
  }
});

window.addEventListener('online', () => {
  window.KasirQueue.updateIndicators();
  window.KasirQueue.sync();
});

window.addEventListener('offline', () => {
  window.KasirQueue.updateIndicators();
});

document.addEventListener('kasir:synced', (e) => {
  const d = e.detail || {};
  const kode = d.transaction ? d.transaction.kode_transaksi : '';
  showToast('Transaksi offline ' + kode + ' berhasil disinkronkan.', 'success');
});

document.addEventListener('kasir:sync-failed', (e) => {
  const msg = (e.detail && e.detail.message) || 'Gagal sinkronisasi transaksi offline.';
  showToast('Sinkronisasi gagal: ' + msg, 'danger');
});
