<?php

class authPhoneMethod extends authBuiltinMethod implements authMethod, authSteppedMethod
{
    const AUTH_TYPE  = 'form';
    // A one-time code sent to the phone, no password involved.
    const USES_PASSWORD = false;

    private const OTP_SESSION_KEY        = 'auth_phone_otp';
    private const OTP_TTL_SECONDS        = 300;
    // Guessing the 6-digit code stays capped in the session: that limit lives
    // no longer than the code itself, and resetting the session invalidates
    // both together (see decision 7 of docs/adr/003-credential-throttle.md).
    private const MAX_ATTEMPTS           = 5;

    public function getId(): string
    {
        return 'phone';
    }

    public function getName(): string
    {
        return 'Телефон (OTP)';
    }

    public function authenticate(array $params): ?int
    {
        // One number, one form, from here on: the otp_send throttle key, the
        // contact lookup, the session state and its reset on a correct code
        // all have to agree that '+7 900 123-45-67' and '79001234567' are the
        // same phone — and agree with authPhoneRecoveryProvider, which keys
        // the very same otp_send budget on the normalized number (AUTH-572).
        $phone = $this->getStepSubject($params);

        if ($phone === '') {
            throw new authGuardException('Введите номер телефона.');
        }

        if ($this->isStepContinuation($params)) {
            return $this->verifyOtp($phone, trim((string)$params['otp_code']));
        }

        return $this->sendOtp($phone);
    }

    public function getStepSubject(array $params): string
    {
        return authProfileValues::normalizePhone(trim((string)($params['phone'] ?? '')));
    }

    /**
     * Only a POST that verifies a code — never one that can reach sendOtp():
     * a live authLoginStepPass lets this skip the captcha (AUTH-856), and
     * the captcha is what guards the paid SMS. "Send the code again" submits
     * the same step-2 form, so a code the visitor already typed still rides
     * along — the flag, not an empty otp_code, is what says "resend" here
     * (AUTH-855).
     */
    public function isStepContinuation(array $params): bool
    {
        return trim((string)($params['otp_code'] ?? '')) !== '' && empty($params['otp_resend']);
    }

    public function handleCallback(array $params): authCallbackResult
    {
        throw new BadMethodCallException('Phone method does not support OAuth callbacks.');
    }

    public function getCallbackUrl(): string
    {
        throw new BadMethodCallException('Phone method does not have a callback URL.');
    }

    // -------------------------------------------------------------------------

    private function sendOtp(string $phone): ?int
    {
        // SMS is a paid resource, so resends/sends are capped the same way as
        // any other throttled scope — by IP and by the typed phone — rather
        // than the ad hoc session cooldown this used to be (decision 7 of
        // docs/adr/003-credential-throttle.md). Not a credential-guessing
        // scope, so it never touches the 'login' counter.
        $keys = ['ip' => waRequest::getIp(), 'login' => $phone];
        $state = authThrottle::check('otp_send', $keys);
        if ($state->blocked) {
            throw new authMethodStepException([
                'show_code_field' => true,
                'phone'           => $phone,
                'error'           => sprintf(
                    'Код уже отправлен. Повторная отправка через %d сек.',
                    $state->retryAfter
                ),
            ]);
        }
        authThrottle::hit('otp_send', $keys);

        $contact = $this->findByPhone($phone);
        $privacy = authConfig::isPrivacyMode();
        if (!$contact && !$privacy) {
            throw new authGuardException('Пользователь с таким номером не найден.');
        }

        // Privacy mode, unknown number (AUTH-61, docs/adr/008-account-
        // enumeration.md): a decoy, the same one authPhoneRecoveryProvider
        // issues — the same state, the same real bcrypt hash of a real code
        // (so the step costs the same CPU), the same answer; only no SMS
        // goes out. contact_id 0 is what verifyOtp() refuses to sign in as,
        // whatever code is typed. The otp_send throttle above already
        // counted this number exactly like a real one.
        $contact_id = $contact ? (int)$contact['id'] : 0;

        $now  = time();
        $code = (string)random_int(100000, 999999);
        wa()->getStorage()->set(self::OTP_SESSION_KEY, [
            'contact_id' => $contact_id,
            'phone'      => $phone,
            // Never keep the plain code in the session store.
            'hash'       => password_hash($code, PASSWORD_DEFAULT),
            'expires'    => $now + self::OTP_TTL_SECONDS,
            'attempts'   => 0,
        ]);

        if ($contact_id > 0) {
            $this->sendSms($phone, $code);
        }

        // The number travels with every step: step 2 has to post it back,
        // authenticate() refuses without it and verifyOtp() matches it
        // against the session state. In privacy mode the step's own wording
        // (phone.login_form.html, $privacy_mode) is what is true for a real
        // number and a decoy alike: a code went out if it is registered.
        throw new authMethodStepException(['show_code_field' => true, 'phone' => $phone]);
    }

    private function verifyOtp(string $phone, string $code): int
    {
        $stored = wa()->getStorage()->get(self::OTP_SESSION_KEY);

        if (!$stored || $stored['phone'] !== $phone || time() > ($stored['expires'] ?? 0)) {
            wa()->getStorage()->del(self::OTP_SESSION_KEY);
            throw new authMethodStepException([
                'show_code_field' => true,
                'phone'           => $phone,
                'error'           => 'Код устарел. Запросите новый.',
            ]);
        }

        // Cap guesses so a 6-digit code can't be brute-forced within its TTL.
        if (($stored['attempts'] ?? 0) >= self::MAX_ATTEMPTS) {
            wa()->getStorage()->del(self::OTP_SESSION_KEY);
            throw new authGuardException('Слишком много неверных попыток. Запросите новый код.');
        }

        // A decoy (contact_id 0, see sendOtp()) fails exactly like a wrong
        // code — the same attempt spent, the same message — even if the code
        // its never-sent hash was made of is guessed: it has no one to sign
        // in as.
        $contact_id = (int)($stored['contact_id'] ?? 0);
        if ($contact_id <= 0 || !password_verify($code, (string)($stored['hash'] ?? ''))) {
            $stored['attempts'] = (int)($stored['attempts'] ?? 0) + 1;
            wa()->getStorage()->set(self::OTP_SESSION_KEY, $stored);
            $left = self::MAX_ATTEMPTS - $stored['attempts'];
            throw new authMethodStepException([
                'show_code_field' => true,
                'phone'           => $phone,
                'error'           => $left > 0
                    ? sprintf('Неверный код. Осталось попыток: %d.', $left)
                    : 'Неверный код.',
            ]);
        }

        wa()->getStorage()->del(self::OTP_SESSION_KEY);

        // Proving control of this phone means the sends *to it* were
        // legitimate — clears the identifier's otp_send counter the same
        // way a successful login clears scope 'login' (see authThrottle's
        // own docblock). Never the IP key: this says nothing about whatever
        // other numbers that IP has been requesting codes for.
        authThrottle::reset('otp_send', ['login' => $phone]);

        // A correct code IS the proof: this is one of the four sites that
        // stamp confirmed (docs/adr/005-value-confirmation.md), and the only
        // one where the login value's own authentication mechanism is what
        // proves it — see authLoginConfirmGate for why the strict-login gate
        // must never run ahead of this stamp for this method specifically.
        authContactStatus::confirmPhone($contact_id, $phone);

        return $contact_id;
    }

    private function findByPhone(string $phone): ?array
    {
        $model = new waContactModel();
        $sql = "SELECT c.* FROM wa_contact c
                JOIN wa_contact_data d ON c.id = d.contact_id AND d.field = 'phone'
                WHERE d.value = s:phone
                  AND d.sort = 0
                  AND c.password != ''
                  AND c.is_user > -1
                ORDER BY c.id LIMIT 1";

        return $model->query($sql, ['phone' => $phone])->fetchAssoc() ?: null;
    }

    private function sendSms(string $phone, string $code): void
    {
        // SMS sending is handled by the system's SMS plugins.
        // Use wa()-based SMS sending or throw if not configured.
        $sms = new waSMS();
        $sms->send($phone, "Ваш код подтверждения: {$code}");
    }
}
