const test = require('node:test');
const assert = require('node:assert/strict');
const picker = require('../public/assets/js/organization-inn-picker.js');

test('discards obsolete results and preserves a manually edited name', async () => {
    const pending = [];
    global.fetch = () => new Promise(resolve => pending.push(resolve));
    const wire = {name: ''};
    const form = picker(wire, '/lookup');
    form.$el = {isConnected: true};
    const first = form.lookup('7707083893');
    const second = form.lookup('500100732259');
    const answer = name => ({ok: true, json: async () => ({existing: null, suggestions: [{name}]})});
    pending[1](answer('Current'));
    await second;
    pending[0](answer('Obsolete'));
    await first;
    assert.equal(wire.name, 'Current');
    const third = form.lookup('0272014137');
    wire.name = 'Manual';
    form.edits++;
    pending[2](answer('Registry'));
    await third;
    assert.equal(wire.name, 'Manual');
});
