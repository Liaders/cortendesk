// @vitest-environment happy-dom
import { readFileSync } from 'node:fs';
import { beforeEach, expect, test } from 'vitest';

const view = readFileSync('../resources/views/statusdesk.blade.php', 'utf8').split('<body')[1];
const start = new Function('fetch', 'setInterval', readFileSync('../public/statusdesk.js', 'utf8'));
const el = (selector) => document.querySelector(selector);
const tabs = () => [...document.querySelectorAll('#nav button')].map((tab) => tab.title);

async function open(account = '1', books = []) {
    document.head.innerHTML = '<meta name="csrf-token" content="test">';
    document.body.dataset.account = account;
    document.body.innerHTML = view.slice(view.indexOf('>') + 1, view.indexOf('</body>'));
    const groups = [
        { id: 2, name: 'Вектор', inn: '0012345678' },
        { id: 5, name: 'Север' },
    ];
    const devices = [
        { row: 1, id: '000123', name: 'Касса', created: 90000, groups },
        { id: '000456', name: 'Сервер', created: 93600, groups: [groups[1]] },
    ];
    start(
        async (path) => {
            if (path === '/web/books') return Response.json({ books });
            if (path === '/web/books/3?after=0')
                return Response.json({ entries: [{ id: '000123', entry: 4, alias: 'Моя касса' }] });
            return Response.json({ account, devices, now: 97200, canBooks: true });
        },
        () => {},
    );
    await new Promise((resolve) => setTimeout(resolve, 0));
}

beforeEach(() => localStorage.clear());

test('tab order, visibility and collapsed state persist only for the current operator', async () => {
    await open();
    expect(tabs()).toEqual(['Адресная книга', 'Организации', 'Коллеги', 'Новые']);
    expect(el('#nav .active').title).toBe('Организации');
    el('#collapse').click();
    const collapsed = el('#home').classList.contains('collapsed');
    el('#customize').click();
    el('#order > div:nth-child(2) input').click();
    el('#order > div:nth-child(3) button:last-child').click();
    el('#order > div:nth-child(6) input').click();
    el('#preferences').close('save');
    expect(el('#nav .active').title).toBe('Адресная книга');
    await open();
    expect(tabs()).toEqual(['Адресная книга', 'Новые', 'Коллеги', 'Доступные устройства']);
    expect(el('#home').classList.contains('collapsed')).toBe(collapsed);
    await open('2');
    expect(el('#nav .active').title).toBe('Организации');
    expect(el('#home').classList.contains('collapsed')).toBe(!collapsed);
});

test('the last visible tab is protected and cancellation discards the draft', async () => {
    await open();
    el('#customize').click();
    const boxes = document.querySelectorAll('#order input');
    for (const index of [0, 1, 2]) boxes[index].click();
    expect(boxes[3].disabled).toBe(true);
    el('#preferences').close('cancel');
    expect(tabs()).toHaveLength(4);
});

test('a shared device is listed once and organization and peer searches compose', async () => {
    await open();
    expect(document.querySelectorAll('.peer')).toHaveLength(2);
    const input = (selector, value) => {
        el(selector).value = value;
        el(selector).dispatchEvent(new Event('input'));
    };
    input('#find-group', '00123');
    expect(document.querySelectorAll('.directory')).toHaveLength(1);
    expect(el('.peer').textContent).toContain('Касса');
    input('#search', 'сервер');
    expect(el('.peer')).toBeNull();
    input('#find-group', 'ЕВЕР');
    expect(el('.peer').textContent).toContain('Сервер');
});

test('selecting a device only reveals the explicit connect button', async () => {
    await open();
    const [first, second] = document.querySelectorAll('.peer');
    first.click();
    expect(el('.selected .peer')).toBe(first);
    expect(el('.selected .start-peer').hidden).toBe(false);
    second.click();
    expect(el('.selected .peer')).toBe(second);
    expect(first.getAttribute('aria-expanded')).toBe('false');
    second.click();
    expect(el('.selected')).toBeNull();
    expect(el('iframe')).toBeNull();
});

test('directory navigation returns to the list and fresh cards include age and organization', async () => {
    await open();
    expect(el('#home').dataset.step).toBe('directory');
    el('.directory').click();
    expect(el('#home').dataset.step).toBe('devices');
    el('#back-group').click();
    expect(el('#home').dataset.step).toBe('directory');
    el('[data-tab="fresh"]').click();
    expect(el('.fresh-details').textContent).toContain('Север');
    expect(el('.fresh-details time').textContent).toBe('1 час назад');
    expect(el('.card:last-child .fresh-details').textContent).toContain('Несколько организаций');
    expect(el('.new b').textContent).toBe('2');
});

test('personal book opens directly and shared books require an explicit choice', async () => {
    const shared = { id: 2, name: 'Общая', is_personal: false };
    await open('1', [shared, { id: 3, name: 'Личная', is_personal: true }]);
    el('[data-tab=books]').click();
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(el('#directory').hidden).toBe(true);
    expect(el('.peer').textContent).toContain('Моя касса');
    expect(el('#switch-book').hidden).toBe(false);
    await open('1', [shared]);
    el('[data-tab=books]').click();
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(el('.peer')).toBeNull();
    expect(el('#grid').textContent).toContain('недоступна');
});

test('legacy order and favorites survive adding an optional tab', async () => {
    localStorage.setItem(
        'statusdesk.1.tab-order',
        JSON.stringify(['people', 'books', 'groups', 'fresh', 'recent', 'devices']),
    );
    localStorage.setItem('statusdesk.1.favorites', '[1]');
    await open();
    expect(tabs()).toEqual(['Коллеги', 'Адресная книга', 'Организации', 'Новые']);
    el('#customize').click();
    el('#order > div:last-child input').click();
    el('#preferences').close('save');
    el('[data-tab=favorites]').click();
    expect(document.querySelectorAll('.peer')).toHaveLength(1);
    expect(el('.peer').textContent).toContain('Касса');
});

test('directory widths are independent and scoped to the current account', async () => {
    await open();
    const width = () => el('#directory-resize').getAttribute('aria-valuenow');
    el('#directory-resize').dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight' }));
    expect(width()).toBe('224');
    el('[data-tab=people]').click();
    expect(width()).toBe('216');
    el('[data-tab=groups]').click();
    expect(width()).toBe('224');
    await open();
    expect(width()).toBe('224');
    el('#directory-resize').dispatchEvent(new Event('dblclick'));
    expect(width()).toBe('216');
    await open('2');
    expect(width()).toBe('216');
});
