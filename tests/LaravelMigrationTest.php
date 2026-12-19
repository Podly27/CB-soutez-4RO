<?php

use App\Http\Utilities;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;

class LaravelMigrationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        // Exercise the real forgery protection, normally bypassed by Laravel during tests.
        $this->app['env'] = 'local';
    }

    public function testContactRequiresBothTokensAndSendsOnlyOnce(): void
    {
        Mail::fake();
        config(['ctvero.ownerMail' => 'owner@example.test', 'ctvero.recaptchaSiteKey' => null]);
        $this->get('/')->assertOk()->assertSee('name="_token"', false);
        $data = [
            '_csrf' => session('_csrf'),
            'name' => 'Test',
            'email' => 'test@example.test',
            'subject' => 'Laravel',
            'message' => 'Local mail transport test',
        ];
        $this->post('/message', $data)->assertStatus(419);
        Mail::assertNothingSent();
        $data['_token'] = csrf_token();
        $this->post('/message', $data)->assertRedirect();
        Mail::assertSent(App\Mail\MessageMail::class, 1);
        $this->post('/message', $data)->assertRedirect();
        Mail::assertSent(App\Mail\MessageMail::class, 1);
    }

    public function testMapKeepsItsOwnTokenAndNicknameUsesLaravelToken(): void
    {
        $this->get('/')->assertOk();
        $coordinates = ['gpsLon' => 15, 'gpsLat' => 50];
        $this->post('/api/v0/util/gpsToLocator', $coordinates)->assertForbidden();
        $coordinates['_token'] = Utilities::getSessionSafeToken();
        $this->post('/api/v0/util/gpsToLocator', $coordinates)->assertOk()->assertJsonStructure(['qthLocator']);
        $user = User::factory()->create();
        $this->actingAs($user)->get('/profile')->assertOk();
        $data = ['nickname' => 'Test migration'];
        $this->post('/api/v0/user/nickname', $data)->assertStatus(419);
        $this->post('/api/v0/user/nickname', $data + ['_token' => csrf_token()])->assertOk();
        $this->assertSame($data['nickname'], $user->refresh()->nickname);
    }

    public function testAdminCanOpenAndSaveDiaryWithRenderedTokens(): void
    {
        $admin = User::factory()->create(['email' => 'admin@example.test']);
        $this->actingAs($admin);
        foreach (['/admin', '/admin/contests', '/admin/contests/create', '/admin/diaries'] as $url) {
            $this->get($url)->assertOk();
        }
        $diary = App\Models\Diary::firstOrFail();
        $url = '/admin/diaries/'.$diary->id;
        $page = $this->get($url.'/edit')->assertOk();
        $doc = new DiDom\Document($page->getContent());
        $forms = $doc->find('form');
        $this->assertCount(2, $forms);
        $data = $diary->only(['qth_name', 'qth_locator', 'qso_count', 'category_id', 'contest_id']);
        $data['call_sign'] = 'Migration test';
        foreach (['_token', '_csrf'] as $field) {
            $data[$field] = $forms[0]->first('input[name='.$field.']')->value;
        }
        $this->post($url, $data)->assertRedirect($url.'/edit');
        $this->assertSame('Migration test', $diary->refresh()->call_sign);
        $this->post($url, $data)->assertForbidden();
    }

    public function testAdminAndDiagnosticsStayPrivate(): void
    {
        $this->get('/admin')->assertForbidden();
        $this->actingAs(User::factory()->create())->get('/admin')->assertForbidden();
        $this->get('/diag')->assertNotFound();
        $this->get('/_debug/routes')->assertNotFound();
        $this->get('/_setup/migrate')->assertNotFound();
    }
}
