'use strict';
window.statusDeskCatalog = function ({
    job,
    api,
    display,
    notice,
    fail,
    picker,
    confirmChoice,
    getVersion,
    isCurrent,
}) {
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
        const epoch = getVersion();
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
                if (epoch !== getVersion() || seq !== serial) return;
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
                if (epoch === getVersion() && seq === serial) fail(err);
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
        const epoch = getVersion();
        try {
            const opts = await api('create-options?' + new URLSearchParams({ device_id: job.keys.peer }));
            if (epoch !== getVersion() || !isCurrent()) return;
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
                    const creating = getVersion();
                    submit.disabled = true;
                    try {
                        const reply = await api('organizations', { ...data, request_id: receipt });
                        if (creating === getVersion() && isCurrent())
                            confirmChoice(job, reply.organization, true);
                    } catch (err) {
                        if (creating === getVersion()) fail(err);
                    } finally {
                        submit.disabled = false;
                    }
                },
                'sd-primary',
            );
            const results = element('div', '', 'sd-list');
            display(
                'Новая организация',
                inn,
                results,
                name,
                element(
                    'p',
                    'Участники отмеченных групп пользователей получают доступ к основным устройствам организации.',
                ),
                groups,
                submit,
                button('Назад', () => catalog(job)),
            );
            const formVersion = getVersion();
            let timer,
                sequence = 0,
                automatic = '';
            inn.oninput = () => {
                clearTimeout(timer);
                const serial = ++sequence,
                    value = inn.value.trim();
                const valid = () => serial === sequence && formVersion === getVersion() && isCurrent();
                results.replaceChildren();
                notice.textContent = '';
                if (name.value === automatic) name.value = '';
                automatic = '';
                submit.disabled = false;
                if (!/^(\d{10}|\d{12})$/.test(value)) return;
                submit.disabled = true;
                timer = setTimeout(async () => {
                    if (!valid()) return;
                    notice.textContent = 'Проверяем ИНН…';
                    try {
                        const reply = await api('inn-lookup', { device_id: job.keys.peer, inn: value });
                        if (!valid()) return;
                        notice.textContent = '';
                        if (reply.existing) {
                            const bound = job.state.bindings.some((g) => g.id === reply.existing.id);
                            notice.textContent = bound
                                ? 'Организация уже привязана к устройству.'
                                : 'Организация уже существует.';
                            if (!bound)
                                results.append(
                                    button(
                                        'Выбрать ' + reply.existing.name,
                                        () => confirmChoice(job, reply.existing, true),
                                        'sd-active',
                                    ),
                                );
                            return;
                        }
                        const options = reply.suggestions;
                        const fill = (g) => {
                            automatic = name.value = g.name;
                            results.replaceChildren();
                            notice.textContent = 'Название получено из DaData.';
                        };
                        if (!options.length)
                            notice.textContent = 'Организация не найдена. Введите название вручную.';
                        else if (options.length === 1 && !name.value.trim()) fill(options[0]);
                        else
                            for (const g of options)
                                results.append(
                                    button([g.name, g.kpp, g.address].filter(Boolean).join(' · '), () =>
                                        fill(g),
                                    ),
                                );
                    } catch (err) {
                        if (!valid()) return;
                        notice.textContent =
                            err.status === 422
                                ? 'Проверьте ИНН.'
                                : 'Поиск недоступен. Введите название вручную.';
                    }
                    submit.disabled = false;
                }, 450);
            };
            inn.focus();
        } catch (err) {
            if (epoch === getVersion()) fail(err);
        }
    }
    catalog(job);
};
