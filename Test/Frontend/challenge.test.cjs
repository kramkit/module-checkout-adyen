const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const {runInNewContext} = require('node:vm');

const source = readFileSync(resolve(__dirname, '../../view/frontend/web/js/challenge.js'), 'utf8');

test('only one card challenge submission is allowed on the handoff page', () => {
    let handler, sent = 0;
    const form = {
        addEventListener(type, fn) {
            assert.equal(type, 'submit');
            handler = fn;
        },
        requestSubmit() {
            let prevented = false;
            handler({preventDefault() { prevented = true; }});
            if (!prevented) sent++;
        }
    };
    runInNewContext(source, {document: {getElementById(id) {
        assert.equal(id, 'kk-card-redirect');
        return form;
    }}});
    assert.equal(sent, 1);
    form.requestSubmit();
    assert.equal(sent, 1);
});

test('native form remains usable when automatic submission is unavailable', () => {
    for (const form of [null, {}]) {
        runInNewContext(source, {document: {getElementById() { return form; }}});
    }
});
