<?php
/**
 * @author Serge Rodovnichenko <serge@syrnik.com>
 * @copyright Serge Rodovnichenko, 2026
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * When signup hides that an email is taken (AUTH-61,
 * docs/adr/008-account-enumeration.md, decision 3): privacy mode, with the
 * confirmation email on and email among the signup fields — and only then.
 *
 * The private hidesTakenEmail() is reached through Reflection, same as
 * authFrontendChallengeActionTest: the rest of handlePost() is request, mail
 * and contact plumbing around this one decision, checked end to end on the
 * stand instead.
 */
class authFrontendRegisterPrivacyTest extends TestCase
{
    use authTestConfigOverrideTrait;

    private const FIELDS = ['firstname', 'email', 'password'];

    protected function tearDown(): void
    {
        $this->restoreAuthConfig();
        parent::tearDown();
    }

    public function testPrivacyModeWithConfirmationHidesATakenEmail(): void
    {
        $this->overrideAuthConfig(['privacy_mode' => 'private', 'signup_confirm' => true]);

        $this->assertTrue($this->hides(self::FIELDS));
    }

    public function testConvenienceModeSaysSo(): void
    {
        $this->overrideAuthConfig(['privacy_mode' => 'convenient', 'signup_confirm' => true]);

        $this->assertFalse($this->hides(self::FIELDS));
    }

    /**
     * Without the confirmation a successful signup signs in at once, which a
     * taken address cannot — the difference shows anyway.
     */
    public function testWithoutConfirmationThereIsNothingToHideBehind(): void
    {
        $this->overrideAuthConfig(['privacy_mode' => 'private', 'signup_confirm' => false]);

        $this->assertFalse($this->hides(self::FIELDS));
    }

    public function testWithoutAnEmailFieldThereIsNoMailToSend(): void
    {
        $this->overrideAuthConfig(['privacy_mode' => 'private', 'signup_confirm' => true]);

        $this->assertFalse($this->hides(['firstname', 'password']));
    }

    private function hides(array $fields): bool
    {
        $method = new ReflectionMethod(authFrontendRegisterAction::class, 'hidesTakenEmail');
        $method->setAccessible(true);
        $action = (new ReflectionClass(authFrontendRegisterAction::class))->newInstanceWithoutConstructor();

        return $method->invoke($action, $fields);
    }
}
