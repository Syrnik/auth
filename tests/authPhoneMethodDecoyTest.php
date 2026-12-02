<?php
/**
 * @author Serge Rodovnichenko <serge@syrnik.com>
 * @copyright Serge Rodovnichenko, 2026
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Privacy mode's answer to an unknown number on the phone sign-in (AUTH-61,
 * docs/adr/008-account-enumeration.md, decision 4): a decoy step that looks
 * like the real one and can never sign anyone in.
 *
 * Unknown numbers only, so no SMS gateway is ever reached; the verify path
 * seeds the decoy state the send path writes, with a known code, to prove
 * that even the right code does not get through.
 */
class authPhoneMethodDecoyTest extends TestCase
{
    use authTestTemporaryTablesTrait;
    use authTestConfigOverrideTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTemporaryTables('auth_throttle');
        $this->useMode('private');
    }

    protected function tearDown(): void
    {
        wa()->getStorage()->del($this->sessionKey());
        $this->tearDownTemporaryTables();
        $this->restoreAuthConfig();
        parent::tearDown();
    }

    public function testUnknownNumberGetsTheSameStepAsAKnownOne(): void
    {
        $digits = $this->unknownNumber();

        $vars = $this->stepVars(['phone' => $digits]);

        // Exactly what a real send answers with — nothing more to tell them apart by.
        $this->assertSame(['show_code_field' => true, 'phone' => $digits], $vars);
    }

    public function testDecoyStateIsARealCodeStateForNobody(): void
    {
        $digits = $this->unknownNumber();

        $this->stepVars(['phone' => $digits]);

        $state = wa()->getStorage()->get($this->sessionKey());
        $this->assertSame(0, $state['contact_id']);
        $this->assertSame($digits, $state['phone']);
        $this->assertSame(0, $state['attempts']);
        // A real bcrypt hash, as for a real code: the same CPU time.
        $this->assertSame('bcrypt', password_get_info((string)$state['hash'])['algoName']);
    }

    public function testDecoyCountsAgainstTheSendBudgetLikeARealNumber(): void
    {
        $digits = $this->unknownNumber();

        $this->stepVars(['phone' => $digits]);

        $this->assertSame(1, authThrottle::check('otp_send', ['login' => $digits])->attempts);
    }

    public function testDecoyNeverSignsInEvenWithTheRightCode(): void
    {
        $digits = $this->unknownNumber();
        $this->seedDecoy($digits, 0);

        $vars = $this->stepVars(['phone' => $digits, 'otp_code' => '123456']);

        $this->assertStringContainsString('Неверный код', (string)$vars['error']);
        // Spent an attempt like any wrong guess.
        $this->assertSame(1, wa()->getStorage()->get($this->sessionKey())['attempts']);
    }

    public function testDecoyRunsOutOfAttemptsLikeARealCode(): void
    {
        $digits = $this->unknownNumber();
        $this->seedDecoy($digits, 5);

        $this->expectException(authGuardException::class);
        $this->expectExceptionMessage('Слишком много неверных попыток');

        (new authPhoneMethod())->authenticate(['phone' => $digits, 'otp_code' => '123456']);
    }

    public function testConvenienceModeRefusesAnUnknownNumber(): void
    {
        $this->useMode('convenient');

        $this->expectException(authGuardException::class);
        $this->expectExceptionMessage('не найден');

        (new authPhoneMethod())->authenticate(['phone' => $this->unknownNumber()]);
    }

    public function testAnythingButConvenientIsPrivacyMode(): void
    {
        $this->useMode('typo');
        $this->assertTrue(authConfig::isPrivacyMode());

        $this->useMode('convenient');
        $this->assertFalse(authConfig::isPrivacyMode());
    }

    // -------------------------------------------------------------------------

    private function useMode(string $mode): void
    {
        $this->overrideAuthConfig([
            'throttle_enabled'        => true,
            'throttle_login_attempts' => 5,
            'throttle_login_window'   => 900,
            'throttle_ip_attempts'    => 30,
            'throttle_ip_window'      => 900,
            'throttle_delay'          => 2,
            'throttle_otp_delay'      => 60,
            'throttle_lockout'        => 0,
            'throttle_store'          => null,
            'captcha_mode'            => 'off',
            'privacy_mode'            => $mode,
        ]);
    }

    private function stepVars(array $params): array
    {
        $vars = null;
        try {
            (new authPhoneMethod())->authenticate($params);
        } catch (authMethodStepException $e) {
            $vars = $e->getTemplateVars();
        }
        $this->assertNotNull($vars, 'expected authMethodStepException');

        return $vars;
    }

    private function seedDecoy(string $digits, int $attempts): void
    {
        wa()->getStorage()->set($this->sessionKey(), [
            'contact_id' => 0,
            'phone'      => $digits,
            'hash'       => password_hash('123456', PASSWORD_DEFAULT),
            'expires'    => time() + 300,
            'attempts'   => $attempts,
        ]);
    }

    private function unknownNumber(): string
    {
        do {
            $digits = '7900' . random_int(1000000, 9999999);
        } while ((new waContactDataModel())->getByField(['field' => 'phone', 'value' => $digits]));

        return $digits;
    }

    private function sessionKey(): string
    {
        return (new ReflectionClass(authPhoneMethod::class))->getConstant('OTP_SESSION_KEY');
    }
}
