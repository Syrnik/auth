<?php

class authHelper
{
    public static function getLoginUrl(): string
    {
        return wa()->getRouteUrl('auth/frontend/login', [], true);
    }

    public static function getRegisterUrl(): string
    {
        return wa()->getRouteUrl('auth/frontend/register', [], true);
    }

    public static function getLogoutUrl(): string
    {
        return wa()->getRouteUrl('auth/frontend/logout', [], true);
    }

    public static function getRecoveryUrl(): string
    {
        return wa()->getRouteUrl('auth/frontend/recovery', [], true);
    }

    public static function getMyUrl(): string
    {
        return wa()->getRouteUrl('auth/frontend/my', [], true);
    }

    /**
     * Where one profile section is saved, see authFrontendMySaveController.
     */
    public static function getMySaveUrl(string $section): string
    {
        return wa()->getRouteUrl('auth/frontend/mySave', ['section' => $section], true);
    }

    /**
     * Where the "Confirm" action for an already-stored value posts to, see
     * authFrontendMyConfirmSendController and decision 1 of
     * docs/adr/005-value-confirmation.md.
     */
    public static function getMyConfirmSendUrl(string $section): string
    {
        return wa()->getRouteUrl('auth/frontend/myConfirmSend', ['section' => $section], true);
    }

    public static function getChallengeUrl(): string
    {
        return wa()->getRouteUrl('auth/frontend/challenge', [], true);
    }

    public static function getCallbackUrl(string $plugin_id): string
    {
        return wa()->getRouteUrl('auth/frontend/callback', ['method_id' => $plugin_id], true);
    }

    /**
     * Where the profile's "Link" button starts an account-linking round trip
     * (my/link/<method_id>/, see authFrontendMyLinkAction). Carries the _csrf
     * cookie as a query token: the route is a plain GET navigation — it must
     * stay an <a href>, not a form, so a copied theme partial keeps working —
     * and framework-level CSRF checking only runs on POST
     * (waDispatch::dispatch()/dispatchFrontend()), so this app enforces it
     * itself in the action.
     *
     * The cookie can be empty on the very request that mints it
     * (waAuthUser::__construct() sets it on the response, not before), in
     * which case the link degrades the same way any {$wa->csrf()} form would
     * on that same request: the action rejects the empty token and the
     * visitor is asked to retry.
     */
    public static function getMyLinkUrl(string $method_id): string
    {
        return wa()->getRouteUrl('auth/frontend/myLink', ['method_id' => $method_id], true)
            . '?_csrf=' . rawurlencode(waRequest::cookie('_csrf', ''));
    }

    /**
     * Route the visitor back to the "Linked accounts" section after an
     * account-linking round trip, reusing the two flash channels the profile
     * page already reads: the plain "saved" banner on success, and the
     * restore-failed-save channel (authFrontendMySaveController::FAILED_SAVE)
     * on error, which authFrontendMyAction::restoreFailedSave() re-opens in
     * edit mode with the message attached. Error redirects to the bare my/
     * URL on purpose — a restored failure outranks ?section= there.
     */
    public static function flashLinkResult(?string $error = null): string
    {
        if ($error === null) {
            wa()->getStorage()->set('my/profile/updated', true);
            return self::getMyUrl() . '?section=' . authProfileSectionLinkedAccounts::ID . '&mode=edit';
        }

        wa()->getStorage()->set(authFrontendMySaveController::FAILED_SAVE, [
            'section' => authProfileSectionLinkedAccounts::ID,
            'index'   => null,
            'data'    => [],
            'errors'  => ['' => [$error]],
        ]);
        return self::getMyUrl();
    }

    public static function isLoggedIn(): bool
    {
        return wa()->getUser()->isAuth();
    }

    public static function getUser(): waContact
    {
        return wa()->getUser();
    }

    /**
     * Returns HTML of the captcha widget, or empty string if captcha is not
     * configured or not currently required.
     *
     * $required === null (the default) asks the login throttle's own
     * escalation policy — captcha_mode / captcha_after_n, see authThrottle
     * and decision 5 of docs/adr/003-credential-throttle.md — using only the
     * IP counter, since the visitor's typed identifier isn't known until the
     * form POSTs. authLoginController overrides this explicitly on the
     * re-render after a POST, with the just-computed state instead of a
     * fresh (and by then stale) guess.
     *
     * Pass true to force the widget regardless of mode — what registration
     * uses: captcha there stays unconditional at every captcha_mode, since
     * after_n's escalation has no failed-attempt sequence to key on for a
     * signup (decision 5 of the ADR).
     */
    public static function getCaptchaWidget(?bool $required = null): string
    {
        $plugin = authPluginManager::getCaptchaPlugin();
        if (!$plugin) {
            return '';
        }
        if ($required === null) {
            $required = authThrottle::check('login', ['ip' => waRequest::getIp()])->captchaRequired;
        }
        return $required ? $plugin->renderWidget() : '';
    }

    /**
     * POST field name that a rendered login form carries alongside the
     * widget itself (see loginCaptchaWidget()) — never part of a captcha
     * plugin's own markup, so it survives regardless of which plugin is
     * configured.
     */
    public const CAPTCHA_SHOWN_FIELD = '_captcha_shown';

    /**
     * The login form's captcha_widget value: getCaptchaWidget() prefixed
     * with a marker field when non-empty, so authLoginController can tell
     * "this visitor's page never had a widget" apart from "it did, and they
     * left it unsolved".
     *
     * Exists because the GET-time decision (getCaptchaWidget(null), IP
     * counter only — the identifier isn't known yet) and the POST-time
     * decision (authThrottle::check('login', [ip, login]), both counters)
     * can disagree: an identifier counter that climbed since the form was
     * rendered can make captcha_mode:after_n require a captcha on POST that
     * the visitor's own page was never given. Without the marker,
     * authLoginController would run verifyCaptcha() against a POST with no
     * token at all, fail it, and both blame the visitor for a wrong captcha
     * and charge their IP a hit — all before their password was ever
     * checked.
     */
    public static function loginCaptchaWidget(?bool $required = null): string
    {
        $widget = self::getCaptchaWidget($required);
        if ($widget === '') {
            return '';
        }
        return '<input type="hidden" name="' . self::CAPTCHA_SHOWN_FIELD . '" value="1">' . $widget;
    }

    /**
     * Whether the form this POST came from actually carried a captcha
     * widget — see loginCaptchaWidget()'s docblock for why this has to be
     * asked before verifying, not assumed from the current throttle state.
     */
    public static function isCaptchaShown(array $post): bool
    {
        return !empty($post[self::CAPTCHA_SHOWN_FIELD]);
    }

    /**
     * Whether the recovery page (recovery/) is reachable on this domain.
     * Recovery is a domain-level capability, not a property of any one login
     * method — see docs/adr/004-recovery-channels.md, decision 1. Two
     * independent conditions, neither of which looks at a contact (so this
     * is never an enumeration oracle by itself):
     *
     *   - hasPasswordLogin(): there is a password to reset at all. A domain
     *     signing people in only by OTP/OAuth has nothing for recovery to do.
     *   - at least one enabled authRecoveryProvider: there is a channel to
     *     deliver the reset through.
     */
    public static function hasRecovery(): bool
    {
        if (!authConfig::get('recovery_enabled')) {
            return false;
        }
        if (!self::hasPasswordLogin()) {
            return false;
        }
        return authPluginManager::getRecoveryProviders() !== [];
    }

    /**
     * The three rules a new password must satisfy, shared between the
     * profile's password section and password recovery so the two paths
     * cannot silently drift apart — lifted from
     * authProfileSectionPassword::validateSection(), itself lifted from
     * waMyProfileAction::saveFromPost() (waMyProfileAction.class.php:106-115).
     * Checking the current password (only meaningful in the profile, never
     * in recovery, which exists precisely because the old one is unknown)
     * stays out of this shared rule and is the profile section's own concern.
     *
     * @return string|null An error message, or null when the password is acceptable.
     */
    public static function validateNewPassword(string $password, string $confirm): ?string
    {
        if ($password === '') {
            return _ws('Password is required.');
        }
        if (strlen($password) > waAuth::PASSWORD_MAX_LENGTH) {
            return _ws('Specified password is too long.');
        }
        if ($password !== $confirm) {
            return _ws('Passwords do not match');
        }
        return null;
    }

    public static function isRememberMeEnabled(): bool
    {
        return (bool)authConfig::get('rememberme', false);
    }

    /**
     * The registration form is only meaningful when there is at least one
     * password-based (non-OAuth) login method enabled — otherwise visitors
     * already get an account created for them on first OAuth login via
     * authContactResolver, and a separate signup form/link is redundant.
     */
    public static function isRegistrationEnabled(): bool
    {
        if (!authConfig::get('signup_enabled')) {
            return false;
        }
        foreach (authPluginManager::getEnabled() as $method) {
            if (!self::methodIsOAuth($method)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns list of OAuth providers for display on the login page.
     * Each item: ['id' => string, 'name' => string, 'auth_url' => string]
     */
    /**
     * Form-based methods with their theme partial path.
     * Returns [['id' => ..., 'base_id' => ..., 'name' => ...,
     *           'partial' => absolute_path_or_null], ...]
     *
     * base_id is the plugin's id without the instance — what the theme keys
     * a visitor-facing label on in login.html's method switcher; name, the
     * method's own (admin-facing) name, is the switcher's fallback.
     */
    public static function getFormMethods(): array
    {
        $result = [];
        $theme_path = wa()->getAppPath('themes/default', 'auth');
        foreach (authPluginManager::getEnabled() as $id => $method) {
            if (self::methodIsOAuth($method)) {
                continue;
            }
            // Instances of a multi_instance plugin share the plugin's partial:
            // ':' is not filesystem-safe, and a per-instance form makes no sense.
            [$base_id, ] = authPluginManager::splitInstance($id);
            $partial = $theme_path . '/' . $base_id . '.login_form.html';
            $result[] = [
                'id'      => $id,
                'base_id' => $base_id,
                'name'    => self::methodName($method),
                'partial' => file_exists($partial) ? $partial : null,
            ];
        }
        return $result;
    }

    /**
     * Enabled OAuth methods of the current domain, id => method object.
     *
     * Unlike getOAuthProviders() this keeps methods that cannot produce an auth
     * URL right now (missing credentials): the profile still has to show an
     * account already linked through such a provider, and still has to count it
     * as a login factor — an admin clearing credentials for a minute must not
     * turn into a visitor unlinking their last way in.
     */
    public static function getOAuthMethods(): array
    {
        $result = [];
        foreach (authPluginManager::getEnabled() as $id => $method) {
            if (self::methodIsOAuth($method)) {
                $result[$id] = $method;
            }
        }
        return $result;
    }

    /**
     * Whether the domain has an enabled login method that authenticates by
     * password. Phone OTP is form-based but passwordless, so "a form method is
     * enabled" is not the same question.
     */
    public static function hasPasswordLogin(): bool
    {
        foreach (authPluginManager::getEnabled() as $method) {
            if (self::methodUsesPassword($method)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether this domain signs people in with a given contact field — 'email'
     * or 'phone'.
     *
     * The answer is read off login_methods and nothing else, because that is
     * where the two coincide: a built-in method's id IS the field it
     * authenticates by ('email', 'phone'), which is how config.php declares
     * them. This is what tells authProfileSectionEmail from
     * authProfileSectionLoginEmail — decision 2 of
     * docs/adr/001-profile-config-boundaries.md.
     *
     * Deliberately not asking plugins. A plugin authenticating by email does so
     * against its own provider, and the visitor's contact field is not the
     * credential it checks — treating it as one would take the field away from
     * the plain profile for a method that never reads it.
     */
    public static function isLoginField(string $field_id): bool
    {
        foreach (authPluginManager::getEnabled() as $id => $method) {
            if ($id === $field_id && $method instanceof authBuiltinMethod) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the method behind a login field authenticates without a password
     * — phone OTP is the one that does.
     *
     * Asked when counting how many ways in a contact has left: a field checked
     * against a password is the same factor as that password, and counting both
     * would report two ways in where there is one.
     */
    public static function isPasswordlessLoginField(string $field_id): bool
    {
        foreach (authPluginManager::getEnabled() as $id => $method) {
            if ($id === $field_id && $method instanceof authBuiltinMethod) {
                return !self::methodUsesPassword($method);
            }
        }

        return false;
    }

    /**
     * Contact fields this domain signs people in with, in login_methods order.
     *
     * @return string[]
     */
    public static function getLoginFields(): array
    {
        $result = [];
        foreach (['email', 'phone'] as $field_id) {
            if (self::isLoginField($field_id)) {
                $result[] = $field_id;
            }
        }

        return $result;
    }

    public static function getOAuthProviders(): array
    {
        $providers = [];
        foreach (authPluginManager::getEnabled() as $id => $method) {
            if (!self::methodIsOAuth($method)) {
                continue;
            }
            try {
                $auth_url = $method->getCallbackUrl();
            } catch (BadMethodCallException $e) {
                continue;
            }
            if (!$auth_url) {
                continue;
            }
            $providers[] = [
                'id'       => $id,
                'name'     => self::methodName($method),
                'auth_url' => $auth_url,
            ];
        }
        return $providers;
    }

    /**
     * CSRF token for a hidden form field — issued first for a visitor who
     * has none yet, anonymous ones included (see authCsrf).
     */
    public static function getCsrfToken(): string
    {
        return authCsrf::token();
    }

    /**
     * The full set of template variables login.html expects. Both the normal
     * form action and the OAuth callback's error path render that template, so
     * they share this single source instead of two hand-kept assign() blocks
     * that drift out of sync (a missing key makes Smarty warn or break).
     */
    public static function loginViewData(
        string $goal_url = '',
        string $error = '',
        array $step_vars = [],
        ?bool $captcha_required = null,
        string $resend_url = '',
        string $step_method = '',
        string $active_method = ''
    ): array {
        $form_methods = self::getFormMethods();
        return [
            'goal_url'         => $goal_url,
            'error'            => $error,
            'step_vars'        => $step_vars,
            // Which method's form the step_vars belong to: login.html hands
            // them only to that partial, so with email and phone both enabled
            // the OTP step never leaks into the email form (AUTH-855).
            'step_method'      => $step_method,
            'form_methods'     => $form_methods,
            // The method login.html shows open in its switcher (AUTH-65).
            'active_method'    => self::resolveActiveMethod($form_methods, $active_method),
            'oauth_providers'  => self::getOAuthProviders(),
            'csrf_token'       => self::getCsrfToken(),
            'has_recovery'     => self::hasRecovery(),
            'rememberme'       => self::isRememberMeEnabled(),
            'has_registration' => self::isRegistrationEnabled(),
            'register_url'     => self::getRegisterUrl(),
            'recovery_url'     => self::getRecoveryUrl(),
            'captcha_widget'   => self::loginCaptchaWidget($captcha_required),
            // Set only when authLoginConfirmGate blocked this attempt —
            // login.html shows the resend link next to $error only then.
            'resend_url'       => $resend_url,
            // Whether answers must not tell an account exists (AUTH-61): the
            // phone partial's code step then says a code went out *if* the
            // number is registered, true for a decoy too.
            'privacy_mode'     => authConfig::isPrivacyMode(),
        ];
    }

    /**
     * The form method login.html opens with: the one asked for — the method a
     * failed POST or a step came from, so a re-rendered page does not jump
     * back to the first method — when it is a renderable form method,
     * otherwise the first that is (AUTH-65).
     */
    private static function resolveActiveMethod(array $form_methods, string $wanted): string
    {
        $first = '';
        foreach ($form_methods as $m) {
            if (!$m['partial']) {
                continue;
            }
            if ($m['id'] === $wanted) {
                return $wanted;
            }
            if ($first === '') {
                $first = $m['id'];
            }
        }
        return $first;
    }

    /**
     * Sanitize a post-auth redirect target that originates from user input
     * (the goal_url carried through the login flow) so it can never send the
     * visitor to another site — the classic open-redirect / phishing vector.
     *
     * Only same-site destinations survive: root-relative paths ("/my/") and
     * absolute URLs whose host equals the current request host. Everything else
     * collapses to $fallback — protocol-relative "//evil.com", the "/\evil.com"
     * backslash trick browsers normalize to "//", "https://evil.com",
     * "javascript:..." and CR/LF header-injection payloads.
     */
    public static function localRedirectUrl(?string $url, string $fallback = '/'): string
    {
        $url = trim((string)$url);
        if ($url === '' || strpbrk($url, "\r\n\0") !== false) {
            return $fallback;
        }

        // Common case: a root-relative path. Reject "//" and "/\", which a
        // browser reads as protocol-relative — i.e. a jump to another host.
        if ($url[0] === '/') {
            return (isset($url[1]) && ($url[1] === '/' || $url[1] === '\\')) ? $fallback : $url;
        }

        // Absolute URL: keep it only if it points back at the current host.
        $host = parse_url($url, PHP_URL_HOST);
        if ($host !== null && strcasecmp($host, (string)waRequest::server('HTTP_HOST')) === 0) {
            return $url;
        }

        return $fallback;
    }

    public static function methodIsOAuth($method): bool
    {
        if ($method instanceof authPlugin) {
            return ($method->getInfo()['auth_type'] ?? '') === 'oauth';
        }
        if ($method instanceof authBuiltinMethod) {
            return defined(get_class($method).'::AUTH_TYPE')
                && constant(get_class($method).'::AUTH_TYPE') === 'oauth';
        }
        return false;
    }

    public static function methodName($method): string
    {
        if ($method instanceof authPlugin) {
            return $method->getName();
        }
        if ($method instanceof authBuiltinMethod) {
            return method_exists($method, 'getName') ? $method->getName() : $method->getId();
        }
        return '';
    }

    // -------------------------------------------------------------------------

    private static function methodUsesPassword($method): bool
    {
        if ($method instanceof authPlugin) {
            return (bool)($method->getInfo()['uses_password'] ?? false);
        }
        if ($method instanceof authBuiltinMethod) {
            return defined(get_class($method).'::USES_PASSWORD')
                && (bool)constant(get_class($method).'::USES_PASSWORD');
        }
        return false;
    }

}
