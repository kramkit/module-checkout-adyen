const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {resolve} = require('node:path');
const {test} = require('node:test');
const {runInNewContext} = require('node:vm');

const source = readFileSync(resolve(__dirname, '../../view/frontend/web/js/provider.js'), 'utf8');
const encrypted = ['eyJ' + 'a'.repeat(35), 'b'.repeat(172), 'c'.repeat(16), 'd'.repeat(49), 'e'.repeat(22)].join('.');
const encryptedFields = ['encryptedCardNumber', 'encryptedExpiryMonth', 'encryptedExpiryYear', 'encryptedSecurityCode'];

function stateData() {
    return {
        paymentMethod: {
            type: 'scheme', brand: 'visa', holderName: 'É. Dvořák', checkoutAttemptId: 'metadata',
            ...Object.fromEntries(encryptedFields.map(field => [field, encrypted]))
        },
        browserInfo: {
            colorDepth: 24, screenWidth: 1920, screenHeight: 1080, timeZoneOffset: -60, language: 'fr-FR',
            userAgent: 'Excluded browser header', acceptHeader: 'Excluded browser header'
        },
        riskData: {clientData: 'excluded'},
        origin: 'https://store.example'
    };
}

async function run({sdkError = false, cardData = stateData(), isValid = true, resubmitValid = true} = {}) {
    let submissions = 0;
    let rejected = 0;
    let validationAttempts = 0;
    let reloads = 0;
    let listener;
    let startOptions;
    let cardOptions;
    let pageshow;
    const assets = [];
    const form = {
        addEventListener(type, handler) {
            assert.equal(type, 'submit');
            listener = handler;
        },
        requestSubmit() {
            if (resubmitValid) this.submitEvent();
        },
        submitEvent() {
            let prevent = false;
            listener({preventDefault: () => { prevent = true; }});
            if (!prevent) submissions++;
        }
    };
    const attributes = {};
    const fields = {disabled: false};
    const card = {setAttribute: (name, value) => { attributes[name] = value; }};
    const button = {disabled: true};
    const status = {
        textContent: 'Loading', dataset: {loadError: 'Unavailable', cardError: 'Review card', submitting: 'Placing order'}
    };
    const payload = {
        elements: [], append(input) { this.elements.push(input); }, replaceChildren() { this.elements.length = 0; }
    };
    const root = {
        dataset: {config: JSON.stringify({
            clientKey: 'test_client', environment: 'test', locale: 'fr-FR', countryCode: 'FR',
            amount: {currency: 'EUR', value: 2500}, brands: ['visa', 'mc'], hasHolderName: true, holderNameRequired: true
        })},
        querySelector() { return {dataset: {sdk: '/static/adyen.js', sdkStyle: '/static/adyen.css'}}; }
    };
    const nodes = {
        'kk-provider': root, 'kk-payment': form, 'kk-adyen-fields': fields, 'kk-adyen-card': card,
        'kk-adyen-submit': button, 'kk-adyen-status': status, 'kk-adyen-payload': payload
    };
    let mount;
    const mounted = new Promise(resolve => { mount = resolve; });
    runInNewContext(source, {
        document: {
            getElementById: id => nodes[id], createElement: tag => ({tag}), currentScript: {nonce: 'checkout-nonce'},
            head: {append(asset) { assets.push(asset); (sdkError && asset.tag === 'script' ? asset.onerror : asset.onload)(); }}
        },
        window: {
            setTimeout: () => 1, clearTimeout() {}, location: {reload: () => { reloads++; }},
            addEventListener(type, handler) { if (type === 'pageshow') pageshow = handler; },
            AdyenWeb: {
                AdyenCheckout: async options => { startOptions = options; return {}; },
                Card: class {
                    constructor(_checkout, options) { cardOptions = options; this.isValid = isValid; }
                    mount(target) { assert.equal(target, card); cardOptions.onConfigSuccess(); mount(); }
                    submit() {
                        if (isValid) startOptions.onSubmit({isValid, data: cardData}, this, {reject: () => { rejected++; }});
                        else validationAttempts++;
                    }
                }
            }
        }
    });
    if (sdkError) await new Promise(resolve => setImmediate(resolve));
    else await mounted;
    return {
        form, button, status, payload, fields, assets, attributes, startOptions, cardOptions, pageshow,
        submissions: () => submissions, rejected: () => rejected, reloads: () => reloads,
        validationAttempts: () => validationAttempts
    };
}

test('loads the pinned SDK and submits just the validated one-time card fields', async () => {
    const page = await run();
    assert.equal(page.assets[0].nonce, 'checkout-nonce');
    assert.equal(page.assets[0].src, '/static/adyen.js');
    assert.match(page.assets[0].integrity, /^sha384-/);
    assert.match(page.assets[1].integrity, /^sha384-/);
    assert.equal(page.startOptions.environment, 'test');
    assert.equal(page.cardOptions.enableStoreDetails, false);
    assert.equal(page.cardOptions.holderNameRequired, true);
    assert.equal(page.attributes['aria-busy'], 'false');
    assert.equal(page.button.disabled, false);
    page.form.submitEvent();
    page.form.submitEvent();
    const values = Object.fromEntries(page.payload.elements.map(({name, value}) => [name, value]));
    assert.equal(page.submissions(), 1);
    assert.equal(page.fields.disabled, true);
    assert.equal(page.button.disabled, true);
    assert.equal(page.status.textContent, 'Placing order');
    assert.deepEqual(Object.keys(values).sort(), [
        ...encryptedFields, 'brand', 'browserInfo', 'holderName'
    ].map(field => `provider[${field}]`).sort());
    assert.equal(values['provider[encryptedCardNumber]'], encrypted);
    assert.equal(values['provider[holderName]'], 'É. Dvořák');
    assert.deepEqual(Object.keys(JSON.parse(values['provider[browserInfo]'])).sort(), [
        'colorDepth', 'language', 'screenHeight', 'screenWidth', 'timeZoneOffset'
    ]);
    page.pageshow({persisted: true});
    assert.equal(page.reloads(), 1);
});

test('keeps form submission blocked if the SDK cannot load', async () => {
    const page = await run({sdkError: true});
    assert.equal(page.button.disabled, true);
    assert.equal(page.status.textContent, 'Unavailable');
    page.form.submitEvent();
    assert.equal(page.submissions(), 0);
});

test('requests SDK validation when card fields are incomplete', async () => {
    const page = await run({isValid: false});
    page.form.submitEvent();
    assert.equal(page.status.textContent, 'Review card');
    assert.equal(page.validationAttempts(), 1);
    assert.equal(page.submissions(), 0);
    assert.equal(page.button.disabled, false);
});

test('rejects plaintext, tokens and invalid names even when the SDK signals success', async () => {
    for (const [field, value] of [
        ['encryptedCardNumber', '1234567890123456'], ['storedPaymentMethodId', 'stored-card'],
        ['encryptedExpiryYear', '2029'], ['holderName', '1234 5678 9012 3456']
    ]) {
        const cardData = stateData();
        cardData.paymentMethod[field] = value;
        const page = await run({cardData});
        page.form.submitEvent();
        assert.equal(page.submissions(), 0);
        assert.equal(page.rejected(), 1);
        assert.equal(page.payload.elements.length, 0);
        assert.equal(page.fields.disabled, false);
    }
});

test('clears payload and unlocks fields if browser form validation cancels the payment submit', async () => {
    const page = await run({resubmitValid: false});
    page.form.submitEvent();
    assert.equal(page.submissions(), 0);
    assert.equal(page.rejected(), 1);
    assert.equal(page.payload.elements.length, 0);
    assert.equal(page.fields.disabled, false);
    assert.equal(page.button.disabled, false);
});
