<?php

class authFrontendRegisterAction extends waViewAction
{
    use authJsonResponseTrait;

    public function execute(): void
    {
        if (!authHelper::isRegistrationEnabled()) {
            throw new waException('Регистрация отключена.', 404);
        }

        authCsrf::token();

        if (waRequest::method() === 'post') {
            $this->handlePost();
        } else {
            $this->showForm();
        }
    }

    private function showForm(array $errors = [], array $data = []): void
    {
        $this->setLayout(new authFrontendLayout());
        $this->view->assign([
            'signup_fields' => authConfig::get('signup_fields', ['firstname', 'email', 'password']),
            'errors'        => $errors,
            'data'          => $data,
            'csrf_token'    => authHelper::getCsrfToken(),
            'login_url'     => authHelper::getLoginUrl(),
            // Unconditional at every captcha_mode — see decision 5 of
            // docs/adr/003-credential-throttle.md: after_n's escalation has
            // no failed-attempt sequence to key on for a signup.
            'captcha_widget' => authHelper::getCaptchaWidget(true),
        ]);
        $this->setThemeTemplate('register.html');
    }

    private function handlePost(): void
    {
        $post = waRequest::post();
        $fields = authConfig::get('signup_fields', ['firstname', 'email', 'password']);
        $errors = [];

        // First, before the throttle hit and anything that creates a
        // contact or sends mail (AUTH-573, see authCsrf). The password is
        // never echoed back into the re-rendered form.
        if (!authCsrf::isValid()) {
            unset($post['password']);
            $this->showForm(['general' => authCsrf::errorMessage()], $post);
            return;
        }

        // Throttle: only by IP (AUTH-49) — a signup has no identifier that
        // repeats across attempts, unlike login, so there is nothing else to
        // key on. Checked before the captcha on purpose: verifyCaptcha() is
        // an outgoing HTTP call for most captcha plugins, and a blocked IP
        // shouldn't get to spend it.
        $throttle_keys = ['ip' => waRequest::getIp()];
        $throttle_state = authThrottle::check('signup', $throttle_keys);
        if ($throttle_state->blocked) {
            $this->showForm(['general' => authThrottle::blockedMessage($throttle_state->retryAfter)], $post);
            return;
        }

        // Captcha: stop immediately on failure, same as authLoginController —
        // a bad captcha shouldn't still spend guard checks (rate limits, etc.)
        // or have its error overwritten by a later guard block.
        $captcha = authPluginManager::getCaptchaPlugin();
        if ($captcha && !$captcha->verifyCaptcha($post)) {
            $this->showForm(['captcha' => 'Неверный код капчи.'], $post);
            return;
        }

        // Counts the request itself, not a failure: a signup consumes
        // resources (a new contact, a confirmation email) whether or not it
        // ends up valid, so every accepted POST past this point counts.
        authThrottle::hit('signup', $throttle_keys);

        // Guards: a guard block is final, so show it alone and stop —
        // field validation makes no sense for a signup that cannot proceed
        try {
            foreach (authPluginManager::getGuardsEnabled('signup') as $guard) {
                $guard->checkSignup($post);
            }
        } catch (authGuardException $e) {
            $this->showForm(['guard' => $e->getMessage()], $post);
            return;
        }

        // Basic field validation
        $taken_email = '';
        if (in_array('email', $fields) && empty($post['email'])) {
            $errors['email'] = 'Email обязателен.';
        } elseif (in_array('email', $fields) && !filter_var($post['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Некорректный email.';
        } elseif (in_array('email', $fields) && $this->emailTaken($post['email'])) {
            // Never a duplicate: two accounts sharing an email make the email
            // login method ambiguous (it takes the lowest id), so the second
            // registrant could never log in by email anyway. Whether to say so
            // is the privacy mode's call (AUTH-61) — see below.
            if ($this->hidesTakenEmail($fields)) {
                $taken_email = (string)$post['email'];
            } else {
                $errors['email'] = 'Этот email уже зарегистрирован.';
            }
        }
        if (in_array('password', $fields) && empty($post['password'])) {
            $errors['password'] = 'Пароль обязателен.';
        }

        if ($errors) {
            $this->showForm($errors, $post);
            return;
        }

        // Privacy mode, the address is taken (AUTH-61, docs/adr/008-account-
        // enumeration.md): no account is created, its owner is told by mail
        // instead, and the answer is the one a successful signup gets — the
        // "check your email" screen, true in both cases. Only after every
        // other check, so a form error looks the same for a taken and a free
        // address too.
        if ($taken_email !== '') {
            $this->sendTakenNotice($taken_email);
            $this->respondConfirmRequired($taken_email);
            return;
        }

        // Create contact
        $contact = new waContact();
        foreach ($fields as $field) {
            if (isset($post[$field]) && $field !== 'password') {
                $contact[$field] = $post[$field];
            }
        }
        if (in_array('password', $fields) && !empty($post['password'])) {
            $contact['password'] = $post['password'];
        }
        $contact['is_user'] = 1;
        $contact->save();

        if ($contact->getId() <= 0) {
            $this->showForm(['general' => 'Ошибка при создании аккаунта.'], $post);
            return;
        }

        wa()->event('signup', $contact);

        // Confirm by email
        if (authConfig::get('signup_confirm') && in_array('email', $fields)) {
            $email = (string)$contact->get('email', 'default');
            $token = (new authSignupConfirmModel())->createToken($contact->getId(), $email);

            $confirm_url = wa()->getRouteUrl(
                'auth/frontend/confirm',
                ['token' => $token],
                true
            );
            $this->sendConfirmEmail($email, $confirm_url);
            $this->respondConfirmRequired($email);
            return;
        }

        // Auto-login — a sign-in like any other, so the login guards decide it
        // (AUTH-86, docs/adr/009-guard-value-check.md): a guard that only
        // watches logins was never asked by the signup check above. The
        // account exists by now; it simply is not signed in.
        try {
            authGuards::checkLogin((int)$contact->getId());
        } catch (authGuardException $e) {
            $this->showForm(['guard' => $e->getMessage()], ['email' => $post['email'] ?? '']);
            return;
        }

        wa()->getAuth()->auth(['id' => $contact->getId()]);
        wa()->event('login', $contact);
        $redirect = authHelper::localRedirectUrl(authConfig::get('redirect_after_register'), authHelper::getMyUrl());

        if (waRequest::isXMLHttpRequest()) {
            $this->sendJson(['status' => 'ok', 'redirect' => $redirect]);
        } else {
            wa()->getResponse()->redirect($redirect);
        }
    }

    /**
     * Whether a taken email gets the same answer as a free one (AUTH-61).
     * Only with the confirmation email: without it a successful signup signs
     * in at once, and a taken address cannot — the difference shows anyway,
     * so the plain message is the honest answer there.
     */
    private function hidesTakenEmail(array $fields): bool
    {
        return authConfig::isPrivacyMode()
            && authConfig::get('signup_confirm')
            && in_array('email', $fields);
    }

    /**
     * The "check your email" answer — one for a new account waiting for its
     * confirmation and for a taken address whose owner got a notice.
     */
    private function respondConfirmRequired(string $email): void
    {
        if (waRequest::isXMLHttpRequest()) {
            $this->sendJson(['status' => 'confirm_required']);
        } else {
            $this->setLayout(new authFrontendLayout());
            $this->view->assign(['email' => $email]);
            $this->setThemeTemplate('register.confirm.html');
        }
    }

    /**
     * To the owner of an address someone tried to sign up with: the account
     * exists, here is the way in. Sent in place of a confirmation, so the
     * mailbox is the only place that tells the two apart.
     */
    private function sendTakenNotice(string $email): void
    {
        $body = '<p>Кто-то пытался зарегистрироваться на сайте с этим адресом. Аккаунт с ним у вас уже есть.</p>'
            . '<p><a href="' . htmlspecialchars(authHelper::getLoginUrl()) . '">Войти</a></p>';
        if (authHelper::hasRecovery()) {
            $body .= '<p>Если не помните пароль, <a href="' . htmlspecialchars(authHelper::getRecoveryUrl()) . '">восстановите его</a>.</p>';
        }
        $body .= '<p>Если это были не вы, просто не обращайте внимания на это письмо.</p>';

        try {
            $m = new waMailMessage('Попытка регистрации');
            $m->setBody($body);
            $m->setTo($email);
            $m->send();
        } catch (Exception $e) {
            waLog::log('auth register taken-email notice failed: ' . $e->getMessage(), 'auth.log');
        }
    }

    private function emailTaken(string $email): bool
    {
        $model = new waContactModel();
        return (bool) $model->query(
            "SELECT c.id FROM wa_contact_emails e
             JOIN wa_contact c ON e.contact_id = c.id
             WHERE e.email = s:email AND c.is_user > -1
             LIMIT 1",
            ['email' => $email]
        )->fetchField('id');
    }

    private function sendConfirmEmail(string $email, string $confirm_url): void
    {
        try {
            $m = new waMailMessage('Подтверждение регистрации');
            $m->setBody('<a href="' . htmlspecialchars($confirm_url) . '">Подтвердить регистрацию</a>');
            $m->setTo($email);
            $m->send();
        } catch (Exception $e) {
            waLog::log('auth register confirm email failed: ' . $e->getMessage(), 'auth.log');
        }
    }

}
