<?php

use App\Http\Middleware\DeploymentCheck;
use DiDom\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class RecaptchaBrowserTest extends TestCase
{
    private const RELEASE = 'releaseabcdef0-123-1';
    private const URL = '/message/check/'.self::RELEASE;

    public static function cases(): array
    {
        return [['accepted'], ['missing'], ['expired'], ['wrong-ticket'], ['filled'], ['bad-csrf'],
            ['skipped'], ['rejected'], ['no-session']];
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function testBrowserCheck(string $case): void
    {
        if ($case === 'missing') {
            $this->get(self::URL)->assertNotFound();
            return;
        }
        $file = base_path('.4ro-recaptcha-check');
        $ticket = self::RELEASE.':'.(time() + ($case === 'expired' ? -1 : 500)).':'.bin2hex(random_bytes(32));
        $handle = fopen($file, 'x');
        fwrite($handle, $ticket);
        fclose($handle);
        try {
            config(['ctvero.recaptchaSiteKey' => 'fixture']);
            $start = $this->get(self::URL);
            if ($case === 'expired') {
                $start->assertNotFound();
                return;
            }
            $start->assertOk()->assertCookieMissing('XSRF-TOKEN')->assertCookieMissing(DeploymentCheck::COOKIE);
            $doc = new Document($start->getContent(), false);
            $this->assertCount(2, $doc->find('form input[type=hidden]'));
            $this->assertCount(2, $doc->find('form input'));
            $this->assertSame(url(self::URL), $doc->first('form')->getAttribute('action'));
            $data = ['g-recaptcha-response' => 'test-token'];
            foreach (['_token', '_csrf'] as $name) {
                $data[$name] = $doc->first("input[name=$name]")->value;
            }
            if ($case !== 'no-session') {
                $this->withCookie(DeploymentCheck::CAPTCHA_COOKIE, $start->getCookie(DeploymentCheck::CAPTCHA_COOKIE)->getValue());
            }
            $this->refreshApplication();
            Mail::fake();
            config([
                'app.env' => 'production',
                'ctvero.recaptchaSiteKey' => 'fixture',
                'ctvero.recaptchaSecret' => $case === 'skipped' ? '' : 'fixture',
                'ctvero.recaptchaEnterpriseProjectId' => '',
                'ctvero.recaptchaEnterpriseApiKey' => '',
            ]);
            $captcha = Mockery::mock('overload:ReCaptcha\ReCaptcha');
            $calls = 0;
            if (in_array($case, ['accepted', 'rejected'])) {
                $captcha->shouldReceive('setScoreThreshold')->andReturnSelf();
                $captcha->shouldReceive('verify')->with('test-token', Mockery::any())
                    ->andReturnUsing(function () use ($case, &$calls) {
                        $calls++;
                        return new \ReCaptcha\Response($case === 'accepted', $case === 'accepted' ? [] : ['invalid-input-response']);
                    });
            } else {
                $captcha->shouldNotReceive('verify');
            }
            if ($case === 'bad-csrf') $data['_csrf'] = 'bad';
            if ($case === 'filled') $data['message'] = 'Must not send';
            if ($case === 'wrong-ticket') {
                $ticket = self::RELEASE.':'.(time() + 500).':'.bin2hex(random_bytes(32));
                file_put_contents($file, $ticket);
            }
            $response = $this->post(self::URL, $data);
            $this->assertSame(1, (int) DB::selectOne('SELECT @@session.tx_read_only AS ro')->ro);
            Mail::assertNothingSent();
            $this->assertSame(in_array($case, ['accepted', 'rejected']) ? 1 : 0, $calls);
            if ($case === 'accepted') {
                $response->assertOk();
                $this->assertSame('ok:'.$ticket, file_get_contents($file));
                $this->refreshApplication();
                $this->get(self::URL)->assertNotFound();
            } elseif (in_array($case, ['rejected', 'skipped'])) {
                $response->assertStatus(422);
                $this->assertSame('failed:'.$ticket, file_get_contents($file));
            } else {
                $this->assertContains($response->status(), [403, 419, 422]);
                $this->assertSame($ticket, file_get_contents($file));
            }
        } finally {
            unlink($file);
            DB::purge();
        }
    }
}
