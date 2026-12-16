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
    $this->post(route('verification.send'))->assertRedirect()->assertSessionHas('status', 'verification-throttled');
    Notification::assertSentToTimes(User::query()->where('email', 'signup@example.org')->sole(), VerifyEmail::class, 3);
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

test('valid signup still works after a distributed invalid signup flood', function (): void {
    for ($i = 1; $i <= 60; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.$i])->postJson('/register', ['email' => 'signup@example.org'])->assertUnprocessable();
    }
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20']);
    $this->post('/register', protectedSignupInput($this))->assertRedirect(route('verification.notice'));
    Notification::assertSentTo(User::query()->where('email', 'signup@example.org')->sole(), VerifyEmail::class);
    expect(Tenant::query()->count())->toBe(0);
});

test('valid signup is not blocked by filled honeypot submissions targeting its address', function (): void {
    $input = protectedSignupInput($this);
    for ($i = 1; $i <= 3; $i++) {
        $bad = $input;
        $bad['contact_website'] = 'bot';
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.$i])->postJson('/register', $bad)->assertUnprocessable()->assertJsonValidationErrors('contact_website');
    }
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.25'])->post('/register', $input)->assertRedirect(route('verification.notice'));
    Notification::assertSentTo(User::query()->where('email', 'signup@example.org')->sole(), VerifyEmail::class);
});

test('genuine mail exhaustion keeps new accounts pending and reports when to retry', function (): void {
    $sender = app(App\Services\Auth\SignupVerificationEmails::class);
    for ($i = 0; $i < 50; $i++) {
        $user = User::factory()->unverified()->create();
        expect($sender->send($user))->toBe(0);
    }
    $this->post('/register', protectedSignupInput($this))->assertRedirect(route('verification.notice'))->assertSessionHas('verification_retry_after', fn ($seconds) => $seconds > 0);
    $this->get(route('verification.notice'))->assertSee('Email delivery is temporarily busy');
    expect(User::query()->where('email', 'signup@example.org')->sole()->pending_signup)->not->toBeNull();
    expect(Tenant::query()->count())->toBe(0);
    Notification::assertCount(50);
    $this->travel(61)->minutes();
    $this->post(route('verification.send'))->assertRedirect()->assertSessionHas('status', 'verification-link-sent');
    Notification::assertCount(51);
});

test('the verification email recipient budget is shared between initial mail and resends', function (): void {
    $sender = app(App\Services\Auth\SignupVerificationEmails::class);
    $user = User::factory()->unverified()->create();
    expect($sender->send($user))->toBe(0)->and($sender->send($user))->toBe(0)->and($sender->send($user))->toBe(0);
    expect($sender->send($user))->toBeGreaterThan(0);
    Notification::assertSentToTimes($user, VerifyEmail::class, 3);
});

test('an uncertain verification transport retains its reserved budget', function (): void {
    $sender = app(App\Services\Auth\SignupVerificationEmails::class);
    $user = User::factory()->unverified()->create();
    Notification::partialMock()->shouldReceive('send')->times(3)->andThrow(new RuntimeException('Uncertain transport'));
    for ($i = 0; $i < 3; $i++) {
        expect(fn () => $sender->send($user))->toThrow(RuntimeException::class, 'Uncertain transport');
    }
    expect($sender->send($user))->toBeGreaterThan(0);
});

test('verification email counters remain shared across independent local limiter instances', function (): void {
    $user = User::factory()->unverified()->create();
    $freshLocalLimiter = function (): void {
        app()->instance(Illuminate\Cache\RateLimiter::class, new Illuminate\Cache\RateLimiter(new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore)));
        Illuminate\Support\Facades\RateLimiter::clearResolvedInstance(Illuminate\Cache\RateLimiter::class);
    };
    $freshLocalLimiter();
    $sender = app(App\Services\Auth\SignupVerificationEmails::class);
    expect($sender->send($user))->toBe(0)->and($sender->send($user))->toBe(0)->and($sender->send($user))->toBe(0);
    $freshLocalLimiter();
    expect(app(App\Services\Auth\SignupVerificationEmails::class)->send($user))->toBeGreaterThan(0);
    Notification::assertSentToTimes($user, VerifyEmail::class, 3);
});

test('verification reservations bound cleanup of expired shared counter records', function (): void {
    Illuminate\Support\Facades\Cache::store('signup_mail')->put('expired-budget-test', 1, 1);
    $this->travel(2)->seconds();
    $user = User::factory()->unverified()->create();
    expect(app(App\Services\Auth\SignupVerificationEmails::class)->send($user))->toBe(0);
    expect(Illuminate\Support\Facades\DB::connection('landlord')->table('signup_verification_mail_cache')->where('expiration', '<=', now()->timestamp)->count())->toBe(0);
});

test('rollback cannot erase active verification email reservations', function (): void {
    $user = User::factory()->unverified()->create();
    $sender = app(App\Services\Auth\SignupVerificationEmails::class);
    expect($sender->send($user))->toBe(0);
    $migration = require database_path('migrations/landlord/2026_12_16_135409_create_signup_verification_mail_cache_table.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Active verification email reservations');
    expect($sender->send($user))->toBe(0)->and($sender->send($user))->toBe(0);
    expect($sender->send($user))->toBeGreaterThan(0);
    Notification::assertSentToTimes($user, VerifyEmail::class, 3);
});
