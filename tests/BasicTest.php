<?php

class BasicTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->contest = \App\Models\Contest::factory()->create();
        $this->sessionCookieName = 'ctvero_rocnich_obdobi_session';
    }

    public function tearDown(): void
    {
        $this->contest->delete();
        parent::tearDown();
    }

    public function testIndex()
    {
        $response = $this->get('/lang/cs');

        $response = $this->get('/');
        $response->assertSeeTextInOrder([
            'Čtvero ročních období',
            'CB soutěž',
        ]);
        $response->assertStatus(200);
    }

    public function testGalleryReservesOnePhotoWhileLoading()
    {
        $response = $this->get('/');
        $images = config('ctvero.headerImages');
        $response->assertSee('src="/static/img/gallery-img-'.array_key_first($images).'.jpg"', false);
        $html = $response->getContent();
        $this->assertSame(count($images), substr_count($html, '<img width="1280" height="480"'));
        $this->assertSame(count($images) - 1, substr_count($html, 'data-lazy="/static/img/gallery-img-'));
    }

    public function testIndexCsLocale()
    {
        $response = $this->get('/', $headers = [ 'Accept-Language' => 'cs' ]);
        $response->assertSeeTextInOrder([
            'Čtvero ročních období',
            'CB soutěž',
        ]);
        $response->assertStatus(200);
    }

    public function testIndexDeLocale()
    {
        $response = $this->get('/', $headers = [ 'Accept-Language' => 'de-AT' ]);
        $response->assertSeeTextInOrder([
            'Die vier Jahreszeiten',
            'CB-Wettbewerb',
        ]);
        $response->assertStatus(200);
    }

    public function testIndexEnLocale()
    {
        $response = $this->get('/', $headers = [ 'Accept-Language' => 'en-US' ]);
        $response->assertSeeTextInOrder([
            'The Four Seasons',
            'CB-Contest',
        ]);
        $response->assertStatus(200);
    }

    public function testIndexMultipleLocalesDePreferred()
    {
        $response = $this->get('/', $headers = [ 'Accept-Language' => 'de-AT,cs' ]);
        $response->assertSeeTextInOrder([
            'Die vier Jahreszeiten',
            'CB-Wettbewerb',
        ]);
        $response->assertStatus(200);
    }

    public function testIndexMultipleLocalesEnPreferred()
    {
        $response = $this->get('/', $headers = [ 'Accept-Language' => 'en-US,cs' ]);
        $response->assertSeeTextInOrder([
            'The Four Seasons',
            'CB-Contest',
        ]);
        $response->assertStatus(200);
    }

    public function testIndexFallbackLocale()
    {
        $response = $this->get('/', $headers = [ 'Accept-Language' => 'unsupported' ]);
        $response->assertSeeTextInOrder([
            'Čtvero ročních období',
            'CB soutěž',
        ]);
        $response->assertStatus(200);
    }

    public function testSwitchLocaleToCs()
    {
        $response = $this->get('/lang/cs');
        $sessionCookie = $response->getCookie($this->sessionCookieName);
        $response = $this->get('/', $headers = [ 'Set-Cookie' => $this->sessionCookieName . '=' . $sessionCookie ]);
        $response->assertSeeTextInOrder([
            'Čtvero ročních období',
            'CB soutěž',
        ]);
        $response->assertStatus(200);
    }

    public function testSwitchLocaleToDe()
    {
        $response = $this->get('/lang/de');
        $sessionCookie = $response->getCookie($this->sessionCookieName);
        $response = $this->get('/', $headers = [ 'Set-Cookie' => $this->sessionCookieName . '=' . $sessionCookie ]);
        $response->assertSeeTextInOrder([
            'Die vier Jahreszeiten',
            'CB-Wettbewerb',
        ]);
        $response->assertStatus(200);
    }

    public function testSwitchLocaleToUnsupported()
    {
        $response = $this->get('/lang/unsupported');
        $response->assertStatus(422);
    }

    public function test404()
    {
        $response = $this->get('/non-existing-page');
        $response->assertStatus(404);
    }

    public function testResults()
    {
        $response = $this->get('/results');
        $response->assertStatus(200);
    }

    public function testResultsOldUrl()
    {
        $response = $this->get('/vysledky');
        $response->assertStatus(302);
    }

    public function testSubmissionForm()
    {
        $response = $this->get('/submission');
        $response->assertStatus(200);
    }

    public function testSubmissionFormOldUrl()
    {
        $response = $this->get('/hlaseni');
        $response->assertStatus(302);
    }

    public function testSubmissionFormInvalidStep()
    {
        $response = $this->get('/lang/cs');

        $response = $this->get('/submission?step=999999999');
        $response->assertSeeText('Neplatný formulářový krok');
        $response->assertStatus(422);
    }

    public function testCalendar()
    {
        $response = $this->get('/calendar?contest=Jaro 2021');
        $response->assertDownload();
        $response->assertStatus(200);
    }

    public function testCalendarOldUrl()
    {
        $response = $this->get('/kalendar?soutez=Jaro 2021');
        $response->assertStatus(302);
    }

    public function testCalendarLinkInIndexPage()
    {
        $response = $this->get('/');
        $response->assertSee('/calendar?contest=');
        $response->assertStatus(200);
    }

    public function testCalendarBadRequest()
    {
        $response = $this->get('/calendar');
        $response->assertStatus(400);
    }

    public function testCalendarNonExistingContest()
    {
        $response = $this->get('/calendar?contest=Neexistující soutěž');
        $response->assertStatus(404);
    }

    public function testRecaptchaOnMessageSend()
    {
        if (! config('ctvero.recaptchaSiteKey')) {
            $this->markTestSkipped('ReCAPTCHA is not configured.');
        }
        $originalConfig = config('app.env');
        config([ 'app.env' => 'production' ]);
        $response = $this->get('/');
        $csrf = (new \DiDom\Document($response->getContent()))->first('input[name=_csrf]')->value;
        $response->assertSee('recaptcha/api.js?render=test-site-key');
        $response->assertSee('data-form="contact-form"', false);
        $response = $this->post('/message', [
            '_csrf' => $csrf,
            'name' => 'Test',
            'email' => 'test@example.test',
            'subject' => 'Missing token',
            'message' => 'Test',
        ]);
        $response->assertStatus(302);
        $this->assertSame(['Zprávu se nepodařilo odeslat, zkuste to prosím později.'],
            $this->app['session.store']->get('messageErrors'));
        config([ 'app.env' => $originalConfig ]);
    }

    public function testMessageSendDoesNotRequireLoginWhenRecaptchaSiteKeyMissing()
    {
        $originalConfig = config('app.env');
        config([
            'app.env' => 'production',
            'ctvero.recaptchaSiteKey' => null,
            'ctvero.recaptchaSecret' => null,
            'ctvero.recaptchaEnterpriseProjectId' => 'test-project',
            'ctvero.recaptchaEnterpriseApiKey' => 'test-api-key',
        ]);

        $response = $this->get('/');
        $doc = new \DiDom\Document($response->getContent(), false);
        $csrfToken = $doc->first('form#contact-form input[name=_csrf]')->value;

        $response = $this->post('/message', [
            '_csrf' => $csrfToken,
            'name' => 'Tester',
            'email' => 'tester@example.com',
            'subject' => 'Hello',
            'message' => 'Test message',
        ]);

        $this->assertTrue(in_array($response->getStatusCode(), [200, 302], true));
        config([ 'app.env' => $originalConfig ]);
    }

    public function testWrongMethodOnMessageSend()
    {
        $response = $this->get('/message');
        $response->assertStatus(405);
    }

    public function testRecaptchaOnSubmissionSend()
    {
        if (! config('ctvero.recaptchaSiteKey')) {
            $this->markTestSkipped('ReCAPTCHA is not configured.');
        }
        $originalConfig = config('app.env');
        config([ 'app.env' => 'production' ]);
        $response = $this->get('/submission');
        $csrf = (new \DiDom\Document($response->getContent()))->first('input[name=_csrf]')->value;
        $response = $this->post('/submission', [ '_csrf' => $csrf, 'step' => 1 ]);
        $response->assertStatus(403);
        config([ 'app.env' => $originalConfig ]);
    }

    public function testSubmissionSendDoesNotRequireLoginWhenRecaptchaSiteKeyMissing()
    {
        $originalConfig = config('app.env');
        config([
            'app.env' => 'production',
            'ctvero.recaptchaSiteKey' => null,
            'ctvero.recaptchaSecret' => null,
            'ctvero.recaptchaEnterpriseProjectId' => 'test-project',
            'ctvero.recaptchaEnterpriseApiKey' => 'test-api-key',
        ]);

        $response = $this->get('/submission');
        $doc = new \DiDom\Document($response->getContent(), false);
        $csrfToken = $doc->first('form#submission-form input[name=_csrf]')->value;

        $response = $this->post('/submission', [
            '_csrf' => $csrfToken,
            'step' => 2,
        ]);

        $this->assertNotSame(403, $response->getStatusCode());
        config([ 'app.env' => $originalConfig ]);
    }

    public function testRecaptchaOnSubmissionSendStepTwo()
    {
        if (! config('ctvero.recaptchaSiteKey')) {
            $this->markTestSkipped('ReCAPTCHA is not configured.');
        }
        $originalConfig = config('app.env');
        config([ 'app.env' => 'production' ]);
        $response = $this->get('/submission');
        $csrf = (new \DiDom\Document($response->getContent()))->first('input[name=_csrf]')->value;
        $response = $this->post('/submission', [ '_csrf' => $csrf, 'step' => 2 ]);
        $response->assertStatus(403);
        config([ 'app.env' => $originalConfig ]);
    }

    public function testContests()
    {
        $response = $this->get('/contests');
        $response->assertStatus(200);
    }

    public function testContest()
    {
        $response = $this->get('/contest/'.rawurlencode('Jaro 2021'));
        $response->assertStatus(200);
    }

    public function testContestNonExisting()
    {
        $response = $this->get('/contest/'.rawurlencode('Neexistující soutěž'));
        $response->assertStatus(404);
    }

    public function testContact()
    {
        $response = $this->get('/contact');
        $response->assertStatus(302);
        $response->assertSeeTextInOrder([
            'Redirecting to ',
            '#contact-message',
        ]);
    }
}
