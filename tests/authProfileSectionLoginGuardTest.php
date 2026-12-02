<?php
/**
 * @author Serge Rodovnichenko <serge@syrnik.com>
 * @copyright Serge Rodovnichenko, 2026
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The profile's login sections and the login guards (AUTH-86,
 * docs/adr/009-guard-value-check.md): a login value a guard refuses is
 * refused before any proof goes out and again once proven, and a way in a
 * guard shuts does not count as the one left when another is removed.
 *
 * blackmailguard with '*@blocked.test' is the guard; real contacts,
 * shadowed auth_profile_confirm and auth_throttle.
 */
class authProfileSectionLoginGuardTest extends TestCase
{
    use authTestContactFixtureTrait;
    use authTestConfigOverrideTrait;
    use authTestTemporaryTablesTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTemporaryTables(['auth_profile_confirm', 'auth_throttle']);
        authProfileFields::clearCache();
    }

    protected function tearDown(): void
    {
        $this->tearDownTemporaryTables();
        $this->restoreAuthConfig();
        authProfileFields::clearCache();
        $this->tearDownTestContacts();
        parent::tearDown();
    }

    public function testABlockedLoginValueIsRefusedBeforeAnyProofIsSent(): void
    {
        $this->useGuard(['email']);
        $contact = $this->createTestContact(['email' => 'mine-' . uniqid() . '@allowed.test', 'password' => 'x']);
        $blocked = 'new-' . uniqid() . '@blocked.test';

        $section = new authProfileSectionLoginEmail($contact);
        $url = $section->getConfirmationUrl(['email' => [0 => ['value' => $blocked]]], 0);

        $this->assertNull($url);
        $this->assertStringContainsString('запрещён', implode(' ', $this->flattenErrors($section->getErrors())));
        $this->assertSame(0, (int)(new authProfileConfirmModel())->countByField('contact_id', $contact->getId()));
        // And save() does not write it straight through either.
        $this->assertFalse($section->save(['email' => [0 => ['value' => $blocked]]], 0));
    }

    public function testAnAllowedLoginValueStillGoesToConfirmation(): void
    {
        $this->useGuard(['email']);
        $contact = $this->createTestContact(['email' => 'mine-' . uniqid() . '@allowed.test', 'password' => 'x']);
        $value = 'new-' . uniqid() . '@allowed.test';

        $section = new authProfileSectionLoginEmail($contact);
        $section->getConfirmationUrl(['email' => [0 => ['value' => $value]]], 0);

        $this->assertSame([], $this->flattenErrors($section->getErrors()));
        $this->assertSame(1, (int)(new authProfileConfirmModel())->countByField('contact_id', $contact->getId()));
    }

    public function testASecondaryValueIsNoBusinessOfTheGuard(): void
    {
        $this->useGuard(['email']);
        $contact = $this->createTestContact(['email' => 'mine-' . uniqid() . '@allowed.test', 'password' => 'x']);

        $section = new authProfileSectionLoginEmail($contact);

        $this->assertNull($section->getConfirmationUrl(['email' => [1 => ['value' => 'extra@blocked.test']]], 1));
        $this->assertSame([], $this->flattenErrors($section->getErrors()));
    }

    public function testABlockedValueIsRefusedOnceProvenToo(): void
    {
        $this->useGuard(['email']);
        $contact = $this->createTestContact(['email' => 'mine-' . uniqid() . '@allowed.test', 'password' => 'x']);

        $section = new authProfileSectionLoginEmail($contact);

        $this->assertFalse($section->applyConfirmedValue('late-' . uniqid() . '@blocked.test'));
        $this->assertStringContainsString('запрещён', implode(' ', $this->flattenErrors($section->getErrors())));
    }

    public function testABlockedEmailIsNoWayInLeftWhenThePhoneGoes(): void
    {
        $this->useGuard(['phone', 'email']);
        $contact = $this->createTestContact([
            'phone'    => $this->unknownNumber(),
            'email'    => 'left-' . uniqid() . '@blocked.test',
            'password' => 'x',
        ]);

        $section = new authProfileSectionLoginPhone($contact);

        $this->assertNotNull($section->getRemovalLock(0));
    }

    public function testAnAllowedEmailIsAWayInLeftWhenThePhoneGoes(): void
    {
        $this->useGuard(['phone', 'email']);
        $contact = $this->createTestContact([
            'phone'    => $this->unknownNumber(),
            'email'    => 'left-' . uniqid() . '@allowed.test',
            'password' => 'x',
        ]);

        $section = new authProfileSectionLoginPhone($contact);

        $this->assertNull($section->getRemovalLock(0));
    }

    // -------------------------------------------------------------------------

    private function useGuard(array $login_methods): void
    {
        $this->overrideAuthConfig([
            'login_methods'    => $login_methods,
            'throttle_enabled' => true,
            'guard_plugins'    => ['blackmailguard'],
            'plugin_settings'  => ['blackmailguard' => ['rules' => ['*@blocked.test']]],
        ]);
    }

    private function unknownNumber(): string
    {
        do {
            $digits = '7900' . random_int(1000000, 9999999);
        } while ((new waContactDataModel())->getByField(['field' => 'phone', 'value' => $digits]));

        return $digits;
    }

    private function flattenErrors(array $errors): array
    {
        $flat = [];
        foreach ($errors as $messages) {
            foreach ((array)$messages as $message) {
                $flat[] = (string)$message;
            }
        }
        return $flat;
    }
}
