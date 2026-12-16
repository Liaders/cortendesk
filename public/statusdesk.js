'use strict';
const $ = (id) => document.getElementById(id);
const account = document.body.dataset.account;
const sections = {
    books: ['Адресная книга', 'contacts-book'],
    groups: ['Организации', 'building'],
    people: ['Коллеги', 'team'],
    fresh: ['Новые', 'notification-3'],
    recent: ['Недавние', 'history'],
    devices: ['Доступные устройства', 'computer'],
    extra: ['Ещё', 'more'],
};
let section = 'groups',
    group = null,
    rows = [],
    limit = 48,
    loading = false,
    canReveal = false,
    canEdit = false,
    canBooks = false,
    offset = 0,
    toastTimer;
const frames = new Map();
const storage = 'statusdesk.' + account + '.';
function read(key) {
    try {
        const list = JSON.parse(localStorage.getItem(storage + key));
        return Array.isArray(list) ? list : [];
    } catch {
        return [];
    }
}
function save(key, list) {
    try {
        localStorage.setItem(storage + key, JSON.stringify(list));
    } catch {
        notify('Локальное хранилище недоступно');
    }
}
const fav = new Set(read('favorites'));
let recent = read('recent');
function node(tag, text = '', cls = '') {
    const e = document.createElement(tag);
    e.className = cls;
    e.textContent = text;
    return e;
}
function icon(name) {
    return node('i', '', 'ri-' + name + '-line');
}
function button(label, fn, symbol, only = false) {
    const el = node('button');
    el.type = 'button';
    el.title = label;
    el.setAttribute('aria-label', label);
    if (symbol) el.append(icon(symbol));
    if (!only) el.append(label);
    el.onclick = fn;
    return el;
}
function notify(text) {
    clearTimeout(toastTimer);
    $('toast').textContent = text;
    $('toast').hidden = false;
    toastTimer = setTimeout(() => ($('toast').hidden = true), 4200);
}
function options(title, items) {
    const menu = $('menu');
    menu.replaceChildren(node('h2', title));
    for (const [label, action, symbol] of items)
        menu.append(
            button(
                label,
                () => {
                    menu.close();
                    action();
                },
                symbol,
            ),
        );
    menu.append(button('Отмена', () => menu.close(), 'close'));
    menu.showModal();
}
$('menu').onclick = (e) => {
    if (e.target === $('menu')) $('menu').close();
};
const format = (id) => id.replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
const lower = (s) => String(s ?? '').toLocaleLowerCase('ru');
const fresh = (d) =>
    d.created && d.created <= offset + Date.now() / 1000 && d.created >= offset + Date.now() / 1000 - 86400;
let bookList = [],
    bookEntries = [],
    bookVersion = 0,
    bookError = '';
async function loadBooks() {
    const request = ++bookVersion;
    bookError = '';
    if (section !== 'books' || group?.id === 'favorites' || !canBooks) return;
    try {
        if (!group) {
            const result = await webRequest('books');
            if (request === bookVersion) bookList = result.books;
        } else {
            const selected = group.id,
                all = [];
            let after = 0;
            do {
                const page = await webRequest('books/' + selected + '?after=' + after);
                if (request !== bookVersion) return;
                all.push(...page.entries);
                after = page.after;
            } while (after);
            bookEntries = all;
        }
    } catch {
        if (request !== bookVersion) return;
        bookList = [];
        bookEntries = [];
        bookError = 'Не удалось загрузить адресную книгу';
    }
    if (request === bookVersion) render();
}
function choose(key, detail = null) {
    if (key === 'extra')
        return options('Ещё', [
            ['Избранное', () => choose('books', { id: 'favorites', name: 'Избранное' }), 'star'],
            ['Настройки', () => location.assign('/account'), 'settings-3'],
            ['Выйти', () => document.querySelector('aside form').requestSubmit(), 'logout-box'],
        ]);
    section = key;
    group = detail;
    bookEntries = [];
    loadBooks();
    limit = 48;
    $('search').value = '';
    document.querySelector('main').scrollTop = 0;
    render();
}
function navigation() {
    const n = rows.filter(fresh).length;
    for (const [bar, keys] of [
        ['nav', Object.keys(sections).slice(0, -1)],
        ['bottom', Object.keys(sections).slice(0, -1)],
    ]) {
        $(bar).replaceChildren(
            ...keys.map((k) => {
                const [label, symbol] = sections[k];
                const btn = button(
                    bar === 'bottom' ? { books: 'Книга', devices: 'Устройства' }[k] || label : label,
                    () => choose(k),
                    symbol,
                );
                if (k === section || (k === 'extra' && !keys.includes(section))) btn.classList.add('active');
                if (k === 'fresh' && n) {
                    btn.classList.add('new');
                    btn.append(node('b', n));
                }
                return btn;
            }),
        );
    }
}
function card(d) {
    const el = node('article', '', 'card' + (d.online ? ' online' : ''));
    const open = button('Подключиться к ' + d.name, () => launch(d));
    open.className = 'peer';
    open.replaceChildren();
    const id = node('strong', format(d.id)),
        dot = node('span', '', 'dot');
    dot.title = !d.row ? 'Статус неизвестен' : d.online ? 'В сети' : 'Не в сети';
    id.prepend(dot);
    const info = node('div', '', 'info'),
        name = node('span', d.name);
    const os = node(
        'i',
        '',
        'ri-' +
            ({
                windows: 'windows-fill',
                macos: 'apple-fill',
                android: 'android-fill',
                linux: 'ubuntu-fill',
                ios: 'apple-fill',
            }[d.platform] || 'computer-line'),
    );
    name.append(
        node(
            'small',
            group && section === 'groups'
                ? group.name
                : d.primary || (d.row ? 'Без организации' : group?.name),
        ),
    );
    info.append(os, name);
    open.append(id, info);
    const actions = node('div', '', 'actions');
    if (d.key) {
        const key = button('Подключиться с паролем с сервера', () => unlock(d), 'key-2', true);
        key.className = 'key';
        actions.append(key);
    }
    const context = () =>
        options(d.name, [
            ['Подключиться', () => launch(d), 'computer'],
            ...(d.row && canEdit
                ? [
                      ['Изменить псевдоним', () => editDevice(d, 'alias'), 'edit'],
                      ['Назначить организацию', () => editDevice(d, 'organization'), 'building'],
                  ]
                : []),
            ...(d.row
                ? [
                      [
                          fav.has(d.row) ? 'Убрать из избранного' : 'В избранное',
                          () => {
                              if (!fav.delete(d.row)) fav.add(d.row);
                              save('favorites', [...fav]);
                              render();
                          },
                          'star',
                      ],
                  ]
                : []),
            [
                'Копировать ID',
                async () => {
                    try {
                        await navigator.clipboard.writeText(d.id);
                        notify('ID скопирован');
                    } catch {
                        notify('Не удалось скопировать ID');
                    }
                },
                'file-copy',
            ],
            ...(d.row
                ? [
                      [
                          'Открыть устройство в веб-панели',
                          () => window.open('/devices/' + d.row, '_blank', 'noopener'),
                          'external-link',
                      ],
                  ]
                : []),
        ]);
    actions.append(button('Действия', context, 'more', true));
    el.oncontextmenu = (e) => {
        e.preventDefault();
        context();
    };
    el.append(open, actions);
    return el;
}
function render() {
    navigation();
    const directory = ['groups', 'people', 'books'].includes(section),
        listing = directory && !group;
    const entries = (d) => (section === 'people' ? (d.owner ? [d.owner] : []) : d.groups);
    const q = lower($('search').value.trim()),
        matches = (s) => lower(s).includes(q);
    $('title').textContent = sections[section][0];
    $('filter').replaceChildren();
    $('search').placeholder = listing
        ? section === 'books'
            ? 'Поиск книг'
            : section === 'people'
              ? 'Поиск сотрудников'
              : 'Название или ИНН'
        : 'Поиск устройств';
    if (group) $('filter').append(button(group.name, () => choose(section), 'arrow-left'));
    let data = [];
    if (section === 'books' && listing) {
        data = [
            ...(canBooks ? bookList : []),
            { id: 'favorites', name: 'Избранное', count: rows.filter((d) => fav.has(d.row)).length },
        ].filter((b) => matches(b.name));
    } else if (listing) {
        const map = new Map();
        for (const d of rows)
            for (const item of entries(d)) {
                if (!map.has(item.id)) map.set(item.id, { ...item, count: 0 });
                map.get(item.id).count++;
            }
        data = [...map.values()]
            .filter((g) => matches(g.name) || matches(g.inn))
            .sort((a, b) => a.name.localeCompare(b.name, 'ru'));
    } else {
        let source = rows;
        if (section === 'books' && group.id !== 'favorites') {
            const visible = new Map(rows.map((d) => [d.id, d]));
            source = canBooks
                ? bookEntries.map((entry) => {
                      const device = visible.get(entry.id);
                      return {
                          groups: [],
                          ...device,
                          id: entry.id,
                          name: entry.alias || device?.name || entry.hostname || entry.id,
                          platform: device?.platform || entry.platform,
                      };
                  })
                : [];
        }
        data = source.filter(
            (d) =>
                (!group || section === 'books' || entries(d).some((g) => g.id === group.id)) &&
                (section !== 'fresh' || fresh(d)) &&
                (group?.id !== 'favorites' || fav.has(d.row)) &&
                (section !== 'recent' || recent.includes(d.row)) &&
                (matches(d.name) ||
                    matches(d.id) ||
                    matches(format(d.id)) ||
                    d.groups.some((g) => matches(g.name) || matches(g.inn))),
        );
        data.sort((a, b) =>
            section === 'fresh'
                ? b.created - a.created
                : section === 'recent'
                  ? recent.indexOf(a.row) - recent.indexOf(b.row)
                  : Number(b.online) - Number(a.online) || a.name.localeCompare(b.name, 'ru'),
        );
    }
    $('count').textContent = data.length;
    $('grid').replaceChildren(
        ...data.slice(0, limit).map((d) => {
            if (!listing) return card(d);
            const item = button(d.name + ' · ' + d.count, () => choose(section, d), sections[section][1]);
            item.className = 'card directory';
            return item;
        }),
    );
    if (section === 'books' && bookError) $('filter').append(node('small', bookError));
    if (!data.length)
        $('grid').append(node('small', loading ? 'Загрузка…' : q ? 'Ничего не найдено' : 'Здесь пока пусто'));
    $('more').hidden = data.length <= limit;
}
async function refresh() {
    if (loading) return;
    loading = true;
    $('refresh').disabled = true;
    try {
        let after = 0;
        const devices = [];
        do {
            const response = await fetch('/web/devices?after=' + after, {
                headers: { Accept: 'application/json' },
                cache: 'no-store',
                redirect: 'error',
            });
            if ([401, 403, 419].includes(response.status)) {
                location.reload();
                return;
            }
            if (!response.ok) throw Error();
            const page = await response.json();
            if (String(page.account) !== account) {
                location.reload();
                return;
            }
            devices.push(...page.devices);
            canReveal = page.canReveal;
            canEdit = page.canEdit;
            canBooks = page.canBooks;
            offset = page.now - Date.now() / 1000;
            after = page.after;
        } while (after);
        rows = devices;
        if (section === 'books') await loadBooks();
        $('health').textContent = 'Сервер доступен';
        $('health').className = 'online';
    } catch {
        rows = [];
        bookVersion++;
        bookList = [];
        bookEntries = [];
        canBooks = canEdit = false;
        canReveal = false;
        $('health').textContent = 'Ошибка загрузки';
        $('health').className = '';
        notify('Не удалось обновить список устройств');
    } finally {
        loading = false;
        $('refresh').disabled = false;
        render();
    }
}
$('refresh').onclick = refresh;
$('search').oninput = () => {
    limit = 48;
    render();
};
$('more').onclick = () => {
    limit += 48;
    render();
};
$('layout').onclick = () => {
    const list = $('grid').classList.toggle('list');
    $('layout').replaceChildren(node('i', '', list ? 'ri-grid-line' : 'ri-list-check'));
    $('layout').title = list ? 'Показать карточками' : 'Показать списком';
};

let active = null;
function show(id = null) {
    $('toast').hidden = true;
    active = id;
    $('home').hidden = id !== null;
    $('sessions').hidden = id === null;
    const tab = button('Главная', () => show(), 'home-4');
    if (!id) tab.className = 'active';
    $('tabs').replaceChildren(tab);
    for (const [key, frame] of frames) {
        frame.hidden = key !== id;
        const item = node('div', '', key === id ? 'active' : '');
        item.append(
            button(frame.title, () => show(key)),
            button('Закрыть', () => closeSession(key), 'close', true),
        );
        $('tabs').append(item);
        if (!frame.hidden) frame.focus();
    }
    $('windows').lastElementChild.textContent = frames.size;
    $('windows').lastElementChild.hidden = !frames.size;
    $('tabs').querySelector('.active')?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
}
function closeSession(key) {
    const child = frames.get(key).contentWindow;
    if (child?.statusDeskClose) {
        show(key);
        child.statusDeskClose(() => removeSession(key));
        return;
    }
    if (!confirm('Закрыть окно подключения «' + frames.get(key).title + '»?')) return;
    removeSession(key);
}
function removeSession(key) {
    frames.get(key).remove();
    frames.delete(key);
    show(active === key ? null : active);
    if (!active) refresh();
}
window.addEventListener('message', (event) => {
    if (event.origin !== location.origin || event.data !== 'statusdesk:disconnected') return;
    for (const [key, frame] of frames)
        if (event.source === frame.contentWindow) {
            removeSession(key);
            return;
        }
});
document.querySelector('header .avatar').onclick = (e) => {
    e.preventDefault();
    choose('extra');
};
$('brand').onclick = () => show();
$('windows').onclick = () =>
    options('Окна', [
        ['Главная', () => show(), 'home-4'],
        ...[...frames].map(([key, f]) => [f.title, () => show(key), 'computer']),
        ...(active ? [['Закрыть текущее окно', () => closeSession(active), 'close']] : []),
    ]);
let choosing = false;
async function launch(d, vault = false) {
    if (d.platform === 'ios') return notify('Это устройство не принимает подключения');
    if (frames.has(d.id)) return show(d.id);
    if (choosing) return;
    choosing = true;
    const suggestion = section === 'groups' ? group?.id : null;
    let selected = null;
    try {
        const reply = await fetch('/web/choices/' + encodeURIComponent(d.id), {
            headers: { Accept: 'application/json' },
            cache: 'no-store',
            redirect: 'error',
        });
        if (reply.ok) {
            const { groups } = await reply.json();
            if (groups.length === 1) selected = groups[0].id;
            if (groups.length > 1) {
                selected = await pickOrganization(d.name, groups, suggestion);
                if (selected === undefined) return;
            }
        } else if (reply.status !== 404 || d.row) {
            throw Error();
        }
    } catch {
        notify('Не удалось проверить организации. Обновите список устройств.');
        return;
    } finally {
        choosing = false;
    }
    const frame = node('iframe');
    frame.title = d.name;
    const query = new URLSearchParams({ id: d.id, workspace: '1' });
    frame.dataset.peer = d.id;
    if (selected) frame.dataset.organization = selected;
    if (vault) query.set('vault', d.row);
    frame.src = '/webclient?' + query;
    frame.allow = 'fullscreen; clipboard-read; clipboard-write; microphone';
    frame.allowFullscreen = true;
    frames.set(d.id, frame);
    $('sessions').append(frame);
    show(d.id);
    if (d.row) {
        recent = [d.row, ...recent.filter((id) => id !== d.row)].slice(0, 100);
        save('recent', recent);
        render();
    }
}
function pickOrganization(name, groups, suggestion) {
    const dialog = $('work-picker');
    let selected = groups.find((g) => g.id === suggestion)?.id;
    const list = node('div', '', 'work-list');
    const search = node('input');
    search.type = 'search';
    search.placeholder = 'Найти организацию';
    const accept = button('Подключиться', () => dialog.close('accept'));
    accept.className = 'orange';
    function redraw() {
        accept.disabled = !selected;
        const options = groups
            .filter((g) => lower(g.name).includes(lower(search.value.trim())))
            .sort((a, b) => Number(b.id === suggestion) - Number(a.id === suggestion));
        list.replaceChildren(
            ...options.map((g) => {
                const btn = button(
                    g.name,
                    () => {
                        selected = g.id;
                        redraw();
                    },
                    g.id === selected ? 'radio-button' : 'checkbox-blank-circle',
                );
                btn.setAttribute('aria-pressed', String(g.id === selected));
                if (g.id === selected) btn.className = 'active';
                return btn;
            }),
        );
        if (!options.length) list.append(node('small', 'Ничего не найдено'));
    }
    search.oninput = redraw;
    redraw();
    dialog.replaceChildren(
        node('h2', 'Организация сеанса'),
        node('small', name),
        search,
        list,
        accept,
        button('Не выбирать', () => dialog.close('skip')),
        button('Отмена', () => dialog.close('cancel')),
    );
    dialog.returnValue = 'cancel';
    return new Promise((resolve) => {
        dialog.onclose = () =>
            resolve(
                dialog.returnValue === 'accept' ? selected : dialog.returnValue === 'skip' ? null : undefined,
            );
        dialog.showModal();
    });
}
$('connect').onsubmit = (e) => {
    e.preventDefault();
    const input = e.target.querySelector('input'),
        id = input.value.replace(/\s/g, '');
    if (!/^[a-zA-Z0-9_-]{1,100}$/.test(id)) return notify('Проверьте ID устройства');
    launch(rows.find((d) => d.id === id) || { id, name: id });
    input.value = '';
};
async function webRequest(path, body, method = body ? 'POST' : 'GET') {
    const response = await fetch('/web/' + path, {
        method,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
        },
        body: body ? JSON.stringify(body) : undefined,
        cache: 'no-store',
        redirect: 'error',
        signal: AbortSignal.timeout(12000),
    });
    if (!response.ok) throw Object.assign(Error(), { status: response.status });
    return response.json();
}
async function editDevice(d, mode) {
    const dialog = $('editor'),
        notice = node('p', '', 'sd-error'),
        id = encodeURIComponent(d.id);
    let version = 0;
    const isCurrent = () => dialog.open && dialog.contains(notice);
    function display(title, ...nodes) {
        version++;
        notice.textContent = '';
        const heading = node('h2', title);
        const close = button('×', () => dialog.close());
        close.className = 'sd-x';
        heading.append(close);
        dialog.replaceChildren(heading, node('small', d.name + ' · ' + format(d.id)), ...nodes, notice);
        if (!dialog.open) dialog.showModal();
    }
    function fail(e) {
        notice.textContent =
            {
                403: 'Недостаточно прав',
                404: 'Устройство недоступно',
                422: 'Проверьте данные. Возможно, организация уже существует.',
                429: 'Повторите попытку позже.',
            }[e.status] || 'Не удалось выполнить запрос';
    }
    function submit(text, fn) {
        const b = button(text, async () => {
            b.disabled = true;
            try {
                await fn();
                if (isCurrent()) dialog.close();
                notify('Сохранено');
                await refresh();
            } catch (e) {
                fail(e);
            } finally {
                b.disabled = false;
            }
        });
        b.className = 'sd-primary';
        return b;
    }
    if (mode === 'alias') {
        const alias = node('input');
        alias.placeholder = 'Псевдоним устройства';
        alias.maxLength = 255;
        alias.value = d.alias || '';
        const save = submit('Сохранить', () =>
            webRequest('devices/' + id + '/alias', { alias: alias.value.trim() }, 'PUT'),
        );
        alias.onkeydown = (e) => {
            if (e.key === 'Enter' && !e.isComposing) save.click();
        };
        display('Изменить псевдоним', alias, save);
        alias.select();
        return;
    }
    display('Назначить организацию', node('p', 'Загрузка…'));
    try {
        const state = await webRequest('organizations/' + id + '?pageSize=1');
        if (!isCurrent()) return;
        const job = { keys: { peer: d.id }, state };
        function confirmChoice(job, g) {
            const request_id = crypto.randomUUID();
            display(
                'Назначить организацию',
                node('strong', g.name),
                node(
                    'p',
                    state.bindings.length
                        ? 'Организация будет добавлена для учёта времени. Основная организация сохранится.'
                        : 'Устройство станет основным устройством организации.',
                ),
                submit('Назначить', () =>
                    webRequest('devices/' + id + '/organization', { group_id: g.id, request_id }),
                ),
                button('Назад', open),
            );
        }
        function open() {
            window.statusDeskCatalog({
                job,
                api: webRequest,
                display,
                notice,
                fail,
                getVersion: () => version,
                isCurrent,
                picker: () => dialog.close(),
                confirmChoice,
            });
        }
        open();
    } catch (e) {
        fail(e);
    }
}
async function post(path, payload) {
    const res = await fetch(path, {
        method: 'POST',
        redirect: 'error',
        cache: 'no-store',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
        },
        body: JSON.stringify(payload),
    });
    const data = await res.json();
    if (!res.ok) throw Object.assign(Error(), { status: res.status, methods: data.error?.methods });
    return data;
}
const auth = $('auth'),
    verify = $('verify'),
    password = verify.querySelector('input'),
    remember = verify.querySelector('[type=checkbox]');
let pending = null;
const check = (d) => post('/devices/' + d.row + '/saved-password/connect', { check: true });
async function unlock(d) {
    if (!canReveal) return notify('У текущего пользователя нет доступа к сохранённым паролям');
    if (frames.has(d.id)) return show(d.id);
    try {
        await check(d);
        launch(d, true);
    } catch (e) {
        if (e.status !== 428) return notify('Не удалось подтвердить доступ');
        pending = { device: d };
        verify.reset();
        verify.querySelector('p').textContent = '';
        password.hidden = verify.querySelector('.orange').hidden = !e.methods.includes('password');
        $('sso').hidden = !e.methods.includes('oidc');
        auth.showModal();
        if (!password.hidden) password.focus();
    }
}
auth.onclose = () => {
    pending = null;
    verify.reset();
};
$('cancel').onclick = () => auth.close();
async function verifyIdentity(method) {
    const job = pending;
    if (!job || job.busy) return;
    job.busy = true;
    const error = verify.querySelector('p');
    error.textContent = 'Подтверждение…';
    try {
        const args = { method, remember_until_end_of_day: remember.checked };
        if (method === 'password') {
            args.password = password.value;
            password.value = '';
        }
        const result = post('/password-confirmations', args);
        delete args.password;
        const reply = await result;
        if (job !== pending) return;
        if (method === 'oidc') {
            const url = new URL(reply.browser_url);
            if (url.origin !== location.origin) throw Error();
            const link = node('a', 'Продолжить через SSO ↗');
            link.href = url.href;
            link.target = '_blank';
            link.rel = 'noopener';
            error.replaceChildren(link);
            let done = false;
            for (let i = 0; i < 90; i++) {
                await new Promise((resolve) => setTimeout(resolve, 2000));
                if (job !== pending) return;
                const poll = await post('/password-confirmations/oidc/result', {
                    challenge_id: reply.challenge_id,
                });
                if (poll.ok) {
                    done = true;
                    break;
                }
            }
            if (!done) throw Error();
        }
        await check(job.device);
        if (job === pending) {
            auth.close();
            launch(job.device, true);
        }
    } catch (e) {
        if (job === pending)
            error.textContent =
                e.status === 429
                    ? 'Слишком много попыток. Попробуйте позже.'
                    : 'Не удалось подтвердить личность или доступ';
    } finally {
        job.busy = false;
    }
}
verify.onsubmit = (e) => {
    e.preventDefault();
    verifyIdentity('password');
};
$('sso').onclick = () => verifyIdentity('oidc');
show();
refresh().finally(() => $('startup')?.remove());
render();
setInterval(() => {
    if (!document.hidden && !active && !$('menu').open && !auth.open) refresh();
}, 60000);
