(function () {
    'use strict';

    /**
     * Handles forms with data-auth attribute by submitting them via fetch (AJAX).
     * JSON response protocol:
     *   {status: 'ok',              redirect: url}   → redirect to url
     *   {status: 'error',           error: message,
     *    resend_url?: url}                            → show error message,
     *                                                    with a resend link
     *                                                    when the domain's
     *                                                    strict-login gate
     *                                                    (AUTH-51) refused
     *   {status: 'step',            html: html}      → replace form content (OTP step etc.)
     *   {status: 'confirm_required'}                 → reload page
     *   {status: 'challenge',       redirect: url}   → redirect to challenge page
     */
    function submitAuthForm(form, submitter) {
        var formData = new FormData(form);
        // FormData(form) leaves the pressed button out, and a named one is
        // how the form says which action it means — e.g. "send the code
        // again" (otp_resend) on the phone OTP step (AUTH-855).
        if (submitter && submitter.name) {
            formData.append(submitter.name, submitter.value);
        }
        var errorEl  = form.querySelector('.auth-error') || createErrorEl(form);

        fetch(form.action || window.location.href, {
            method: 'POST',
            body: formData,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(function (response) {
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            return response.json();
        })
        .then(function (data) {
            errorEl.textContent = '';
            errorEl.style.display = 'none';

            if (data.status === 'ok' || data.status === 'challenge') {
                if (data.redirect) {
                    window.location.href = data.redirect;
                }
            } else if (data.status === 'error') {
                errorEl.textContent = data.error || 'Ошибка.';
                errorEl.style.display = '';
                if (data.resend_url) {
                    // authLoginConfirmGate's own refusal (AUTH-51): the
                    // password was right, the login just is not confirmed
                    // yet, and confirm/ is the way out — see
                    // authLoginController::renderError()'s XHR branch.
                    errorEl.appendChild(document.createTextNode(' '));
                    var resendLink = document.createElement('a');
                    resendLink.href = data.resend_url;
                    resendLink.textContent = 'Отправить новую ссылку подтверждения';
                    errorEl.appendChild(resendLink);
                }
                if (data.csrf_token) {
                    // The POST was refused for a stale or missing _csrf
                    // (AUTH-573, authCsrf): the server has just issued a
                    // fresh cookie, so the field must follow it for the
                    // next submit to pass.
                    var csrfInput = form.querySelector('input[name="_csrf"]');
                    if (!csrfInput) {
                        csrfInput = document.createElement('input');
                        csrfInput.type = 'hidden';
                        csrfInput.name = '_csrf';
                        form.appendChild(csrfInput);
                    }
                    csrfInput.value = data.csrf_token;
                }
                resetCaptcha(form);
                if (data.captcha_widget) {
                    injectCaptcha(form, data.captcha_widget);
                }
            } else if (data.status === 'step') {
                // The captcha stays outside the step area, still showing the
                // token this submit just spent. Continuing the step (the
                // code) needs none (AUTH-856, authLoginStepPass), but
                // "Send the code again" does — with a fresh one.
                resetCaptcha(form);
                var stepHtml = data.html || '';
                if (stepHtml) {
                    var wrapper = form.querySelector('[data-auth-step]') || form;
                    wrapper.innerHTML = stepHtml;
                    // autofocus in injected markup is ignored by the browser.
                    var focusEl = wrapper.querySelector('[autofocus]');
                    if (focusEl) {
                        focusEl.focus();
                    }
                }
            } else if (data.status === 'confirm_required') {
                window.location.reload();
            }
        })
        .catch(function (err) {
            errorEl.textContent = 'Ошибка соединения. Попробуйте ещё раз.';
            errorEl.style.display = '';
            // The request may have reached the server and spent the token
            // before failing.
            resetCaptcha(form);
        });
    }

    /**
     * Captcha tokens are typically single-use: once a submit has carried one
     * to the server it is spent, whatever the outcome, and a retry with the
     * same token fails verification (AUTH-854). auth.js knows nothing of any
     * particular captcha — it fires auth:captcha-reset on the form, and the
     * widget's own script makes sure the next submit carries a fresh token
     * (the contract is described in authCaptcha's docblock).
     */
    function resetCaptcha(form) {
        var event;
        if (typeof window.CustomEvent === 'function') {
            event = new CustomEvent('auth:captcha-reset');
        } else {
            event = document.createEvent('CustomEvent');
            event.initCustomEvent('auth:captcha-reset', false, false, null);
        }
        form.dispatchEvent(event);
    }

    /**
     * The login form's error response comes with a captcha_widget on every
     * failure while a captcha is required (authLoginController::renderError())
     * — but it only needs injecting the first time, when it just became
     * necessary mid-session (AUTH-49's captcha_mode escalation) and the page
     * was rendered without one. A widget already in the container has just
     * been reset; injecting it again would run its script a second time and
     * leave two sets of handlers on the form, each sending its own POST
     * (AUTH-854).
     *
     * `.innerHTML =` alone would parse but never execute the widget's own
     * <script> tags (every captcha plugin's markup relies on one running,
     * see plugins/gcaptcha/templates/*.html) — each script is rebuilt as a
     * fresh element and appended so the browser actually runs it, in place
     * of the inert node innerHTML left behind.
     */
    function injectCaptcha(form, html) {
        var container = form.querySelector('[data-auth-captcha]');
        if (!container || container.firstElementChild) {
            return;
        }
        container.innerHTML = html;
        var scripts = container.querySelectorAll('script');
        for (var i = 0; i < scripts.length; i++) {
            var old = scripts[i];
            var fresh = document.createElement('script');
            for (var a = 0; a < old.attributes.length; a++) {
                fresh.setAttribute(old.attributes[a].name, old.attributes[a].value);
            }
            fresh.textContent = old.textContent;
            old.parentNode.replaceChild(fresh, old);
        }
    }

    function createErrorEl(form) {
        var el = document.createElement('div');
        el.className = 'auth-error';
        el.style.display = 'none';
        form.insertBefore(el, form.firstChild);
        return el;
    }

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form.dataset || !form.dataset.auth) {
            return;
        }
        // A listener on the form itself (a captcha widget fetching its
        // token) has held this submit back and will submit again once
        // ready — sending this one too would POST twice, the first time
        // without a token (AUTH-854).
        if (event.defaultPrevented) {
            return;
        }
        event.preventDefault();
        submitAuthForm(form, event.submitter);
    });
}());
