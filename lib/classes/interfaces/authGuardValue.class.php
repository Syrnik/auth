<?php

/**
 * Optional companion to authGuard: a guard that can judge a value on its own,
 * before any account is signed in with it (AUTH-86,
 * docs/adr/009-guard-value-check.md).
 *
 * authGuard::checkLogin() judges an account — it is given a contact id and
 * looks at whatever it needs. That cannot answer "would this value be
 * refused?" about a value not stored yet: a login email the visitor is about
 * to switch to in the profile, or the phone that would be the only way in
 * left once the email is removed. This interface is that question.
 *
 * Detected with instanceof among the guards enabled for login (guard_login
 * in the plugin's info), so a guard without it keeps working exactly as
 * before — its checkLogin() still runs at every sign-in, it simply has
 * nothing to say ahead of time.
 */
interface authGuardValue
{
    /**
     * Throw authGuardException, with a user-visible message, if signing in
     * with $value as the contact's $field_id ('email', 'phone', a plugin's
     * own field) would be refused. Fields the guard knows nothing about pass.
     *
     * Must not depend on whether an account with $value exists: the answer
     * is shown to whoever asked (docs/adr/008-account-enumeration.md).
     */
    public function checkValue(string $field_id, string $value): void;
}
