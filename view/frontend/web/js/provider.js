(() => {
    'use strict';

    const root = document.getElementById('kk-provider');
    const form = document.getElementById('kk-payment');
    const fields = document.getElementById('kk-adyen-fields');
    const card = document.getElementById('kk-adyen-card');
    const button = document.getElementById('kk-adyen-submit');
    const status = document.getElementById('kk-adyen-status');
    const payload = document.getElementById('kk-adyen-payload');
    if (!root || !form || !fields || !card || !button || !status || !payload || !form.requestSubmit) return;

    // These are the byte-identical Adyen Web assets distributed by Adyen_Payment 11.5.0.
    const scriptIntegrity = 'sha384-41eBIOFomPpNNd9/d6EZz1ZvAILhml5RLiBbIGbl4+NgjPnU2lRVa67pjNIcmE+5';
    const styleIntegrity = 'sha384-A4AEWC3x15wmwFZrgP/8OLBdlkQxLvZ++t42WrSn3CJG5is+XRIuP6sUTpZ4KySP';
    const nonce = document.currentScript?.nonce;
    const assets = root.querySelector('.kk-adyen').dataset;
    const encryptedFields = ['encryptedCardNumber', 'encryptedExpiryMonth', 'encryptedExpiryYear', 'encryptedSecurityCode'];
    const jwe = /^eyJ[A-Za-z0-9_-]{13,253}\.[A-Za-z0-9_-]{128,1024}\.[A-Za-z0-9_-]{12,64}\.[A-Za-z0-9_-]{12,2048}\.[A-Za-z0-9_-]{16,128}$/;
    const cse = /^adyenjs_[0-9]+_[0-9]+_[0-9]+\$[A-Za-z0-9+/=]{128,1024}\$[A-Za-z0-9+/=]{24,2048}$/;
    let component;
    let config;
    let ready = false;
    let failed = false;
    let processing = false;
    let submitting = false;
    let submitted = false;
    const timeout = window.setTimeout(loadError, 20000);

    function loadError() {
        window.clearTimeout(timeout);
        failed = true;
        button.disabled = true;
        card.setAttribute('aria-busy', 'false');
        status.textContent = status.dataset.loadError;
    }

    function asset(element) {
        return new Promise((resolve, reject) => {
            element.crossOrigin = 'anonymous';
            element.onload = resolve;
            element.onerror = reject;
            document.head.append(element);
        });
    }

    function encryptedPayload(data) {
        const method = data?.paymentMethod;
        if (method?.type !== 'scheme' || method.storedPaymentMethodId || method.fastlaneData
            || data.storePaymentMethod || data.installments || data.order || !data.browserInfo) {
            return null;
        }
        const result = {};
        for (const field of encryptedFields) {
            const value = method[field];
            if (typeof value !== 'string' || value.length > 4096 || /\s/.test(value)
                || (!jwe.test(value) && !cse.test(value))) return null;
            result[field] = value;
        }
        if (method.brand) {
            if (!config.brands.includes(method.brand)) return null;
            result.brand = method.brand;
        }
        const name = method.holderName;
        if (name) {
            if (typeof name !== 'string') return null;
            if (!config.hasHolderName || !/^[\p{L}\p{M}\p{Zs}.'’\-\u2010\u2011]{1,70}$/u.test(name)
                || !/\p{L}/u.test(name) || /[\r\n]/.test(name)) return null;
            result.holderName = name.trim();
        } else if (config.holderNameRequired) {
            return null;
        }
        const {colorDepth, screenHeight, screenWidth, timeZoneOffset, language} = data.browserInfo;
        if (![colorDepth, screenHeight, screenWidth, timeZoneOffset].every(Number.isInteger)
            || typeof language !== 'string' || !/^[a-z]{2,8}(?:-[a-z0-9]{1,8}){0,5}$/i.test(language)) return null;
        result.browserInfo = JSON.stringify({colorDepth, screenHeight, screenWidth, timeZoneOffset, language});
        return result;
    }

    function reset(message) {
        payload.replaceChildren();
        fields.disabled = false;
        processing = false;
        submitting = false;
        submitted = false;
        button.disabled = !ready || failed;
        status.textContent = message;
    }

    function complete(state, _component, actions) {
        if (!processing || submitted || failed) {
            actions.reject();
            return;
        }
        try {
            const values = state.isValid && encryptedPayload(state.data);
            if (values) {
                for (const [field, value] of Object.entries(values)) {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = `provider[${field}]`;
                    input.value = value;
                    payload.append(input);
                }
                submitting = true;
                // Submit only the validated copies, including the optional holder name.
                fields.disabled = true;
                status.textContent = status.dataset.submitting;
                form.requestSubmit();
            }
        } catch {
            reset(status.dataset.cardError);
        }
        if (!submitted) {
            reset(status.dataset.cardError);
            actions.reject();
        }
    }

    form.addEventListener('submit', event => {
        if (submitting) {
            submitting = false;
            submitted = true;
            return;
        }
        event.preventDefault();
        if (!ready || failed || processing || submitted) return;

        processing = component.isValid;
        button.disabled = processing;
        status.textContent = processing ? '' : status.dataset.cardError;
        try {
            component.submit();
        } catch {
            reset(status.dataset.cardError);
        }
    });

    window.addEventListener('pageshow', event => {
        if (event.persisted && submitted) window.location.reload();
    });

    async function initialize() {
        config = JSON.parse(root.dataset.config);
        const script = document.createElement('script');
        script.src = assets.sdk;
        script.integrity = scriptIntegrity;
        if (nonce) script.nonce = nonce;
        const stylesheet = document.createElement('link');
        stylesheet.href = assets.sdkStyle;
        stylesheet.rel = 'stylesheet';
        stylesheet.integrity = styleIntegrity;
        await Promise.all([asset(script), asset(stylesheet)]);
        if (failed) return;

        const sdk = window.AdyenWeb;
        const checkout = await sdk.AdyenCheckout({
            clientKey: config.clientKey,
            environment: config.environment,
            countryCode: config.countryCode,
            locale: config.locale,
            amount: config.amount,
            paymentMethodsResponse: {paymentMethods: [{type: 'scheme', brands: config.brands}]},
            onSubmit: complete,
            onError: () => { if (!ready) loadError(); }
        });
        if (failed) return;

        component = new sdk.Card(checkout, {
            brands: config.brands,
            hasHolderName: config.hasHolderName,
            holderNameRequired: config.holderNameRequired,
            enableStoreDetails: false,
            billingAddressRequired: false,
            showPayButton: false,
            configuration: {socialSecurityNumberMode: 'hide'},
            onConfigSuccess: () => {
                if (failed) return;
                window.clearTimeout(timeout);
                ready = true;
                card.setAttribute('aria-busy', 'false');
                reset('');
            }
        });
        component.mount(card);
    }

    initialize().catch(loadError);
})();
