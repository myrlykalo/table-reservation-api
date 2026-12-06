document.addEventListener('DOMContentLoaded', () => {
  const idInput = document.getElementById('booking-id');
  const keyInput = document.getElementById('guest-key');
  const lookupForm = document.getElementById('lookup-form');
  const lookupAlert = document.getElementById('lookup-alert');

  const manageSection = document.getElementById('manage-section');
  const summaryEl = document.getElementById('booking-summary');
  const moveForm = document.getElementById('move-form');
  const moveDate = document.getElementById('move-date');
  const moveTime = document.getElementById('move-time');
  const moveDuration = document.getElementById('move-duration');
  const moveParty = document.getElementById('move-party');
  const moveBtn = document.getElementById('move-btn');
  const cancelBtn = document.getElementById('cancel-btn');
  const actionAlert = document.getElementById('action-alert');

  moveDate.min = moscowDateOffset(0);
  moveDate.max = moscowDateOffset(30);
  populateTimeSelect(moveTime, '19:15');
  populateDurationSelect(moveDuration, '90');
  populatePartySelect(moveParty, '4');

  let activeId = '';
  let activeKey = '';

  function renderBooking(booking) {
    const startTs = new Date(booking.start_at).getTime();
    const endTs = new Date(booking.end_at).getTime();
    const durationMin = Math.round((endTs - startTs) / 60000);

    summaryEl.innerHTML = `
      <dt>Статус</dt><dd><span class="badge ${escapeHtml(booking.status)}">${statusLabel(booking.status)}</span></dd>
      <dt>Столик</dt><dd><strong>${escapeHtml(booking.table.label)}</strong> (${seatsLabel(booking.table.capacity)})</dd>
      <dt>Время визита</dt><dd>${escapeHtml(formatVisitWindow(booking.start_at, booking.end_at))}</dd>
      <dt>Гостей</dt><dd>${booking.party_size}</dd>
      <dt>Гость</dt><dd>${escapeHtml(booking.guest_name)}${booking.phone ? ' · ' + escapeHtml(booking.phone) : ''}</dd>
      <dt>ID брони</dt><dd class="mono">${escapeHtml(booking.id)}</dd>
    `;

    moveDate.value = booking.start_at.slice(0, 10);
    moveTime.value = booking.start_at.slice(11, 16);
    moveDuration.value = String(durationMin);
    moveParty.value = String(booking.party_size);

    const editable = booking.status === 'confirmed';
    moveBtn.disabled = !editable;
    cancelBtn.disabled = !editable;
    manageSection.classList.remove('hidden');
  }

  async function loadBooking(id, key) {
    hideAlert(lookupAlert);
    hideAlert(actionAlert);
    const res = await apiFetch('GET', `/api/reservations/${encodeURIComponent(id)}`, { guestKey: key });
    if (!res.ok) {
      manageSection.classList.add('hidden');
      showAlert(lookupAlert, res.data.detail || `Не удалось открыть бронь (код ${res.status}).`, 'error');
      return;
    }
    activeId = id;
    activeKey = key;
    saveLastBooking(id, key);
    renderBooking(res.data);
  }

  lookupForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const id = idInput.value.trim();
    const key = keyInput.value.trim();
    if (!id || !key) {
      showAlert(lookupAlert, 'Укажите идентификатор брони и гостевой ключ.', 'error');
      return;
    }
    await loadBooking(id, key);
  });

  moveForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    hideAlert(actionAlert);
    const body = {
      start_at: buildIsoStart(moveDate.value, moveTime.value),
      duration_minutes: Number(moveDuration.value),
      party_size: Number(moveParty.value),
    };
    const res = await apiFetch('PUT', `/api/reservations/${encodeURIComponent(activeId)}/visit`, {
      body,
      guestKey: activeKey,
    });
    if (!res.ok) {
      showAlert(
        actionAlert,
        (res.data.detail || `Перенос отклонён (код ${res.status}).`) + ' Прежний столик и время сохранены.',
        'error',
      );
      return;
    }
    renderBooking(res.data);
    showAlert(actionAlert, 'Параметры визита обновлены.', 'success');
  });

  cancelBtn.addEventListener('click', async () => {
    hideAlert(actionAlert);
    const res = await apiFetch('DELETE', `/api/reservations/${encodeURIComponent(activeId)}`, {
      guestKey: activeKey,
    });
    if (!res.ok) {
      showAlert(actionAlert, res.data.detail || `Не удалось отменить бронь (код ${res.status}).`, 'error');
      return;
    }
    renderBooking(res.data);
    showAlert(actionAlert, 'Бронь отменена, столик снова доступен в поиске.', 'success');
  });

  // Pre-fill from query parameter or last created session booking.
  const params = new URLSearchParams(window.location.search);
  const saved = loadLastBooking();
  const initialId = params.get('id') || (saved ? saved.id : '');
  const initialKey = saved && (!params.get('id') || saved.id === params.get('id')) ? saved.key : '';
  if (initialId) {
    idInput.value = initialId;
  }
  if (initialKey) {
    keyInput.value = initialKey;
  }
  if (initialId && initialKey) {
    loadBooking(initialId, initialKey);
  }
});
