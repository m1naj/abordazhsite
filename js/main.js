/* «Абордаж» — скрипты публичной части */
(() => {
  'use strict';

  const $ = (id) => document.getElementById(id);

  /* Мобильное меню */
  const burger = $('burger');
  const menu = $('menu');
  if (burger && menu) {
    const closeMenu = () => {
      menu.classList.remove('open');
      burger.classList.remove('open');
      burger.setAttribute('aria-expanded', 'false');
    };
    burger.addEventListener('click', () => {
      const open = menu.classList.toggle('open');
      burger.classList.toggle('open', open);
      burger.setAttribute('aria-expanded', String(open));
    });
    menu.querySelectorAll('a').forEach((link) => link.addEventListener('click', closeMenu));
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeMenu(); });
  }

  /* Появление блоков при прокрутке */
  if ('IntersectionObserver' in window) {
    const observer = new IntersectionObserver((entries) => {
      entries.forEach((entry) => {
        if (!entry.isIntersecting) return;
        entry.target.classList.add('in');
        observer.unobserve(entry.target);
      });
    }, { threshold: 0.12 });
    document.querySelectorAll('.reveal').forEach((el) => observer.observe(el));
  } else {
    document.querySelectorAll('.reveal').forEach((el) => el.classList.add('in'));
  }

  /* Подсветка меню и кнопка «наверх» */
  const links = [...document.querySelectorAll('.menu a[href^="#"]')];
  const sections = [...document.querySelectorAll('main section[id]')];
  const toTop = $('toTop');
  let ticking = false;

  const updateScrollState = () => {
    const y = window.scrollY + 160;
    let current = sections[0]?.id;
    sections.forEach((section) => { if (section.offsetTop <= y) current = section.id; });
    links.forEach((link) => link.classList.toggle('active', link.getAttribute('href') === `#${current}`));
    toTop?.classList.toggle('show', window.scrollY > 600);
    ticking = false;
  };

  addEventListener('scroll', () => {
    if (ticking) return;
    ticking = true;
    requestAnimationFrame(updateScrollState);
  }, { passive: true });
  updateScrollState();
  toTop?.addEventListener('click', () => scrollTo({ top: 0, behavior: 'smooth' }));

  /* Форма заявки */
  const form = $('conForm');
  if (form) {
    const nameInput = $('fName');
    const contactInput = $('fTel');
    const messageInput = $('fMsg');
    const websiteInput = $('fWebsite');
    const submitButton = form.querySelector('button[type="submit"]');
    const okBlock = $('formOk');
    const errBlock = $('formErr');

    const setError = (text = '') => {
      if (!errBlock) return;
      errBlock.textContent = text;
      errBlock.classList.toggle('show', text !== '');
    };

    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      setError();
      okBlock?.classList.remove('show');

      const name = nameInput.value.trim();
      const contact = contactInput.value.trim();
      if (!name) { nameInput.focus(); return; }
      if (!contact) { contactInput.focus(); return; }

      submitButton.disabled = true;
      try {
        const response = await fetch('api.php?action=submit_lead', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          credentials: 'same-origin',
          body: JSON.stringify({
            name,
            contact,
            message: messageInput.value.trim(),
            website: websiteInput ? websiteInput.value : ''
          })
        });
        const data = await response.json();
        if (!data.ok) { setError(data.error || 'Не удалось отправить заявку.'); return; }

        form.reset();
        okBlock?.classList.add('show');
        setTimeout(() => okBlock?.classList.remove('show'), 7000);
      } catch {
        setError('Не удалось отправить заявку. Попробуйте позже.');
      } finally {
        submitButton.disabled = false;
      }
    });
  }

  /* Клик по услуге → переход к форме */
  const formSection = $('contacts');
  document.querySelectorAll('.srv').forEach((card) => {
    card.setAttribute('tabindex', '0');
    const goToForm = () => {
      if (!formSection) return;
      formSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
      const messageInput = $('fMsg');
      const service = card.querySelector('h3')?.textContent.trim();
      if (messageInput && service && !messageInput.value.trim()) {
        messageInput.value = `Интересует «${service}». `;
      }
      setTimeout(() => $('fName')?.focus({ preventScroll: true }), 700);
    };
    card.addEventListener('click', goToForm);
    card.addEventListener('keydown', (e) => {
      if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); goToForm(); }
    });
  });

  /* Акции */
  const promoGrid = $('promoGrid');
  const escHtml = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  const bindPromoActions = () => {
    document.querySelectorAll('.promo-order').forEach((btn) => {
      btn.addEventListener('click', () => {
        const card = btn.closest('[data-promo-title]');
        const title = card?.getAttribute('data-promo-title') || 'акция';
        if (!formSection) return;
        formSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
        const messageInput = $('fMsg');
        if (messageInput) messageInput.value = `Интересует акция «${title}». `;
        setTimeout(() => $('fName')?.focus({ preventScroll: true }), 700);
      });
    });
  };

  const loadPromos = async () => {
    if (!promoGrid) return;
    try {
      const res = await fetch('api.php?action=get_promos', { credentials: 'same-origin' });
      const data = await res.json();
      if (!data.ok) throw new Error();
      const promos = Array.isArray(data.promos) ? data.promos : [];
      if (!promos.length) {
        promoGrid.innerHTML = '<div class="promo-empty reveal in">Сейчас акций на горизонте нет — но вы можете написать нам, и мы подберём выгодное предложение.</div>';
        return;
      }
      promoGrid.innerHTML = promos.map((p) => {
        const badge = p.badge ? `<div class="promo-badge">${escHtml(p.badge)}</div>` : '';
        const oldPrice = p.old_price ? `<span class="promo-old">${escHtml(p.old_price)}</span>` : '';
        const price = p.price ? `<span class="promo-price">${escHtml(p.price)}</span>` : '';
        const prices = (price || oldPrice) ? `<div class="promo-prices">${price}${oldPrice}</div>` : '';
        return `<article class="promo-card reveal in" data-promo-title="${escHtml(p.title)}">
          ${badge}
          <h3>${escHtml(p.title)}</h3>
          <p>${escHtml(p.description)}</p>
          ${prices}
          <div class="promo-action"><button type="button" class="btn promo-order">⚓ Заказать по акции</button></div>
          <div class="promo-mark" aria-hidden="true">☠</div>
        </article>`;
      }).join('');
      bindPromoActions();
    } catch {
      promoGrid.innerHTML = '<div class="promo-empty reveal in">Не удалось загрузить акции. Позвоните нам — расскажем о текущих предложениях.</div>';
    }
  };

  loadPromos();

  const year = $('year');
  if (year) year.textContent = String(new Date().getFullYear());
})();
