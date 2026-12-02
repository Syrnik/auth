<?php
/**
 * @author Serge Rodovnichenko <serge@syrnik.com>
 * @copyright Serge Rodovnichenko, 2026
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Changing the profile login to a value that is someone else's (AUTH-61,
 * docs/adr/008-account-enumeration.md, decision 5): convenience mode refuses
 * up front, privacy mode sends the proof as for any value and refuses only
 * once it is proven — so the answer to the request itself never tells.
 *
 * Real contacts (isTaken() is real SQL), shadowed auth_profile_confirm and
 * auth_throttle (startConfirmation() issues a row and hits otp_send).
 */
class authProfileSectionLoginPrivacyTest extends TestCase
{
    use authTestContactFixtureTrait;
    use authTestConfigOverrideTrait;
    use authTestTemporaryTablesTrait;

    private const TAKEN_MESSAGE = 'This value is already used by another account.';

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

    public function testConvenienceModeRefusesATakenValueUpFront(): void
    {
        $this->useMode('convenient');
        [$mine, $theirs] = $this->twoContacts();

        $section = new authProfileSectionLoginEmail($mine);
        $url = $section->getConfirmationUrl(['email' => [0 => ['value' => $theirs]]], 0);

        $this->assertNull($url);
        $this->assertContains(_w(self::TAKEN_MESSAGE), $this->flattenErrors($section->getErrors()));
        $this->assertSame(0, $this->pendingRows($mine));
    }

    public function testPrivacyModeSendsTheProofForATakenValueToo(): void
    {
        $this->useMode('private');
        [$mine, $theirs] = $this->twoContacts();

        $section = new authProfileSectionLoginEmail($mine);
        $section->getConfirmationUrl(['email' => [0 => ['value' => $theirs]]], 0);

        $this->assertNotContains(_w(self::TAKEN_MESSAGE), $this->flattenErrors($section->getErrors()));
        // The same request a free value makes: a pending change, counted
        // against the send budget.
        $this->assertSame(1, authThrottle::check('otp_send', ['login' => $theirs])->attempts);
    }

    public function testPrivacyModeStillRefusesATakenValueOnceProven(): void
    {
        $this->useMode('private');
        [$mine, $theirs] = $this->twoContacts();

        $section = new authProfileSectionLoginEmail($mine);

        $this->assertFalse($section->applyConfirmedValue($theirs));
        $this->assertContains(_w(self::TAKEN_MESSAGE), $this->flattenErrors($section->getErrors()));
    }

    // -------------------------------------------------------------------------

    private function useMode(string $mode): void
    {
        $this->overrideAuthConfig([
            'login_methods'    => ['email'],
            'throttle_enabled' => true,
            'privacy_mode'     => $mode,
        ]);
    }

    /**
     * @return array{0: waContact, 1: string} this visitor's contact, and the
     *         login email of another account
     */
    private function twoContacts(): array
    {
        $mine   = $this->createTestContact(['email' => 'mine-' . uniqid() . '@example.test', 'password' => 'irrelevant']);
        $theirs = 'theirs-' . uniqid() . '@example.test';
        $this->createTestContact(['email' => $theirs, 'password' => 'irrelevant']);

        return [$mine, $theirs];
    }

    private function pendingRows(waContact $contact): int
    {
        return (int)(new authProfileConfirmModel())->countByField('contact_id', $contact->getId());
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
