<?php

use App\Models\Category;
use App\Models\Contest;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;

class DiaryApiTest extends TestCase
{
    use DatabaseTransactions;

    public function testOnlyAdminsCanManageKeys(): void
    {
        $this->get('/admin/api-keys')->assertForbidden();
        $this->actingAs(User::factory()->create());
        $this->get('/admin/api-keys')->assertForbidden();
        $this->post('/admin/api-keys', ['name' => 'Test'])->assertForbidden();
        $this->post('/admin/api-keys/1/revoke')->assertForbidden();
    }

    public function testKeyLifecycle(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'admin@example.test']));
        $this->get('/admin')->assertSee('/admin/api-keys');
        $this->post('/admin/api-keys', ['name' => 'Test'])->assertForbidden();
        $this->get('/admin/api-keys')->assertOk();
        $response = $this->post('/admin/api-keys', ['name' => 'Test', '_csrf' => session('_csrf')]);
        $response->assertOk();
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertSame(1, preg_match('/4ro_[a-f0-9]{64}/', $response->getContent(), $matches));
        $token = $matches[0];
        $key = DB::table('diary_api_keys')->latest('id')->first();
        $this->assertSame(hash('sha256', $token), $key->token_hash);
        $this->get('/admin/api-keys')->assertSee('Test')->assertDontSee($token)->assertDontSee($key->token_hash);

        $this->get('/api/v1/options')->assertUnauthorized();
        $headers = ['Authorization' => 'Bearer '.$token];
        $this->get('/api/v1/options', $headers)->assertOk()->assertJsonStructure(['contests', 'categories']);
        $this->assertNotNull(DB::table('diary_api_keys')->find($key->id)->last_used_at);
        $this->post("/admin/api-keys/{$key->id}/revoke", ['_csrf' => session('_csrf')])->assertRedirect();
        $this->get('/api/v1/options', $headers)->assertUnauthorized();
        $this->postJson('/api/v1/diaries', [], $headers)->assertUnauthorized();
    }

    public function testRateLimitIncludesInvalidKeys(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->get('/api/v1/options')->assertUnauthorized();
        }
        $this->postJson('/api/v1/diaries', [])->assertStatus(429)->assertHeader('Retry-After');
    }

    public function testSubmission(): void
    {
        $path = '/api/v1/diaries';
        $this->postJson($path, [])->assertUnauthorized();
        $this->withToken('invalid')->postJson($path, [])->assertUnauthorized();
        $token = '4ro_'.bin2hex(random_bytes(32));
        DB::table('diary_api_keys')->insert([
            'token_hash' => hash('sha256', $token), 'name' => 'Test', 'created_at' => now(),
        ]);
        $this->withToken($token);
        $contest = Contest::factory()->create();
        $category = Category::firstOrFail();
        $this->get('/api/v1/options')->assertJsonFragment([$contest->name])->assertJsonFragment([$category->name]);
        $data = [
            'contest' => $contest->name, 'category' => $category->name,
            'callSign' => 'Test 4RO', 'qthName' => 'Brno', 'qthLocator' => 'jn89he',
            'qsoCount' => 12, 'email' => 'contact@example.test', 'score_points' => 999, 'user_id' => 999,
        ];
        $this->call('POST', $path, [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json',
        ], '{')->assertStatus(400);
        $this->post($path, $data)->assertStatus(415);
        $this->postJson($path, ['category' => '???', 'qthLocator' => [], 'qsoCount' => 0,
            'diaryUrl' => 'javascript:alert(1)'] + $data)
            ->assertUnprocessable()->assertJsonValidationErrors(['category', 'qthLocator', 'qsoCount', 'diaryUrl']);
        $id = $this->postJson($path, $data)->assertCreated()->assertJsonCount(1)->json('id');
        $this->assertDatabaseHas('diary', [
            'id' => $id, 'qth_locator' => 'JN89HE', 'contest_id' => $contest->id,
            'category_id' => $category->id, 'user_id' => null, 'diary_url' => null, 'score_points' => null,
        ]);
        $this->assertNotNull(DB::table('diary')->find($id)->qth_locator_lat);
        $data['diaryUrl'] = 'https://example.test/diary/123';
        $this->postJson($path, $data)->assertCreated();
        $this->postJson($path, $data)->assertConflict();
        $contest->update(['submission_end' => now()->subDay()]);
        $this->postJson($path, $data)->assertUnprocessable()->assertJsonValidationErrors('contest');
    }
}
