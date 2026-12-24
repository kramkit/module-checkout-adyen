(() => {
    'use strict';
    const form = document.getElementById('kk-card-redirect');
    if (!form || !form.requestSubmit) return;
    let sent = false;
    form.addEventListener('submit', event => {
        if (sent) event.preventDefault();
        sent = true;
    });
    form.requestSubmit();
})();
