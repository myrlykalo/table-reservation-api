const STORAGE_LAST_BOOKING = 'booking_last_record';
const STORAGE_ADMIN_KEY = 'booking_admin_key';

function generateUuidV4() {
  if (window.crypto && typeof window.crypto.randomUUID === 'function') {
    return window.crypto.randomUUID();
  }
  const bytes = new Uint8Array(16);
  window.crypto.getRandomValues(bytes);
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

function moscowDateOffset(days) {
  const now = new Date();
  const mskMs = now.getTime() + 3 * 3600 * 1000 + days * 86400 * 1000;
  const d = new Date(mskMs);
  const y = d.getUTCFullYear();
  const m = String(d.getUTCMonth() + 1).padStart(2, '0');
  const day = String(d.getUTCDate()).padStart(2, '0');
  return `${y}-${m}-${day}`;
}

function populateTimeSelect(selectEl, defaultValue = '19:00') {
  selectEl.innerHTML = '';
  for (let h = 12; h <= 22; h++) {
    for (let m = 0; m < 60; m += 15) {
      if (h === 22 && m > 30) {
        continue;
      }
      const val = `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}`;
      const opt = document.createElement('option');
      opt.value = val;
      opt.textContent = val;
      if (val === defaultValue) {
        opt.selected = true;
      }
      selectEl.appendChild(opt);
    }
  }
}

function populateDurationSelect(selectEl, defaultValue = '90') {
  selectEl.innerHTML = '';
  for (let mins = 30; mins <= 180; mins += 15) {
    const opt = document.createElement('option');
    opt.value = String(mins);
    opt.textContent = `${mins} мин`;
    if (String(mins) === String(defaultValue)) {
      opt.selected = true;
    }
    selectEl.appendChild(opt);
  }
}

function seatsLabel(n) {
  const count = Number(n);
  if (count === 1) return '1 место';
  if (count >= 2 && count <= 4) return `${count} места`;
  return `${count} мест`;
}

function populatePartySelect(selectEl, defaultValue = '4') {
  selectEl.innerHTML = '';
  for (let n = 1; n <= 8; n++) {
    const opt = document.createElement('option');
    opt.value = String(n);
    opt.textContent = n === 1 ? '1 гость' : (n <= 4 ? `${n} гостя` : `${n} гостей`);
    if (String(n) === String(defaultValue)) {
      opt.selected = true;
    }
    selectEl.appendChild(opt);
  }
}

function populateCapacitySelect(selectEl, defaultValue = '4') {
  selectEl.innerHTML = '';
  for (let n = 1; n <= 8; n++) {
    const opt = document.createElement('option');
    opt.value = String(n);
    opt.textContent = seatsLabel(n);
    if (String(n) === String(defaultValue)) {
      opt.selected = true;
    }
    selectEl.appendChild(opt);
  }
}

function buildIsoStart(dateYmd, timeHm) {
  return `${dateYmd}T${timeHm}:00+03:00`;
}

function formatVisitWindow(startIso, endIso) {
  const datePart = startIso.slice(0, 10).split('-').reverse().join('.');
  const t1 = startIso.slice(11, 16);
  const t2 = endIso.slice(11, 16);
  return `${datePart}, ${t1}–${t2} МСК`;
}

function statusLabel(status) {
  return status === 'confirmed' ? 'Подтверждена' : 'Отменена';
}

function escapeHtml(text) {
  return String(text ?? '')
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;');
}

async function apiFetch(method, url, { body = null, guestKey = null, adminKey = null } = {}) {
  const headers = { Accept: 'application/json' };
  if (body !== null) {
    headers['Content-Type'] = 'application/json';
  }
  if (guestKey) {
    headers['Authorization'] = `Bearer ${guestKey}`;
  }
  if (adminKey) {
    headers['X-Admin-Key'] = adminKey;
  }
  const response = await fetch(url, {
    method,
    headers,
    body: body !== null ? JSON.stringify(body) : undefined,
  });
  let data = null;
  try {
    data = await response.json();
  } catch {
    data = { detail: 'Не удалось разобрать ответ сервера.' };
  }
  return { status: response.status, ok: response.ok, data };
}

function showAlert(el, message, kind = '') {
  el.textContent = message;
  el.className = kind ? `alert ${kind}` : 'alert';
  el.classList.remove('hidden');
}

function hideAlert(el) {
  el.classList.add('hidden');
}

function saveLastBooking(id, key) {
  try {
    sessionStorage.setItem(STORAGE_LAST_BOOKING, JSON.stringify({ id, key }));
  } catch {
    // ignore storage limits
  }
}

function loadLastBooking() {
  try {
    const raw = sessionStorage.getItem(STORAGE_LAST_BOOKING);
    return raw ? JSON.parse(raw) : null;
  } catch {
    return null;
  }
}
