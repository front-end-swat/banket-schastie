async function getJson(url) {
  const response = await fetch(apiUrl(url), { headers: { Accept: 'application/json' } });
  const data = await response.json().catch(() => null);
  if (!response.ok || !data) throw new Error('Не удалось загрузить данные');
  return data;
}

function showLoadError(container) {
  container.textContent = 'Не удалось загрузить данные. Обновите страницу позже.';
  container.classList.add('empty-state');
}

function parseFeatures(value) {
  try {
    const parsed = JSON.parse(value || '[]');
    return Array.isArray(parsed) ? parsed : [];
  } catch {
    return [];
  }
}

async function renderServices(containerId, featureLimit = Infinity) {
  const container = document.getElementById(containerId);
  if (!container) return;
  try {
    const services = await getJson('services');
    const estimate = document.getElementById('bookingEstimate');
    if (estimate && services.length) setupBookingEstimate(estimate, services);
    container.replaceChildren(...services.map(service => {
      const card = document.createElement('div');
      card.className = `service-card${service.is_featured ? ' service-card--featured' : ''}`;

      const heading = document.createElement('h3');
      heading.className = 'service-card__badge';
      heading.textContent = service.name;
      card.appendChild(heading);

      if (service.badge && service.badge !== service.name) {
        const badge = document.createElement('p');
        badge.className = 'service-card__note';
        badge.textContent = service.badge;
        card.appendChild(badge);
      }

      const price = document.createElement('div');
      price.className = 'service-card__price';
      price.append(`от ${Number(service.price || 0).toLocaleString('ru-RU')} ₽`);
      const suffix = document.createElement('span');
      suffix.textContent = '/чел';
      price.appendChild(suffix);

      const list = document.createElement('ul');
      list.className = 'service-card__list';
      parseFeatures(service.features).slice(0, featureLimit).forEach(feature => {
        const item = document.createElement('li');
        item.textContent = String(feature);
        list.appendChild(item);
      });

      const link = document.createElement('a');
      link.href = 'contact.html?service=' + encodeURIComponent(service.id) + '#contactForm';
      link.className = `btn ${service.is_featured ? 'btn--primary' : 'btn--outline'}`;
      link.textContent = 'Оставить заявку';
      card.append(price, list, link);
      return card;
    }));
  } catch {
    showLoadError(container);
  }
}

function setupBookingEstimate(form, services) {
  const packages = form.elements.package;
  const guests = form.elements.guest_count;
  const output = form.querySelector('output');
  const submit = form.querySelector('button');
  const money = new Intl.NumberFormat('ru-RU', { style: 'currency', currency: 'RUB', maximumFractionDigits: 0 });

  packages.replaceChildren(new Option('Выберите пакет', ''), ...services.map(service =>
    new Option(service.name, service.id)));
  form.hidden = false;

  function updateEstimate() {
    const service = services.find(item => String(item.id) === packages.value);
    submit.disabled = !service || !guests.validity.valid;
    output.textContent = submit.disabled ? '' : 'От ' + money.format(service.price * guests.valueAsNumber);
  }

  form.addEventListener('input', updateEstimate);
  form.addEventListener('change', updateEstimate);
  form.addEventListener('submit', event => {
    event.preventDefault();
    const params = new URLSearchParams({ service: packages.value, guest_count: guests.value });
    location.href = 'contact.html?' + params + '#contactForm';
  });
}

async function renderReviews(containerId, limit = Infinity) {
  const container = document.getElementById(containerId);
  if (!container) return;
  try {
    const reviews = await getJson('reviews');
    if (reviews.length === 0) {
      container.textContent = 'Опубликованных отзывов пока нет.';
      return;
    }
    container.replaceChildren(...reviews.slice(0, limit).map(review => {
      const card = document.createElement('div');
      card.className = 'review-card';
      const starsCount = Math.max(0, Math.min(5, Number(review.stars) || 0));

      const stars = document.createElement('div');
      stars.className = 'review-card__stars';
      stars.textContent = '★'.repeat(starsCount) + '☆'.repeat(5 - starsCount);

      const body = document.createElement('p');
      body.className = 'review-card__text';
      body.textContent = `«${review.text || ''}»`;

      const author = document.createElement('div');
      author.className = 'review-card__author';
      const name = document.createElement('strong');
      name.textContent = review.author || '';
      author.appendChild(name);
      if (review.event) {
        const event = document.createElement('span');
        event.textContent = review.event;
        author.appendChild(event);
      }

      card.append(stars, body, author);
      return card;
    }));
  } catch {
    showLoadError(container);
  }
}
