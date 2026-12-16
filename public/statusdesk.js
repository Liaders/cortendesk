'use strict';
const $ = (id) => document.getElementById(id);
const account = document.body.dataset.account;
const sections = {
    books: ['Адресная книга', 'contacts-book'],
    groups: ['Организации', 'building-4'],
    people: ['Коллеги', 'team'],
    fresh: ['Новые', 'sparkling'],
    recent: ['Недавние', 'history'],
    devices: ['Доступные устройства', 'computer'],
    favorites: ['Избранное', 'star'],
};
let section,
    group = null,
    rows = [],
    limit = 48,
    loading = false,
    canReveal = false,
    canEdit = false,
    canBooks = false,
    canWriteBooks = false,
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
    d.created && d.created <= offset + Date.now() / 1000 && d.created > offset + Date.now() / 1000 - 86400;
let bookList = [],
    bookEntries = [],
    bookVersion = 0,
    bookError = '';
async function loadBooks(refreshList = true) {
    const request = ++bookVersion;
    bookError = '';
    if (section !== 'books') return;
    if (!canBooks) {
        group = null;
        bookList = bookEntries = [];
        return;
    }
    try {
        if (refreshList) {
            const result = await webRequest('books');
            if (request !== bookVersion) return;
            bookList = result.books;
            group = bookList.find((b) => b.id === group?.id) ?? bookList.find((b) => b.is_personal) ?? null;
            if (!group) {
                bookEntries = [];
                bookError = 'Личная адресная книга недоступна';
            }
        }
        if (group) {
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
        if (refreshList) {
            bookList = [];
            group = null;
        }
        bookEntries = [];
        bookError = 'Не удалось загрузить адресную книгу';
    }
    if (request === bookVersion) render();
}

const keys = Object.keys(sections);
const savedOrder = read('tab-order');
let order = [...new Set([...savedOrder.filter((k) => keys.includes(k)), ...keys])];
const savedTabs = read('visible-tabs').filter((k) => keys.includes(k));
let visible = new Set(savedTabs.length ? savedTabs : keys.slice(0, 4));
function initialTab() {
    return visible.has('groups') ? 'groups' : order.find((k) => visible.has(k));
}
section = initialTab();
const tablet = matchMedia('(max-width: 1190px)');
function panel() {
    const collapsed = read('collapsed')[0] ?? tablet.matches;
    $('home').classList.toggle('collapsed', collapsed);
    sizeDirectory();
    const label = collapsed ? 'Развернуть панель' : 'Свернуть панель';
    $('collapse').replaceChildren(
        icon(collapsed ? 'arrow-right-double' : 'arrow-left-double'),
        node('span', label),
    );
    $('collapse').title = label;
    $('collapse').setAttribute('aria-label', label);
    $('collapse').setAttribute('aria-expanded', String(!collapsed));
}
function directoryResizer() {
    const handle = $('directory-resize'),
        widths = {},
        min = 168,
        initial = 216;
    let key, max, current, drag;
    function update() {
        if (section !== 'groups' && section !== 'people') return;
        const sidebar = $('home').classList.contains('collapsed') ? 68 : 218;
        max = Math.max(initial, Math.min(560, window.innerWidth - sidebar - 320));
        key = 'width-' + section;
        if (!(key in widths)) {
            const saved = read(key)[0];
            widths[key] = Number.isFinite(saved) ? saved : initial;
        }
        current = Math.round(Math.max(min, Math.min(max, widths[key])));
        $('home').style.setProperty('--directory-width', current + 'px');
        handle.setAttribute('aria-valuenow', String(current));
        handle.setAttribute('aria-valuemin', String(min));
        handle.setAttribute('aria-valuemax', String(max));
    }
    function change(value, persist = true) {
        widths[key] = Math.max(min, Math.min(max, value));
        update();
        if (persist) save(key, [current]);
    }
    handle.onpointerdown = (e) => {
        if (e.button !== 0 || !e.isPrimary) return;
        handle.setPointerCapture(e.pointerId);
        drag = { id: e.pointerId, x: e.clientX, width: current, key };
        handle.classList.add('moving');
    };
    handle.onpointermove = (e) => {
        if (drag?.id === e.pointerId && key === drag.key) change(drag.width + e.clientX - drag.x, false);
    };
    handle.onlostpointercapture = (e) => {
        if (drag?.id !== e.pointerId) return;
        if (key === drag.key) save(key, [current]);
        drag = null;
        handle.classList.remove('moving');
    };
    handle.ondblclick = () => change(initial);
    handle.onkeydown = (e) => {
        const step = e.shiftKey ? 32 : 8;
        const value = {
            ArrowLeft: current - step,
            ArrowRight: current + step,
            Home: min,
            End: max,
            Enter: initial,
        }[e.key];
        if (typeof value === 'number') {
            e.preventDefault();
            change(value);
        }
    };
    return update;
}
const sizeDirectory = directoryResizer();
window.addEventListener('resize', sizeDirectory);
tablet.addEventListener('change', panel);
$('collapse').onclick = () => {
    save('collapsed', [!$('home').classList.contains('collapsed')]);
    panel();
};
panel();
function preferences() {
    const dialog = $('preferences'),
        list = $('order'),
        enabled = new Set(visible);
    const draft = [...order];
    function move(from, to) {
        draft.splice(to, 0, draft.splice(from, 1)[0]);
        draw();
    }
    function draw() {
        list.replaceChildren(
            ...draft.map((k, index) => {
                const row = node('div'),
                    label = node('label'),
                    box = node('input');
                box.type = 'checkbox';
                box.checked = enabled.has(k);
                box.onchange = () => {
                    if (box.checked) enabled.add(k);
                    else enabled.delete(k);
                    guard();
                };
                label.append(box, sections[k][0]);
                const handle = node('i', '', 'ri-draggable');
                handle.onpointerdown = (e) => {
                    if (!e.isPrimary || e.button !== 0) return;
                    handle.setPointerCapture(e.pointerId);
                    const bounds = [...list.children].map((el) => el.getBoundingClientRect());
                    let target = index;
                    handle.onpointermove = (event) => {
                        target = bounds.findIndex((b) => event.clientY < b.bottom);
                        if (target < 0) target = draft.length - 1;
                        for (const [i, el] of [...list.children].entries()) {
                            el.classList.toggle('before', i === target && target < index);
                            el.classList.toggle('after', i === target && target > index);
                        }
                    };
                    handle.onpointerup = () => move(index, target);
                    handle.onpointercancel = draw;
                };
                row.append(handle, label);
                for (const step of [-1, 1]) {
                    const dest = index + step;
                    const arrow = button(
                        (step < 0 ? 'Выше: ' : 'Ниже: ') + sections[k][0],
                        () => {
                            move(index, dest);
                            list.children[dest].querySelector('input').focus();
                        },
                        step < 0 ? 'arrow-up-s' : 'arrow-down-s',
                        true,
                    );
                    arrow.disabled = dest < 0 || dest >= draft.length;
                    row.append(arrow);
                }
                return row;
            }),
        );
        guard();
    }
    function guard() {
        for (const box of list.querySelectorAll('input')) box.disabled = box.checked && enabled.size === 1;
    }
    draw();
    dialog.returnValue = 'cancel';
    dialog.onclose = () => {
        if (dialog.returnValue !== 'save') return;
        order = draft;
        visible = enabled;
        save('visible-tabs', [...enabled]);
        save('tab-order', order);
        if (!visible.has(section)) choose(initialTab());
        else navigation();
    };
    dialog.showModal();
}
$('customize').onclick = preferences;
function choose(key, detail = null) {
    if (key !== section || !detail) {
        $('find-group').value = '';
        $('entries').scrollTop = 0;
    }
    selectedPeer = null;
    section = key;
    sizeDirectory();
    group = detail;
    bookEntries = [];
    loadBooks(!detail);
    limit = 48;
    $('search').value = '';
    $('home').classList.remove('searching');
    $('toggle-search').setAttribute('aria-expanded', 'false');
    $('results').scrollTop = 0;
    render();
}
function navigation() {
    const n = rows.filter(fresh).length;
    $('nav').replaceChildren(
        ...order
            .filter((k) => visible.has(k))
            .map((k) => {
                const [label, symbol] = sections[k];
                const btn = button(label, () => choose(k), symbol, true);
                btn.dataset.tab = k;
                btn.append(node('span', label));
                if (k === section) {
                    btn.classList.add('active');
                    btn.setAttribute('aria-current', 'page');
                }
                if (k === 'fresh' && n) {
                    btn.classList.add('new');
                    btn.append(node('b', n));
                }
                return btn;
            }),
    );
}
// Match Flutter str2color: only the low 24 bits survive the final mask.
function identityColor(value, opacity = '7f') {
    let hash = 0;
    for (let i = 0; i < value.length; i++) hash = (Math.imul(hash, 31) + value.charCodeAt(i)) | 0;
    return '#' + (hash & 0xff7fff).toString(16).padStart(6, '0') + opacity;
}
const relativeTime = new Intl.RelativeTimeFormat('ru');
function deviceDetails(d) {
    const details = node('div', '', 'fresh-details');
    const names = d.groups.map((g) => g.name);
    const org = names.length > 1 ? 'Несколько организаций' : names[0] || d.primary;
    const label = node('span', org || 'Без организации');
    label.title = names.join(', ') || label.textContent;
    if (!org) details.classList.add('unassigned');
    const minutes = Math.floor((offset + Date.now() / 1000 - d.created) / 60);
    const text =
        minutes < 1
            ? 'Только что'
            : minutes < 60
              ? relativeTime.format(-minutes, 'minute')
              : relativeTime.format(-Math.floor(minutes / 60), 'hour');
    const age = node('time', text);
    age.dateTime = new Date(d.created * 1000).toISOString();
    age.title = new Date(d.created * 1000).toLocaleString('ru');
    details.append(label, icon('building-4'), age);
    return details;
}
async function addToBook(d) {
    try {
        const books = (await webRequest('books')).books.filter((b) => b.writable);
        if (!books.length) return notify('Нет доступных для записи адресных книг');
        options(
            'Добавить в адресную книгу',
            books.map((b) => [
                b.name,
                async () => {
                    try {
                        const result = await webRequest('books/' + b.id + '/devices/' + d.row, null, 'PUT');
                        notify(
                            result.added
                                ? 'Устройство добавлено в книгу «' + b.name + '»'
                                : 'Устройство уже есть в этой книге',
                        );
                        if (section === 'books') loadBooks();
                    } catch {
                        notify('Не удалось добавить устройство в книгу');
                    }
                },
                'contacts-book',
            ]),
        );
    } catch {
        notify('Не удалось загрузить адресные книги');
    }
}
function removeFromBook(d, book) {
    options('Удалить «' + d.name + '» из книги «' + book.name + '»?', [
        [
            'Удалить из адресной книги',
            async () => {
                try {
                    await webRequest('books/' + book.id + '/entries/' + d.entry, null, 'DELETE');
                    if (section === 'books') await loadBooks();
                    notify('Запись удалена из адресной книги');
                } catch {
                    notify('Не удалось удалить запись из книги');
                }
            },
            'delete-bin',
        ],
    ]);
}
let selectedPeer = null;
function selectPeer(el) {
    const previous = $('grid').querySelector('.selected');
    if (previous) {
        previous.classList.remove('selected');
        previous.querySelector('.peer').setAttribute('aria-expanded', 'false');
        previous.querySelector('.start-peer').hidden = true;
    }
    selectedPeer = el === previous ? null : el.dataset.id;
    if (!selectedPeer) return;
    el.classList.add('selected');
    el.querySelector('.peer').setAttribute('aria-expanded', 'true');
    el.querySelector('.start-peer').hidden = false;
    el.scrollIntoView({ block: 'nearest' });
}
function card(d) {
    const el = node('article', '', 'card' + (d.online ? ' online' : ''));
    el.dataset.id = d.id;
    const selected = selectedPeer === d.id;
    el.classList.toggle('selected', selected);
    const open = button('Выбрать ' + d.name, () => selectPeer(el));
    open.setAttribute('aria-expanded', String(selected));
    open.className = 'peer';
    open.replaceChildren();
    const id = node('strong', d.name || format(d.id)),
        dot = node('span', '', 'dot');
    dot.title = !d.row ? 'Статус неизвестен' : d.online ? 'В сети' : 'Не в сети';
    id.prepend(dot);
    const info = node('div', '', 'info');
    const platform = { 'mac os': 'macos', mac: 'macos' }[d.platform] || d.platform;
    const platformName = {
        windows: 'Windows',
        macos: 'Mac OS',
        linux: 'Linux',
        android: 'Android',
        ios: 'iOS',
    }[platform];
    const os = icon('computer');
    if (platformName) os.className = 'platform ' + platform;
    os.style.backgroundColor = identityColor(d.id + (platformName || ''));
    os.title = platformName || 'Устройство';
    info.append(id, node('small', format(d.id)));
    open.append(os, info);
    open.title = [d.name, format(d.id), section === 'groups' && group ? group.name : d.primary]
        .filter(Boolean)
        .join(' · ');
    const actions = node('div', '', 'actions');
    if (d.key) {
        const key = button('Подключиться с паролем с сервера', () => unlock(d), 'key-2', true);
        key.className = 'key';
        actions.append(key);
    }
    const context = () =>
        options(d.name, [
            ['Подключиться', () => launch(d), 'computer'],
            ...(d.entry && group?.writable
                ? [['Удалить из адресной книги', () => removeFromBook(d, group), 'delete-bin']]
                : []),
            ...(d.row && canWriteBooks && !d.entry
                ? [['Добавить в адресную книгу', () => addToBook(d), 'contacts-book']]
                : []),
            ...(d.row && canEdit
                ? [
                      ['Изменить псевдоним', () => editDevice(d, 'alias'), 'edit'],
                      ['Назначить организацию', () => editDevice(d, 'organization'), 'building-4'],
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
    actions.append(button('Действия', context, 'more-2', true));
    el.oncontextmenu = (e) => {
        e.preventDefault();
        context();
    };
    const line = node('div', '', 'peer-line');
    line.append(open, actions);
    const connect = button('Подключиться', () => launch(d), 'arrow-right');
    connect.className = 'orange start-peer';
    connect.hidden = !selected;
    el.append(line);
    if (section === 'fresh') el.append(deviceDetails(d));
    el.append(connect);
    return el;
}
$('switch-book').onclick = () =>
    options(
        'Адресные книги',
        bookList.map((b) => [b.name, () => choose('books', b), 'contacts-book']),
    );
function render(devicesOnly = false) {
    if (!devicesOnly) navigation();
    const directory = ['groups', 'people'].includes(section);
    const switcher = $('switch-book');
    switcher.hidden = section !== 'books' || !canBooks || !bookList.some((b) => !b.is_personal);
    switcher.querySelector('span').textContent = group?.name || 'Выбрать адресную книгу';
    $('directory').hidden = !directory;
    const entries = (d) => (section === 'people' ? (d.owner ? [d.owner] : []) : d.groups);
    const q = lower($('search').value.trim()),
        matches = (s) => lower(s).includes(q);
    const term = lower($('find-group').value.trim());
    const matchGroup = (g) => lower(g.name).includes(term) || lower(g.inn).includes(term);
    if (directory && !devicesOnly) {
        const placeholder = { groups: 'Название или ИНН', people: 'Поиск сотрудников' }[section];
        $('find-group').placeholder = placeholder;
        $('find-group').setAttribute('aria-label', placeholder);
        const map = new Map();
        for (const d of rows)
            for (const entry of entries(d)) {
                if (!map.has(entry.id)) map.set(entry.id, { ...entry, count: 0 });
                map.get(entry.id).count++;
            }
        const items = [...map.values()].sort((a, b) => a.name.localeCompare(b.name, 'ru'));
        if (group) group = items.find((g) => g.id === group.id) ?? null;
        const buttons = items.filter(matchGroup).map((item) => {
            const btn = button(
                item.name,
                () => choose(section, group?.id === item.id ? null : item),
                sections[section][1],
                true,
            );
            btn.className = 'directory';
            if (section === 'people') {
                const avatar = node('span', item.name.trim().charAt(0).toUpperCase(), 'initial');
                avatar.style.backgroundColor = identityColor(item.name, 'a0');
                btn.replaceChildren(avatar);
            }
            btn.setAttribute('aria-pressed', String(group?.id === item.id));
            btn.append(node('span', item.name));
            if (section === 'people' && String(item.id) === account) btn.append(node('em', 'Я'));
            btn.append(node('small', item.count));
            return btn;
        });

        if (!buttons.length) buttons.push(node('small', loading ? 'Загрузка…' : 'Нет результатов'));
        $('entries').replaceChildren(...buttons);
    }
    const drill = section === 'groups' || section === 'people';
    $('home').dataset.step = drill ? (group ? 'devices' : 'directory') : '';
    $('back-group').querySelector('span').textContent = group?.name || '';
    $('title').textContent = group?.name || sections[section][0];
    let data = [];
    if (section !== 'books' || group) {
        let source = rows;
        if (section === 'books') {
            const visible = new Map(rows.map((d) => [d.id, d]));
            source = canBooks
                ? bookEntries.map((entry) => {
                      const device = visible.get(entry.id);
                      return {
                          groups: [],
                          ...device,
                          entry: entry.entry,
                          id: entry.id,
                          name: entry.alias || device?.name || entry.hostname || entry.id,
                          platform: device?.platform || entry.platform,
                      };
                  })
                : [];
        }
        data = source.filter(
            (d) =>
                (!directory || entries(d).some((g) => (group ? g.id === group.id : matchGroup(g)))) &&
                (section !== 'fresh' || fresh(d)) &&
                (section !== 'favorites' || fav.has(d.row)) &&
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
    $('summary').textContent = data.length
        ? data.filter((d) => d.online).length + ' в сети из ' + data.length
        : '';
    const page = data.slice(0, limit);
    if (!page.some((d) => d.id === selectedPeer)) selectedPeer = null;
    $('grid').replaceChildren(...page.map(card));
    if (!data.length)
        $('grid').append(
            node(
                'small',
                loading
                    ? 'Загрузка…'
                    : section === 'books' && (bookError || !group)
                      ? bookError ||
                        (!canBooks
                            ? 'Нет доступа к адресной книге'
                            : !bookList.length
                              ? 'Загрузка…'
                              : 'Личная адресная книга недоступна')
                      : q || term
                        ? 'Ничего не найдено'
                        : 'Здесь пока пусто',
            ),
        );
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
            canWriteBooks = page.canWriteBooks;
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
        if (section === 'books') group = null;
        canWriteBooks = canBooks = canEdit = false;
        canReveal = false;
        $('health').textContent = 'Ошибка загрузки';
        $('health').className = '';
        notify('Не удалось обновить список устройств');
    } finally {
        $('health').title = $('health').textContent;
        loading = false;
        $('refresh').disabled = false;
        render();
    }
}
$('refresh').onclick = refresh;
$('search').oninput = () => {
    limit = 48;
    $('results').scrollTop = 0;
    if ($('search').value) {
        $('home').classList.add('searching');
        $('toggle-search').setAttribute('aria-expanded', 'true');
    }
    render(true);
};
$('more').onclick = () => {
    limit += 48;
    render(true);
};
$('find-group').oninput = () => {
    selectedPeer = null;
    if (group) bookVersion++;
    group = null;
    bookEntries = [];
    limit = 48;
    $('entries').scrollTop = $('results').scrollTop = 0;
    render();
};
function setView(list) {
    $('grid').classList.toggle('list', list);
    $('list-view').setAttribute('aria-pressed', String(list));
    $('grid-view').setAttribute('aria-pressed', String(!list));
}
setView(read('list')[0] ?? true);
for (const list of [true, false]) {
    $(list ? 'list-view' : 'grid-view').onclick = () => {
        save('list', [list]);
        setView(list);
    };
}
$('back-group').onclick = () => {
    const scroll = $('entries').scrollTop;
    const term = $('find-group').value;
    choose(section);
    $('find-group').value = term;
    render();
    $('entries').scrollTop = scroll;
};
$('clear-id').onclick = () => {
    const input = $('connect').querySelector('input');
    input.value = '';
    input.focus();
};
$('toggle-search').onclick = () => {
    if ($('home').dataset.step === 'directory') return $('find-group').focus();
    const open = $('home').classList.toggle('searching');
    $('toggle-search').setAttribute('aria-expanded', String(open));
    if (open) $('search').focus();
    else {
        $('search').value = '';
        render();
    }
};
$('connection').onclick = () => $('connect').querySelector('input').focus();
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
    for (const id of ['windows', 'switch-session']) {
        $(id).lastElementChild.textContent = frames.size;
        $(id).lastElementChild.hidden = !frames.size;
    }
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
function settings() {
    options('Настройки', [
        ['Настроить вкладки', preferences, 'equalizer'],
        ['Профиль', () => location.assign('/account'), 'account-circle'],
        ['Выйти', () => document.querySelector('aside form').requestSubmit(), 'logout-box'],
    ]);
}
for (const id of ['settings', 'account-menu', 'profile']) $(id).onclick = settings;
$('switch-session').onclick = () => $('windows').click();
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
    selectedPeer = null;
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
