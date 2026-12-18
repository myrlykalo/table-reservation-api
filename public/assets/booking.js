document.addEventListener('DOMContentLoaded', () => {
  const dateInput = document.getElementById('visit-date');
  const timeSelect = document.getElementById('visit-time');
  const durationSelect = document.getElementById('visit-duration');
  const partySelect = document.getElementById('visit-party');
  const guestNameInput = document.getElementById('guest-name');
  const guestPhoneInput = document.getElementById('guest-phone');

  const checkBtn = document.getElementById('check-btn');
  const availabilityBox = document.getElementById('availability-result');
  const bookingForm = document.getElementById('booking-form');
  const bookingAlert = document.getElementById('booking-alert');
  const receiptCard = document.getElementById('receipt-card');
  const receiptDetails = document.getElementById('receipt-details');
  const manageLink = document.getElementById('open-manage-link');

  dateInput.min = moscowDateOffset(0);
  dateInput.max = moscowDateOffset(30);
  dateInput.value = moscowDateOffset(1);
  populateTimeSelect(timeSelect, '19:00');
  populateDurationSelect(durationSelect, '90');
  populatePartySelect(partySelect, '4');

  // Keep the same client UUIDv4 for identical form payloads so retries are idempotent.
  let pendingSignature = '';
  let pendingKey = '';
  let availabilityRequestSeq = 0;

  function currentVisitPayload() {
    return {
      start_at: buildIsoStart(dateInput.value, timeSelect.value),
      duration_minutes: Number(durationSelect.value),
      party_size: Number(partySelect.value),
    };
  }

  async function checkAvailability() {
    const requestId = ++availabilityRequestSeq;
    if (!dateInput.value) {
      availabilityBox.innerHTML = '<div class="alert">Укажите дату визита, чтобы проверить свободные столики.</div>';
      return;
    }
    const visit = currentVisitPayload();
    const qs = new URLSearchParams({
      start_at: visit.start_at,
      duration_minutes: String(visit.duration_minutes),
      party_size: String(visit.party_size),
    });
    availabilityBox.innerHTML = '<div class="alert">Проверка свободных столиков…</div>';
    const res = await apiFetch('GET', `/api/availability?${qs.toString()}`);
    if (requestId !== availabilityRequestSeq) {
      return;
    }
    if (!res.ok) {
      availabilityBox.innerHTML = `<div class="alert error">${escapeHtml(res.data.detail || 'Ошибка проверки.')}</div>`;
      return;
    }
    const tables = res.data;
    if (!Array.isArray(tables) || tables.length === 0) {
      availabilityBox.innerHTML = '<div class="alert error">На выбранный период подходящих свободных столиков нет. Выберите другое время или дату.</div>';
      return;
    }
    const chips = tables.map((t, idx) => (
      `<div class="chip${idx === 0 ? ' best' : ''}">` +
      `${escapeHtml(t.label)} · ${seatsLabel(t.capacity)}${idx === 0 ? ' (будет назначен)' : ''}` +
      `</div>`
    )).join('');
    availabilityBox.innerHTML =
      `<div class="alert success">Свободно подходящих столиков: ${tables.length}. Система назначит наименьший подходящий — <strong>${escapeHtml(tables[0].label)}</strong>.</div>` +
      `<div class="table-chips">${chips}</div>`;
  }

  checkBtn.addEventListener('click', checkAvailability);
  for (const control of [dateInput, timeSelect, durationSelect, partySelect]) {
    control.addEventListener('change', () => {
      hideAlert(bookingAlert);
      checkAvailability();
    });
  }

  bookingForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    hideAlert(bookingAlert);

    const visit = currentVisitPayload();
    const name = guestNameInput.value.trim();
    const phoneRaw = guestPhoneInput.value.trim();
    const payload = {
      ...visit,
      guest_name: name,
    };
    if (phoneRaw !== '') {
      payload.phone = phoneRaw;
    }

    const signature = JSON.stringify(payload);
    if (signature !== pendingSignature || !pendingKey) {
      pendingSignature = signature;
      pendingKey = generateUuidV4();
    }

    const res = await apiFetch('POST', '/api/reservations', { body: payload, guestKey: pendingKey });
    if (!res.ok) {
      showAlert(bookingAlert, res.data.detail || `Ошибка бронирования (код ${res.status}).`, 'error');
      return;
    }

    const booking = res.data;
    saveLastBooking(booking.id, pendingKey);
    const note = res.status === 200
      ? 'Повторная отправка той же заявки: возвращена существующая бронь без дублирования.'
      : 'Бронь подтверждена. Сохраните идентификатор и гостевой ключ для переноса или отмены.';
    showAlert(bookingAlert, note, 'success');

    receiptDetails.innerHTML = `
      <dt>Статус</dt><dd><span class="badge ${escapeHtml(booking.status)}">${statusLabel(booking.status)}</span></dd>
      <dt>Столик</dt><dd><strong>${escapeHtml(booking.table.label)}</strong> (${seatsLabel(booking.table.capacity)})</dd>
      <dt>Время визита</dt><dd>${escapeHtml(formatVisitWindow(booking.start_at, booking.end_at))}</dd>
      <dt>Гостей</dt><dd>${booking.party_size}</dd>
      <dt>Гость</dt><dd>${escapeHtml(booking.guest_name)}${booking.phone ? ' · ' + escapeHtml(booking.phone) : ''}</dd>
      <dt>ID брони</dt><dd class="mono">${escapeHtml(booking.id)}</dd>
      <dt>Гостевой ключ</dt><dd class="mono">${escapeHtml(pendingKey)}</dd>
    `;
    manageLink.href = `/manage?id=${encodeURIComponent(booking.id)}`;
    receiptCard.classList.remove('hidden');
    await checkAvailability();
  });

  // Load initial availability on page open.
  checkAvailability();
});
