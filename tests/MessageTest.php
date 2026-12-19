<?php

use DiDom\Document;

class MessageTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->app['config']->set('mail.default', 'array');
        $this->app['config']->set('ctvero.ownerMail', 'owner@example.com');

        $response = $this->get('/lang/cs');
        $response = $this->get('/');

        // CSRF
        $doc = new Document($response->getContent(), false);
        $this->csrfToken = $doc->first('form#contact-form input[name=_csrf]')->value;
    }

    public function testMessageFormMissingCsrf()
    {
        $response = $this->post('/message', []);
        $response->assertStatus(302);
        $response = $this->get('/');
        $response->assertSeeText('Zprávu se nepodařilo odeslat, zkuste to prosím později.');
    }

    public function testMessageFormMissingData()
    {
        $response = $this->post('/message', [ '_csrf' => $this->csrfToken ]);
        $response->assertHeaderMissing('X-4RO-Recaptcha');
        $response = $this->get('/');
        $response->assertSeeText('Pole name je vyžadováno.');
        $response->assertSeeText('Pole email je vyžadováno.');
        $response->assertSeeText('Pole subject je vyžadováno.');
        $response->assertSeeText('Pole message je vyžadováno.');
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testEmptyContactReportsOnlyVerifiedCaptcha(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        config([
            'app.env' => 'production',
            'ctvero.recaptchaSiteKey' => 'fixture',
            'ctvero.recaptchaSecret' => 'fixture',
            'ctvero.recaptchaEnterpriseProjectId' => '',
            'ctvero.recaptchaEnterpriseApiKey' => '',
        ]);
        $captcha = Mockery::mock('overload:ReCaptcha\ReCaptcha');
        $captcha->shouldReceive('setScoreThreshold')->andReturnSelf();
        $captcha->shouldReceive('verify')->with('test-token', Mockery::any())->andReturnSelf();
        $captcha->shouldReceive('isSuccess')->andReturnTrue();
        $this->post('/message', ['_csrf' => $this->csrfToken, 'g-recaptcha-response' => 'test-token'])
            ->assertRedirect('/')
            ->assertHeader('X-4RO-Recaptcha', 'verified')
            ->assertSessionHas('messageErrors', fn ($errors) => count($errors) === 4);
        \Illuminate\Support\Facades\Mail::assertNothingSent();
    }

    public static function captchaRejections(): array
    {
        return [
            [['score-threshold-not-met'], 'submit', true],
            [['score-threshold-not-met', 'invalid-input-response'], 'submit', false],
            [['score-threshold-not-met'], 'other', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    #[\PHPUnit\Framework\Attributes\DataProvider('captchaRejections')]
    public function testOnlyConfirmedLowScoreIsReported(array $errors, string $action, bool $confirmed): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        config([
            'app.env' => 'production',
            'ctvero.recaptchaSiteKey' => 'fixture',
            'ctvero.recaptchaSecret' => 'fixture',
            'ctvero.recaptchaScoreThreshold' => 0.5,
            'ctvero.recaptchaEnterpriseProjectId' => '',
            'ctvero.recaptchaEnterpriseApiKey' => '',
        ]);
        $captcha = Mockery::mock('overload:ReCaptcha\ReCaptcha');
        $captcha->shouldReceive('setScoreThreshold')->andReturnSelf();
        $captcha->shouldReceive('verify')->andReturn(new \ReCaptcha\Response(
            false, $errors, parse_url(url('/'), PHP_URL_HOST), '', '', 0.1, $action
        ));
        $response = $this->post('/message', ['_csrf' => $this->csrfToken, 'g-recaptcha-response' => 'test-token'])
            ->assertRedirect('/')
            ->assertSessionHas('messageErrors', fn ($errors) => count($errors) === 1);
        if ($confirmed) {
            $response->assertHeader('X-4RO-Recaptcha', 'rejected-score');
        } else {
            $response->assertHeaderMissing('X-4RO-Recaptcha');
        }
        \Illuminate\Support\Facades\Mail::assertNothingSent();
    }

    public function testSkippedCaptchaCannotReportSuccess(): void
    {
        config([
            'app.env' => 'production',
            'ctvero.recaptchaSiteKey' => 'fixture',
            'ctvero.recaptchaSecret' => '',
            'ctvero.recaptchaEnterpriseProjectId' => '',
            'ctvero.recaptchaEnterpriseApiKey' => '',
        ]);
        $this->post('/message', ['_csrf' => $this->csrfToken, 'g-recaptcha-response' => 'test-token'])
            ->assertHeaderMissing('X-4RO-Recaptcha');
    }

    public function testMessageFormWrongMail()
    {
        $response = $this->post('/message', [
            '_csrf' => $this->csrfToken,
            'name' => 'Tester',
            'email' => 'Wrong mail address',
        ]);
        $response = $this->get('/');
        $response->assertSeeText('Pole email obsahuje neplatnou e-mailovou adresu.');
    }

    public function testMessageFormValidDataDoesNot500()
    {
        $response = $this->post('/message', [
            '_csrf' => $this->csrfToken,
            'name' => 'Tester',
            'email' => 'tester@example.com',
            'subject' => 'Hello',
            'message' => 'Test message',
        ]);

        $this->assertTrue(in_array($response->getStatusCode(), [200, 302], true));
        $response = $this->get('/');
        $response->assertSeeText('Zpráva byla');
    }
}
