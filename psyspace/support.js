(() => {
  "use strict";
  const supportBase = new URL(".", document.currentScript.src);
  const $ = (id) => document.getElementById(id);
  const chat = $("supportChat"),
    staff = !!$("workspace");
  if (!chat) return;
  const states = {
    waiting: "Ждёт ответа",
    answered: "С ответом",
    closed: "Закрыто",
  };
  let guestId = 0,
    token = "",
    selected = 0,
    epoch = 0,
    last = 0,
    first = 0,
    status = "",
    filter = "all",
    page = 0,
    listVersion = 0,
    signature = "",
    busy = false,
    reading = false,
    ready = false;
  const drafts = new Map();
  chat.innerHTML = `
<div class="chatHead"><i aria-hidden="true">Ψ</i><div><strong id="supportTitle">Поддержка</strong><small id="chatStatus" aria-live="polite"></small></div>
<button id="changeState" hidden></button>
<button type="button" id="chatClose" aria-label="${staff ? "К списку" : "Закрыть чат"}">${staff ? "←" : "×"}</button></div>
<div id="staffContact" hidden></div>
<div id="history"><button type="button" id="older" hidden>Ранее</button>
<div id="bubbles" role="log" aria-label="Переписка"></div>
${
  staff
    ? ""
    : `<fieldset id="contactFields" hidden disabled>
<legend>Как с вами связаться?</legend>
<label>Имя<input form="composer" autocomplete="given-name" id="guestName" maxlength="80" placeholder="Ваше имя" required></label>
<p>Укажите телефон или электронную почту для ответа. Достаточно одного контакта.</p>
<label>Телефон<input form="composer" id="guestPhone" type="tel" autocomplete="tel" maxlength="32" placeholder="+7 (___) ___-__-__"></label>
<label>Электронная почта<input form="composer" id="guestEmail" type="email" autocomplete="email" maxlength="254" placeholder="name@example.ru"></label>
</fieldset>`
}
</div>
<div id="chatError" role="alert"></div>
<form id="composer"><div class="compose">
<textarea rows="1" id="chatText" placeholder="${staff ? "Ваш ответ…" : "Ваш вопрос…"}" aria-label="Текст сообщения" maxlength="2000" required></textarea>
<button id="sendChat" aria-label="Отправить" class="solid" disabled><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 20V4m-7 7 7-7 7 7"/></svg></button></div>
${staff ? "" : '<p class="chatHint">Ответ появится здесь. История доступна в этом браузере до 30 дней. Не отправляйте данные детей, пароли и реквизиты карт.</p><button type="button" hidden id="detach">Забыть чат на этом устройстве</button>'}
</form>`;
  const input = $("chatText"),
    history = $("history"),
    error = $("chatError"),
    messages = $("bubbles");
  function node(tag, text, cls = "") {
    let e = document.createElement(tag);
    e.className = cls;
    e.textContent = text;
    return e;
  }
  function time(stamp) {
    return new Date(stamp * 1000).toLocaleString("ru-RU", {
      day: "2-digit",
      month: "2-digit",
      hour: "2-digit",
      minute: "2-digit",
    });
  }
  async function request(path, data) {
    const r = await fetch(new URL("api/" + path + ".php", supportBase), {
      credentials: "same-origin",
      cache: "no-store",
      method: data ? "POST" : "GET",
      headers: {
        "Content-Type": "application/json",
        "X-PsySpace-Chat": "1",
        "X-CSRF-Token": token,
      },
      body: data ? JSON.stringify(data) : undefined,
      signal: AbortSignal.timeout(15000),
    });
    const result = await r.json();
    if (!r.ok || !result.ok) {
      if (
        staff &&
        path === "store-support" &&
        [401, 403].includes(r.status) &&
        token
      )
        lock("Сеанс изменился. Войдите как администратор.");
      if (!staff && r.status === 410) {
        guestId = 0;
        drafts.clear();
        reset();
        chat.close();
      }
      throw new Error(result.error || "request", { cause: r.status });
    }
    return result;
  }
  function api(action, params = {}) {
    return request("store-support", {
      action,
      staff,
      id: staff ? selected : guestId,
      ...params,
    });
  }
  function guestContact() {
    const name = $("guestName").value.trim(),
      phone = $("guestPhone").value.trim(),
      email = $("guestEmail").value.trim();
    const problem = (id, message) => {
      error.dataset.type = "contact";
      error.textContent = message;
      $(id).focus();
      return null;
    };
    if (!/\p{L}/u.test(name) || /[<>\p{C}]/u.test(name))
      return problem("guestName", "Введите имя.");
    if (!phone && !email)
      return problem("guestPhone", "Укажите телефон или электронную почту.");
    if (
      phone &&
      (!/^\+?[0-9 ()-]+$/.test(phone) ||
        !/^\d{7,15}$/.test(phone.replace(/\D/g, "")))
    )
      return problem("guestPhone", "Проверьте номер телефона.");
    if (email && !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email))
      return problem("guestEmail", "Проверьте адрес электронной почты.");
    return { name, phone, email };
  }
  function contactView(thread) {
    if (!staff) {
      const fields = $("contactFields");
      const hide = !!thread?.has_contact;
      if (hide && !fields.hidden) {
        for (const field of fields.querySelectorAll("input")) field.value = "";
      }
      fields.hidden = hide;
      fields.disabled = hide || busy;
      return;
    }
    const card = $("staffContact"),
      c = thread?.contact;
    card.hidden = !c;
    if (!c || card.dataset.thread === String(thread.id)) return;
    card.dataset.thread = String(thread.id);
    card.replaceChildren(node("strong", c.guest_name));
    for (const [text, href] of [
      [c.phone, "tel:" + c.phone.replace(/[^+0-9]/g, "")],
      [c.email, "mailto:" + c.email],
    ]) {
      if (!text) continue;
      const link = node("a", text);
      link.href = href;
      card.append(link);
    }
  }
  function controls() {
    if (!staff) $("contactFields").disabled = $("contactFields").hidden || busy;
    $("sendChat").disabled = busy || !ready || !input.value.trim();
    $("changeState").disabled = busy || !ready;
    input.readOnly = busy;
    input.style.height = "48px";
    if (input.scrollHeight > 48)
      input.style.height = Math.min(112, input.scrollHeight + 2) + "px";
  }
  input.oninput = controls;
  input.onkeydown = (e) => {
    if (
      e.key === "Enter" &&
      !e.shiftKey &&
      !e.isComposing &&
      matchMedia("(pointer:fine)").matches
    ) {
      e.preventDefault();
      $("composer").requestSubmit();
    }
  };
  function reset() {
    epoch++;
    reading = ready = busy = false;
    first = last = 0;
    status = "";
    messages.replaceChildren();
    $("staffContact").hidden = true;
    $("staffContact").replaceChildren();
    delete $("staffContact").dataset.thread;
    if (!staff) {
      $("contactFields").hidden = true;
      $("detach").hidden = true;
    }
    $("older").hidden = $("changeState").hidden = true;
    $("chatStatus").textContent = "Подключение…";
    error.textContent = "";
    input.value = drafts.get(selected)?.text || "";
    controls();
  }
  function render(data, older = false) {
    const nearEnd =
      history.scrollHeight - history.scrollTop - history.clientHeight < 80;
    const oldHeight = history.scrollHeight;
    const initial = !last;
    const thread = data.thread;
    if (!older) {
      ready = true;
      contactView(thread);
      if (!staff) {
        guestId = Number(thread?.id || 0);
        $("detach").hidden = !guestId;
      }
      status = thread?.state || "";
      $("supportTitle").textContent = staff
        ? "Обращение №" + selected
        : "Поддержка";
      $("chatStatus").textContent = staff
        ? states[status]
        : thread
          ? "№" +
            thread.id +
            " · " +
            (status === "closed"
              ? "Закрыто · напишите, чтобы продолжить"
              : status === "waiting"
                ? "Ожидает ответа"
                : "Есть ответ")
          : "Цифровая психологическая служба";
      $("changeState").hidden = !staff;
      $("changeState").textContent =
        status === "closed" ? "Открыть" : "Закрыть";
      if (!thread && !messages.childElementCount)
        messages.append(
          node("div", "Здравствуйте! Чем можем помочь?", "bubble"),
        );
      controls();
    }
    if (!data.messages.length) return;
    if (initial || (!older && data.more)) {
      messages.replaceChildren();
      first = 0;
    }
    const group = document.createDocumentFragment();
    for (const m of data.messages) {
      let mine = Boolean(Number(m.staff)) === staff;
      let row = node("div", m.body, "bubble" + (mine ? " mine" : ""));
      row.append(
        node(
          "time",
          (mine ? "Вы" : staff ? "Посетитель" : "Поддержка") +
            " · " +
            time(m.stamp),
        ),
      );
      group.append(row);
    }
    if (!first || older) {
      first = Number(data.messages[0].id);
      $("older").hidden = !data.more;
    }
    if (older) {
      messages.prepend(group);
      history.scrollTop += history.scrollHeight - oldHeight;
    } else {
      last = Number(data.messages.at(-1).id);
      messages.append(group);
      if (initial || nearEnd || busy) history.scrollTop = history.scrollHeight;
    }
  }
  async function read(older = false) {
    if (reading || busy || !(staff ? selected : chat.open)) return;
    const version = epoch;
    reading = true;
    try {
      let data = await api("read", older ? { before: first } : { after: last });
      if (version !== epoch || busy) return;
      render(data, older);
      if (error.dataset.type === "network") error.textContent = "";
    } catch {
      if (version === epoch) {
        error.dataset.type = "network";
        error.textContent = "Не удалось обновить чат. Повторяем подключение…";
      }
    } finally {
      if (version === epoch) reading = false;
    }
  }
  $("older").onclick = () => read(true);
  async function write(action) {
    if (busy || !ready) return;
    let params = { last, after: last };
    if (action === "send") {
      if (!input.value.trim()) return;
      if (!staff && !$("contactFields").hidden) {
        params.contact = guestContact();
        if (!params.contact) return;
      }
      let draft = drafts.get(selected);
      if (draft?.text !== input.value)
        draft = { text: input.value, nonce: crypto.randomUUID() };
      drafts.set(selected, draft);
      Object.assign(params, draft);
    }
    busy = true;
    controls();
    error.textContent = "";
    const version = ++epoch;
    reading = false;
    try {
      const result = await api(action, params);
      if (version !== epoch) return;
      if (action === "send") {
        drafts.delete(selected);
        input.value = "";
      }
      render(result);
      if (staff) refresh();
    } catch (e) {
      if (version !== epoch) return;
      error.dataset.type = "write";
      error.textContent =
        {
          409: "Есть новое сообщение. Проверьте переписку.",
          429: "Слишком много сообщений. Повторите через минуту.",
          428: "Разрешите cookie для работы чата.",
          422:
            e.message === "contact_required"
              ? "Проверьте имя и контактные данные."
              : "Проверьте текст сообщения.",
        }[e.cause] ||
        "Действие не подтверждено. Проверьте соединение и повторите.";
    } finally {
      if (version === epoch) {
        busy = false;
        controls();
        if (action === "send") input.focus({ preventScroll: true });
      }
    }
  }
  $("composer").onsubmit = (e) => {
    e.preventDefault();
    write("send");
  };
  $("changeState").onclick = () =>
    write(status === "closed" ? "reopen" : "close");
  function saveDraft() {
    if (!input.value) drafts.delete(selected);
    else if (input.value !== drafts.get(selected)?.text)
      drafts.set(selected, { text: input.value, nonce: crypto.randomUUID() });
  }
  if (!staff) {
    $("detach").onclick = async () => {
      if (
        busy ||
        !confirm(
          "Удалить доступ к переписке из этого браузера? Обращение сохранится у поддержки. Восстановить чат на устройстве не получится.",
        )
      )
        return;
      busy = true;
      controls();
      try {
        await api("detach");
        guestId = 0;
        drafts.clear();
        reset();
        chat.close();
      } catch {
        error.textContent = "Не удалось завершить чат. Попробуйте ещё раз.";
      } finally {
        busy = false;
        controls();
      }
    };
    $("contactFields").oninput = () => {
      if (error.dataset.type === "contact") error.textContent = "";
    };
    const floating = $("supportFloat");
    // Keep the launcher clear of storefront actions when the page settles.
    const actions = [
      ...document.querySelectorAll(
        "main .btn, #supportLaunch, #tour-open, .footer a",
      ),
    ];
    let settle;
    function placeLauncher() {
      if (chat.open) return;
      const rect = floating.getBoundingClientRect();
      const bottom =
        window.innerHeight - parseFloat(getComputedStyle(floating).bottom);
      const obstacles = actions
        .map((el) => el.getBoundingClientRect())
        .filter(
          (box) =>
            box.right > rect.left - 6 &&
            box.left < rect.right + 6 &&
            box.bottom > bottom - 240,
        )
        .sort((a, b) => b.top - a.top);
      let edge = bottom;
      for (const box of obstacles) {
        if (box.top < edge + 6 && box.bottom > edge - rect.height - 6)
          edge = box.top - 9;
      }
      floating.style.transform =
        "translateY(" + Math.max(-180, edge - bottom) + "px)";
    }
    function updateScrollState() {
      floating.classList.toggle("page-scrolled", window.scrollY > 0);
    }
    updateScrollState();
    function schedulePlacement() {
      updateScrollState();
      clearTimeout(settle);
      settle = setTimeout(placeLauncher, 100);
    }
    window.addEventListener("scroll", schedulePlacement, { passive: true });
    window.addEventListener("resize", schedulePlacement);
    window.addEventListener("pageshow", schedulePlacement);
    placeLauncher();
    const openChat = () => {
      if (!chat.open) {
        reset();
        chat.showModal();
        read();
      }
    };
    floating.onclick = openChat;
    if ($("supportLaunch")) $("supportLaunch").onclick = openChat;
    $("chatClose").onclick = () => chat.close();
    chat.onclose = () => {
      for (const field of $("contactFields").querySelectorAll("input"))
        field.value = "";
      saveDraft();
      epoch++;
    };
    chat.onclick = (e) => {
      const r = chat.getBoundingClientRect();
      if (
        e.target === chat &&
        (e.clientX < r.left ||
          e.clientX > r.right ||
          e.clientY < r.top ||
          e.clientY > r.bottom)
      )
        chat.close();
    };
  } else {
    $("chatClose").onclick = () => select(0);
    $("logout").onclick = async () => {
      if (!token) return;
      try {
        if (
          !confirm(
            "Выйти из учётной записи? Сеанс психологического кабинета в этом браузере тоже завершится.",
          )
        )
          return;
        await request("auth/logout", {});
        lock("");
      } catch {
        $("listError").textContent =
          "Не удалось завершить сеанс. Повторите выход.";
      }
    };
    $("signin").onsubmit = async (e) => {
      e.preventDefault();
      const form = e.target;
      const values = Object.fromEntries(new FormData(form));
      form.elements.password.value = "";
      await signIn(values);
    };
    $("filters").onclick = (e) => {
      const b = e.target.closest("button");
      if (!b) return;
      filter = b.dataset.filter;
      for (const x of $("filters").children)
        x.setAttribute("aria-pressed", String(x === b));
      page = 0;
      refresh();
    };
    let timer;
    $("searchBox").oninput = () => {
      clearTimeout(timer);
      page = 0;
      listVersion++;
      timer = setTimeout(refresh, 280);
    };
    $("prev").onclick = () => {
      page = Math.max(0, page - 1);
      refresh();
    };
    $("next").onclick = () => {
      page++;
      refresh();
    };
    signIn();
  }
  function select(id) {
    if (selected) saveDraft();
    selected = Number(id);
    reset();
    $("workspace").classList.toggle("active", !!selected);
    $("deskEmpty").hidden = !!selected;
    chat.hidden = !selected;
    for (const b of $("tickets").querySelectorAll("button"))
      b.setAttribute("aria-current", String(+b.dataset.id === selected));
    if (selected) read();
  }
  function lock(message) {
    token = "";
    listVersion++;
    signature = "";
    selected = 0;
    drafts.clear();
    select(0);
    $("tickets").replaceChildren();
    $("searchBox").value = "";
    page = 0;
    $("authView").hidden = false;
    $("workspace").hidden = true;
    $("logout").hidden = true;
    $("loginError").textContent = message;
  }
  async function signIn(values) {
    const button = $("signin").querySelector("button");
    button.disabled = true;
    $("loginError").textContent = "";
    try {
      const data = await request(values ? "auth/login" : "auth/me", values);
      token = data.csrf_token;
      $("logout").hidden = false;
      if (
        !["admin", "administrator", "school_admin"].includes(data.user.role)
      ) {
        $("loginError").textContent =
          "Доступ открыт только администратору кабинета.";
        return;
      }
      $("authView").hidden = true;
      $("workspace").hidden = false;
      const link = new URL(location.href);
      const thread = link.searchParams.get("thread");
      if (thread && /^[1-9]\d{0,14}$/.test(thread)) {
        select(Number(thread));
        link.searchParams.delete("thread");
        window.history.replaceState(null, "", link);
      }
      refresh();
    } catch (e) {
      $("loginError").textContent =
        e.cause === 401
          ? values
            ? "Проверьте логин и пароль."
            : ""
          : "Не удалось подключиться. Повторите вход.";
    } finally {
      button.disabled = false;
    }
  }
  async function refresh() {
    if (!staff || !token || $("workspace").hidden) return;
    const version = ++listVersion;
    try {
      let data = await api("list", {
        filter,
        page,
        search: $("searchBox").value,
      });
      if (version !== listVersion) return;
      if (!data.rows.length && page) {
        page--;
        return refresh();
      }
      $("listError").textContent = "";
      const key = JSON.stringify([data, page, filter]);
      if (key === signature) return;
      signature = key;
      const total = Object.values(data.counts).reduce(
        (a, b) => a + Number(b),
        0,
      );
      $("total").textContent = total;
      $("pending").textContent = data.counts.waiting || "";
      document.title =
        (data.counts.waiting ? "(" + data.counts.waiting + ") " : "") +
        "Обращения • PsySpace";
      const list = $("tickets");
      let fragment = document.createDocumentFragment();
      for (const r of data.rows) {
        const b = node("button", "");
        b.dataset.id = r.id;
        b.setAttribute("aria-current", String(+r.id === selected));
        const title = node(
          "strong",
          r.guest_name ? r.guest_name + " · №" + r.id : "Обращение №" + r.id,
        );
        title.append(node("time", time(r.stamp)));
        b.append(
          title,
          node("span", r.preview, "snippet"),
          node("small", states[r.state], r.state),
        );
        b.onclick = () => select(r.id);
        fragment.append(b);
      }
      if (!data.rows.length)
        fragment.append(
          node(
            "p",
            total
              ? "Нет подходящих обращений"
              : "Новые обращения появятся здесь",
          ),
        );
      list.replaceChildren(fragment);
      $("pages").hidden = !data.more && !page;
      $("pageNo").textContent = page + 1;
      $("prev").disabled = !page;
      $("next").disabled = !data.more;
    } catch {
      if (version === listVersion)
        $("listError").textContent = "Не удалось обновить список. Повторяем…";
    }
  }
  function poll() {
    if (!document.hidden) {
      read();
      refresh();
    }
  }
  document.addEventListener("visibilitychange", poll);
  window.addEventListener("pageshow", (e) => {
    if (e.persisted && staff) {
      lock("");
      signIn();
    }
  });
  setInterval(poll, 5000);
})();
