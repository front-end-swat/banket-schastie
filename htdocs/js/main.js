document.addEventListener('DOMContentLoaded', () => {

  // Active nav link
  const currentPage = window.location.pathname.split('/').pop() || 'index.html';
  document.querySelectorAll('.nav__link').forEach(link => {
    const href = link.getAttribute('href');
    if (href === currentPage) {
      link.classList.add('nav__link--active');
      link.setAttribute('aria-current', 'page');
    }
  });

  // Header scroll effect
  const header = document.getElementById('header');
  window.addEventListener('scroll', () => {
    header.classList.toggle('header--scrolled', window.scrollY > 80);
  });

  // Scroll to top button
  const scrollBtn = document.getElementById('scrollTop');
  if (scrollBtn) {
    window.addEventListener('scroll', () => {
      scrollBtn.classList.toggle('visible', window.scrollY > 500);
    });
    scrollBtn.addEventListener('click', () => {
      window.scrollTo({ top: 0, behavior: 'smooth' });
    });
  }

  // Burger menu
  const burger = document.getElementById('burger');
  const nav = document.getElementById('nav');
  if (burger && nav) {
    function setMenu(open) {
      burger.classList.toggle('active', open);
      nav.classList.toggle('open', open);
      burger.setAttribute('aria-expanded', String(open));
      burger.setAttribute('aria-label', open ? 'Закрыть меню' : 'Открыть меню');
    }
    burger.addEventListener('click', () => setMenu(!nav.classList.contains('open')));
    nav.querySelectorAll('.nav__link').forEach(link => link.addEventListener('click', () => setMenu(false)));
    document.addEventListener('keydown', event => {
      if (event.key === 'Escape' && nav.classList.contains('open')) {
        setMenu(false);
        burger.focus();
      }
    });
  }

  // Reveal animation on scroll (Intersection Observer)
  const revealElements = document.querySelectorAll(
    '.section__header, .about__item, .service-card, .gallery__item, .review-card, .contact__item, .contact__form'
  );
  const revealObserver = new IntersectionObserver((entries) => {
    entries.forEach(entry => {
      if (entry.isIntersecting) {
        entry.target.classList.add('reveal', 'visible');
        revealObserver.unobserve(entry.target);
      }
    });
  }, { threshold: 0.1 });
  revealElements.forEach(el => revealObserver.observe(el));

  const galleryItems = [...document.querySelectorAll('.gallery__item')];
  const filters = [...document.querySelectorAll('.gallery-filter')];

  filters.forEach(button => button.addEventListener('click', () => {
    filters.forEach(filter => filter.setAttribute('aria-pressed', String(filter === button)));
    const category = button.dataset.filter;
    galleryItems.forEach(item => {
      item.hidden = category !== 'all' && !item.dataset.category.split(' ').includes(category);
    });
  }));

  if (galleryItems.length) {
    const lightbox = document.createElement('dialog');
    lightbox.className = 'lightbox';
    lightbox.setAttribute('aria-label', 'Просмотр фотографий');

    const stage = document.createElement('div');
    stage.className = 'lightbox__stage';
    const caption = document.createElement('p');
    caption.className = 'lightbox__caption';
    caption.setAttribute('aria-live', 'polite');

    const toolbar = document.createElement('div');
    toolbar.className = 'lightbox__toolbar';

    const previous = document.createElement('button');
    previous.type = 'button';
    previous.textContent = '← Назад';
    const close = document.createElement('button');
    close.type = 'button';
    close.textContent = 'Закрыть';
    close.autofocus = true;
    const next = document.createElement('button');
    next.type = 'button';
    next.textContent = 'Вперёд →';

    toolbar.append(previous, close, next);
    lightbox.append(stage, caption, toolbar);
    document.body.appendChild(lightbox);

    let visibleItems = [];
    let currentIndex = 0;
    let latestImage;
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

    async function openImage(index) {
      currentIndex = (index + visibleItems.length) % visibleItems.length;
      const item = visibleItems[currentIndex];
      const preview = item.querySelector('img');
      const label = item.querySelector('.gallery__caption > span');
      const kind = item.querySelector('.gallery__caption > small');
      const description = (kind ? label.textContent + ' · ' + kind.textContent : label.textContent)
        + ' · ' + (currentIndex + 1) + ' из ' + visibleItems.length;
      const image = new Image();
      latestImage = image;
      image.src = preview.currentSrc || preview.src;
      image.alt = preview.alt;

      // Keep the current photo visible until the next one is ready to paint.
      await image.decode().catch(() => {});
      if (latestImage !== image || !lightbox.open) return;

      const outgoing = stage.lastElementChild;
      caption.textContent = description;
      if (!outgoing || reducedMotion.matches) {
        stage.replaceChildren(image);
        return;
      }

      const outgoingOpacity = getComputedStyle(outgoing).opacity;
      outgoing.getAnimations().forEach(animation => animation.cancel());
      stage.replaceChildren(outgoing, image);
      outgoing.inert = true;
      const timing = { duration: 240, easing: 'ease-in-out' };
      outgoing.animate([{ opacity: outgoingOpacity }, { opacity: 0 }], timing).onfinish = () => outgoing.remove();
      image.animate([{ opacity: 0 }, { opacity: 1 }], timing);
    }

    galleryItems.forEach(item => item.addEventListener('click', () => {
      visibleItems = galleryItems.filter(photo => !photo.hidden);
      stage.replaceChildren();
      caption.textContent = '';
      previous.hidden = next.hidden = visibleItems.length === 1;
      lightbox.showModal();
      openImage(visibleItems.indexOf(item));
    }));
    previous.addEventListener('click', () => openImage(currentIndex - 1));
    next.addEventListener('click', () => openImage(currentIndex + 1));
    close.addEventListener('click', () => lightbox.close());
    lightbox.addEventListener('click', event => {
      if (event.target === lightbox) lightbox.close();
    });
    lightbox.addEventListener('keydown', event => {
      if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
        event.preventDefault();
        if (visibleItems.length > 1) openImage(currentIndex + (event.key === 'ArrowRight' ? 1 : -1));
      }
    });
  }

  // Counter animation on scroll
  const counters = document.querySelectorAll('.counter');
  if (counters.length) {
    const counterObserver = new IntersectionObserver((entries) => {
      entries.forEach(entry => {
        if (entry.isIntersecting) {
          const el = entry.target;
          const target = parseInt(el.dataset.target);
          const duration = 2000;
          const start = performance.now();
          function update(now) {
            const progress = Math.min((now - start) / duration, 1);
            el.textContent = Math.floor(progress * target).toLocaleString();
            if (progress < 1) requestAnimationFrame(update);
          }
          requestAnimationFrame(update);
          counterObserver.unobserve(el);
        }
      });
    });
    counters.forEach(c => counterObserver.observe(c));
  }
});
