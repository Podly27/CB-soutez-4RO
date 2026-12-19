<?php

use Illuminate\Support\Facades\Auth;

use App\Models\User;

class AuthTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->usersToDelete = array();
    }

    public function tearDown(): void
    {
        User::whereIn('id', $this->usersToDelete)->delete();

        parent::tearDown();
    }

    public static function providers(): array
    {
        return [['google', 'accounts.google.com'], ['facebook', 'www.facebook.com'], ['twitter', 'api.twitter.com']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('providers')]
    public function testLogin($provider, $host)
    {
        $response = $this->get('/login/'.$provider);
        $response->assertRedirect('/auth/'.$provider);
        if ($provider === 'twitter') {
            // OAuth 1 normally requests a temporary token from Twitter.
            \Laravel\Socialite\Facades\Socialite::shouldReceive('driver')->once()->with('twitter')
                ->andReturn(new class {
                    public function redirect() { return redirect('https://api.twitter.com/oauth/authenticate'); }
                });
        }
        $response = $this->get('/auth/'.$provider);
        $response->assertStatus(302);
        $location = $response->headers->get('Location');
        $this->assertSame('https', parse_url($location, PHP_URL_SCHEME));
        $this->assertSame($host, parse_url($location, PHP_URL_HOST));
        $this->assertStringContainsString('oauth', $location);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('providers')]
    public function testLoginCallbackError($provider, $host)
    {
        $response = $this->get('/login/'.$provider.'/callback');
        $response->assertRedirect('/auth/'.$provider.'/callback');
        \Laravel\Socialite\Facades\Socialite::shouldReceive('driver')->once()->with($provider)
            ->andThrow(new RuntimeException('Provider unavailable'));
        $response = $this->get('/auth/'.$provider.'/callback');
        $response->assertRedirect('/login');
        $this->assertStringContainsString($provider === 'facebook' ? 'Facebook login error' : $provider,
            $this->app['session.store']->get('errors')[0]);
    }

    public function testGoogleCallbackSignsInExistingUser()
    {
        $user = User::factory()->create();
        $this->usersToDelete[] = $user->id;
        $profile = (new \Laravel\Socialite\Two\User)->map([
            'id' => 'fake-google-'.$user->id,
            'name' => $user->name,
            'email' => $user->email,
            'avatar' => 'https://example.test/avatar.png',
        ]);
        $driver = Mockery::mock(\Laravel\Socialite\Contracts\Provider::class);
        $driver->shouldReceive('user')->once()->andReturn($profile);
        \Laravel\Socialite\Facades\Socialite::shouldReceive('driver')->once()
            ->with('google')->andReturn($driver);

        try {
            $response = $this->get('/auth/google/callback');
            $response->assertStatus(302);
            $this->assertSame($user->id, Auth::id());
            $this->assertDatabaseHas('user_provider', [
                'user_id' => $user->id,
                'provider' => 'google',
                'provider_uid' => $profile->getId(),
            ]);
        } finally {
            $user->providers()->delete();
        }
    }

    public function testUnsupportedAuthProvider()
    {
        $response = $this->get('/login/unsupported/callback');
        $response->assertStatus(422);
        $response->assertSeeText('Neznámý nebo nepodporovaný poskytovatel autentizace: unsupported');
    }

    public function testAlreadyLoggedIn()
    {
        $user = User::factory()->create();
        array_push($this->usersToDelete, $user->id);

        $response = $this->get('/');
        Auth::login($user);
        $response = $this->get('/auth/google');
        $response->assertStatus(302);
        $response = $this->get('/');
        $response->assertSeeText('Uživatelský účet je již přihlášen.');
    }

    public function testAlreadyLoggedInOnCallback()
    {
        $user = User::factory()->create();
        array_push($this->usersToDelete, $user->id);

        $response = $this->get('/');
        Auth::login($user);
        $response = $this->get('/auth/google/callback');
        $response->assertStatus(302);
        $response = $this->get('/');
        $response->assertSeeText('Uživatelský účet je již přihlášen.');
    }

    public function testLogout()
    {
        $user = User::factory()->create();
        array_push($this->usersToDelete, $user->id);

        $response = $this->get('/');
        Auth::login($user);
        $response = $this->get('/logout');
        $response->assertStatus(302);
        $response = $this->get('/');
        $response->assertSeeText('Odhlášení proběhlo úspěšně.');
    }

    public function testLogoutWithoutLogin()
    {
        $response = $this->get('/logout');
        $response->assertStatus(302);
        $response = $this->get('/');
        $response->assertSeeText('Uživatelský účet nebyl přihlášen.');
    }
}
