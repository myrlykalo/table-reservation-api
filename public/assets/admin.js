document.addEventListener('DOMContentLoaded', () => {
  const keyInput = document.getElementById('admin-key');
  const authForm = document.getElementById('admin-auth-form');
  const authAlert = document.getElementById('admin-auth-alert');

  const panel = document.getElementById('admin-panel');
  const dayInput = document.getElementById('journal-day');
  const refreshBtn = document.getElementById('refresh-journal');
  const journalBody = document.getElementById('journal-body');
  const journalEmpty = document.getElementById('journal-empty');
  const tablesList = document.getElementById('tables-list');

  const statTables = document.getElementById('stat-tables');
  const statTotal = document.getElementById('stat-total');
  const statConfirmed = document.getElementById('stat-confirmed');
  const statCancelled = document.getElementById('stat-cancelled');

  const addTableForm = document.getElementById('add-table-form');
  const tableLabelInput = document.getElementById('table-label');
  const tableCapacitySelect = document.getElementById('table-capacity');
  const addTableAlert = document.getElementById('add-table-alert');

  dayInput.value = moscowDateOffset(1);
  populateCapacitySelect(tableCapacitySelect, '4');

  let adminKey = '';

  async function refreshDashboard() {
    hideAlert(authAlert);
    const day = dayInput.value;
    const [bookRes, tablesRes] = await Promise.all([
      apiFetch('GET', `/api/admin/reservations?day=${encodeURIComponent(day)}`, { adminKey }),
      apiFetch('GET', '/api/admin/tables', { adminKey }),
    ]);

    if (!bookRes.ok) {
      panel.classList.add('hidden');
      showAlert(authAlert, bookRes.data.detail || `Доступ запрещён (код ${bookRes.status}).`, 'error');
      return;
    }

    panel.classList.remove('hidden');
    const rows = Array.isArray(bookRes.data) ? bookRes.data : [];
    const tables = tablesRes.ok && Array.isArray(tablesRes.data) ? tablesRes.data : [];

    const confirmedCount = rows.filter((r) => r.status === 'confirmed').length;
    const cancelledCount = rows.filter((r) => r.status === 'cancelled').length;

    statTables.textContent = String(tables.length);
    statTotal.textContent = String(rows.length);
    statConfirmed.textContent = String(confirmedCount);
    statCancelled.textContent = String(cancelledCount);

    if (rows.length === 0) {
      journalBody.innerHTML = '';
      journalEmpty.classList.remove('hidden');
    } else {
      journalEmpty.classList.add('hidden');
      journalBody.innerHTML = rows.map((r) => `
        <tr>
          <td class="mono">${escapeHtml(r.start_at.slice(11, 16))}–${escapeHtml(r.end_at.slice(11, 16))}</td>
          <td><strong>${escapeHtml(r.table.label)}</strong> (${r.table.capacity})</td>
          <td>${r.party_size}</td>
          <td>${escapeHtml(r.guest_name)}</td>
          <td class="mono">${escapeHtml(r.phone || '—')}</td>
          <td><span class="badge ${escapeHtml(r.status)}">${statusLabel(r.status)}</span></td>
        </tr>
      `).join('');
    }

    tablesList.innerHTML = tables.map((t) => (
      `<div class="chip"><strong>${escapeHtml(t.label)}</strong> · ${seatsLabel(t.capacity)}</div>`
    )).join('');
  }

  authForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const entered = keyInput.value.trim();
    if (!entered) {
      showAlert(authAlert, 'Введите служебный ключ сотрудника.', 'error');
      return;
    }
    adminKey = entered;
    try {
      sessionStorage.setItem(STORAGE_ADMIN_KEY, adminKey);
    } catch {
      // ignore storage errors
    }
    await refreshDashboard();
  });

  refreshBtn.addEventListener('click', refreshDashboard);
  dayInput.addEventListener('change', refreshDashboard);

  addTableForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    hideAlert(addTableAlert);
    const body = {
      label: tableLabelInput.value.trim(),
      capacity: Number(tableCapacitySelect.value),
    };
    const res = await apiFetch('POST', '/api/admin/tables', { body, adminKey });
    if (!res.ok) {
      showAlert(addTableAlert, res.data.detail || `Ошибка добавления (код ${res.status}).`, 'error');
      return;
    }
    tableLabelInput.value = '';
    showAlert(addTableAlert, `Столик ${res.data.label} (${seatsLabel(res.data.capacity)}) добавлен в зал.`, 'success');
    await refreshDashboard();
  });

  try {
    const savedKey = sessionStorage.getItem(STORAGE_ADMIN_KEY);
    if (savedKey) {
      keyInput.value = savedKey;
      adminKey = savedKey;
      refreshDashboard();
    }
  } catch {
    // ignore storage errors
  }
});
