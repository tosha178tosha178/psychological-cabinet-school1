(() => {
  'use strict';
  const base = '/psyspace/design-mockups/';
  const endpoint = '/psyspace/api/auth/profiles.php';
  const cabinet = base + 'concept-03-school-service.html';
  const login = base + 'login.html';
  const byId = id => document.getElementById(id);
  const onCabinet = Boolean(byId('profile-panel'));
  let status = null, loading = null, modal = null, changing = false;
  const messages = {
    invalid_credentials: 'Проверьте логин и пароль.',
    invalid_pin: 'Неверный ПИН-код. Попробуйте ещё раз.',
    invalid_pin_format: 'ПИН-код должен состоять из четырёх цифр.',
    too_many_attempts: 'Слишком много попыток. Повторите через 15 минут или восстановите ПИН по паролю.',
    profile_unavailable: 'Профиль больше недоступен. Войдите в него заново.',
    already_current: 'Вы уже находитесь в этом профиле.',
    profile_limit: 'Можно добавить не более восьми профилей.',
    pin_required: 'Для этого профиля нужно создать ПИН-код.',
    pin_already_set: 'ПИН уже создан. Повторите действие с действующим ПИН.',
    csrf_failed: 'Сеанс изменился. Обновите страницу.',
    forbidden: 'Переключение для этого профиля недоступно.',
    server_error: 'Сервис переключения недоступен. Попробуйте позже.'
  };
  const errorText = e => messages[e.message] || 'Не удалось выполнить действие. Проверьте соединение и повторите.';
  const roleName = role => role === 'admin' ? 'Администратор' : 'Психолог';
  const profileName = p => p.full_name || p.login || 'Профиль';

  const style = document.createElement('style');
  style.textContent = `
    .ps-profile-switch-list[hidden],.ps-pin-card[hidden],.ps-unlock-card[hidden]{display:none!important}
    .ps-profile-switch-list{border-top:1px solid #dce8df;padding:5px 0}
    .ps-profile-switch-list .dropdown-item{white-space:normal;text-align:left;width:100%;min-height:44px}
    #profile-panel .ps-profile-switch-list .ps-profile-name{width:auto;text-align:left;display:flex;flex-direction:column;gap:2px;min-width:0;flex:1}
    .ps-profile-switch-list .ps-profile-name small{font-weight:400;color:#607782;font-size:11px;line-height:1.3}
    .ps-profile-switch-list .ps-profile-name strong{font-size:13px;font-weight:650;overflow-wrap:anywhere}
    .ps-pin-card,.ps-unlock-card{border:1px solid #dce8e7;border-radius:15px;padding:14px;background:#f6faf8;margin:16px 0}
    .ps-pin-card h3,.ps-unlock-card h3{margin:0 0 6px;font-size:16px;color:#234b32}
    .ps-pin-card p,.ps-unlock-card p{color:#607782;font-size:13px;margin:0 0 10px}
    .ps-switch-dialog{box-sizing:border-box;width:min(440px,calc(100vw - 32px));max-height:calc(100vh - 32px);overflow:auto;border:1px solid #dce9df;border-radius:18px;padding:24px;color:#234b32;background:#fff;box-shadow:0 24px 70px #0004;font:14px/1.45 Inter,system-ui,sans-serif}
    .ps-switch-dialog::backdrop{background:#0f231b99;backdrop-filter:blur(4px)}
    .ps-switch-dialog h2{font-size:20px;margin:0 0 8px;line-height:1.3}
    .ps-switch-dialog p{margin:0 0 15px;color:#607782;font-size:13px;overflow-wrap:anywhere}
    .ps-switch-dialog form{display:grid;gap:12px}
    .ps-switch-dialog label{display:grid;gap:6px;color:#234b32;font-size:13px;font-weight:650}
    .ps-switch-dialog input{box-sizing:border-box;width:100%;min-height:43px;padding:10px 12px;border:1px solid #dce8de;border-radius:10px;background:#fff;color:#172b3b;font:inherit}
    .ps-switch-dialog input:focus{outline:2px solid #78b58d;outline-offset:1px}
    .ps-switch-dialog .ps-check{display:flex;align-items:center;font-weight:500;gap:8px}
    .ps-switch-dialog .ps-check input{width:17px;min-height:17px;accent-color:#27844d}
    .ps-switch-dialog .ps-dialog-error{margin:0;color:#a33b36;min-height:0;font-size:13px}
    .ps-switch-dialog .ps-actions{display:flex;justify-content:flex-end;gap:9px;flex-wrap:wrap}
    .ps-switch-dialog button,.ps-pin-card button,.ps-unlock-card button{min-height:40px;padding:9px 14px;border:1px solid #dce8de;border-radius:10px;background:#fff;color:#45634e;font:650 13px/1.3 Inter,system-ui,sans-serif;cursor:pointer}
    .ps-switch-dialog button.ps-primary,.ps-pin-card button.ps-primary,.ps-unlock-card button.ps-primary{background:#39865b;color:white;border-color:#39865b}
    .ps-switch-dialog button:disabled,.ps-pin-card button:disabled,.ps-unlock-card button:disabled{opacity:.55;cursor:wait}
    .ps-switch-dialog .ps-link{padding:0;min-height:24px;border:0;text-align:left;color:#24764b;text-decoration:underline;background:none}
    .ps-unlock-card button{width:100%;margin-top:7px}
  `;
  document.head.append(style);

  async function getStatus() {
    if (loading) return loading;
    loading = (async () => {
      const r = await fetch(endpoint, {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}});
      const d = await r.json().catch(() => ({}));
      if (!r.ok || !d.ok) throw Error(d.error || 'connection');
      status = d;
      return d;
    })();
    try { return await loading; } finally { loading = null; }
  }

  async function post(data) {
    if (!status?.csrf_token) await getStatus();
    const r = await fetch(endpoint, {
      method: 'POST', credentials: 'same-origin', cache: 'no-store',
      headers: {'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': status.csrf_token || ''},
      body: JSON.stringify(data)
    });
    const d = await r.json().catch(() => ({}));
    if (!r.ok || !d.ok) throw Error(d.error || 'connection');
    return d;
  }

  // Only an account-change signal is written, never credentials/profile data.
  const eventKey = 'psyspace-mock-profile-changed';
  const announce = () => { try { localStorage.setItem(eventKey, String(Date.now()) + ':' + Math.random()); } catch (_) {} };
  const navigate = url => { changing = true; announce(); location.replace(url); };
  window.psyspaceNotifyMockProfileChanged = announce;
  window.addEventListener('storage', e => {
    if (e.key === eventKey && !changing) { changing = true; location.reload(); }
  });
  window.addEventListener('pageshow', e => { if (e.persisted) location.reload(); });

  function makeButton(text, cls, click) {
    const b = document.createElement('button');
    b.type = 'button'; b.className = cls || ''; b.textContent = text; b.addEventListener('click', click);
    return b;
  }
  function field(form, label, name, type, pin = false) {
    const wrap = document.createElement('label');
    wrap.textContent = label;
    const input = document.createElement('input');
    input.type = type; input.name = name; input.required = true;
    input.autocomplete = type === 'password' ? 'off' : 'username';
    input.maxLength = pin ? 4 : name === 'login' ? 190 : 4096;
    if (pin) {
      input.inputMode = 'numeric'; input.pattern = '[0-9]{4}'; input.minLength = 4;
      input.addEventListener('input', () => {input.value = input.value.replace(/[^0-9]/g, '').slice(0, 4);});
    }
    wrap.append(input); form.append(wrap); return input;
  }

  function showDialog({title, description, build, submit, label = 'Продолжить', onSuccess, recovery}) {
    if (modal || changing) return;
    const dlg = document.createElement('dialog');
    modal = dlg;
    dlg.className = 'ps-switch-dialog';
    dlg.setAttribute('aria-labelledby', 'ps-switch-title');
    const heading = document.createElement('h2'); heading.id = 'ps-switch-title'; heading.textContent = title;
    const intro = document.createElement('p'); intro.textContent = description;
    const form = document.createElement('form'); form.autocomplete = 'off';
    const collect = build(form);
    const error = document.createElement('p'); error.className = 'ps-dialog-error'; error.setAttribute('role', 'alert');
    form.append(error);
    let busy = false;
    const close = () => { if (!busy) dlg.close(); };
    if (recovery) form.append(makeButton('Забыли ПИН-код?', 'ps-link', () => { if (!busy) { modal = null; dlg.close(); recovery(); } }));
    const actions = document.createElement('div'); actions.className = 'ps-actions';
    const cancel = makeButton('Отмена', '', close);
    const btn = document.createElement('button'); btn.type = 'submit'; btn.className = 'ps-primary'; btn.textContent = label;
    actions.append(cancel, btn); form.append(actions); dlg.append(heading, intro, form);
    document.body.append(dlg);
    dlg.addEventListener('cancel', e => {if (busy) e.preventDefault();});
    dlg.addEventListener('close', () => {if (modal === dlg) modal = null; dlg.remove();});
    form.addEventListener('submit', async e => {
      e.preventDefault(); if (busy) return;
      const data = collect();
      if (!data) return;
      busy = true; btn.disabled = true; cancel.disabled = true; error.textContent = '';
      try {
        const response = await submit(data);
        busy = false; dlg.close(); onSuccess(response);
      } catch (e) {
        error.textContent = errorText(e);
        // Keep the dialog available for another attempt; discard the secret on a rejected PIN/password.
        form.querySelectorAll('input[type=password]').forEach(x => { x.value = ''; });
      } finally {busy = false; btn.disabled = false; cancel.disabled = false;}
    });
    dlg.showModal();
    form.querySelector('input')?.focus();
  }

  function collectNewPin(form, name = 'new_pin', label = 'Новый ПИН-код (4 цифры)') {
    const input = field(form, label, name, 'password', true);
    const confirmation = field(form, 'Повторите ПИН-код', 'confirm_pin', 'password', true);
    confirmation.addEventListener('input', () => confirmation.setCustomValidity(''));
    input.addEventListener('input', () => confirmation.setCustomValidity(''));
    return () => {
      if (input.value !== confirmation.value) {
        confirmation.setCustomValidity('ПИН-коды не совпадают.');
        confirmation.reportValidity(); return null;
      }
      return input.value;
    };
  }

  function addProfile() {
    window.closeHeaderPanels?.();
    showDialog({
      title: 'Добавить профиль',
      description: 'Введите логин и пароль психолога или администратора. Если ПИН уже создан, введите действующий код; иначе придумайте новый.',
      build(form) {
        const loginInput = field(form, 'Логин', 'login', 'text');
        const password = field(form, 'Пароль', 'password', 'password');
        const pin = collectNewPin(form, 'pin', 'ПИН-код (4 цифры)');
        const checkLabel = document.createElement('label'); checkLabel.className = 'ps-check';
        const reset = document.createElement('input'); reset.type = 'checkbox';
        checkLabel.append(reset, document.createTextNode('Заменить существующий ПИН-код по паролю')); form.append(checkLabel);
        return () => {const code = pin(); return code === null ? null : {action: 'add', login: loginInput.value.trim(), password: password.value, pin: code, reset_pin: reset.checked};};
      },
      submit: post, label: 'Добавить и открыть', onSuccess: () => navigate(cabinet)
    });
  }

  function switchProfile(p, locked = false, recovering = false) {
    window.closeHeaderPanels?.();
    const action = locked ? 'resume' : 'switch';
    const recovery = recovering || !p.has_pin;
    showDialog({
      title: recovery ? (p.has_pin ? 'Восстановить ПИН-код' : 'Создать ПИН-код') : 'Переключить профиль',
      description: profileName(p) + ' · ' + roleName(p.role) + (recovery ? '. Подтвердите пароль и задайте новый ПИН.' : '. Введите четырёхзначный ПИН-код.'),
      build(form) {
        if (recovery) {
          const password = field(form, 'Пароль профиля', 'password', 'password');
          const pin = collectNewPin(form);
          return () => {const code = pin(); return code === null ? null : {action, user_id: p.id, recover: true, password: password.value, new_pin: code};};
        }
        const pin = field(form, 'ПИН-код', 'pin', 'password', true);
        return () => ({action, user_id: p.id, pin: pin.value});
      },
      recovery: !recovery ? () => { setTimeout(() => switchProfile(p, locked, true), 0); } : null,
      submit: post, label: 'Открыть профиль', onSuccess: () => navigate(cabinet)
    });
  }

  function setPin() {
    if (!status?.current) return;
    showDialog({
      title: status.current.has_pin ? 'Изменить ПИН-код' : 'Создать ПИН-код',
      description: 'Подтвердите пароль своего профиля. ПИН используется только для переключения добавленных профилей.',
      build(form) {
        const password = field(form, 'Пароль текущего профиля', 'password', 'password');
        const pin = collectNewPin(form);
        return () => {const code = pin(); return code === null ? null : {action: 'set_pin', password: password.value, new_pin: code};};
      },
      submit: post, label: 'Сохранить', onSuccess: () => {
        if (status?.current) status.current.has_pin = true;
        renderPinCard();
      }
    });
  }

  let profileList, pinCard;
  function renderPinCard() {
    if (!pinCard) return;
    pinCard.replaceChildren(); pinCard.hidden = !status?.current;
    if (pinCard.hidden) return;
    const title = document.createElement('h3'); title.textContent = 'ПИН-код профиля';
    const p = document.createElement('p');
    p.textContent = status.current.has_pin ? 'ПИН-код создан. Изменить или восстановить его можно по паролю.' : 'ПИН-код пока не создан.';
    pinCard.append(title, p, makeButton(status.current.has_pin ? 'Изменить ПИН-код' : 'Создать ПИН-код', 'ps-primary', setPin));
  }

  function renderList() {
    if (!profileList) return;
    profileList.replaceChildren(); profileList.hidden = !status?.current || !status.available || status.locked;
    if (profileList.hidden) return;
    for (const p of status.profiles) {
      const b = makeButton('', 'dropdown-item', () => switchProfile(p));
      const mark = document.createElement('span'); mark.textContent = '⇄'; mark.setAttribute('aria-hidden', 'true');
      const detail = document.createElement('span'); detail.className = 'ps-profile-name';
      const name = document.createElement('strong'); name.textContent = profileName(p);
      const note = document.createElement('small'); note.textContent = roleName(p.role) + ' · ' + p.login;
      detail.append(name, note); b.append(mark, detail); profileList.append(b);
    }
    profileList.append(makeButton('+ Добавить профиль', 'dropdown-item', addProfile));
  }

  async function refresh() {
    try {await getStatus();} catch (_) {status = null;}
    renderList(); renderPinCard();
  }

  if (onCabinet) {
    const logout = byId('profileLogoutButton');
    profileList = document.createElement('div'); profileList.className = 'ps-profile-switch-list'; profileList.hidden = true;
    logout.before(profileList);
    const settings = byId('ops-max-card');
    if (settings) {pinCard = document.createElement('div'); pinCard.className = 'ps-pin-card'; pinCard.hidden = true; settings.before(pinCard);}
    const initialRefresh = window.refreshConceptHeaderProfile;
    if (typeof initialRefresh === 'function') window.refreshConceptHeaderProfile = async (...args) => {
      profileList.hidden = true; const result = await initialRefresh(...args); await refresh(); return result;
    };
    const openSettings = window.orbitOpenProfileSettings;
    if (typeof openSettings === 'function') window.orbitOpenProfileSettings = async (...args) => {
      if (pinCard) pinCard.hidden = true;
      const result = await openSettings(...args); await refresh(); return result;
    };
    // Capture before the legacy logout handler. If multi-profile status is not available,
    // a normal logout remains available and destroys the whole session.
    logout.addEventListener('click', async e => {
      e.preventDefault(); e.stopImmediatePropagation();
      if (changing || logout.disabled) return;
      logout.disabled = true;
      window.conceptLogoutInProgress = true;
      let submitted = false;
      try {
        const d = await getStatus();
        if (d.available && d.current) {
          submitted = true;
          const result = await post({action: 'logout'});
          navigate(result.locked ? login : '/psyspace/present-one.html');
          return;
        }
      } catch (e) {
        if (submitted) {
          // A lost response may follow a successful server logout; inspect fresh session state.
          changing = true; announce(); location.replace(login); return;
        }
      }
      try {
        const r = await fetch('/psyspace/api/auth/me.php', {credentials: 'same-origin', cache: 'no-store'});
        const me = await r.json();
        if (!r.ok || !me.ok) {navigate(login); return;}
        const response = await fetch('/psyspace/api/auth/logout.php', {method: 'POST', credentials: 'same-origin',
          headers: {'Content-Type': 'application/json', Accept: 'application/json'},
          body: JSON.stringify({csrf_token: me.csrf_token})});
        const data = await response.json();
        if (!response.ok || !data.ok) throw Error(data.error);
        navigate('/psyspace/present-one.html');
      } catch (_) {
        window.conceptLogoutInProgress = false; alert('Не удалось завершить сеанс. Обновите страницу и повторите попытку.');
        logout.disabled = false;
      }
    }, true);
    refresh();
  } else {
    const form = byId('loginForm');
    if (!form) return;
    const unlock = document.createElement('section'); unlock.className = 'ps-unlock-card'; unlock.hidden = true; form.before(unlock);
    getStatus().then(d => {
      if (!d.locked || !d.profiles?.length) return;
      const p = d.profiles[0];
      unlock.hidden = false;
      const h = document.createElement('h3'); h.textContent = 'Вернуться к предыдущему профилю';
      const detail = document.createElement('p'); detail.textContent = profileName(p) + ' · ' + roleName(p.role);
      const open = makeButton(p.has_pin ? 'Ввести ПИН-код' : 'Создать ПИН-код', 'ps-primary', () => switchProfile(p, true));
      const forget = makeButton('Завершить все сеансы в этом браузере', '', async () => {
        forget.disabled = true;
        try {await post({action: 'forget'}); navigate(login);} catch (e) {alert(errorText(e)); forget.disabled = false;}
      });
      unlock.append(h, detail, open, forget);
      switchProfile(p, true);
    }).catch(() => {});
  }
})();
