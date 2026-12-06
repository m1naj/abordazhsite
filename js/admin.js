/* «Абордаж» — админ-панель. Авторизация через сессию + CSRF, без токенов в localStorage. */
(() => {
  'use strict';

  const state = { csrf: '', authenticated: false, promos: [] };
  const $ = (id) => document.getElementById(id);

  const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
  })[c]);

  async function api(action, { method = 'GET', body = null } = {}) {
    const headers = {};
    if (method !== 'GET') {
      headers['Content-Type'] = 'application/json';
      headers['X-CSRF-Token'] = state.csrf;
    }
    let response;
    try {
      response = await fetch(`api.php?action=${encodeURIComponent(action)}`, {
        method,
        headers,
        credentials: 'same-origin',
        body: body === null ? undefined : JSON.stringify(body)
      });
    } catch {
      throw new Error('Нет связи с сервером');
    }

    let data;
    try { data = await response.json(); } catch { throw new Error('Некорректный ответ сервера'); }

    if (typeof data.csrf === 'string') state.csrf = data.csrf;

    if (response.status === 401 && data.error === 'auth' && action !== 'login') {
      state.authenticated = false;
      showGate();
    }
    if (!data.ok) throw new Error(data.error || 'Ошибка запроса');
    return data;
  }

  function showGate(message) {
    state.authenticated = false;
    $('gate').hidden = false;
    $('panel').hidden = true;
    const err = $('loginErr');
    if (message) { err.textContent = message; err.classList.add('show'); }
    else err.classList.remove('show');
  }

  function showPanel() {
    state.authenticated = true;
    $('gate').hidden = true;
    $('panel').hidden = false;
    $('loginErr').classList.remove('show');
  }

  async function renderLeads() {
    const { leads } = await api('get_leads');

    $('statTotal').textContent = String(leads.length);
    $('statNew').textContent = String(leads.filter((l) => l.status === 'new').length);
    $('statDone').textContent = String(leads.filter((l) => l.status === 'done').length);

    const tbody = $('leadsBody');
    if (!leads.length) {
      tbody.innerHTML = '<tr><td colspan="6" class="empty">Пока пусто — ни одной голубиной вести…</td></tr>';
      return;
    }

    tbody.innerHTML = leads.map((lead) => {
      const status = lead.status === 'done' ? 'done' : 'new';
      const label = status === 'done' ? 'обработана' : 'новая';
      return `<tr class="${status}">
        <td>${esc(lead.date)}</td>
        <td><b>${esc(lead.name)}</b></td>
        <td>${esc(lead.contact)}</td>
        <td>${esc(lead.message || '—')}</td>
        <td><span class="badge ${status}">${label}</span></td>
        <td class="acts">
          <button type="button" data-act="toggle" data-id="${esc(lead.id)}" data-status="${status}" title="Сменить статус">✔</button>
          <button type="button" data-act="del" data-id="${esc(lead.id)}" title="Удалить">☠</button>
        </td>
      </tr>`;
    }).join('');
  }

  function promoStatus(promo) {
    return promo.is_active ? '<span class="badge done">на сайте</span>' : '<span class="badge new">скрыта</span>';
  }

  async function renderPromos() {
    const { promos } = await api('get_promos_admin');
    state.promos = Array.isArray(promos) ? promos : [];
    const tbody = $('promosBody');
    if (!state.promos.length) {
      tbody.innerHTML = '<tr><td colspan="6" class="empty">Акций пока нет. Добавьте первую — и она появится на сайте.</td></tr>';
      return;
    }
    tbody.innerHTML = state.promos.map((promo) => {
      const oldPrice = promo.old_price ? `<span class="promo-old-admin">${esc(promo.old_price)}</span>` : '';
      const price = (promo.price || promo.old_price)
        ? `<span class="promo-price-cell">${esc(promo.price || '')}${oldPrice}</span>`
        : '<span class="promo-price-cell">—</span>';
      return `<tr class="${promo.is_active ? '' : 'done'}">
        <td>${esc(promo.sort_order)}</td>
        <td><b>${esc(promo.title)}</b>${promo.badge ? `<div class="admin-note">${esc(promo.badge)}</div>` : ''}</td>
        <td>${esc(promo.description)}</td>
        <td>${price}</td>
        <td>${promoStatus(promo)}</td>
        <td class="acts">
          <button type="button" data-promo-act="edit" data-id="${esc(promo.id)}" title="Редактировать">✎</button>
          <button type="button" data-promo-act="del" data-id="${esc(promo.id)}" title="Удалить">☠</button>
        </td>
      </tr>`;
    }).join('');
  }

  async function render() {
    if (!state.authenticated) return;
    await Promise.all([renderLeads(), renderPromos()]);
  }

  function setPromoStatus(text = '', type = '') {
    const el = $('promoFormStatus');
    if (!el) return;
    el.textContent = text;
    el.className = `promo-form-status ${type}`.trim();
  }

  function openPromoForm(promo = null) {
    $('promoId').value = promo ? String(promo.id) : '';
    $('promoTitle').value = promo?.title || '';
    $('promoBadge').value = promo?.badge || '';
    $('promoPrice').value = promo?.price || '';
    $('promoOldPrice').value = promo?.old_price || '';
    $('promoSort').value = String(promo?.sort_order ?? 0);
    $('promoDesc').value = promo?.description || '';
    $('promoActive').checked = promo ? Boolean(promo.is_active) : true;
    setPromoStatus(promo ? 'Редактирование акции.' : 'Новая акция.', '');
    $('promoForm').hidden = false;
    $('promoTitle').focus();
    $('promoForm').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  function closePromoForm() {
    $('promoForm').reset();
    $('promoId').value = '';
    $('promoSort').value = '0';
    $('promoActive').checked = true;
    setPromoStatus();
    $('promoForm').hidden = true;
  }

  async function runAction(button, action) {
    if (button.disabled) return;
    button.disabled = true;
    try { await action(); } catch (err) { alert(err.message || 'Ошибка'); }
    finally { button.disabled = false; }
  }

  document.addEventListener('DOMContentLoaded', async () => {
    try {
      const auth = await api('check_auth');
      if (auth.authenticated) { showPanel(); await render(); }
      else showGate();
    } catch (err) {
      showGate('Не удалось связаться с сервером');
    }
  });

  $('loginForm').addEventListener('submit', (e) => {
    e.preventDefault();
    const button = e.target.querySelector('button[type="submit"]');
    const username = $('loginUser').value.trim();
    const password = $('loginPass').value;

    runAction(button, async () => {
      try {
        await api('login', { method: 'POST', body: { username, password } });
        $('loginPass').value = '';
        showPanel();
        await render();
      } catch (err) {
        showGate(err.message === 'Неверный логин или пароль'
          ? err.message
          : 'Не удалось войти. Попробуйте позже.');
      }
    });
  });

  $('logoutBtn').addEventListener('click', (e) => {
    runAction(e.currentTarget, async () => {
      await api('logout', { method: 'POST' });
      closePromoForm();
      showGate();
    });
  });

  $('refreshBtn').addEventListener('click', (e) => runAction(e.currentTarget, render));

  $('clearBtn').addEventListener('click', (e) => {
    if (!confirm('Стереть ВСЮ базу заявок? Действие необратимо!')) return;
    runAction(e.currentTarget, async () => { await api('clear_leads', { method: 'POST' }); await render(); });
  });

  $('leadsBody').addEventListener('click', (e) => {
    const button = e.target.closest('button[data-act]');
    if (!button || button.disabled) return;
    const id = Number(button.dataset.id);
    if (!Number.isInteger(id) || id <= 0) return;

    runAction(button, async () => {
      if (button.dataset.act === 'del') {
        if (!confirm('Удалить заявку безвозвратно?')) return;
        await api('delete_lead', { method: 'POST', body: { id } });
      } else {
        const status = button.dataset.status === 'done' ? 'new' : 'done';
        await api('update_lead', { method: 'POST', body: { id, status } });
      }
      await render();
    });
  });

  $('exportBtn').addEventListener('click', (e) => {
    runAction(e.currentTarget, async () => {
      const { leads } = await api('get_leads');
      if (!leads.length) { alert('Нет заявок для экспорта.'); return; }
      const rows = [
        ['Дата', 'Имя', 'Контакт', 'Сообщение', 'Статус'],
        ...leads.map((l) => [l.date, l.name, l.contact, l.message || '', l.status === 'new' ? 'новая' : 'обработана'])
      ];
      const csv = '\uFEFF' + rows.map((row) => row.map((cell) => `"${String(cell).replace(/"/g, '""')}"`).join(';')).join('\r\n');
      const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
      const link = document.createElement('a');
      link.href = url;
      link.download = 'abordazh-leads.csv';
      link.click();
      URL.revokeObjectURL(url);
    });
  });

  $('newPromoBtn').addEventListener('click', () => openPromoForm(null));
  $('promoCancelBtn').addEventListener('click', closePromoForm);

  $('promoForm').addEventListener('submit', (e) => {
    e.preventDefault();
    const button = $('promoSaveBtn');
    const payload = {
      id: Number($('promoId').value || 0),
      title: $('promoTitle').value.trim(),
      badge: $('promoBadge').value.trim(),
      price: $('promoPrice').value.trim(),
      old_price: $('promoOldPrice').value.trim(),
      sort_order: Number($('promoSort').value || 0),
      description: $('promoDesc').value.trim(),
      is_active: $('promoActive').checked
    };

    if (!payload.title || !payload.description) {
      setPromoStatus('Заполните название и описание акции.', 'err');
      return;
    }

    if (button.disabled) return;
    button.disabled = true;
    (async () => {
      setPromoStatus('Сохраняем…');
      try {
        await api('save_promo', { method: 'POST', body: payload });
        setPromoStatus('Акция сохранена.', 'ok');
        await renderPromos();
        if (!payload.id) closePromoForm();
      } catch (err) {
        setPromoStatus(err.message || 'Не удалось сохранить акцию.', 'err');
      } finally {
        button.disabled = false;
      }
    })();
  });

  $('promosBody').addEventListener('click', (e) => {
    const button = e.target.closest('button[data-promo-act]');
    if (!button || button.disabled) return;
    const id = Number(button.dataset.id);
    if (!Number.isInteger(id) || id <= 0) return;

    runAction(button, async () => {
      if (button.dataset.promoAct === 'edit') {
        const promo = state.promos.find((p) => Number(p.id) === id);
        if (promo) openPromoForm(promo);
        return;
      }
      if (button.dataset.promoAct === 'del') {
        if (!confirm('Удалить акцию безвозвратно?')) return;
        await api('delete_promo', { method: 'POST', body: { id } });
        if (Number($('promoId').value) === id) closePromoForm();
        await renderPromos();
      }
    });
  });
})();