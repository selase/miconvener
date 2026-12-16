<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected $connectionsToTransact = ['landlord'];

    protected function setUp(): void
    {
        parent::setUp();

        if (str_contains(config('app.url'), '.test')) {
            config(['session.domain' => '.miconvener.test']);
            config(['app.url' => 'http://miconvener.test']);
        }
    }
    /** @param array<string, mixed> $input
     * @param array<string, string> $headers
     */
    public function submitVerifiedSignup(array $input, array $headers = []): \Illuminate\Testing\TestResponse
    {
        $html = $this->get('/register', $headers)->getContent();
        preg_match('/name="signup_challenge" value="([^"]+)"/', $html, $matches);
        $this->travel(3)->seconds();
        $response = $this->post('/register', $input + ['contact_website' => '', 'signup_challenge' => html_entity_decode($matches[1] ?? '')], $headers);
        if ($response->headers->get('Location') !== route('verification.notice')) { return $response; }
        $user = \App\Models\User::query()->where('email', mb_strtolower(mb_trim($input['email'])))->sole();
        $user->markEmailAsVerified();
        $this->actingAs($user->fresh());

        return $this->post(route('register.complete'), [], $headers);
    }

}
