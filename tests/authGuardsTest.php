<?php
/**
 * @author Serge Rodovnichenko <serge@syrnik.com>
 * @copyright Serge Rodovnichenko, 2026
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * authGuards — the single runner for the login guards and the optional
 * value check (AUTH-86, docs/adr/009-guard-value-check.md), against the real
 * blackmailguard plugin (implements authGuardValue for email) and testguard
 * (a guard without it, signup only).
 */
class authGuardsTest extends TestCase
{
    use authTestContactFixtureTrait;
    use authTestConfigOverrideTrait;

    protected function tearDown(): void
    {
        $this->restoreAuthConfig();
        $this->tearDownTestContacts();
        parent::tearDown();
    }

    public function testValueCheckRefusesWhatTheGuardBlocks(): void
    {
        $this->useGuards(['blackmailguard']);

        $this->expectException(authGuardException::class);
        $this->expectExceptionMessage('запрещён');

        authGuards::checkValue('email', 'someone@blocked.test');
    }

    public function testValueCheckPassesOtherValuesAndOtherFields(): void
    {
        $this->useGuards(['blackmailguard']);

        $this->assertTrue(authGuards::allowsValue('email', 'someone@allowed.test'));
        // The guard knows nothing about phones: not its business.
        $this->assertTrue(authGuards::allowsValue('phone', 'someone@blocked.test'));
    }

    public function testExceptionRuleWinsInTheValueCheckToo(): void
    {
        $this->useGuards(['blackmailguard'], ['*@blocked.test', '!vip@blocked.test']);

        $this->assertTrue(authGuards::allowsValue('email', 'vip@blocked.test'));
    }

    public function testAGuardWithoutTheValueCheckChangesNothing(): void
    {
        // testguard is signup-only and does not implement authGuardValue.
        $this->useGuards(['testguard']);

        $this->assertTrue(authGuards::allowsValue('email', 'someone@example.com'));
    }

    public function testNoGuardsAllowEverything(): void
    {
        $this->useGuards([]);

        $this->assertTrue(authGuards::allowsValue('email', 'someone@blocked.test'));
    }

    public function testLoginCheckJudgesTheAccount(): void
    {
        $this->useGuards(['blackmailguard']);
        $blocked = $this->createTestContact(['email' => 'g-' . uniqid() . '@blocked.test']);
        $allowed = $this->createTestContact(['email' => 'g-' . uniqid() . '@allowed.test']);

        authGuards::checkLogin((int)$allowed->getId());

        $this->expectException(authGuardException::class);
        authGuards::checkLogin((int)$blocked->getId());
    }

    // -------------------------------------------------------------------------

    private function useGuards(array $guards, array $rules = ['*@blocked.test']): void
    {
        $this->overrideAuthConfig([
            'guard_plugins'   => $guards,
            'plugin_settings' => ['blackmailguard' => ['rules' => $rules]],
        ]);
    }
}
