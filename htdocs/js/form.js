document.addEventListener('DOMContentLoaded', () => {
  const form = document.getElementById('contactForm');
  const toast = document.getElementById('toast');

  if (!form) return;

  const date = form.elements.date;
  const params = new URLSearchParams(location.search);
  const requestedService = params.get('service');
  const guestCount = Number(params.get('guest_count'));
  if (Number.isInteger(guestCount) && guestCount >= 10 && guestCount <= 200) {
    const guestRanges = [[20, '10-20'], [50, '20-50'], [100, '50-100'], [200, '100+']];
    form.elements.guests.value = guestRanges.find(([limit]) => guestCount <= limit)[1];
  }
  const bookingService = document.getElementById('bookingService');
  function setMinimumDate() {
    const parts = new Intl.DateTimeFormat('en', {
      timeZone: 'Europe/Moscow', year: 'numeric', month: '2-digit', day: '2-digit',
    }).formatToParts(new Date());
    const value = Object.fromEntries(parts.map(part => [part.type, part.value]));
    date.min = [value.year, value.month, value.day].join('-');
  }
  setMinimumDate();

  const showToast = (message, isError = false) => {
    toast.textContent = message;
    toast.style.background = isError ? '#c0392b' : '#1a1a1a';
    toast.classList.add('show');
    setTimeout(() => toast.classList.remove('show'), 4000);
  };

  if (requestedService && /^[1-9]\d*$/.test(requestedService)) {
    const submit = form.querySelector('button[type="submit"]');
    submit.disabled = true;
    fetch(apiUrl('services')).then(response => {
      if (!response.ok) throw new Error('Список услуг недоступен');
      return response.json();
    }).then(services => {
      const service = services.find(item => String(item.id) === requestedService);
      if (!service) throw new Error('Пакет недоступен');
      form.elements.service_id.value = service.id;
      bookingService.textContent = 'Выбранный пакет: ' + service.name;
      bookingService.hidden = false;
    }).catch(() => {
      bookingService.textContent = 'Не удалось выбрать пакет. Можно оставить общую заявку.';
      bookingService.hidden = false;
    }).finally(() => { submit.disabled = false; });
  }

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    setMinimumDate();
    if (!form.reportValidity()) return;

    const name = form.name.value.trim();
    const phone = form.phone.value.trim();

    if (!name) {
      showToast('Пожалуйста, введите ваше имя', true);
      form.name.focus();
      return;
    }

    if (!phone) {
      showToast('Пожалуйста, введите номер телефона', true);
      form.phone.focus();
      return;
    }

    const phoneClean = phone.replace(/[\s\-\(\)]/g, '');
    if (!/^\+?\d{10,15}$/.test(phoneClean)) {
      showToast('Пожалуйста, введите корректный номер телефона', true);
      form.phone.focus();
      return;
    }

    const submitBtn = form.querySelector('button[type="submit"]');
    submitBtn.disabled = true;
    submitBtn.textContent = 'Отправка...';

    const formData = new FormData(form);
    const data = Object.fromEntries(formData.entries());

    try {
      const response = await fetch(apiUrl('bookings'), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(data),
      });

      if (response.ok) {
        const receipt = await response.json();
        showToast('Заявка принята. Номер ' + receipt.id + '. Дата пока не подтверждена.');
        const serviceId = form.elements.service_id.value;
        form.reset();
        form.elements.service_id.value = serviceId;
      } else {
        const err = await response.json();
        showToast(err.error || 'Ошибка при отправке. Попробуйте позже.', true);
      }
    } catch {
      showToast('Ошибка соединения с сервером.', true);
    } finally {
      submitBtn.disabled = false;
      submitBtn.textContent = 'Отправить заявку';
    }
  });
});
