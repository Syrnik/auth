<?php

abstract class authBuiltinMethod
{
    abstract public function getId(): string;

    /**
     * Absolute path to a template in themes/default/ directory.
     * Returns null if the template does not exist.
     */
    public function getTemplatePath(string $part): ?string
    {
        $path = wa()->getAppPath('themes/default/' . $this->getId() . '.' . $part . '.html', 'auth');
        return file_exists($path) ? $path : null;
    }

    /**
     * Spends the time a password check takes, for a sign-in whose
     * identifier matched no account (AUTH-61, docs/adr/008-account-
     * enumeration.md). The answer is already the same either way ("user not
     * found or wrong password"); without this, its timing was not: a known
     * identifier paid for a bcrypt check, an unknown one returned at once.
     *
     * Checked against a hash made by this server's own
     * waContact::getPasswordHash(), cached for good, so its cost is the one
     * new passwords here get — not a constant baked in at some other cost
     * (PHP 8.4 raised the default from 10 to 12).
     */
    protected static function spendPasswordCheck(string $password): void
    {
        waContact::verifyPasswordHash($password, self::dummyPasswordHash());
    }

    private static function dummyPasswordHash(): string
    {
        $cache = new waVarExportCache('dummy_password_hash', -1, 'auth');
        $hash  = $cache->get();
        if (!is_string($hash) || $hash === '') {
            $hash = waContact::getPasswordHash(bin2hex(random_bytes(16)));
            $cache->set($hash);
        }
        return $hash;
    }
}
