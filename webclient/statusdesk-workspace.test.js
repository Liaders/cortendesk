// @vitest-environment happy-dom
import { readFileSync } from 'node:fs';
import { beforeEach, expect, test } from 'vitest';

const view = readFileSync('../resources/views/statusdesk.blade.php', 'utf8').split('<body')[1];
const start = new Function('fetch', 'setInterval', readFileSync('../public/statusdesk.js', 'utf8'));
const el = (selector) => document.querySelector(selector);
const tabs = () => [...document.querySelectorAll('#nav button')].map((tab) => tab.title);

async function open(account = '1') {
    document.body.dataset.account = account;
    document.body.innerHTML = view.slice(view.indexOf('>') + 1, view.indexOf('</body>'));
    const groups = [{ id: 2, name: 'Вектор', inn: '0012345678' }, { id: 5, name: 'Север' }];
    const devices = [
        { id: '000123', name: 'Касса', groups },
        { id: '000456', name: 'Сервер', groups: [groups[1]] },
    ];
    start(async () => Response.json({ account, devices, now: 1 }), () => {});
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
