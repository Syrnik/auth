<?php

/**
 * A captcha plugin: renders a widget into the frontend forms and verifies
 * what the widget posted.
 *
 * Client-side contract for the widget's own script (AUTH-854):
 *
 * - The login form is submitted via AJAX (js/auth.js, forms with data-auth)
 *   and the page is not reloaded after a failure, so the widget has to make
 *   the *next* submit carry a fresh token by itself. After every response
 *   that does not leave the page (an error, the next step, a network
 *   failure) js/auth.js fires a non-bubbling `auth:captcha-reset` event on
 *   the form. The widget listens for it on its own form (closest('form') of
 *   its markup) and resets itself: forgets a spent token, re-arms whatever
 *   issues a new one.
 * - A widget that has to fetch its token before the form may go (invisible
 *   or score-based captchas) holds the submit back with preventDefault() on
 *   a listener on the form, and submits again once the token is in — with
 *   form.requestSubmit(event.submitter), which goes through js/auth.js and
 *   keeps the pressed button: a named one says which action the form means
 *   (otp_resend on the phone OTP step). js/auth.js leaves an already
 *   prevented submit alone.
 * - The widget's markup may be injected after page load (captcha_mode
 *   escalation, js/auth.js injectCaptcha()) with its <script> tags re-run,
 *   so the script must not rely on DOMContentLoaded or on running once per
 *   page; it runs once per form.
 */
interface authCaptcha
{
    /**
     * Render the captcha widget HTML (script + markup), following the
     * client-side contract above. Returns empty string if no widget output
     * is needed.
     */
    public function renderWidget(): string;

    /**
     * Verify the captcha response from POST data.
     * Returns false to abort request processing with an error.
     */
    public function verifyCaptcha(array $post): bool;
}
