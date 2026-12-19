<?php

use App\Http\Middleware\GoogleLoginCheck;
use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;

class GoogleLoginCheckTest extends TestCase
{
    private const RELEASE = 'releaseabcdef0-123-1';
    private const START = '/auth/google/check/'.self::RELEASE;

    public function testDisabledOutsideDeployment(): void
    {
        $this->get(self::START)->assertNotFound();
        $this->get('/auth/google/callback?state=4ro-check.invalid')->assertNotFound();
    }

    public static function scenarios(): array
    {
        return [['success'], ['unknown'], ['not-admin'], ['wrong-state'], ['expired'], ['missing-session'], ['wrong-release']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scenarios')]
    public function testReadOnlyLogin(string $scenario): void
    {
        $file = base_path('.4ro-google-check');
        $ticket = self::RELEASE.':'.(time() + ($scenario === 'expired' ? -1 : 500)).':'.bin2hex(random_bytes(32));
        $user = User::factory()->create(['email' => $scenario === 'not-admin' ? 'member@example.test' : 'admin@example.test']);
        $user->providers()->create(['provider'=>'google', 'provider_uid'=>'123456', 'avatar_url'=>'old']);
        $count = User::count();
        $handle = fopen($file, 'x');
        fwrite($handle, $ticket);
        fclose($handle);
        try {
            if ($scenario === 'wrong-release') {
                $this->get(self::START.'2')->assertNotFound();
                return;
            }
            $start = $this->get(self::START);
            if ($scenario === 'expired') {
                $start->assertNotFound();
                return;
            }
            $start->assertRedirect()->assertCookieMissing('XSRF-TOKEN');
            $this->assertSame('accounts.google.com', parse_url($start->headers->get('Location'), PHP_URL_HOST));
            parse_str(parse_url($start->headers->get('Location'), PHP_URL_QUERY), $params);
            $this->assertStringStartsWith(GoogleLoginCheck::PREFIX, $params['state']);
            $this->assertSame(1, (int) DB::selectOne('SELECT @@session.tx_read_only AS ro')->ro);
            if ($scenario !== 'missing-session') {
                $this->withCookie(GoogleLoginCheck::COOKIE, $start->getCookie(GoogleLoginCheck::COOKIE)->getValue());
            }
            $this->refreshApplication();
            $mock = new MockHandler([
                new Response(200, [], '{"access_token":"fake-token"}'),
                new Response(200, [], json_encode([
                    'sub' => $scenario === 'unknown' ? '654321' : '123456',
                    'email' => $scenario === 'unknown' ? $user->email : 'changed@example.test',
                    'picture' => 'new',
                ])),
            ]);
            Socialite::shouldReceive('driver')->with('google')->andReturnUsing(
                fn () => (new GoogleProvider(request(), 'id', 'secret', 'https://example.test'))
                    ->setHttpClient(new Client(['handler' => $mock]))
            );
            $callback = $this->get('/auth/google/callback?code=fixture&state='.$params['state'].($scenario === 'wrong-state' ? 'x' : ''));
            $this->assertSame($ticket, file_get_contents($file));
            $this->assertSame($count, User::count());
            $this->assertSame('old', $user->providers()->first()->avatar_url);
            if ($scenario !== 'success') {
                $callback->assertForbidden();
                return;
            }
            $callback->assertRedirect(self::START.'/finish');
            $this->withCookie(GoogleLoginCheck::COOKIE, $callback->getCookie(GoogleLoginCheck::COOKIE)->getValue());
            $this->refreshApplication();
            $this->get(self::START.'/finish')->assertOk();
            $this->assertSame('ok:'.$ticket, file_get_contents($file));
            $this->expectExceptionMessage('Read-only Google check');
            DB::statement('UPDATE user SET name = name WHERE 1=0');
        } finally {
            unlink($file);
            DB::purge();
            $user->providers()->delete();
            $user->delete();
        }
    }
}
