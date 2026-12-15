// Loaded only inside the authenticated StatusDesk workspace.
(() => {
    const root = document.getElementById('rd-root');
    const csrf = document.querySelector('meta[name=csrf-token]').content;
    const element = (tag, text = '', cls = '') => {
        const el = document.createElement(tag);
        el.className = cls;
        el.textContent = text;
        return el;
    };
    const button = (text, action, cls = '') => {
        const el = element('button', text, cls);
        el.type = 'button';
        el.onclick = action;
        return el;
    };
    const icon = (name) => element('i', '', 'ri-' + name + '-line');
    const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
    async function api(path, body, method = body ? 'POST' : 'GET') {
        const r = await fetch('/web/' + path, {
            method,
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
            body: body ? JSON.stringify(body) : undefined,
            cache: 'no-store',
            redirect: 'error',
            signal: AbortSignal.timeout(10000),
        });
        if (!r.ok) throw Object.assign(Error(), { status: r.status });
        return r.json();
    }
    let current = null,
        exit = null,
        pinned = true,
        timer,
        version = 0;
    const modal = element('dialog', '', 'sd-dialog');
    const notice = element('p', '', 'sd-error');
    notice.setAttribute('role', 'alert');
    const chip = button('', () => openPicker(), 'sd-org');
    const chipText = element('span');
    chip.append(icon('building'), chipText, icon('arrow-down-s'));
    const mobile = () => root.classList.contains('rd-mobile');
    const grip = button('⌄', () => (mobile() ? openPicker() : expand()), 'sd-grip');
    grip.title = 'Показать панель';
    const pin = button(
        '',
        () => {
            pinned = !pinned;
            updatePin();
            schedule();
        },
        'sd-pin',
    );
    const handle = button('', () => {}, 'sd-handle');
    handle.title = 'Перетащите панель вдоль верхнего края. Двойной щелчок — по центру.';
    handle.append(icon('drag-move-2'));
    let center = 0.5;
    function position() {
        const island = pin.parentElement;
        if (!island || mobile()) return;
        const margin = Math.max(0, (innerWidth - island.offsetWidth) / 2 - 5);
        const offset = Math.min(margin, Math.max(-margin, (center - 0.5) * innerWidth));
        island.style.transform = 'translateX(' + offset + 'px)';
        grip.style.left = innerWidth / 2 + offset + 'px';
    }
    handle.onpointerdown = (e) => {
        const original = pin.parentElement.getBoundingClientRect();
        const dx = original.left + original.width / 2 - e.clientX;
        handle.setPointerCapture(e.pointerId);
        handle.onpointermove = (event) => {
            center = Math.max(0, Math.min(1, (event.clientX + dx) / innerWidth));
            position();
        };
        handle.onlostpointercapture = () => {
            handle.onpointermove = null;
            schedule();
        };
    };
    handle.ondblclick = () => {
        center = 0.5;
        position();
    };
    window.addEventListener('resize', position);
    function updatePin() {
        pin.title = pinned ? 'Открепить панель' : 'Закрепить панель';
        pin.setAttribute('aria-label', pin.title);
        pin.setAttribute('aria-pressed', String(pinned));
        pin.replaceChildren(icon(pinned ? 'pushpin' : 'unpin'));
    }
    function expand() {
        root.classList.remove('sd-folded');
        schedule();
    }
    function schedule() {
        clearTimeout(timer);
        if (pinned || !current || modal.open) return;
        timer = setTimeout(() => {
            if (
                handle.onpointermove ||
                document.querySelector('.rd-pop') ||
                document.getElementById('rd-toolbar').matches(':hover')
            ) {
                schedule();
                return;
            }
            root.classList.add('sd-folded');
        }, 2200);
    }
    function install() {
        const bar = document.getElementById('rd-toolbar'),
            island = bar.querySelector('.rd-tb-island');
        if (!island || pin.isConnected) return;
        for (const img of document.querySelectorAll('.rd-tb-brand img,.rd-logo')) {
            img.src = '/statusdesk-logo.png';
            img.alt = 'StatusDesk';
        }
        island.prepend(handle, pin, chip);
        new ResizeObserver(position).observe(island);
        const disconnect = bar.querySelector('#rd-btn-disconnect');
        disconnect.title = disconnect.textContent;
        disconnect.setAttribute('aria-label', disconnect.title);
        disconnect.replaceChildren(icon('shut-down'));
        root.append(grip, modal);
        bar.onmouseenter = expand;
        bar.onmouseleave = schedule;
        let hoverTimer;
        grip.onmouseenter = () => {
            if (!mobile() && matchMedia('(hover:hover)').matches) hoverTimer = setTimeout(expand, 350);
        };
        grip.onmouseleave = grip.onpointerdown = () => clearTimeout(hoverTimer);
        updatePin();
    }
    window.addEventListener('DOMContentLoaded', install);
    for (const event of ['keydown', 'keyup', 'keypress', 'paste', 'copy', 'cut', 'beforeinput', 'input']) {
        window.addEventListener(
            event,
            (e) => {
                if (modal.open) e.stopImmediatePropagation();
            },
            true,
        );
    }
    modal.onclose = () => {
        version++;
        exit = null;
        schedule();
    };
    function display(title, ...nodes) {
        version++;
        notice.textContent = '';
        const heading = element('h2', title);
        const close = button('×', () => modal.close(), 'sd-x');
        close.title = 'Закрыть';
        heading.append(close);
        modal.replaceChildren(heading, ...nodes, notice);
        if (exit) modal.append(button('Завершить без выбора', finish, 'sd-end'));
        if (!modal.open) modal.showModal();
    }
    function finish() {
        const fn = exit;
        exit = null;
        modal.close();
        fn?.();
    }
    function fail(err) {
        notice.textContent =
            {
                403: 'Недостаточно прав',
                404: 'Сеанс или устройство недоступны',
                409: 'Данные изменились. Обновите список.',
                422: 'Проверьте данные и доступность организации.',
                429: 'Слишком много запросов. Повторите позже.',
            }[err.status] || 'Нет ответа от сервера. Повторите попытку.';
    }
    function paint(job) {
        if (job !== current) return;
        const s = job.state;
        const text =
            s?.group?.name ||
            (s ? 'Назначить организацию' : job.failed ? 'Проверить организацию' : 'Проверяем сеанс…');
        chipText.textContent = text;
        chip.title = text;
        chip.disabled = job.busy;
        root.classList.toggle('sd-missing', !s?.group);
        grip.textContent = s?.group && !mobile() ? '⌄' : text + '  ⌄';
        grip.title = mobile() ? text : 'Показать панель';
        grip.disabled = mobile() && job.busy;
    }
    async function resolve(job, initial = false) {
        for (let attempt = 0; attempt < (initial ? 7 : 1); attempt++) {
            if (job !== current) return;
            try {
                const state = await api('session', job.keys);
                if (job !== current) return;
                if (job.state && job.state.guid !== state.guid) throw Object.assign(Error(), { status: 409 });
                job.state = state;
                job.failed = false;
                return;
            } catch (err) {
                if (!initial || attempt === 6 || err.status !== 404) throw err;
                await wait(Math.min(3000, 350 * 2 ** attempt));
            }
        }
    }
    async function save(job, item, attach = false) {
        if (current !== job || job.busy) return;
        const s = job.state;
        if (!s || (!attach && !s.bindings.some((g) => g.id === item.id))) return;
        job.busy = true;
        paint(job);
        const changing = !!s.group;
        const path = 'session/' + s.guid + (changing ? '/switch' : '');
        notice.textContent = 'Сохранение…';
        try {
            await api(
                path,
                {
                    ...job.keys,
                    group_id: item.id,
                    expected_revision: s.work_group_revision,
                    attach_device_if_needed: attach,
                },
                changing ? 'POST' : 'PUT',
            );
            await resolve(job);
            if (current !== job) return;
            if (job.state.group?.id !== item.id) throw Object.assign(Error(), { status: 409 });
            if (modal.open) finish();
        } catch (err) {
            if (current !== job) return;
            try {
                await resolve(job);
            } catch {
                job.failed = true;
                job.state = null;
            }
            if (!modal.open)
                display(
                    'Организация сеанса',
                    button('Проверить ещё раз', () => openPicker()),
                );
            fail(err);
        } finally {
            job.busy = false;
            paint(job);
        }
    }
    async function start(job, suggestion) {
        try {
            await resolve(job, true);
            if (job !== current) return;
            job.busy = false;
            const item = job.state.groups.find((g) => g.id === suggestion);
            if (job.state.status === 'required' && item) await save(job, item);
        } catch {
            job.failed = true;
        } finally {
            job.busy = false;
            paint(job);
            schedule();
        }
    }
    window.addEventListener('statusdesk:state', ({ detail }) => {
        install();
        if (detail.state !== 'streaming') {
            if (detail.state === 'closed' || detail.state === 'error' || detail.state === 'connecting') {
                current = null;
                modal.close();
                root.classList.remove('sd-folded', 'sd-missing');
            }
            return;
        }
        if (!detail.peer || !detail.session_id || current?.keys.session_id === detail.session_id) return;
        const frame = window.frameElement;
        const suggested = frame?.dataset.peer === detail.peer ? Number(frame.dataset.organization) : null;
        if (frame) delete frame.dataset.organization;
        const job = (current = { keys: { peer: detail.peer, session_id: detail.session_id }, busy: true });
        paint(job);
        start(job, suggested);
    });
    function requestExit(fn) {
        if (current?.busy) {
            display(
                'Проверяем организацию сеанса',
                button('Вернуться к сеансу', () => modal.close()),
                button(
                    'Завершить без ожидания',
                    () => {
                        modal.close();
                        fn();
                    },
                    'sd-end',
                ),
            );
            return;
        }
        if (current && !current.state?.group) {
            exit = fn;
            openPicker();
            return;
        }
        if (confirm('Завершить подключение?')) fn();
    }
    window.statusDeskClose = requestExit;
    window.addEventListener('statusdesk:disconnect', (e) => {
        e.preventDefault();
        requestExit(e.detail);
    });

    async function openPicker() {
        const job = current;
        if (!job || job.busy) return;
        display('Организация сеанса', element('p', 'Обновляем список…'));
        const epoch = version;
        try {
            await resolve(job);
            if (current !== job || epoch !== version) return;
            paint(job);
            picker(job);
        } catch (err) {
            if (current !== job || epoch !== version) return;
            display(
                'Организация сеанса',
                button('Повторить', () => openPicker()),
            );
            fail(err);
        }
    }
    function picker(job) {
        const s = job.state;
        const list = element('div', '', 'sd-list');
        const hint = exit
            ? 'Вы завершаете сеанс без выбранной организации. Выберите организацию для учёта всего сеанса или завершите без выбора.'
            : s.group
              ? 'Сейчас: ' +
                s.group.name +
                '. При смене время до этого момента останется у прежней организации.'
              : 'Выбранной организации будет назначено время всего сеанса.';
        const search = element('input');
        search.placeholder = 'Найти организацию';
        search.type = 'search';
        function redraw() {
            list.replaceChildren();
            for (const item of s.bindings.filter((g) =>
                g.name.toLowerCase().includes(search.value.trim().toLowerCase()),
            )) {
                const selected = s.group?.id === item.id;
                const option = button(
                    (selected ? '✓  ' : '') + item.name,
                    () => confirmChoice(job, item, false),
                    selected ? 'sd-active' : '',
                );
                option.disabled =
                    selected || !(s.group ? s.permissions.can_switch_work_group : s.permissions.can_assign);
                list.append(option);
            }
            if (!list.childElementCount)
                list.append(
                    element(
                        'p',
                        s.bindings.length ? 'Ничего не найдено' : 'К устройству не привязаны организации',
                    ),
                );
        }
        search.oninput = redraw;
        redraw();
        display('Организация сеанса', element('p', hint), ...(s.bindings.length > 6 ? [search] : []), list);
        if (s.permissions.can_attach)
            list.after(button('Добавить организацию', () => catalog(job), 'sd-active'));
    }
    function confirmChoice(job, item, attach) {
        const switching = !!job.state.group;
        const title = switching ? 'Сменить организацию?' : 'Назначить организацию?';
        const text =
            (attach ? 'Организация будет привязана к устройству. ' : '') +
            (switching
                ? 'Время для новой организации начнётся с момента подтверждения.'
                : 'Весь сеанс будет учтён для этой организации.');
        display(
            title,
            element('strong', item.name),
            element('p', text),
            button(
                exit ? 'Назначить и завершить' : switching ? 'Сменить' : 'Назначить',
                () => save(job, item, attach),
                'sd-primary',
            ),
            button('Назад', () => picker(job)),
        );
    }
    function catalog(job) {
        const input = element('input');
        input.type = 'search';
        input.placeholder = 'Название или ИНН';
        const list = element('div', '', 'sd-list');
        const create = button('Создать организацию', () => createForm(job), 'sd-active');
        display(
            'Добавить организацию',
            input,
            ...(job.state.permissions.can_create ? [create] : []),
            list,
            button('Назад', () => picker(job)),
        );
        const epoch = version;
        let serial = 0,
            debounce;
        async function load(page, seq) {
            try {
                const data = await api(
                    'organizations/' +
                        encodeURIComponent(job.keys.peer) +
                        '?' +
                        new URLSearchParams({ q: input.value, current: page, pageSize: 40 }),
                );
                if (epoch !== version || seq !== serial) return;
                notice.textContent = '';
                for (const g of data.data) {
                    if (job.state.bindings.some((b) => b.id === g.id)) continue;
                    list.append(
                        button(g.name + (g.inn ? ' · ' + g.inn : ''), () => confirmChoice(job, g, true)),
                    );
                }
                if (page * 40 < data.total) {
                    const more = button('Показать ещё', () => {
                        more.remove();
                        load(page + 1, seq);
                    });
                    list.append(more);
                }
                if (!list.childElementCount) list.append(element('p', 'Нет доступных организаций'));
            } catch (err) {
                if (epoch === version && seq === serial) fail(err);
            }
        }
        input.oninput = () => {
            clearTimeout(debounce);
            serial++;
            list.replaceChildren();
            debounce = setTimeout(() => load(1, serial), 250);
        };
        input.focus();
        load(1, serial);
    }
    async function createForm(job) {
        const epoch = version;
        try {
            const opts = await api('create-options?' + new URLSearchParams({ device_id: job.keys.peer }));
            if (epoch !== version || job !== current) return;
            const name = element('input'),
                inn = element('input'),
                groups = element('div', '', 'sd-list');
            name.placeholder = 'Название организации';
            name.maxLength = 255;
            inn.placeholder = 'ИНН';
            inn.inputMode = 'numeric';
            inn.maxLength = 12;
            for (const g of opts.user_groups) {
                const label = element('label'),
                    check = element('input');
                check.type = 'checkbox';
                check.value = g.id;
                check.checked = opts.default_user_group_ids.includes(g.id);
                label.append(check, g.name);
                groups.append(label);
            }
            let previous = '',
                receipt = '';
            const submit = button(
                'Создать',
                async () => {
                    if (!name.value.trim() || !/^([0-9]{10}|[0-9]{12})$/.test(inn.value.trim())) {
                        notice.textContent = 'Укажите название и ИНН из 10 или 12 цифр';
                        return;
                    }
                    const data = {
                        name: name.value.trim(),
                        inn: inn.value.trim(),
                        device_id: job.keys.peer,
                        user_group_ids: [...groups.querySelectorAll(':checked')].map((e) => Number(e.value)),
                    };
                    if (JSON.stringify(data) !== previous) {
                        previous = JSON.stringify(data);
                        receipt = crypto.randomUUID();
                    }
                    const creating = version;
                    submit.disabled = true;
                    try {
                        const reply = await api('organizations', { ...data, request_id: receipt });
                        if (creating === version && job === current)
                            confirmChoice(job, reply.organization, true);
                    } catch (err) {
                        if (creating === version) fail(err);
                    } finally {
                        submit.disabled = false;
                    }
                },
                'sd-primary',
            );
            display(
                'Новая организация',
                name,
                inn,
                element(
                    'p',
                    'Участники отмеченных групп пользователей получают доступ к основным устройствам организации.',
                ),
                groups,
                submit,
                button('Назад', () => catalog(job)),
            );
            name.focus();
        } catch (err) {
            if (epoch === version) fail(err);
        }
    }
})();
