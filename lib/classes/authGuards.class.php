<?php

/**
 * The one place the login guards are run from (AUTH-86,
 * docs/adr/009-guard-value-check.md).
 *
 * Every path that ends in a session — sign-in by form, OAuth, a completed
 * password recovery, a followed signup confirmation link, a signup that
 * signs in at once — asks checkLogin() first; a second factor completes a
 * sign-in that already passed it. Before this the first three looped over
 * the guards on their own, and the other three let a blocked account in.
 */
class authGuards
{
    /**
     * Throws authGuardException with the first refusing guard's message.
     */
    public static function checkLogin(int $contact_id): void
    {
        foreach (authPluginManager::getGuardsEnabled('login') as $guard) {
            $guard->checkLogin($contact_id);
        }
    }

    /**
     * Throws authGuardException if any login guard that can judge a value
     * on its own (authGuardValue) refuses $value as $field_id.
     */
    public static function checkValue(string $field_id, string $value): void
    {
        foreach (authPluginManager::getGuardsEnabled('login') as $guard) {
            if ($guard instanceof authGuardValue) {
                $guard->checkValue($field_id, $value);
            }
        }
    }

    public static function allowsValue(string $field_id, string $value): bool
    {
        try {
            self::checkValue($field_id, $value);
        } catch (authGuardException $e) {
            return false;
        }

        return true;
    }
}
