<?php

use Illuminate\Support\Facades\Auth;

use App\Models\User;

class ProfileTest extends TestCase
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

    public function testProfileNotLoggedIn()
    {
        $response = $this->get('/profile');
        $response->assertStatus(401);
        $response->assertSeeText('Je vyžadováno přihlášení.');
    }

    public function testProfile()
    {
        $user = User::factory()->create();
        array_push($this->usersToDelete, $user->id);

        $response = $this->get('/');
        Auth::login($user);
        $response = $this->get('/profile');
        $response->assertStatus(200);
        $response->assertSeeInOrder([
            'name',
            $user->name,
            'email',
            $user->email,
        ]);
    }
}
