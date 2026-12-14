'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../public/app.js'), 'utf8');
const start = source.indexOf('function sshCopyText(');
const end = source.indexOf('function anydeskCell(', start);
assert.ok(start >= 0 && end > start);
class Node {
    constructor(tag, text, cls) {
        this.tag = tag; this.textContent = text; this.className = cls;
        this.children = []; this.events = {};
    }
    append(...nodes) { this.children.push(...nodes); }
    setAttribute() {}
    addEventListener(name, fn) { this.events[name] = fn; }
}
let copied, notice;
const context = {
    el: (tag, text, cls) => new Node(tag, text, cls),
    svgEl: tag => new Node(tag),
    navigator: {clipboard: {writeText: async text => { copied = text; }}},
    showCopyNotice: message => { notice = message; },
};
vm.createContext(context);
vm.runInContext(source.slice(start, end), context);
const cases = [
    ['192.0.2.11', 'example', 'ssh example@192.0.2.11'],
    ['192.0.2.11', 'Example User', "ssh 'Example User'@192.0.2.11"],
    ['192.0.2.11', "O'Brien", "ssh 'O'\\''Brien'@192.0.2.11"],
    ['192.0.2.11', 'a$(date)', "ssh 'a$(date)'@192.0.2.11"],
    ['192.0.2.11', '-example', 'ssh -- -example@192.0.2.11'],
    ['2001:db8::12', 'Example User', "ssh 'Example User'@2001:db8::12"],
    ['192.0.2.11', null, '192.0.2.11'],
    ['192.0.2.11', '', '192.0.2.11'],
    ['192.0.2.11', '   ', '192.0.2.11'],
    ['192.0.2.11', 'bad\nname', '192.0.2.11'],
];
(async () => {
    for (const [address, username, expected] of cases) {
        assert.equal(context.sshCopyText(address, username), expected);
        const cell = context.ipAddressCell({computer_name: 'example', ip_address: address, username});
        assert.equal(cell.tag, 'td');
        assert.equal(cell.children[0].children[0].textContent, address);
        const hasUsername = typeof username === 'string' && !!username.trim();
        assert.equal(cell.children.length, hasUsername ? 2 : 1);
        if (hasUsername) assert.equal(cell.children[1].textContent, username);
        const copy = cell.children[0].children[1];
        await copy.events.click();
        assert.equal(copied, expected);
        assert.equal(notice, 'Copied ' + expected);
        assert.equal(copy.disabled, false);
    }
    for (const username of [null, 'Example User']) {
        const cell = context.ipAddressCell({computer_name: 'example', ip_address: null, username});
        assert.equal(cell.children[0].textContent, '—');
        assert.equal(cell.children.length, username ? 2 : 1);
    }
    console.log('SSH copy tests passed');
})().catch(error => { console.error(error); process.exitCode = 1; });
