
/*
 * ARBR — People Map Integration
 * Версия 2.2
 *
 * Один персональный узел на пользователя.
 * Просмотр профилей всеми участниками.
 * Перемещение только собственного узла.
 * Карточка профиля слева.
 * Статистика из bootstrap API.
 * Персональные связи в отдельной SVG-группе.
 */

(() => {
  'use strict';

  if (window.ARBRPeopleMap) return;

  const API_URL = 'api.php';
  const PROFILE_EMOJIS = ['🌳','🌱','🌿','🍀','🌲','🌴','🌵','🌻','🌼','🌸','🍃','🌍','⭐','✨','🦋','🐝','🦉','🦊','🐢','💚','💎','🔥','🚀','🪴'];

  const state = {
    loaded: false,
    loading: false,
    csrf: '',
    user: null,
    people: [],
    agents: [],
    tasks: [],
    links: [],
    selectedPersonId: null,
    profileEditingPersonId: null,
    positions: {},
    saving: new Set(),
    dragPointerId: null,
    tourTaskLink: null
  };

  const $ = (selector, root = document) =>
    root.querySelector(selector);

  const escapeHtml = value =>
    String(value ?? '').replace(/[&<>"']/g, char => ({
      '&': '&amp;',
      '<': '&lt;',
      '>': '&gt;',
      '"': '&quot;',
      "'": '&#039;'
    })[char]);

  const number = value => {
    const result = Number(value);
    return Number.isFinite(result) ? result : 0;
  };

  const currentUserId = () => number(state.user?.id);

  const isDirector = () =>
    Boolean(state.user?.is_director) ||
    String(state.user?.role || '').toLowerCase() === 'director';

  function personName(person) {
    return person.display_name ||
      person.full_name ||
      person.username ||
      `Участник ${person.id}`;
  }

  function personRole(person) {
    if (String(person.panel_admin_role || '').toLowerCase() === 'admin') {
      return 'Администратор панели';
    }

    if (
      String(person.role || '').toLowerCase() === 'director' ||
      Boolean(person.is_director)
    ) {
      return 'Директор ARBR';
    }

    const roleLabels = {
      employee: 'Участник команды',
      tester: 'Тестировщик',
      marketer: 'Маркетолог',
      it: 'Айтишник',
      accountant: 'Бухгалтер'
    };

    const roleKey = String(person.role || '').toLowerCase();
    return roleLabels[roleKey] ||
      person.position ||
      person.job_title ||
      person.title ||
      person.role_name ||
      'Участник команды';
  }

  function personDescription(person) {
    return person.profile_bio ||
      person.bio ||
      person.about ||
      person.description ||
      person.specialization ||
      'Описание профиля пока не заполнено.';
  }

  function personStatus(person) {
    const value = String(
      person.status || person.account_status || 'active'
    ).toLowerCase();

    const labels = {
      active: 'Активен',
      online: 'В сети',
      offline: 'Не в сети',
      inactive: 'Неактивен',
      paused: 'Приостановлен',
      invited: 'Приглашён'
    };

    return labels[value] || person.status || 'Участник ARBR';
  }

  function personJoined(person) {
    const value =
      person.created_at ||
      person.joined_at ||
      person.registered_at ||
      person.date_joined;

    if (!value) return 'Не указана';

    const date = new Date(String(value).replace(' ', 'T'));

    if (Number.isNaN(date.getTime())) return String(value);

    return date.toLocaleDateString('ru-RU', {
      day: 'numeric',
      month: 'long',
      year: 'numeric'
    });
  }

  function getAgentById(id) {
    return state.agents.find(agent =>
      number(agent.id) === number(id)
    );
  }

  function personLinks(personId) {
    return state.links.filter(link =>
      number(link.user_id) === number(personId)
    );
  }

  /*
   * Статистика берётся из people, сформированного API.
   * Это важно: после одобрения результата назначение задачи
   * может удаляться, поэтому считать завершённые задачи
   * по текущим назначениям нельзя.
   */

  function completedTasks(person) {
    if (person.completed_tasks !== undefined) {
      return Math.max(0, number(person.completed_tasks));
    }

    return 0;
  }

  function activeTask(person) {
    const currentTask = person.current_task &&
      typeof person.current_task === 'object'
      ? person.current_task
      : null;

    if (currentTask) return currentTask;

    if (
      person.active_task_title ||
      person.active_task_id
    ) {
      return {
        id: person.active_task_id,
        title: person.active_task_title || 'Задача ARBR',
        status: person.active_task_status || 'work',
        assigned_agent_id: person.active_task_agent_id || null
      };
    }

    /*
     * Совместимость со старым bootstrap.
     * Используем только если API ещё не передаёт active_task_*.
     */
    return state.tasks.find(task =>
      number(
        task.assigned_user_id ??
        task.user_id ??
        task.executor_id ??
        task.assigned_to
      ) === number(person.id) &&
      ['work', 'review'].includes(
        String(task.status || '').toLowerCase()
      )
    ) || null;
  }

  function activeTasksCount(person) {
    if (person.active_tasks_count !== undefined) {
      return Math.max(0, number(person.active_tasks_count));
    }

    return activeTask(person) ? 1 : 0;
  }

  function taskStatusLabel(status) {
    const labels = {
      new: 'Новая',
      work: 'В работе',
      review: 'На проверке',
      done: 'Завершена'
    };

    return labels[String(status || '').toLowerCase()] ||      'Не определён';
  }

  function taskAgentName(task) {
    const agent = getAgentById(task.assigned_agent_id);
    return agent?.name || 'Направление ARBR';
  }

  function requestOptions(data) {
    return {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        'X-CSRF-Token': state.csrf
      },
      body: JSON.stringify({
        ...data,
        csrf: state.csrf
      })
    };
  }

  async function apiPost(data) {
    const response = await fetch(API_URL, requestOptions(data));

    let result;

    try {
      result = await response.json();
    } catch {
      throw new Error('Сервер вернул некорректный ответ.');
    }

    if (!response.ok || !result.ok) {
      throw new Error(
        result.error || 'Не удалось выполнить действие.'
      );
    }

    return result;
  }

  function notify(message, type = 'info') {
    if (typeof window.showToast === 'function') {
      window.showToast(message, type);
      return;
    }

    const toast = $('#toast');

    if (toast) {
      toast.textContent = message;
      toast.classList.add('show');

      window.setTimeout(() => {
        toast.classList.remove('show');
      }, 2800);

      return;
    }

    console.info('[ARBR]', message);
  }

  async function loadData() {
    if (state.loading) return;

    state.loading = true;

    try {
      const response = await fetch(
        `${API_URL}?action=bootstrap&_=${Date.now()}`,
        {
          credentials: 'same-origin',
          cache: 'no-store'
        }
      );

      const data = await response.json();

      if (!response.ok || !data.ok) {
        throw new Error(
          data.error || 'Не удалось загрузить участников.'
        );
      }

      state.csrf = data.csrf || '';
      state.user = data.user || null;
      state.people = Array.isArray(data.people)
        ? data.people
        : [];
      state.agents = Array.isArray(data.agents)
        ? data.agents
        : [];
      state.tasks = Array.isArray(data.tasks)
        ? data.tasks
        : [];
      state.links = Array.isArray(data.user_agent_links)
        ? data.user_agent_links
        : [];

      state.loaded = true;

      state.people.forEach(person => {
        const x = number(person.position_x);
        const y = number(person.position_y);

        if (x !== 0 || y !== 0) {
          state.positions[person.id] = { x, y };
        } else if (!state.positions[person.id]) {
          delete state.positions[person.id];
        }
      });

      installStyles();
      renderPeople();
      updateAgentStatusStyles();
      drawPersonEdges();

      if (state.selectedPersonId !== null) {
        const selected = state.people.find(person =>
          number(person.id) === number(state.selectedPersonId)
        );

        if (selected) {
          // Не уничтожаем введённый текст: bootstrap обновляет данные периодически.
          // Открытый редактор остаётся в DOM до сохранения или отмены.
          if (number(state.profileEditingPersonId) !== number(selected.id)) {
            renderPersonCard(selected);
          }
        } else {
          closePersonCard();
        }
      }
    } catch (error) {
      console.error('[ARBR people map]', error);
      notify(
        error.message || 'Ошибка загрузки участников.',
        'error'
      );
    } finally {
      state.loading = false;
    }
  }

  function installStyles() {
    if ($('#arbrPeopleMapStyles')) return;

    const style = document.createElement('style');
    style.id = 'arbrPeopleMapStyles';

    style.textContent = `
      .arbr-person-node {
        position:absolute;
        width:160px;
        min-height:86px;
        box-sizing:border-box;
        transform:translate(-50%,-50%);
        z-index:8;
        display:flex;
        flex-direction:column;
        align-items:center;
        justify-content:center;
        gap:5px;
        padding:12px 10px;
        border:1px solid rgba(72,224,174,.48);
        border-radius:15px;
        color:#e9fff6;
        background:
          radial-gradient(circle at 50% 0%,
            rgba(40,160,120,.22),transparent 70%),
          rgba(5,25,23,.94);
        box-shadow:
          0 0 18px rgba(27,190,135,.16),
          inset 0 0 15px rgba(27,190,135,.08);
        cursor:grab;
        user-select:none;
        touch-action:none;
        transition:border-color .2s,box-shadow .2s;
      }

      .arbr-person-node:active { cursor:grabbing; }

      /* Собственный блок каждого вошедшего участника всегда заметен на карте. */
      .arbr-person-node.current {
        z-index:14;
        border:2px solid rgba(112,255,198,1);
        background:
          radial-gradient(circle at 50% 0%,rgba(55,255,177,.34),transparent 74%),
          rgba(5,31,26,.98);
        box-shadow:
          0 0 0 3px rgba(65,255,181,.16),
          0 0 20px rgba(40,255,174,.72),
          0 0 42px rgba(40,255,174,.48),
          0 0 68px rgba(40,255,174,.24),
          inset 0 0 22px rgba(40,255,174,.2);
        animation:arbrCurrentPersonPulse 2.2s ease-in-out infinite;
      }

      .arbr-person-node.current::before {
        content:"ЭТО ВЫ";
        position:absolute;
        top:-13px;
        right:-9px;
        z-index:2;
        padding:4px 8px;
        border:1px solid rgba(185,255,224,.95);
        border-radius:999px;
        color:#06271b;
        background:linear-gradient(135deg,#c5ffe4,#54f5ad);
        box-shadow:0 0 12px rgba(73,255,177,.75),0 0 25px rgba(73,255,177,.38);
        font-size:9px;
        line-height:1;
        font-weight:900;
        letter-spacing:.7px;
        white-space:nowrap;
        pointer-events:none;
      }

      .arbr-person-node.current::after {
        content:"";
        position:absolute;
        inset:-9px;
        z-index:-1;
        border:1px solid rgba(105,255,195,.8);
        border-radius:21px;
        box-shadow:0 0 18px rgba(45,255,174,.58),0 0 38px rgba(45,255,174,.3);
        pointer-events:none;
        animation:arbrCurrentPersonHalo 2.2s ease-in-out infinite;
      }

      @keyframes arbrCurrentPersonPulse {
        0%,100% {
          box-shadow:0 0 0 3px rgba(65,255,181,.13),0 0 18px rgba(40,255,174,.58),0 0 36px rgba(40,255,174,.34),inset 0 0 18px rgba(40,255,174,.16);
        }
        50% {
          box-shadow:0 0 0 5px rgba(65,255,181,.24),0 0 29px rgba(40,255,174,.92),0 0 58px rgba(40,255,174,.58),inset 0 0 25px rgba(40,255,174,.25);
        }
      }

      @keyframes arbrCurrentPersonHalo {
        0%,100% { opacity:.38;transform:scale(1); }
        50% { opacity:1;transform:scale(1.045); }
      }

      @media (prefers-reduced-motion:reduce) {
        .arbr-person-node.current,
        .arbr-person-node.current::after { animation:none!important; }
      }

      .arbr-person-node.director {
        border-color:rgba(255,211,120,.8);
        box-shadow:
          0 0 20px rgba(255,196,95,.2),
          0 0 30px rgba(35,220,160,.12);
      }

      .arbr-person-node.panel-admin {
        border-color:rgba(102,190,255,.82);
        background:
          radial-gradient(circle at 50% 0%,rgba(65,145,225,.24),transparent 72%),
          rgba(7,24,37,.96);
        box-shadow:
          0 0 18px rgba(75,160,255,.22),
          inset 0 0 16px rgba(75,160,255,.08);
      }
      .arbr-person-node.panel-admin .person-role {
        color:#9acbff;
      }

      .arbr-person-node .person-icon {
        font-size:19px;
        line-height:1;
      }

      .arbr-person-node .person-name,
      .arbr-person-node .person-role {
        max-width:140px;
        overflow:hidden;
        text-overflow:ellipsis;
        white-space:nowrap;
      }

      .arbr-person-node .person-name {
        font-size:12px;
        font-weight:700;
      }

      .arbr-person-node .person-role {
        font-size:10px;
        color:#83cbb2;
      }
      .arbr-person-node.director .person-role {
        color:#f4d38e;
      }

      .arbr-person-node.dragging {
        z-index:30;
        border-color:#a1ffe0;
        box-shadow:0 0 30px rgba(45,255,180,.55);
      }

      .arbr-person-node.selected {
        outline:2px solid rgba(102,232,237,.65);
        outline-offset:4px;
      }

      .node.has-new {
        border-color:rgba(255,91,105,.95)!important;
        animation:arbrNewPulse 1.7s ease-in-out infinite;
        box-shadow:
          0 0 17px rgba(255,65,90,.5),
          0 0 30px rgba(35,220,160,.25)!important;
      }

      /* Статус busy не меняет внешний вид самого узла агента. */
      /* Новые задачи получают отдельный красно-изумрудный ореол. */
      .node.has-new {
        border-color:rgba(255,75,96,.98)!important;
        box-shadow:0 0 17px rgba(255,55,83,.55),0 0 29px rgba(35,220,160,.3)!important;
      }
      .node.has-new:after {
        content:"";position:absolute;inset:-7px;
        border:1px solid rgba(255,75,96,.9);border-radius:21px;
        box-shadow:0 0 17px rgba(255,55,83,.55),0 0 29px rgba(35,220,160,.4);
        pointer-events:none;animation:arbrBusyHalo 1.7s ease-in-out infinite;
      }

      /* Если у агента одновременно есть новые и активные задачи:
         синий цвет показывает работу, красный ореол — новую задачу. */
      .node.busy.has-new:after {
        border-color:rgba(255,75,96,.9);
        box-shadow:0 0 17px rgba(255,55,83,.55),0 0 29px rgba(35,220,160,.4);
      }

      @keyframes arbrBusyHalo {
        0%,100% { opacity:.42;transform:scale(1); }
        50% { opacity:1;transform:scale(1.035); }
      }

      @keyframes arbrNewPulse {
        0%,100% {
          box-shadow:
            0 0 12px rgba(255,65,90,.32),
            0 0 22px rgba(35,220,160,.18);
        }
        50% {
          box-shadow:
            0 0 25px rgba(255,65,90,.72),
            0 0 38px rgba(35,220,160,.42);
        }
      }

      /* Ярко выделяем именно SVG-связь сотрудника с его активным агентом. */
      .arbr-person-edge {
        stroke:#16a8ff!important;
        stroke-width:6!important;
        stroke-linecap:round;
        stroke-dasharray:none!important;
        opacity:1!important;
        filter:
          drop-shadow(0 0 3px #ffffff)
          drop-shadow(0 0 8px #20b7ff)
          drop-shadow(0 0 17px rgba(0,125,255,1))
          drop-shadow(0 0 30px rgba(0,90,255,.95));
        pointer-events:none;
        animation:arbrPersonEdgePulse 1.15s ease-in-out infinite;
      }
      .arbr-person-edge.tour-demo {
        stroke:#22aaff!important;
        stroke-width:8!important;
        stroke-dasharray:15 7!important;
        filter:drop-shadow(0 0 4px #ffffff) drop-shadow(0 0 10px #22baff) drop-shadow(0 0 22px rgba(0,115,255,.98))!important;
        animation:arbrTourTaskEdgeFlow 1.1s linear infinite!important;
      }
      @keyframes arbrTourTaskEdgeFlow { to { stroke-dashoffset:-40; } }
      @keyframes arbrPersonEdgePulse {
        0%,100% {
          stroke:#087dff;
          stroke-width:5.5;
          filter:drop-shadow(0 0 5px #16a8ff) drop-shadow(0 0 15px #006eff);
        }
        50% {
          stroke:#eafaff;
          stroke-width:7;
          filter:drop-shadow(0 0 5px #fff) drop-shadow(0 0 13px #20b7ff) drop-shadow(0 0 27px #006eff);
        }
      }
      @media (prefers-reduced-motion:reduce) {
        .arbr-person-edge { animation:none!important; }
      }

      .arbr-person-drawer {
        position:fixed;
        z-index:10050;
        top:0;
        bottom:0;
        left:0;
        right:auto;
        width:min(390px,92vw);
        box-sizing:border-box;
        padding:22px;
        overflow-y:auto;
        overflow-x:hidden;
        scrollbar-width:none!important;
        scrollbar-color:transparent transparent;
        -ms-overflow-style:none;
        color:#eafff5;
        background:
          radial-gradient(circle at 0% 0%,
            rgba(36,120,91,.22),transparent 48%),
          linear-gradient(155deg,#102a25,#071713 75%);
        border-right:1px solid rgba(66,220,165,.38);
        border-left:0;
        box-shadow:12px 0 45px rgba(0,0,0,.38);
        transform:translateX(-105%);
        visibility:hidden;
        transition:transform .28s ease,visibility .28s ease;
      }

      #arbrPersonDrawer.arbr-person-drawer,
      #arbrPersonDrawer.arbr-person-drawer.open {
        left:0!important;
        right:auto!important;
      }

      .arbr-person-drawer.open {
        transform:translateX(0);
        visibility:visible;
      }
      .arbr-person-drawer::-webkit-scrollbar,
      .arbr-person-drawer::-webkit-scrollbar-track,
      .arbr-person-drawer::-webkit-scrollbar-thumb{
        display:none!important;width:0!important;height:0!important;
        background:transparent!important;border:0!important
      }

      .arbr-person-drawer-head {
        display:flex;
        align-items:flex-start;
        justify-content:space-between;
        gap:12px;
        margin-bottom:22px;
      }

      .arbr-person-drawer h3 {
        margin:0 0 7px;
        font-size:21px;
        line-height:1.25;
      }

      .arbr-person-drawer p {
        color:#a4cbbb;
        font-size:13px;
        line-height:1.55;
      }

      .arbr-person-drawer .person-close {
        flex:0 0 auto;
        width:34px;
        height:34px;
        border:1px solid rgba(75,220,165,.35);
        border-radius:10px;
        color:#eafff5;
        background:rgba(25,120,85,.25);
        cursor:pointer;
        font-size:18px;
      }

      .arbr-person-avatar {
        width:58px;
        height:58px;
        display:flex;
        align-items:center;
        justify-content:center;
        margin-bottom:14px;
        border:1px solid rgba(90,220,170,.4);
        border-radius:18px;
        background:rgba(30,120,90,.25);
        font-size:27px;
      }

      .arbr-person-profile-actions {
        margin:12px 0 4px;
      }
      .arbr-person-profile-edit-btn,
      .arbr-person-profile-save,
      .arbr-person-profile-cancel {
        min-height:38px;padding:8px 13px;border:1px solid rgba(92,220,166,.35);
        border-radius:10px;color:#eafff5;background:rgba(20,90,65,.35);
        font-size:12px;font-weight:700;cursor:pointer;
      }
      .arbr-person-profile-edit-btn,
      .arbr-person-profile-save {
        border-color:rgba(100,235,170,.55);
        background:linear-gradient(120deg,rgba(29,133,87,.72),rgba(16,76,59,.85));
      }
      .arbr-person-profile-editor {
        display:grid;gap:8px;margin:12px 0;padding:14px;
        border:1px solid rgba(85,210,158,.3);border-radius:13px;
        background:rgba(5,27,22,.72);
      }
      .arbr-person-profile-editor label {
        margin:4px 0 0;color:#9dd9bd;font-size:11px;font-weight:700;
      }
      .arbr-person-profile-editor input,
      .arbr-person-profile-editor textarea,
      .arbr-person-profile-editor select {
        width:100%;box-sizing:border-box;padding:10px 11px;
        border:1px solid rgba(91,180,139,.35);border-radius:9px;
        color:#effff5;background:#071a14;font:13px/1.45 Arial,sans-serif;      }
      .arbr-person-profile-editor textarea {resize:vertical;min-height:85px}
      .arbr-person-profile-editor-actions {display:flex;gap:8px;flex-wrap:wrap;margin-top:5px}
      .arbr-person-profile-note {color:#8fb9a3;font-size:10px;line-height:1.4}

      .arbr-person-tag {
        display:inline-flex;
        padding:5px 9px;
        margin:3px 5px 3px 0;
        border:1px solid rgba(75,220,165,.25);
        border-radius:20px;
        color:#a9e9ce;
        background:rgba(20,90,65,.22);
        font-size:10px;
      }

      .arbr-person-section {
        margin-top:19px;
        padding-top:15px;
        border-top:1px solid rgba(90,180,145,.18);
      }

      .arbr-person-section h4 {
        margin:0 0 10px;
        color:#8ee4bd;
        font-size:11px;
        font-weight:700;
        letter-spacing:.08em;
        text-transform:uppercase;
      }

      .arbr-person-info { display:grid;gap:11px; }

      .arbr-person-info-row {
        display:flex;
        flex-direction:column;
        gap:4px;
      }

      .arbr-person-info-row small {
        color:#7fae9b;
        font-size:10px;
      }

      .arbr-person-info-row strong {
        color:#e4f8ed;
        font-size:13px;
        font-weight:600;
        overflow-wrap:anywhere;
      }

      .arbr-person-metrics {
        display:grid;
        grid-template-columns:repeat(2,minmax(0,1fr));
        gap:9px;
      }

      .arbr-person-metric {
        padding:13px 11px;
        border:1px solid rgba(90,180,145,.2);
        border-radius:13px;
        background:rgba(15,55,43,.42);
      }

      .arbr-person-metric strong {
        display:block;
        color:#79edb7;
        font-size:22px;
      }

      .arbr-person-metric span {
        display:block;
        margin-top:4px;
        color:#9ac5b1;
        font-size:10px;
      }

      .arbr-person-task {
        padding:12px;
        border:1px solid rgba(90,180,145,.2);
        border-radius:12px;
        background:rgba(15,55,43,.35);
      }

      .arbr-person-task strong {
        display:block;
        margin-bottom:7px;
        color:#eafff5;
        font-size:13px;
      }

      .arbr-person-task small {
        color:#92bdaa;
        font-size:10px;
      }

      .arbr-person-balance{
        display:flex;align-items:center;gap:12px;padding:14px;
        border:1px solid rgba(92,231,169,.42);border-radius:14px;
        background:linear-gradient(120deg,rgba(19,91,61,.42),rgba(7,36,28,.72));
        box-shadow:0 0 20px rgba(45,220,150,.09);
      }
      .arbr-token-mark{
        width:46px;height:46px;flex:0 0 46px;display:grid;place-items:center;
        border:1px solid rgba(125,244,186,.62);border-radius:50%;
        background:radial-gradient(circle,rgba(38,125,83,.72),rgba(11,48,32,.92) 72%);
        box-shadow:0 0 14px rgba(67,226,148,.25);overflow:hidden;
      }
      .arbr-token-mark img{
        display:block;width:31px;height:31px;object-fit:contain;
        filter:drop-shadow(0 0 5px rgba(120,255,184,.55));
      }
      .arbr-person-balance small{display:block;color:#91c9ac;font-size:10px;margin-bottom:4px}
      .arbr-person-balance strong{display:block;color:#b8ffd4;font-size:19px;font-weight:800;overflow-wrap:anywhere}
      .arbr-person-logout{
        display:inline-flex;align-items:center;justify-content:center;
        min-height:38px;padding:0 14px;border:1px solid rgba(110,190,151,.3);
        border-radius:10px;color:#d8f6e5;background:rgba(20,72,50,.42);
        text-decoration:none;font-size:12px;font-weight:700;
      }
      .arbr-person-logout:hover{background:rgba(30,110,72,.55);border-color:#69dca0}

      .arbr-person-empty {
        color:#8eae9f;
        font-size:12px;
      }

      .arbr-person-edges-list {
        display:flex;
        flex-wrap:wrap;
        gap:6px;
      }

      .arbr-person-backdrop {
        position:fixed;
        inset:0;
        z-index:10040;
        display:none;
        background:rgba(0,10,9,.48);
        backdrop-filter:blur(3px);
      }

      .arbr-person-backdrop.open { display:block; }

      .arbr-person-legend {
        display:inline-flex;
        align-items:center;
        gap:6px;
        margin:4px 8px;
        color:#a9d8c5;
        font-size:10px;
      }

      .arbr-person-legend i {
        width:8px;
        height:8px;
        display:inline-block;
        border-radius:50%;
        background:#4ce0a5;
      }

      @media(max-width:600px) {
        .arbr-person-node {
          width:135px;
          min-height:76px;
          padding:9px 7px;
        }
        .arbr-person-drawer {
          width:min(350px,92vw);
          padding:18px;
        }
      }

      @media(prefers-reduced-motion:reduce) {
        .arbr-person-drawer,
        .arbr-person-node { transition:none!important; }
      }

      /* Персональные узлы и SVG-связи также учитывают системное уменьшение движения. */
      @media (prefers-reduced-motion: reduce) {
        .arbr-person-node,
        .arbr-person-node::before,
        .arbr-person-node::after,
        .node.has-new,
        .node.has-new::after,
        .arbr-person-edge,
        .arbr-person-edge.tour-demo,
        .arbr-person-drawer {
          animation: none !important;
          transition: none !important;
        }
      }
    `;

    document.head.appendChild(style);
  }

  function ensurePersonDrawer() {
    if (!$('#arbrPersonEmojiStyles')) {
      const style = document.createElement('style');
      style.id = 'arbrPersonEmojiStyles';
      style.textContent = `
          .arbr-person-avatar.is-editable{cursor:pointer;appearance:none;-webkit-appearance:none}
        .arbr-person-emoji-editor[hidden]{display:none!important}
        .arbr-person-emoji-editor{margin:12px 0 16px;padding:12px;border:1px solid #28533d;border-radius:13px;background:#0b2118}
        .arbr-person-emoji-editor>small{display:block;margin-bottom:9px;color:#a8c6b4;font-size:11px}
        .arbr-person-emoji-grid{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:6px}
        .arbr-person-emoji-option{height:38px;border:1px solid #28533d;border-radius:9px;background:#102a20;font-size:21px;cursor:pointer}
        .arbr-person-emoji-option.active{border-color:#7df4ba;background:#174a32;box-shadow:0 0 12px #59e6a544}
        .arbr-person-emoji-option:disabled{opacity:.55;cursor:wait}
      `;
      document.head.appendChild(style);
    }

    if ($('#arbrPersonDrawer')) return;

    const backdrop = document.createElement('div');
    backdrop.id = 'arbrPersonBackdrop';
    backdrop.className = 'arbr-person-backdrop';

    const drawer = document.createElement('aside');
    drawer.id = 'arbrPersonDrawer';
    drawer.className = 'arbr-person-drawer';
    drawer.setAttribute('aria-label', 'Карточка участника');
    drawer.setAttribute('aria-hidden', 'true');

    drawer.innerHTML = `
      <div class="arbr-person-drawer-head">
        <div id="arbrPersonCardContent"></div>
        <button type="button"
          class="person-close"
          id="arbrPersonDrawerClose"
          aria-label="Закрыть карточку">×</button>
      </div>
    `;
    document.body.append(backdrop, drawer);

    const cardContent = $('#arbrPersonCardContent');

    backdrop.addEventListener('click', closePersonCard);

    $('#arbrPersonDrawerClose').addEventListener(
      'click',
      closePersonCard
    );
  }

  function openPersonCard(personId) {
    const person = state.people.find(item =>
      number(item.id) === number(personId)
    );

    if (!person) return;

    state.selectedPersonId = number(person.id);

    ensurePersonDrawer();
    renderPersonCard(person);

    $('#arbrPersonDrawer').classList.add('open');
    $('#arbrPersonDrawer').setAttribute('aria-hidden', 'false');
    $('#arbrPersonBackdrop').classList.add('open');

    document.querySelectorAll('.arbr-person-node')
      .forEach(node => {
        node.classList.toggle(
          'selected',
          number(node.dataset.personId) === number(person.id)
        );
      });
  }

  function renderPersonCard(person) {
    const content = $('#arbrPersonCardContent');
    if (!content) return;

    const isSelf =
      number(person.id) === currentUserId() ||
      String(person.id) === String(state.user?.id ?? '') ||
      Boolean(person.is_current_user) ||
      (Boolean(person.username) &&
        String(person.username).toLowerCase() === String(state.user?.username || '').toLowerCase());
    const isPanelAdmin = String(person.panel_admin_role || '').toLowerCase() === 'admin';
    const profileEmoji = person.profile_emoji || (isPanelAdmin ? '🛠️' : String(person.role || '').toLowerCase() === 'director' ? '👑' : '👤');
    const canEditProfile = isSelf || isDirector();
    const isEditingProfile = number(state.profileEditingPersonId) === number(person.id);
    const profileBio = person.profile_bio || person.bio || person.about || '';
    const director =
      String(person.role || '').toLowerCase() === 'director' ||
      Boolean(person.is_director);

    const links = personLinks(person.id);
    const completed = completedTasks(person);
    const currentTask = activeTask(person);
    const activeCount = activeTasksCount(person);
    const ownBalance = isSelf && state.user?.balance && typeof state.user.balance === 'object'
      ? state.user.balance
      : null;
    const rawBalanceAmount = ownBalance?.amount;
    const numericBalanceAmount = rawBalanceAmount === null || rawBalanceAmount === undefined || rawBalanceAmount === ''
      ? 0
      : Number(rawBalanceAmount);
    const balanceAmount = Number.isFinite(numericBalanceAmount)
      ? numericBalanceAmount.toLocaleString('ru-RU', { maximumFractionDigits: 6 })
      : '0';
    const balanceCurrency = ownBalance?.currency || 'ARBR';

    const linkedAgents = links.map(link =>
      getAgentById(link.agent_id)
    ).filter(Boolean);

    const taskHtml = currentTask
      ? `
        <div class="arbr-person-task">
          <strong>${escapeHtml(
            currentTask.title || 'Задача ARBR'
          )}</strong>
          <small>
            ${escapeHtml(taskAgentName(currentTask))}
            · ${escapeHtml(taskStatusLabel(currentTask.status))}
          </small>
        </div>
      `
      : `
        <div class="arbr-person-empty">
          Сейчас нет активной назначенной задачи.
        </div>
      `;

    const linkedHtml = linkedAgents.length
      ? linkedAgents.map(agent => `
          <span class="arbr-person-tag">
            ${escapeHtml(agent.name)}
          </span>
        `).join('')
      : '<span class="arbr-person-empty">Нет активных связей</span>';

    content.innerHTML = `
      ${isSelf ? `
        <button type="button" class="arbr-person-avatar is-editable" id="arbrOwnProfileAvatar" data-profile-action="toggle-emoji" aria-label="Изменить аватарку" aria-expanded="false" title="Нажмите, чтобы выбрать эмодзи">
          ${escapeHtml(profileEmoji)}
        </button>
      ` : `
        <div class="arbr-person-avatar">${escapeHtml(profileEmoji)}</div>
      `}
      ${isSelf ? `
        <div class="arbr-person-emoji-editor" id="arbrProfileEmojiEditor" hidden>
          <small>Изменить иконку профиля</small>
          <div class="arbr-person-emoji-grid">
${PROFILE_EMOJIS.map(emoji => `<button type="button" class="arbr-person-emoji-option${emoji === profileEmoji ? ' active' : ''}" data-profile-action="select-emoji" data-emoji="${emoji}" aria-label="Выбрать ${emoji}" aria-pressed="${emoji === profileEmoji ? 'true' : 'false'}">${emoji}</button>`).join('')}
          </div>
        </div>
      ` : ''}

      <h3>${escapeHtml(personName(person))}</h3>

      <div>
        <span class="arbr-person-tag">
          ${escapeHtml(personRole(person))}
        </span>
        ${isSelf
          ? '<span class="arbr-person-tag">Ваш профиль</span>'
          : ''}
      </div>

      ${canEditProfile ? `
        <div class="arbr-person-profile-actions">
          <button type="button" class="arbr-person-profile-edit-btn" id="arbrProfileEditToggle">
            ${isEditingProfile ? 'Скрыть редактор' : 'Редактировать профиль'}
          </button>
        </div>
      ` : ''}

      ${isEditingProfile ? `
        <div class="arbr-person-profile-editor" id="arbrProfileEditor">
          <label for="arbrProfileDisplayName">Имя в команде</label>
          <input id="arbrProfileDisplayName" type="text" maxlength="120" value="${escapeHtml(person.display_name || person.full_name || person.username || '')}">
          <label for="arbrProfileBio">О себе</label>
          <textarea id="arbrProfileBio" maxlength="2000" rows="4" placeholder="Расскажите о себе, своих интересах и опыте">${escapeHtml(profileBio)}</textarea>
          ${isDirector() && !isPanelAdmin ? `
            <label for="arbrProfileRole">Роль участника</label>
            <select id="arbrProfileRole">
              <option value="employee" ${String(person.role || '').toLowerCase() === 'employee' ? 'selected' : ''}>Участник команды</option>
              <option value="tester" ${String(person.role || '').toLowerCase() === 'tester' ? 'selected' : ''}>Тестировщик</option>
              <option value="marketer" ${String(person.role || '').toLowerCase() === 'marketer' ? 'selected' : ''}>Маркетолог</option>
              <option value="it" ${String(person.role || '').toLowerCase() === 'it' ? 'selected' : ''}>Айтишник</option>
              <option value="accountant" ${String(person.role || '').toLowerCase() === 'accountant' ? 'selected' : ''}>Бухгалтер</option>
              <option value="director" ${String(person.role || '').toLowerCase() === 'director' ? 'selected' : ''}>Директор</option>
            </select>
          ` : ''}
          <div class="arbr-person-profile-editor-actions">
            <button type="button" class="arbr-person-profile-save" id="arbrProfileSave">Сохранить</button>
            <button type="button" class="arbr-person-profile-cancel" id="arbrProfileCancel">Отмена</button>
          </div>
          ${isDirector() ? '<small class="arbr-person-profile-note">Назначать и менять роли может только директор ARBR.</small>' : ''}
        </div>
      ` : ''}

      <div class="arbr-person-section">
        <h4>О сотруднике</h4>
        <p>${escapeHtml(personDescription(person))}</p>
      </div>

      <div class="arbr-person-section">
        <h4>Информация</h4>
        <div class="arbr-person-info">
          <div class="arbr-person-info-row">
            <small>Статус</small>
            <strong>${escapeHtml(personStatus(person))}</strong>
          </div>
          <div class="arbr-person-info-row">
            <small>В команде с</small>
            <strong>${escapeHtml(personJoined(person))}</strong>
          </div>
        </div>
      </div>

      <div class="arbr-person-section">
        <h4>Результаты работы</h4>
        <div class="arbr-person-metrics">
          <div class="arbr-person-metric">
            <strong>${completed}</strong>
            <span>Завершено задач</span>
          </div>
          <div class="arbr-person-metric">
            <strong>${activeCount}</strong>
            <span>Активных задач</span>
          </div>
        </div>
      </div>

      <div class="arbr-person-section">
        <h4>Текущая задача</h4>
        ${taskHtml}
      </div>

      <div class="arbr-person-section">
        <h4>Рабочие направления</h4>
        <div class="arbr-person-edges-list">
          ${linkedHtml}
        </div>
      </div>

      ${isSelf ? `
        <div class="arbr-person-section">
          <h4>Баланс токена ARBR</h4>
          <div class="arbr-person-balance">
            <span class="arbr-token-mark" aria-hidden="true"><img src="/favicon.svg" alt="" loading="eager"></span>
            <span><small>Ваш личный баланс</small><strong>${escapeHtml(balanceAmount)} ${escapeHtml(balanceCurrency)}</strong></span>
          </div>
        </div>
        <div class="arbr-person-section">
          <h4>Ваш профиль</h4>
          <p>
            Это ваш персональный узел командной сети.            Перемещать его можете только вы.
            Собственные данные можете редактировать вы. Чужие профили и роли участников может менять только директор ARBR.
          </p>
          <a class="arbr-person-logout" href="logout.php">Выйти из аккаунта</a>
        </div>
      ` : ''}
    `;

    // Обработчики назначаются непосредственно реальным кнопкам карточки.
    const avatarButton = content.querySelector('#arbrOwnProfileAvatar');
    const emojiEditor = content.querySelector('#arbrProfileEmojiEditor');
    if (avatarButton && emojiEditor) {
      avatarButton.addEventListener('click', () => {
        emojiEditor.hidden = !emojiEditor.hidden;
        avatarButton.setAttribute('aria-expanded', emojiEditor.hidden ? 'false' : 'true');
      });

      content.querySelectorAll('.arbr-person-emoji-option').forEach(button => {
        button.addEventListener('click', () => {
          chooseOwnProfileEmoji(button.dataset.emoji || '');
        });
      });
    }

    content.querySelector('#arbrProfileEditToggle')?.addEventListener('click', () => {
      state.profileEditingPersonId = isEditingProfile ? null : number(person.id);
      renderPersonCard(person);
    });

    content.querySelector('#arbrProfileCancel')?.addEventListener('click', () => {
      state.profileEditingPersonId = null;
      renderPersonCard(person);
    });

    content.querySelector('#arbrProfileSave')?.addEventListener('click', () => {
      savePersonProfile(person);
    });
  }

  async function savePersonProfile(person) {
    const content = $('#arbrPersonCardContent');
    if (!content) return;

    const displayName = content.querySelector('#arbrProfileDisplayName')?.value.trim() || '';
    const bio = content.querySelector('#arbrProfileBio')?.value.trim() || '';
    const roleSelect = content.querySelector('#arbrProfileRole');

    if (!displayName) {
      notify('Укажите имя для профиля.', 'error');
      return;
    }

    const payload = {
      action: 'save_profile',
      user_id: number(person.id),
      display_name: displayName,
      bio
    };

    // Роль отправляется только из директорского интерфейса.
    if (isDirector() && roleSelect) {
      payload.role = roleSelect.value;
    }

    const saveButton = content.querySelector('#arbrProfileSave');
    if (saveButton) {
      saveButton.disabled = true;
      saveButton.textContent = 'Сохранение…';
    }

    try {
      await apiPost(payload);
      state.profileEditingPersonId = null;
      await loadData();
      notify('Профиль сохранён.');
    } catch (error) {
      notify(error.message || 'Не удалось сохранить профиль.', 'error');
      if (saveButton) {
        saveButton.disabled = false;
        saveButton.textContent = 'Сохранить';
      }
    }
  }

  async function chooseOwnProfileEmoji(emoji) {
    const allowed = PROFILE_EMOJIS;
    if (!allowed.includes(emoji)) return;

    const person = state.people.find(item =>
      number(item.id) === currentUserId() ||
      Boolean(item.is_current_user) ||
      (Boolean(item.username) &&
        String(item.username).toLowerCase() === String(state.user?.username || '').toLowerCase())
    );
    if (!person) return;

    document.querySelectorAll('.arbr-person-emoji-option').forEach(button => { button.disabled = true; });
    try {
      await apiPost({ action: 'save_profile_emoji', emoji });
      person.profile_emoji = emoji;
      if (state.user) state.user.profile_emoji = emoji;
      renderPeople();
      renderPersonCard(person);
      notify('Иконка профиля обновлена.');
    } catch (error) {
      notify(error.message || 'Не удалось сохранить иконку профиля.', 'error');
    } finally {
      document.querySelectorAll('.arbr-person-emoji-option').forEach(button => { button.disabled = false; });
    }
  }

  function closePersonCard() {
    state.selectedPersonId = null;

    $('#arbrPersonDrawer')?.classList.remove('open');
    $('#arbrPersonDrawer')?.setAttribute('aria-hidden', 'true');
    $('#arbrPersonBackdrop')?.classList.remove('open');

    document.querySelectorAll('.arbr-person-node.selected')
      .forEach(node => node.classList.remove('selected'));
  }

  function fallbackPosition(person, index) {
    const centerX = 0;
    const centerY = 260;
    const count = Math.max(state.people.length, 1);
    const angle = (index * Math.PI * 2) / count;
    const radius = Math.max(260, count * 28);

    return {
      x: centerX + Math.cos(angle) * radius,
      y: centerY + Math.sin(angle) * radius + 340
    };
  }

  function getPersonPosition(person, index) {
    const saved = state.positions[person.id];

    if (saved && (saved.x !== 0 || saved.y !== 0)) {
      return saved;
    }

    const x = number(person.position_x);
    const y = number(person.position_y);

    if (x !== 0 || y !== 0) return { x, y };

    return fallbackPosition(person, index);
  }

  function renderPeople() {
    const container = $('#mapNodes');
    if (!container || !state.loaded) return;

    const existing = new Map(
      Array.from(container.querySelectorAll('.arbr-person-node'))
        .map(node => [String(node.dataset.personId), node])
    );
    state.people.forEach((person, index) => {
      const id = String(person.id);
      const position = getPersonPosition(person, index);
      let node = existing.get(id);

      const director =
        String(person.role || '').toLowerCase() === 'director' ||
        Boolean(person.is_director);
      const panelAdmin = String(person.panel_admin_role || '').toLowerCase() === 'admin';
      const isSelf = number(person.id) === currentUserId();

      if (!node) {
        node = document.createElement('div');
        node.className = 'arbr-person-node';
        node.dataset.personId = id;
        node.addEventListener('click', event => {
          if (node.dataset.wasDragged === '1') {
            node.dataset.wasDragged = '0';
            return;
          }
          event.stopPropagation();
          openPersonCard(node.dataset.personId);
        });
        node.addEventListener('pointerdown', event => {
          const current = state.people.find(item => String(item.id) === String(node.dataset.personId));
          if (current) startPersonDrag(event, node, current);
        });
        container.appendChild(node);
      }

      node.classList.toggle('current', isSelf);
      node.classList.toggle('director', director);
      node.classList.toggle('panel-admin', panelAdmin);
      node.classList.toggle('selected', number(state.selectedPersonId) === number(person.id));
      node.style.left = `${position.x}px`;
      node.style.top = `${position.y}px`;
      node.innerHTML = `
        <span class="person-icon">${escapeHtml(person.profile_emoji || (panelAdmin ? '🛠️' : director ? '👑' : '👤'))}</span>
        <span class="person-name">${escapeHtml(personName(person))}</span>
        <span class="person-role">${escapeHtml(personRole(person))}</span>
      `;
      existing.delete(id);
    });

    existing.forEach(node => node.remove());
  }

  function mapScreenToWorld(clientX, clientY) {
    if (typeof window.screenToWorld === 'function') {
      return window.screenToWorld(clientX, clientY);
    }

    const viewport = $('#mapViewport');

    if (!viewport) return { x: 0, y: 0 };

    const rect = viewport.getBoundingClientRect();
    const scale = number(window.mapScale) || 1;
    const mapX = number(window.mapX);
    const mapY = number(window.mapY);

    return {
      x: (clientX - rect.left - mapX) / scale,
      y: (clientY - rect.top - mapY) / scale    };
  }

  function startPersonDrag(event, node, person) {
    if (event.button !== undefined && event.button !== 0) return;

    // Перехватываем pointerdown у всех персональных узлов.
    // Иначе событие всплывает до mapViewport, который захватывает
    // указатель для перемещения карты и мешает открыть чужую карточку.
    event.stopPropagation();

    // Перемещать по-прежнему можно только собственный узел.
    if (number(person.id) !== currentUserId()) return;

    if (state.dragPointerId !== null) return;

    const pointerId = event.pointerId;
    state.dragPointerId = pointerId;

    const start = mapScreenToWorld(
      event.clientX,
      event.clientY
    );

    const initial = getPersonPosition(
      person,
      state.people.indexOf(person)
    );

    const offsetX = start.x - initial.x;
    const offsetY = start.y - initial.y;

    let moved = false;

    try {
      node.setPointerCapture(pointerId);
    } catch (_) {}

    const onMove = moveEvent => {
      if (moveEvent.pointerId !== pointerId) return;

      const point = mapScreenToWorld(
        moveEvent.clientX,
        moveEvent.clientY
      );

      const x = point.x - offsetX;
      const y = point.y - offsetY;

      if (
        Math.abs(x - initial.x) > 3 ||
        Math.abs(y - initial.y) > 3
      ) {
        moved = true;
        node.classList.add('dragging');
      }

      if (!moved) return;

      node.style.left = `${x}px`;
      node.style.top = `${y}px`;

      state.positions[person.id] = { x, y };

      drawPersonEdges();
    };

    const onUp = async upEvent => {
      if (
        upEvent.pointerId !== undefined &&
        upEvent.pointerId !== pointerId
      ) return;

      document.removeEventListener('pointermove', onMove);
      document.removeEventListener('pointerup', onUp);
      document.removeEventListener('pointercancel', onUp);

      node.classList.remove('dragging');
      state.dragPointerId = null;

      if (!moved) return;

      node.dataset.wasDragged = '1';

      const position = state.positions[person.id];

      try {
        await savePersonPosition(
          person.id,
          position.x,
          position.y
        );
      } catch (error) {
        notify(
          error.message || 'Не удалось сохранить положение узла.',
          'error'
        );
      }
    };

    document.addEventListener('pointermove', onMove);
    document.addEventListener('pointerup', onUp);
    document.addEventListener('pointercancel', onUp);
  }

  async function savePersonPosition(userId, x, y) {
    const key = String(userId);

    if (key !== String(currentUserId())) {
      throw new Error('Можно перемещать только собственный узел.');
    }

    if (state.saving.has(key)) return;

    state.saving.add(key);

    try {
      await apiPost({
        action: 'save_user_node_position',
        user_id: number(userId),
        position_x: Number(x.toFixed(2)),
        position_y: Number(y.toFixed(2))
      });
    } finally {
      state.saving.delete(key);
    }
  }

  function agentNodeCenter(agent) {
    const node = Array.from(
      document.querySelectorAll('.node[data-agent-id]')
    ).find(item =>
      number(item.dataset.agentDbId || item.dataset.agentId) === number(agent.id)
    );

    // Не создаём линию к виртуальной точке, если узел удалён.
    if (!node || !node.isConnected) return null;

    return {
      x: node.offsetLeft + node.offsetWidth / 2,
      y: node.offsetTop + node.offsetHeight / 2
    };
  }

  function personNodeCenter(person) {
    const node = Array.from(
      document.querySelectorAll('.arbr-person-node')
    ).find(item =>
      number(item.dataset.personId) === number(person.id)
    );

    if (!node) return null;

    return {
      x: parseFloat(node.style.left) || 0,
      y: parseFloat(node.style.top) || 0
    };
  }

  /*
   * Линии персональных связей хранятся в собственной группе.
   * Мы не очищаем #networkWorld и не удаляем линии других систем.
   * Если drawEdges() очищает SVG, группа создаётся заново.
   */

  function ensurePersonEdgeLayer() {
    const world = $('#networkWorld');

    if (!world) return null;

    let layer = $('#arbrPersonEdgesLayer', world);

    if (!layer) {
      layer = document.createElementNS(
        'http://www.w3.org/2000/svg',
        'g'
      );

      layer.id = 'arbrPersonEdgesLayer';
      layer.setAttribute('pointer-events', 'none');
      world.appendChild(layer);
    }

    return layer;
  }

  function drawPersonEdges() {
    if (!state.loaded) return;

    const layer = ensurePersonEdgeLayer();
    if (!layer) return;

    layer.replaceChildren();

    const renderLinks = state.links.slice();
    const tourLink = state.tourTaskLink;
    if (tourLink && !renderLinks.some(link =>
      number(link.user_id) === number(tourLink.userId) &&
      number(link.agent_id) === number(tourLink.agentId)
    )) {
      renderLinks.push({
        id: 'tour-demo',
        user_id: tourLink.userId,
        agent_id: tourLink.agentId,
        _tourDemo: true
      });
    }

    renderLinks.forEach(link => {
      const person = state.people.find(item =>
        number(item.id) === number(link.user_id)
      );

      const agent = getAgentById(link.agent_id);

      if (!person || !agent) return;

      // Линия соответствует только тому агенту, по которому
      // у участника есть активная задача work/review.
      const activeAgentIds = new Set();
      state.tasks.forEach(task => {
        const assignedUserId = number(
          task.assigned_user_id ??
          task.user_id ??
          task.executor_id ??
          task.assigned_to
        );
        const status = String(task.status || '').toLowerCase();

        if (
          assignedUserId === number(person.id) &&
          ['work', 'review'].includes(status) &&
          number(task.assigned_agent_id) > 0
        ) {
          activeAgentIds.add(number(task.assigned_agent_id));
        }
      });

      const currentTask = activeTask(person);
      if (
        currentTask &&
        ['work', 'review'].includes(String(currentTask.status || 'work').toLowerCase()) &&
        number(currentTask.assigned_agent_id) > 0
      ) {
        activeAgentIds.add(number(currentTask.assigned_agent_id));
      }

      const isTourDemo = Boolean(
        tourLink &&
        number(tourLink.userId) === number(person.id) &&
        number(tourLink.agentId) === number(link.agent_id)
      );
      if (isTourDemo) activeAgentIds.add(number(link.agent_id));
      if (!activeAgentIds.has(number(link.agent_id))) return;

      const a = personNodeCenter(person);
      const b = agentNodeCenter(agent);

      if (!a || !b) return;

      const line = document.createElementNS(
        'http://www.w3.org/2000/svg',
        'line'
      );

      line.classList.add('arbr-person-edge');
      if (isTourDemo) line.classList.add('tour-demo');
      line.setAttribute('x1', String(a.x));
      line.setAttribute('y1', String(a.y));
      line.setAttribute('x2', String(b.x));
      line.setAttribute('y2', String(b.y));
      line.dataset.userLinkId = String(link.id);

      layer.appendChild(line);
    });
  }

  function updateAgentStatusStyles() {
    state.agents.forEach(agent => {
      const node = Array.from(
        document.querySelectorAll('.node[data-agent-id]')
      ).find(item =>
        number(item.dataset.agentDbId || item.dataset.agentId) === number(agent.id)
      );

      if (!node) return;

      node.classList.remove('has-new', 'busy');

      const tasks = state.tasks.filter(task =>
        number(task.assigned_agent_id) === number(agent.id)
      );

      const hasActivePersonTask = state.people.some(person => {
        const task = activeTask(person);
        return Boolean(
          task &&
          number(task.assigned_agent_id) === number(agent.id) &&
          ['work', 'review'].includes(
            String(task.status || 'work').toLowerCase()
          )
        );
      });

      if (tasks.some(task =>
        String(task.status).toLowerCase() === 'new'
      )) {
        node.classList.add('has-new');
      }

      if (
        tasks.some(task =>
          ['work', 'review'].includes(String(task.status).toLowerCase())
        ) ||
        hasActivePersonTask
      ) {
        node.classList.add('busy');
      }
    });
  }

  function addLegend() {
    const toolbar = $('.map-toolbar');

    if (!toolbar || $('#arbrPeopleLegend')) return;

    const legend = document.createElement('span');

    legend.id = 'arbrPeopleLegend';
    legend.className = 'arbr-person-legend';
    legend.innerHTML = '<i></i> Участники сети';

    toolbar.appendChild(legend);
  }

  function wrapMapFunction(name, callback) {
    const original = window[name];

    if (
      typeof original !== 'function' ||
      original.__arbrPeopleWrapped
    ) {
      return;
    }

    const wrapped = function (...args) {
      const result = original.apply(this, args);

      try {
        callback();
      } catch (error) {
        console.error(
          `[ARBR] ${name} extension error`,
          error
        );
      }

      return result;
    };

    wrapped.__arbrPeopleWrapped = true;
    window[name] = wrapped;
  }

  function installMapHooks() {
    wrapMapFunction('renderMap', () => {
      renderPeople();
      updateAgentStatusStyles();
      drawPersonEdges();
    });

    wrapMapFunction('drawEdges', () => {
      drawPersonEdges();
    });

    window.addEventListener('resize', () => {
      window.setTimeout(drawPersonEdges, 100);
    });

    /*
     * Повторная отрисовка после изменения масштаба/позиции карты.
     * Не вмешиваемся в обработчики жестов самой карты.
     */
    ['map:transformed', 'arbr:map-transformed'].forEach(name => {
      window.addEventListener(name, drawPersonEdges);
    });
  }

  function installInteractions() {
    document.addEventListener('keydown', event => {
      if (event.key === 'Escape') closePersonCard();
    });

    window.addEventListener(
      'arbr:refresh-people-map',
      loadData
    );

    document.addEventListener('visibilitychange', () => {
      if (!document.hidden) loadData();
    });

    const viewport = $('#mapViewport');

    if (viewport) {
      viewport.addEventListener('pointerup', () => {
        window.setTimeout(drawPersonEdges, 50);
      });

      viewport.addEventListener('wheel', () => {
        window.setTimeout(drawPersonEdges, 50);
      }, { passive: true });
    }
  }

  async function initialize() {
    if (!$('#mapViewport') || !$('#mapNodes')) {
      console.warn('[ARBR] Контейнер карты не найден.');
      return;
    }

    installStyles();
    ensurePersonDrawer();
    addLegend();
    installInteractions();

    await loadData();

    installMapHooks();

    window.setTimeout(() => {
      renderPeople();
      updateAgentStatusStyles();
      drawPersonEdges();
    }, 350);
  }

  if (document.readyState === 'loading') {
    document.addEventListener(      'DOMContentLoaded',
      initialize,
      { once: true }
    );
  } else {
    initialize();
  }


  window.ARBRPeopleMap = {
    reload: loadData,
    render: renderPeople,
    openPerson: openPersonCard,
    close: closePersonCard,
    isInteracting: () => state.dragPointerId !== null,
    showTourTaskLink: (userId, agentId, enabled = true) => {
      state.tourTaskLink = enabled
        ? { userId: number(userId), agentId: number(agentId) }
        : null;
      drawPersonEdges();
    },
    getState: () => ({
      people: state.people,
      links: state.links,
      user: state.user
    })
  };
})();