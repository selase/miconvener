<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

beforeEach(function (): void {
    $this->seed(Database\Seeders\RoleSeeder::class);
    $this->seed(Database\Seeders\PermissionsSeeder::class);
    $this->seed(Database\Seeders\EventPackageSeeder::class);
    Notification::fake();
    Illuminate\Support\Facades\Mail::fake();
});

function protectedSignupInput($test): array
{
    $html = $test->get('/register')->getContent();
    preg_match('/name="signup_challenge" value="([^"]+)"/', $html, $matches);
    $test->travel(3)->seconds();

    return ['first_name' => 'Ada', 'last_name' => 'Osei', 'organization_name' => 'Verified Company',
        'email' => 'signup@example.org', 'password' => 'Password1!', 'password_confirmation' => 'Password1!',
        'plan' => 'free', 'slug' => 'verified-company', 'contact_website' => '', 'signup_challenge' => html_entity_decode($matches[1] ?? '')];
}

test('signup verifies email before creating any organisation and completion is idempotent', function (): void {
    $input = protectedSignupInput($this);
    $this->post('/register', $input)->assertRedirect(route('verification.notice'));
    $user = User::query()->where('email', $input['email'])->sole();
    expect(Tenant::query()->count())->toBe(0)->and($user->email_verified_at)->toBeNull();
    Notification::assertSentTo($user, VerifyEmail::class);
    $this->post('/register/complete')->assertRedirect(route('verification.notice'));
    expect(Tenant::query()->count())->toBe(0);
    $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(30), ['id' => $user->id, 'hash' => sha1($user->email)]);
    $this->get($url)->assertRedirect(route('register.complete'));
    expect(Tenant::query()->count())->toBe(0);
    $this->get('/register/complete')->assertOk()->assertSee('Create your organisation');
    $this->post('/register/complete', ['slug' => 'injected', 'plan' => 'growth'])->assertRedirect();
    $tenant = Tenant::query()->sole();
    expect($tenant->slug)->toBe('verified-company')->and($user->fresh()->pending_signup)->toBeNull();
    $this->post('/register/complete')->assertRedirect();
    expect(Tenant::query()->count())->toBe(1);
});

test('automated signup submissions create no identity or mail', function (string $kind): void {
    $input = protectedSignupInput($this);
    if ($kind === 'filled') {
        $input['contact_website'] = 'spam';
    }
    if ($kind === 'missing') {
        unset($input['signup_challenge']);
    }
    if ($kind === 'tampered') {
        $input['signup_challenge'] = 'invalid';
    }
    if ($kind === 'fast') {
        $this->travel(-3)->seconds();
    }
    if ($kind === 'expired') {
        $this->travel(3)->hours();
    }
    $this->postJson('/register', $input)->assertUnprocessable();
    expect(User::query()->count())->toBe(0)->and(Tenant::query()->count())->toBe(0);
    Notification::assertNothingSent();
})->with(['filled', 'missing', 'tampered', 'fast', 'expired']);

test('signup challenges are bound to the browser and cannot be replayed', function (): void {
    $input = protectedSignupInput($this);
    $this->flushSession();
    $this->postJson('/register', $input)->assertUnprocessable();
    expect(User::query()->count())->toBe(0);
});

test('verification resends share the signup recipient budget and remain recoverable', function (): void {
    $this->post('/register', protectedSignupInput($this))->assertRedirect(route('verification.notice'));
    $this->post(route('verification.send'))->assertRedirect();
    $this->post(route('verification.send'))->assertRedirect();
    $this->post(route('verification.send'))->assertStatus(429);
    expect(Tenant::query()->count())->toBe(0);
});

test('a returning pending signup resumes email verification after login', function (): void {
    $input = protectedSignupInput($this);
    $this->post('/register', $input)->assertRedirect();
    $this->post('/logout');
    $this->post('/login', ['email' => $input['email'], 'password' => $input['password']])->assertRedirect(route('verification.notice'));
    expect(Tenant::query()->count())->toBe(0);
});

test('workspace creation rechecks fresh email proof before persisting a tenant', function (): void {
    $user = User::factory()->create();
    User::query()->whereKey($user->id)->update(['email_verified_at' => null]);
    try {
        app(App\Services\Tenancy\CreateWorkspace::class)->create($user, [
            'organization_name' => 'Stale proof', 'slug' => 'stale-proof', 'request_key' => (string) Illuminate\Support\Str::uuid(),
        ], 'GHS');
    } catch (Throwable) {
        // The database assertion is the security boundary, regardless of the refusal response.
    }
    expect(Tenant::query()->count())->toBe(0);
});
