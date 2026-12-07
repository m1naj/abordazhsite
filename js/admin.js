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
    const isForm = (typeof FormData !== 'undefined') && body instanceof FormData;
    if (method !== 'GET') {
      if (!isForm) headers['Content-Type'] = 'application/json';
      headers['X-CSRF-Token'] = state.csrf;
    }
    let response;
    try {
      response = await fetch(`api.php?action=${encodeURIComponent(action)}`, {
        method,
        headers,
        credentials: 'same-origin',
        body: body === null ? undefined : (isForm ? body : JSON.stringify(body))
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
      tbody.innerHTML = '<tr><td colspan="6" class="empty">Спец предложения пока не загружено. Добавьте картинку — и оно появится на сайте.</td></tr>';
      return;
    }
    tbody.innerHTML = state.promos.map((promo) => {
      const img = promo.image
        ? `<div class="promo-admin-thumb-wrap"><img class="promo-admin-thumb" src="${esc(promo.image)}" alt=""></div>`
        : '<span class="admin-note">Нет картинки</span>';
      return `<tr class="${promo.is_active ? '' : 'done'}">
        <td>${esc(promo.sort_order)}</td>
        <td><b>${esc(promo.title || 'Спец предложения')}</b></td>
        <td>${esc(promo.description || '—')}</td>
        <td>${img}</td>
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

  function setPromoPreview(src = '') {
    const img = $('promoImagePreview');
    const remove = $('promoRemoveImage');
    if (!img) return;
    if (src) {
      img.src = src;
      img.hidden = false;
      if (remove) { remove.checked = false; remove.disabled = false; }
    } else {
      img.removeAttribute('src');
      img.hidden = true;
      if (remove) { remove.checked = false; remove.disabled = true; }
    }
  }

  function openPromoForm(promo = null) {
    const idEl = $('promoId');
    if (!idEl || !$('promoForm')) {
      console.error('Promo form elements not found. Проверьте, что загружены актуальные admin.html и js/admin.js');
      alert('Форма не найдена. Обновите файлы admin.html и js/admin.js на хостинге (Ctrl+F5 после загрузки).');
      return;
    }
    idEl.value = promo ? String(promo.id) : '';
    const title = $('promoTitle'); if (title) title.value = promo?.title || 'Спец предложения';
    const sort = $('promoSort'); if (sort) sort.value = String(promo?.sort_order ?? 0);
    const desc = $('promoDesc'); if (desc) desc.value = promo?.description || '';
    const active = $('promoActive'); if (active) active.checked = promo ? Boolean(promo.is_active) : true;
    const img = $('promoImage'); if (img) img.value = '';
    setPromoPreview(promo?.image || '');
    setPromoStatus(promo ? 'Редактирование спец предложения.' : 'Новое спец предложение.', '');
    $('promoForm').hidden = false;
    const focusEl = $('promoImage') || $('promoTitle');
    if (focusEl && typeof focusEl.focus === 'function') focusEl.focus();
    $('promoForm').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  function closePromoForm() {
    const form = $('promoForm');
    if (form && typeof form.reset === 'function') form.reset();
    const idEl = $('promoId'); if (idEl) idEl.value = '';
    const sort = $('promoSort'); if (sort) sort.value = '0';
    const active = $('promoActive'); if (active) active.checked = true;
    const img = $('promoImage'); if (img) img.value = '';
    setPromoPreview('');
    setPromoStatus();
    if (form) form.hidden = true;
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

  const newPromoBtn = $('newPromoBtn');
  if (newPromoBtn) newPromoBtn.addEventListener('click', () => openPromoForm(null));
  const promoCancelBtn = $('promoCancelBtn');
  if (promoCancelBtn) promoCancelBtn.addEventListener('click', closePromoForm);

  const promoImageInput = $('promoImage');
  if (promoImageInput) promoImageInput.addEventListener('change', () => {
    const file = promoImageInput.files && promoImageInput.files[0];
    if (!file) {
      const idEl = $('promoId');
      const current = state.promos.find((p) => Number(p.id) === Number((idEl && idEl.value) || 0));
      setPromoPreview(current?.image || '');
      return;
    }
    const reader = new FileReader();
    reader.onload = () => setPromoPreview(String(reader.result || ''));
    reader.readAsDataURL(file);
  });

  const promoRemove = $('promoRemoveImage');
  if (promoRemove) promoRemove.addEventListener('change', () => {
    if (promoRemove.checked && promoImageInput) promoImageInput.value = '';
  });

  const promoForm = $('promoForm');
  if (!promoForm) {
    console.error('promoForm not found in DOM');
    return;
  }
  promoForm.addEventListener('submit', (e) => {
    e.preventDefault();
    const button = $('promoSaveBtn');
    const titleEl = $('promoTitle');
    const descEl = $('promoDesc');
    const imageEl = $('promoImage');
    const idEl = $('promoId');
    const activeEl = $('promoActive');
    const removeEl = $('promoRemoveImage');
    const sortEl = $('promoSort');
    const title = (titleEl ? titleEl.value.trim() : '') || 'Спец предложения';
    const description = (descEl ? descEl.value.trim() : '') || 'Спец предложения';
    const imageFile = imageEl && imageEl.files && imageEl.files[0];
    const currentId = idEl ? (idEl.value || '') : '';
    const isNew = !/^[1-9]/.test(currentId);
    if (isNew && !imageFile) {
      setPromoStatus('Выберите картинку спецпредложения.', 'err');
      return;
    }
    if (!isNew && removeEl && removeEl.checked && !imageFile) {
      setPromoStatus('Нельзя убрать картинку без замены. Загрузите новую картинку.', 'err');
      return;
    }

    const payload = new FormData();
    payload.append('id', currentId || '0');
    payload.append('title', title);
    payload.append('badge', '');
    payload.append('price', '');
    payload.append('old_price', '');
    payload.append('sort_order', (sortEl ? sortEl.value : '0') || '0');
    payload.append('description', description);
    payload.append('is_active', (activeEl ? activeEl.checked : true) ? '1' : '0');
    payload.append('remove_image', (removeEl && removeEl.checked) ? '1' : '0');
    if (imageFile) payload.append('image', imageFile);

    if (button.disabled) return;
    button.disabled = true;
    (async () => {
      setPromoStatus('Сохраняем…');
      try {
        const isNew = !($('promoId').value || '').match(/^[1-9]/);
        const res = await api('save_promo', { method: 'POST', body: payload });
        setPromoStatus('Акция сохранена.', 'ok');
        await renderPromos();
        if (isNew) {
          closePromoForm();
        } else {
          const saved = state.promos.find((p) => Number(p.id) === Number(res.id || $('promoId').value));
          if (saved) {
            $('promoId').value = String(saved.id);
            setPromoPreview(saved.image || '');
            $('promoImage').value = '';
            $('promoRemoveImage').checked = false;
          }
        }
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