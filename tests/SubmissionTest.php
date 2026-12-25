<?php

use DiDom\Document;

use App\Models\Category;
use App\Models\Contest;
use App\Models\Diary;
use App\Models\User;

class SubmissionTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $response = $this->get('/lang/cs');

        $this->app->instance(\App\Services\DiaryDocumentLoader::class, new class extends \App\Services\DiaryDocumentLoader {
            public function load(string $url, string $encoding = 'UTF-8'): Document
            {
                if (preg_match('~^https?://drive\\.cbdx\\.cz/xdenik1503\\.ht0m$~', $url) && $encoding === 'UTF-8') {
                    $rows = [1 => ['Název expedice', 'Expedice Morava'], 2 => ['QTH - místo vysílání', 'Bystré'],
                        3 => ['Lokátor stanoviště', 'JN99FO'], 16 => ['Počet uskutečněných spojení', '27 spojení']];
                } elseif (preg_match('~^https?://www\\.cbpmr\\.cz/deniky/(19124|24597)\\.htm$~', $url) && $encoding === 'ISO-8859-2') {
                    $rows = [5 => ['Volačka', 'Pepa Klobouky'], 6 => ['Místo vysílání', 'Malá Fatra Minčol'],
                        7 => ['Lokátor stanoviště', 'JN99JC'], 17 => ['Počet spojení', '1']];
                } else {
                    throw new RuntimeException('Unexpected diary request');
                }
                $html = '<table class="tbl">';
                for ($i = 1; $i <= 17; $i++) {
                    [$label, $value] = $rows[$i] ?? ['', ''];
                    $html .= "<tr><td>$label</td><td>$value</td></tr>";
                }
                return new Document(iconv('UTF-8', $encoding, $html.'</table>'), false, $encoding);
            }
        });
        $this->contest = Contest::factory()->create();
        $this->assertDatabaseHas('contest', [ 'name' => $this->contest->name ]);
        $this->usersToDelete = array();

        $response = $this->get('/submission');

        // CSRF
        $doc = new Document($response->getContent(), false);
        $this->csrfToken = $doc->first('form#submission-form input[name=_csrf]')->value;
    }

    public function tearDown(): void
    {
        Diary::where('call_sign', 'like', 'Test call sign%')->delete();
        Contest::where('name', 'like', 'Test contest %')->delete();
        User::whereIn('id', $this->usersToDelete)->delete();

        parent::tearDown();
    }

    public function testImportUsesExistingFormAndRejectsInvalidChoices()
    {
        $this->get('/submission')->assertSee('import=1');
        $this->get('/submission?step=2&import=1')
            ->assertSee('id="import-text"', false)
            ->assertSee('id="import-file"', false)
            ->assertSee('id="import-drop"', false)
            ->assertSeeInOrder(['#4ro=', 'googletagmanager.com'], false);

        $this->post('/submission', [
            '_csrf' => session('_csrf'), 'step' => 2,
            'contest' => 'No such contest', 'category' => 'No such category',
            'diaryUrl' => 'javascript:alert(1)', 'qsoCount' => '2147483648',
            'callSign' => 'Test call sign', 'qthName' => 'Brno',
            'qthLocator' => 'JN89HE', 'email' => 'test@example.org',
        ])->assertRedirect(route('submissionForm', ['step' => 2]));
        $this->assertCount(4, session('submissionErrors'));
        $this->assertDatabaseMissing('diary', ['diary_url' => 'javascript:alert(1)']);
    }

    public function testSubmissionManual()
    {
        $category = Category::all()->where('name', 'Pěšák')->first();

        $response = $this->get('/contests');
        $response->assertSeeText($this->contest->name);

        $response = $this->get('/results');
        $response->assertDontSeeText($this->contest->name);

        $response = $this->post('/submission', [
            '_csrf' => $this->csrfToken,
            'step' => 2,
            'contest' => $this->contest->name,
            'category' => $category->name,
            'diaryUrl' => 'https://example.com/diary/url',
            'callSign' => 'Test call sign',
            'qthName' => 'Test QTH name',
            'qthLocator' => 'jn79so',
            'qsoCount' => '99',
            'email' => 'name@example.com'
        ]);
        $this->assertDatabaseHas('diary', [
            'contest_id' => $this->contest->id,
            'category_id' => $category->id,
            'user_id' => NULL,
            'diary_url' => 'https://example.com/diary/url',
            'call_sign' => 'Test call sign',
            'qth_name' => 'Test QTH name',
            'qth_locator' => 'JN79SO',
            'qth_locator_lon' => '15.541667',
            'qth_locator_lat' => '49.604167',
            'qso_count' => '99',
            'email' => 'name@example.com'
        ]);
        $response = $this->get('/submission?step=2');
        $response->assertSeeText('Hlášení do soutěže ' . $this->contest->name . ' bylo úspěšně zpracováno.');

        $response = $this->get('/results');
        $response->assertSeeTextInOrder([
            $this->contest->name,
            ' (průběžné pořadí)',
            '1.',
            'Test call sign',
            'Test QTH name',
            'JN79SO',
            '99',
        ]);

        $response = $this->get('/contest/' . $this->contest->name);
        $response->assertSeeText('Výsledková listina (průběžné pořadí)');
    }

    public function testSubmissionManualLoggedIn()
    {
        $category = Category::all()->where('name', 'Pěšák')->first();
        $user = User::factory()->create();
        array_push($this->usersToDelete, $user->id);

        $response = $this->get('/');
        Auth::login($user);

        $response = $this->get('/submission');
        $doc = new Document($response->getContent(), false);
        $csrfToken = $doc->first('form#submission-form input[name=_csrf]')->value;

        $response = $this->post('/submission', [
            '_csrf' => $csrfToken,
            'step' => 2,
            'contest' => $this->contest->name,
            'category' => $category->name,
            'diaryUrl' => 'https://example.com/diary/url',
            'callSign' => 'Test call sign',
            'qthName' => 'Test QTH name',
            'qthLocator' => 'jn79so',
            'qsoCount' => '99',
            'email' => 'name@example.com'
        ]);
        $this->assertDatabaseHas('diary', [
            'contest_id' => $this->contest->id,
            'category_id' => $category->id,
            'user_id' => $user->id,
            'diary_url' => 'https://example.com/diary/url',
            'call_sign' => 'Test call sign',
            'qth_name' => 'Test QTH name',
            'qth_locator' => 'JN79SO',
            'qth_locator_lon' => '15.541667',
            'qth_locator_lat' => '49.604167',
            'qso_count' => '99',
            'email' => 'name@example.com'
        ]);
        $response = $this->get('/submission?step=2');
        $response->assertSeeText('Hlášení do soutěže ' . $this->contest->name . ' bylo úspěšně zpracováno.');
    }

    public function testSubmissionManualDiaryUrlDuplicity()
    {
        $category = Category::all()->where('name', 'Pěšák')->first();

        for ($i = 0; $i <= 1; $i++) {
            $response = $this->get('/submission');
            $doc = new Document($response->getContent(), false);
            $csrfToken = $doc->first('form#submission-form input[name=_csrf]')->value;

            $response = $this->post('/submission', [
                '_csrf' => $csrfToken,
                'step' => 2,
                'contest' => $this->contest->name,
                'category' => $category->name,
                'diaryUrl' => 'https://example.com/diary/url',
                'callSign' => 'Test call sign',
                'qthName' => 'Test QTH name',
                'qthLocator' => 'JN79SO',
                'qsoCount' => '99',
                'email' => 'name@example.com'
            ]);
        }
        $response = $this->get('/submission?step=2');
        $response->assertSeeText('Pole diary url již obsahuje v databázi stejný záznam.');
    }

    public function testSubmissionManualTwoSubmissionsWithoutDiaryUrl()
    {
        $category = Category::all()->where('name', 'Pěšák')->first();

        for ($i = 0; $i <= 1; $i++) {
            $response = $this->get('/submission');
            $doc = new Document($response->getContent(), false);
            $csrfToken = $doc->first('form#submission-form input[name=_csrf]')->value;

            $response = $this->post('/submission', [
                '_csrf' => $csrfToken,
                'step' => 2,
                'contest' => $this->contest->name,
                'category' => $category->name,
                'diaryUrl' => '',
                'callSign' => 'Test call sign without diary URL ' . ($i + 1),
                'qthName' => 'Test QTH name without diary URL ' . ($i + 1),
                'qthLocator' => 'JN79SO',
                'qsoCount' => 99 - $i,
                'email' => 'name@example.com'
            ]);
        }

        $response = $this->get('/results');
        $response->assertSeeTextInOrder([
            $this->contest->name,
            ' (průběžné pořadí)',
            '1.',
            'Test call sign without diary URL 1',
            'Test QTH name without diary URL 1',
            'JN79SO',
            '99',
            '2.',
            'Test call sign without diary URL 2',
            'Test QTH name without diary URL 2',
            'JN79SO',
            '98',
        ]);
    }

    public function testSubmissionEmptyForm()
    {
        $category = Category::all()->where('name', 'Pěšák')->first();

        $response = $this->post('/submission', [
            '_csrf' => $this->csrfToken,
            'step' => 2
        ]);
        $response = $this->get('/submission?step=2');
        $response->assertSeeText('Pole contest je vyžadováno.');
        $response->assertSeeText('Pole category je vyžadováno.');
        $response->assertSeeText('Pole call sign je vyžadováno.');
        $response->assertSeeText('Pole qth name je vyžadováno.');
        $response->assertSeeText('Pole qth locator je vyžadováno.');
        $response->assertSeeText('Pole qso count je vyžadováno.');
        $response->assertSeeText('Pole email je vyžadováno.');
    }

    public function testDiarySourceError()
    {
        $fetcher = Mockery::mock(\App\Services\Cbpmr\CbpmrShareFetcher::class);
        $fetcher->shouldReceive('fetch')->once()->andThrow(new RuntimeException('Offline'));
        $this->app->instance(\App\Services\Cbpmr\CbpmrShareFetcher::class, $fetcher);
        $response = $this->post('/submission', [
            '_csrf' => $this->csrfToken,
            'step' => 1,
            'diaryUrl' => 'https://www.cbpmr.info/share/4902b6' ]);
        $response->assertStatus(500);
        $response->assertSeeText('Deník se nepodařilo načíst.');

    }

    private function useSharePage()
    {
        $fetcher = Mockery::mock(\App\Services\Cbpmr\CbpmrShareFetcher::class);
        $fetcher->shouldReceive('fetch')->once()
            ->with('https://www.cbpmr.info/share/4902b6', ['use_cookies' => true])
            ->andReturn(['ok' => true, 'http_status' => 200, 'body' =>
                '<title>Filip 84</title><div id="place">Olomouc</div><div id="locator">JN89PO</div>
                 <table id="myTable"><tbody><tr><td>1</td><td>12:34</td>
                 <td><span class="duplicity-name">Test</span></td></tr></tbody></table>']);
        $this->app->instance(\App\Services\Cbpmr\CbpmrShareFetcher::class, $fetcher);
    }

    public function testDiarySourceCbdxCz()
    {
        $response = $this->post('/submission', [
            '_csrf' => $this->csrfToken,
            'step' => 1,
            'diaryUrl' => 'https://drive.cbdx.cz/xdenik1503.ht0m' ]);
        $diaryInSession = $this->app['session.store']->all()['diary'];
        $this->assertEquals($diaryInSession['url'], 'https://drive.cbdx.cz/xdenik1503.ht0m');
        $this->assertEquals($diaryInSession['callSign'], 'Expedice Morava');
        $this->assertEquals($diaryInSession['qthName'], 'Bystré');
        $this->assertEquals($diaryInSession['qthLocator'], 'JN99FO');
        $this->assertEquals($diaryInSession['qsoCount'], 27);
        $response = $this->get('/submission?step=2');
        $response->assertSeeText('Krok 2: Kontrola a doplnění hlášení');
    }

    public function testDiarySourceCbdxCzPlainHttp()
    {
        $response = $this->post('/submission', [
            '_csrf' => $this->csrfToken,
            'step' => 1,
            'diaryUrl' => 'http://drive.cbdx.cz/xdenik1503.ht0m' ]);
        $diaryInSession = $this->app['session.store']->all()['diary'];
        $this->assertEquals($diaryInSession['url'], 'http://drive.cbdx.cz/xdenik1503.ht0m');
        $this->assertEquals($diaryInSession['callSign'], 'Expedice Morava');
        $this->assertEquals($diaryInSession['qthName'], 'Bystré');
        $this->assertEquals($diaryInSession['qthLocator'], 'JN99FO');
        $this->assertEquals($diaryInSession['qsoCount'], 27);
        $response = $this->get('/submission?step=2');
        $response->assertSeeText('Krok 2: Kontrola a doplnění hlášení');
    }

    public function testDiarySourceCbpmrCz()
    {
        $response = $this->post('/submission', [
            '_csrf' => $this->csrfToken,
            'step' => 1,
            'diaryUrl' => 'https://www.cbpmr.cz/deniky/19124.htm' ]);
        $diaryInSession = $this->app['session.store']->all()['diary'];
        $this->assertEquals($diaryInSession['url'], 'https://www.cbpmr.cz/deniky/19124.htm');
        $this->assertEquals($diaryInSession['callSign'], 'Pepa Klobouky');
        $this->assertEquals($diaryInSession['qthName'], 'Malá Fatra Minčol');
        $this->assertEquals($diaryInSession['qthLocator'], 'JN99JC');
        $this->assertEquals($diaryInSession['qsoCount'], 1);
        $response = $this->get('/submission?step=2');
        $response->assertSeeText('Krok 2: Kontrola a doplnění hlášení');
    }

    public function testDiarySourceCbpmrCzPlainHttp()
    {
        $response = $this->post('/submission', [
            '_csrf' => $this->csrfToken,
            'step' => 1,
            'diaryUrl' => 'http://www.cbpmr.cz/deniky/19124.htm' ]);
        $diaryInSession = $this->app['session.store']->all()['diary'];
        $this->assertEquals($diaryInSession['url'], 'http://www.cbpmr.cz/deniky/19124.htm');
        $this->assertEquals($diaryInSession['callSign'], 'Pepa Klobouky');
        $this->assertEquals($diaryInSession['qthName'], 'Malá Fatra Minčol');
        $this->assertEquals($diaryInSession['qthLocator'], 'JN99JC');
        $this->assertEquals($diaryInSession['qsoCount'], 1);
        $response = $this->get('/submission?step=2');
        $response->assertSeeText('Krok 2: Kontrola a doplnění hlášení');
    }

    public function testDiarySourceCbpmrInfo()
    {
        $this->useSharePage();
        $response = $this->post('/submission', [
            '_csrf' => $this->csrfToken,
            'step' => 1,
            'diaryUrl' => 'https://www.cbpmr.info/share/4902b6' ]);
        $diaryInSession = $this->app['session.store']->all()['diary'];
        $this->assertEquals($diaryInSession['url'], 'https://www.cbpmr.info/share/4902b6');
        $this->assertEquals($diaryInSession['callSign'], 'Filip 84');
        $this->assertEquals($diaryInSession['qthName'], 'Olomouc');
        $this->assertEquals($diaryInSession['qthLocator'], 'JN89PO');
        $this->assertTrue($diaryInSession['qsoCount'] > 0);
        $response = $this->get('/submission?step=2');
        $response->assertSeeText('Krok 2: Kontrola a doplnění hlášení');
    }

    public function testDiarySourceCbpmrInfoPlainHttp()
    {
        $this->useSharePage();
        $response = $this->post('/submission', [
            '_csrf' => $this->csrfToken,
            'step' => 1,
            'diaryUrl' => 'http://www.cbpmr.info/share/4902b6' ]);
        $diaryInSession = $this->app['session.store']->all()['diary'];
        $this->assertEquals($diaryInSession['url'], 'https://www.cbpmr.info/share/4902b6');
        $this->assertEquals($diaryInSession['callSign'], 'Filip 84');
        $this->assertEquals($diaryInSession['qthName'], 'Olomouc');
        $this->assertEquals($diaryInSession['qthLocator'], 'JN89PO');
        $this->assertTrue($diaryInSession['qsoCount'] > 0);
        $response = $this->get('/submission?step=2');
        $response->assertSeeText('Krok 2: Kontrola a doplnění hlášení');
    }

    public function testDiaryAlreadyInDb()
    {
        $response = $this->post('/submission', [
            '_csrf' => $this->csrfToken,
            'step' => 1,
            'diaryUrl' => 'http://www.cbpmr.cz/deniky/24597.htm' ]);
        $response = $this->get('/submission?step=2');
        $response->assertSeeText('Pole diary url již obsahuje v databázi stejný záznam.');
    }

    public function testSubmissionFormMissingCsrf()
    {
        $response = $this->post('/submission', []);
        $response->assertStatus(403);
    }

    public function testSubmissionFormMissingAllData()
    {
        $response = $this->post('/submission', [
            '_csrf' => $this->csrfToken,
        ]);
        $response->assertStatus(400);
        $response->assertSeeText('Neplatný formulářový krok nebo neúplný požadavek');
    }

    public function testSubmissionMissingDiaryUrl()
    {
        $response = $this->post('/submission', [
            '_csrf' => $this->csrfToken,
            'step' => 1
        ]);
        $response->assertStatus(400);
        $response->assertSeeText('Neúplný požadavek');
    }

    public function testSubmissionUnknownDiarySource()
    {
        $response = $this->post('/submission', [
            '_csrf' => $this->csrfToken,
            'step' => 1,
            'diaryUrl' => 'http://example.com/unknown/diary/url' ]);
        $response->assertStatus(422);
        $response->assertSeeText('Neznámý zdroj deníku');
    }
}
