<?php

use App\Models\Contest;
use App\Models\Diary;
use Illuminate\Foundation\Testing\DatabaseTransactions;

class DiaryDryRunTest extends TestCase
{
    use DatabaseTransactions;

    private function example(): array
    {
        return [
            '_csrf' => session('_csrf'), 'step' => '2', 'contest' => 'TEST',
            'category' => 'Pěšák', 'callSign' => 'Test bez uložení', 'qthName' => 'Brno',
            'qthLocator' => 'JN89HE', 'qsoCount' => '12', 'email' => 'test@example.org',
            'diaryUrl' => 'https://example.org/test-4ro',
        ];
    }

    public function testFirstVisitMovesPayloadToFragmentBeforeStartingSession(): void
    {
        $json = json_encode(['version' => 1, 'qthName' => 'Žďár + Černá & Háj'], JSON_UNESCAPED_UNICODE);
        $data = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
        foreach (['/submission/test' => '/submission/test', '/submission' => '/submission?step=2&import=1'] as $path => $target) {
            $response = $this->get($path.'?prefill='.$data.'&i=1');
            $response->assertStatus(302)->assertHeader('Location', $target.'#4ro='.rawurlencode($json))
                ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeaderMissing('Set-Cookie');
            $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        }
        foreach (['!!', str_repeat('x', 1801)] as $invalid) {
            $this->get('/submission/test?prefill='.$invalid)
                ->assertHeader('Location', '/submission/test#4ro=');
        }
    }

    public function testOutsideSubmissionPeriod(): void
    {
        Contest::query()->update(['submission_end' => now()->subDay()]);
        $before = Diary::count();
        $this->get('/submission')->assertSee('/submission/test')->assertDontSee('id="submission-form"', false);
        $this->get('/submission/test')->assertOk()->assertSee('Odeslat test bez uložení')
            ->assertSee('action="'.route('submissionTest').'#scroll"', false)
            ->assertSee('id="import-file"', false);
        $this->post('/submission/test', $this->example())->assertOk()
            ->assertSee('Server přijal a ověřil hlášení')->assertDontSee('test@example.org')
            ->assertSessionMissing('diary')->assertSessionMissing('submissionSuccess');
        $this->assertSame($before, Diary::count());
    }

    public function testErrorsAndRetryNeverSaveEvenDuringContest(): void
    {
        $contest = Contest::factory()->create();
        $before = Diary::count();
        $this->post('/submission/test', $this->example())->assertForbidden();
        $this->get('/submission/test')->assertOk();
        foreach (['contest' => $contest->name, 'qsoCount' => '0', 'category' => '???',
                  'qthLocator' => 'XX00XX', 'email' => 'invalid'] as $key => $value) {
            $this->post('/submission/test', [$key => $value] + $this->example())
                ->assertStatus(422)->assertSee('Test bez uložení')->assertDontSee('Test proběhl úspěšně')
                ->assertSessionMissing('diary')->assertSessionMissing('submissionErrors');
        }
        $this->post('/submission/test', $this->example())->assertOk()->assertSee('Test proběhl úspěšně');
        $this->assertSame($before, Diary::count());
        $this->get('/submission?step=2')->assertDontSee('Test bez uložení');
        $this->post('/submission', $this->example())->assertSessionHas('submissionErrors');
        $this->assertSame($before, Diary::count());
    }
}
