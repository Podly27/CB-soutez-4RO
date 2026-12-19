<?php

use HtmlValidator\Validator;

use App\Models\User;

class HtmlTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->contest = \App\Models\Contest::factory()->create();
        $this->errors = array();
        $this->validator = new Validator(getenv('VNU_URL') ?: 'http://127.0.0.1:8888');
        $this->validator->setParser(Validator::PARSER_HTML5);
        $this->usersToDelete = array();
    }

    public function tearDown(): void
    {
        $this->contest->delete();
        User::whereIn('id', $this->usersToDelete)->delete();

        parent::tearDown();
    }

    public function commonErrors($requestUri = NULL)
    {
        if ($requestUri) {
            $this->get($requestUri);
        }
        $this->seeStatusCode($requestUri === '/non-existing-page' ? 404 : 200);
        $result = $this->validator->validateDocument($this->response->getContent());
        foreach ($result->getErrors() as $error) {
            $this->errors[] = $error->getText();
        }
        $this->assertFalse($result->hasWarnings());
        $this->assertSame([], $this->errors, implode("\n", $this->errors));
    }

    public function testIndex()
    {
        $this->commonErrors('/');
    }

    public function testContests()
    {
        $this->commonErrors('/contests');
    }

    public function testContest()
    {
        $this->commonErrors('/contest/Jaro-2021');
    }

    public function testProfile()
    {
        $user = User::factory()->create();
        array_push($this->usersToDelete, $user->id);

        $this->get('/');
        Auth::login($user);
        $this->get('/profile');
        $this->commonErrors();
    }

    public function testResults()
    {
        $this->commonErrors('/results');
    }

    public function testSubmissionForm()
    {
        $this->commonErrors('/submission');
    }

    public function testSubmissionFormStepTwo()
    {
        $this->commonErrors('/submission?step=2');
    }

    public function testTermsAndPrivacy()
    {
        $this->commonErrors('/terms-and-privacy');
    }

    public function test404()
    {
        $this->commonErrors('/non-existing-page');
    }
}
