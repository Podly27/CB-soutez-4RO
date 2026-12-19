<?php

use App\Http\Utilities;
use App\Models\User;

class ApiV0Test extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $response = $this->get('/lang/cs');
        $response = $this->get('/');

        $this->sessionSafeToken = Utilities::getSessionSafeToken();
        $this->usersToDelete = array();
    }

    public function tearDown(): void
    {
        User::whereIn('id', $this->usersToDelete)->delete();

        parent::tearDown();
    }

    public function testApiV0BasicUrl()
    {
        $response = $this->get('/api/v0');
        $response->assertStatus(404);
    }

    public function testApiV0NonExistingEndpoint()
    {
        $response = $this->get('/api/v0/nonexisting/endpoint');
        $response->assertStatus(404);
    }

    public function testApiV0AppMigrateEndpointWrongRequestMethod()
    {
        $response = $this->post('/api/v0/app/migrate');
        $response->assertStatus(405);
    }

    public function testApiV0AppMigrateEndpointWithoutAuth()
    {
        $response = $this->get('/api/v0/app/migrate');
        $response->assertStatus(403);
    }

    public function testApiV0AppMigrateEndpointWithAuth()
    {
        $response = $this->get('/api/v0/app/migrate', $headers = [ 'X-Ctvero-API-Admin-Secret' => config('ctvero.apiAdminSecret') ]);
        $response->assertSeeText('0');
        $response->assertStatus(200);
    }

    public function testApiV0UtilGpsToLocatorMissingSessionSafeToken()
    {
        $response = $this->post('/api/v0/util/gpsToLocator', []);
        $response->assertStatus(403);
    }

    public function testApiV0UtilGpsToLocatorMissingGpsLonLat()
    {
        $response = $this->post('/api/v0/util/gpsToLocator', [
            '_token' => $this->sessionSafeToken
        ]);
        $response->assertJsonPathCanonicalizing('errors', [
                'Pole gps lat je vyžadováno.',
                'Pole gps lon je vyžadováno.'
            ]);
        $response->assertStatus(422);
    }

    public function testApiV0UtilGpsToLocatorGpsLonLatOutOfRange()
    {
        $response = $this->post('/api/v0/util/gpsToLocator', [
            '_token' => $this->sessionSafeToken,
            'gpsLon' => 180.1,
            'gpsLat' => 90.1,
        ]);
        $response->assertJsonPathCanonicalizing('errors', [
                'Pole gps lat neobsahuje hodnotu v rozmezí od -90 do 90.',
                'Pole gps lon neobsahuje hodnotu v rozmezí od -180 do 180.'
            ]);
        $response->assertStatus(422);

        $response = $this->post('/api/v0/util/gpsToLocator', [
            '_token' => $this->sessionSafeToken,
            'gpsLon' => -180.1,
            'gpsLat' => -90.1,
        ]);
        $response->assertJsonPathCanonicalizing('errors', [
                'Pole gps lat neobsahuje hodnotu v rozmezí od -90 do 90.',
                'Pole gps lon neobsahuje hodnotu v rozmezí od -180 do 180.'
            ]);
        $response->assertStatus(422);
    }

    public function testApiV0UtilGpsToLocator()
    {
        $response = $this->post('/api/v0/util/gpsToLocator', [
            '_token' => $this->sessionSafeToken,
            'gpsLon' => 17.2490453,
            'gpsLat' => 49.8127925
        ]);
        $response->assertJson([
            'gpsLon' => 17.2490453,
            'gpsLat' => 49.8127925,
            'qthLocator' => 'JN89OT'
        ]);
        $response->assertStatus(200);
    }

    public function testApiV0UtilLocatorToGpsMissingSessionSafeToken()
    {
        $response = $this->post('/api/v0/util/locatorToGps', []);
        $response->assertStatus(403);
    }

    public function testApiV0UtilLocatorToGpsMissingQthLocator()
    {
        $response = $this->post('/api/v0/util/locatorToGps', [
            '_token' => $this->sessionSafeToken
        ]);
        $response->assertJson([
            'errors' => [
                'Pole qth locator je vyžadováno.'
            ]
        ]);
        $response->assertStatus(422);
    }

    public function testApiV0UtilLocatorToGpsInvalidLocator()
    {
        $response = $this->post('/api/v0/util/locatorToGps', [
            '_token' => $this->sessionSafeToken,
            'qthLocator' => 'XXXXXX'
        ]);
        $response->assertJson([
            'errors' => [
                'Pole qth locator neobsahuje platný QTH lokátor.'
            ]
        ]);
        $response->assertStatus(422);
    }

    public function testApiV0UtilLocatorToGps()
    {
        $response = $this->post('/api/v0/util/locatorToGps', [
            '_token' => $this->sessionSafeToken,
            'qthLocator' => 'JN89OT'
        ]);
        $response->assertJson([
            'qthLocator' => 'JN89OT',
            'gpsLon' => 17.208333333333336,
            'gpsLat' => 49.8125
        ]);
        $response->assertStatus(200);
    }

    public function testApiV0UserNicknameNotLoggedIn()
    {
        $response = $this->post('/api/v0/user/nickname', []);
        $response->assertStatus(401);
    }

    public function testApiV0UserNicknameChangeToSame()
    {
        $user = User::factory()->create();
        $user->nickname = Str::random(40);
        array_push($this->usersToDelete, $user->id);

        Auth::login($user);
        $response = $this->post('/api/v0/user/nickname', [
            'nickname' => $user->nickname,
        ]);
        $response->assertJson([
            'errors' => [ 'Toto je současná přezdívka. Zůstává nezměněna.' ],
        ]);
        $response->assertStatus(422);
    }

    public function testApiV0UserNicknameChangeToExisting()
    {
        $user1 = User::factory()->create();
        array_push($this->usersToDelete, $user1->id);
        $user2 = User::factory()->create();
        $user2->nickname = Str::random(40);
        $user2->save();
        array_push($this->usersToDelete, $user2->id);

        Auth::login($user1);
        $response = $this->post('/api/v0/user/nickname', [
            'nickname' => $user2->nickname,
        ]);
        $response->assertJson([
            'errors' => [ 'Pole nickname již obsahuje v databázi stejný záznam.' ],
        ]);
        $response->assertStatus(422);
    }

    public function testApiV0UserNicknameChangeToEmpty()
    {
        $user = User::factory()->create();
        $user->nickname = Str::random(40);
        array_push($this->usersToDelete, $user->id);

        Auth::login($user);
        $response = $this->post('/api/v0/user/nickname', [
            'nickname' => '',
        ]);
        $response->assertJson([
            'errors' => [ 'Pole nickname je vyžadováno.' ],
        ]);
        $response->assertStatus(422);
    }

    public function testApiV0UserNicknameChange()
    {
        $user = User::factory()->create();
        array_push($this->usersToDelete, $user->id);

        Auth::login($user);
        $response = $this->post('/api/v0/user/nickname', [
            'nickname' => Str::random(40),
        ]);
        $response->assertJson([ 'success' ]);
        $response->assertStatus(200);
    }
}
