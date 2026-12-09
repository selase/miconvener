<?php

declare(strict_types=1);

namespace Tests\Feature\Events;

use App\Mail\Events\EventApplicationCompletionRequested;
use App\Models\Event;
use App\Models\EventApplicationCompletion;
use App\Models\EventFormField;
use App\Models\EventRegistration;
use App\Services\Events\ApplicationCompletion;
use App\Services\Events\PlatformAttendeeVerification;
use App\Services\Events\PlatformAttendeeWorkspaceAuthorizer;
use App\Services\Tenancy\TenantHostMatcher;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    Artisan::call('db:seed', ['--class' => 'RoleSeeder']);
    Artisan::call('db:seed', ['--class' => 'PermissionsSeeder']);
    Mail::fake();
    [$this->tenant, $this->reviewer] = eventHost('completion');
    $this->event = Event::factory()->published()->create(['tenant_id' => $this->tenant->id, 'requires_approval' => true, 'hide_prices_until_approved' => true, 'registration_settings' => ['phone' => 'required']]);
    $this->registration = EventRegistration::factory()->create(['tenant_id' => $this->tenant->id, 'event_id' => $this->event->id, 'email' => 'applicant@example.com', 'status' => 'pending_approval', 'phone' => null, 'amount' => 60000, 'currency' => 'GHS', 'form_answers' => ['institution' => 'Original University', 'learning_goals' => 'A short original answer']]);
    foreach ([['institution', 'text', false, null], ['learning_goals', 'textarea', true, 5], ['motivation', 'textarea', true, 5], ['consent', 'checkbox', true, null]] as $index => [$key, $type, $required, $min]) {
        EventFormField::create(['tenant_id' => $this->tenant->id, 'event_id' => $this->event->id, 'field_key' => $key, 'label' => $key, 'field_type' => $type, 'is_required' => $required, 'min_length' => $min, 'length_unit' => $min ? 'words' : 'characters', 'sort_order' => $index]);
    }
    $this->host = app(TenantHostMatcher::class)->baseDomain();
    $this->staffHost = eventSubdomainHost('completion');
    $this->service = app(ApplicationCompletion::class);
    $this->proof = [PlatformAttendeeVerification::SESSION_KEY => ['email' => 'applicant@example.com', 'verified_at' => now()->timestamp, 'expires_at' => now()->addHours(12)->timestamp]];
    $this->staffUrl = "http://{$this->staffHost}/events/{$this->event->id}/registrations/{$this->registration->id}/request-completion";
    $this->invite = fn () => $this->service->request($this->registration, $this->reviewer);
    $this->link = fn ($invite) => "http://{$this->host}/my/events/{$this->registration->id}/application/{$invite->id}";
    $this->answers = ['learning_goals' => 'I want to learn practical engineering skills', 'motivation' => 'I want to build useful software', 'consent' => true];
});

test('a reviewer emails an expiring completion request and stores encrypted original answers', function (): void {
    $this->actingAs($this->reviewer)->postJson($this->staffUrl, [], ['HTTP_HOST' => $this->staffHost])->assertSuccessful()->assertJsonPath('completion.status', 'pending');
    $invite = EventApplicationCompletion::firstOrFail();
    expect($invite->expires_at->greaterThan(now()))->toBeTrue()
        ->and($invite->original_answers)->toBe($this->registration->form_answers)
        ->and($invite->getRawOriginal('original_answers'))->not->toContain('Original University');
    Mail::assertQueued(EventApplicationCompletionRequested::class, fn ($mail) => $mail->hasTo('applicant@example.com') && parse_url($mail->completionUrl, PHP_URL_HOST) === $this->host && str_contains($mail->completionUrl, '/application/'.$invite->id));
});

test('completion links require current email proof even with checkout access', function (): void {
    $invite = ($this->invite)();
    $this->withSession([PlatformAttendeeWorkspaceAuthorizer::CHECKOUT_GRANTS_SESSION_KEY => [$this->registration->id => now()->addHour()->timestamp]])
        ->get(($this->link)($invite), ['HTTP_HOST' => $this->host])->assertRedirect();
    $this->withSession([PlatformAttendeeVerification::SESSION_KEY => ['email' => 'other@example.com', 'expires_at' => now()->addHour()->timestamp]])
        ->get(($this->link)($invite), ['HTTP_HOST' => $this->host])->assertNotFound();
});

test('the verified applicant sees their answers but no price and only missing or inadequate fields are editable', function (): void {
    $invite = ($this->invite)();
    $this->withSession($this->proof)->get(($this->link)($invite), ['HTTP_HOST' => $this->host])
        ->assertSuccessful()->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn ($page) => $page->component('Public/Events/CompleteApplication')
            ->where('application.answers.institution', 'Original University')
            ->where('application.fields.0.editable', false)
            ->where('application.fields.1.editable', true)
            ->where('application.needs_phone', true)
            ->missing('application.amount')->missing('application.ticket_price'));
});

test('completion updates the same application while preserving identity fees status and original history', function (): void {
    $invite = ($this->invite)();
    $original = $this->registration->fresh()->getAttributes();
    $this->withSession($this->proof)->post(($this->link)($invite), ['form_answers' => $this->answers, 'phone' => '0241234567'], ['HTTP_HOST' => $this->host])->assertRedirect()->assertSessionHasNoErrors();
    $after = $this->registration->fresh();
    expect(EventRegistration::count())->toBe(1)
        ->and($after->amount)->toBe(60000)->and($after->status)->toBe('pending_approval')
        ->and($after->email)->toBe('applicant@example.com')->and($after->phone)->toBe('0241234567')
        ->and($after->form_answers['institution'])->toBe('Original University')
        ->and($after->form_answers['learning_goals'])->toBe($this->answers['learning_goals'])
        ->and($invite->fresh()->original_answers['learning_goals'])->toBe('A short original answer')
        ->and($invite->fresh()->completed_at)->not->toBeNull();
    foreach (['ticket_type_id', 'platform_fee_amount', 'currency', 'payment_reference', 'ticket_code'] as $key) {
        expect($after->getRawOriginal($key))->toBe($original[$key] ?? null);
    }
});

test('validation errors do not consume a completion request', function (): void {
    $invite = ($this->invite)();
    $this->withSession($this->proof)->post(($this->link)($invite), ['form_answers' => ['learning_goals' => 'short'], 'phone' => '0241234567'], ['HTTP_HOST' => $this->host])
        ->assertSessionHasErrors(['form_answers.learning_goals', 'form_answers.motivation', 'form_answers.consent']);
    expect($invite->fresh()->completed_at)->toBeNull();
});

test('completion rejects attempts to alter recorded answers identity money or selected option', function (): void {
    $invite = ($this->invite)();
    $this->withSession($this->proof)->postJson(($this->link)($invite), ['form_answers' => [...$this->answers, 'institution' => 'Changed'], 'amount' => 1, 'email' => 'other@example.com', 'ticket_type_id' => 'other', 'phone' => '0241234567'], ['HTTP_HOST' => $this->host])->assertUnprocessable();
    expect($this->registration->fresh()->form_answers['institution'])->toBe('Original University')
        ->and($this->registration->fresh()->amount)->toBe(60000);
});

test('a used completion cannot be replayed', function (): void {
    $invite = ($this->invite)();
    $url = ($this->link)($invite);
    $payload = ['form_answers' => $this->answers, 'phone' => '0241234567'];
    $this->withSession($this->proof)->post($url, $payload, ['HTTP_HOST' => $this->host])->assertSessionHasNoErrors();
    $this->postJson($url, $payload, ['HTTP_HOST' => $this->host])->assertUnprocessable();
    $this->get($url, ['HTTP_HOST' => $this->host])->assertInertia(fn ($page) => $page->where('application.completed', true));
});

test('expiry address changes approval and form edits invalidate completion', function (string $change): void {
    $invite = ($this->invite)();
    match ($change) {
        'expiry' => $invite->update(['expires_at' => now()]),
        'email' => $this->registration->update(['email' => 'changed@example.com']),
        'approval' => $this->registration->update(['status' => 'pending_payment']),
        'schema' => $this->event->formFields()->where('field_key', 'motivation')->update(['min_length' => 10]),
        'answers' => $this->registration->update(['phone' => 'new phone']),
    };
    $this->withSession($this->proof)->postJson(($this->link)($invite), ['form_answers' => $this->answers, 'phone' => '0241234567'], ['HTTP_HOST' => $this->host])->assertStatus(in_array($change, ['email', 'expiry']) ? 404 : 422);
    expect($invite->fresh()->completed_at)->toBeNull();
})->with(['expiry', 'email', 'approval', 'schema', 'answers']);

test('resending revokes the old request and links cannot cross registrations', function (): void {
    $first = ($this->invite)();
    $next = ($this->invite)();
    expect($first->fresh()->expires_at->lessThanOrEqualTo(now()))->toBeTrue();
    $other = EventRegistration::factory()->create(['tenant_id' => $this->tenant->id, 'event_id' => $this->event->id, 'email' => 'applicant@example.com', 'status' => 'pending_approval']);
    $url = str_replace($this->registration->id, $other->id, ($this->link)($next));
    $this->withSession($this->proof)->get($url, ['HTTP_HOST' => $this->host])->assertNotFound();
});

test('staff requests are tenant bounded and need event update permission', function (): void {
    [, $other] = eventHost('other');
    $this->actingAs($other)->postJson(str_replace($this->staffHost, eventSubdomainHost('other'), $this->staffUrl), [], ['HTTP_HOST' => eventSubdomainHost('other')])->assertNotFound();
    $this->actingAs($this->reviewer)->getJson(str_replace('/request-completion', '/application', $this->staffUrl), ['HTTP_HOST' => $this->staffHost])->assertJsonPath('completion.status', 'none');
    Mail::assertNothingQueued();
});

test('requests do not allow changing a price bearing choice through completion', function (): void {
    EventFormField::create(['tenant_id' => $this->tenant->id, 'event_id' => $this->event->id, 'field_key' => 'paid_extra', 'label' => 'Paid extra', 'field_type' => 'select', 'is_required' => true, 'sort_order' => 10, 'options' => [['label' => 'Extra', 'value' => 'extra', 'price' => 5000]]]);
    expect(fn () => ($this->invite)())->toThrow(ValidationException::class);
    Mail::assertNothingQueued();
});

test('a reader without update permission cannot send completion invitations', function (): void {
    $reader = \App\Models\User::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->tenant->users()->attach($reader->id);
    setPermissionsTeamId($this->tenant->id);
    $reader->givePermissionTo('read event');
    $this->actingAs($reader)->postJson($this->staffUrl, [], ['HTTP_HOST' => $this->staffHost])->assertForbidden();
    $this->getJson(str_replace('/request-completion', '/application', $this->staffUrl), ['HTTP_HOST' => $this->staffHost])->assertJsonPath('completion.can_request', false);
    Mail::assertNothingQueued();
});

test('conditional answers validate against recorded and new answers together', function (): void {
    EventFormField::create(['tenant_id' => $this->tenant->id, 'event_id' => $this->event->id, 'field_key' => 'track', 'label' => 'Track', 'field_type' => 'select', 'is_required' => true, 'sort_order' => 10, 'options' => [['label' => 'Other', 'value' => 'other'], ['label' => 'Web', 'value' => 'web']]]);
    EventFormField::create(['tenant_id' => $this->tenant->id, 'event_id' => $this->event->id, 'field_key' => 'other_track', 'label' => 'Other track', 'field_type' => 'text', 'is_required' => true, 'sort_order' => 11, 'conditional_logic' => ['depends_on_field' => 'track', 'operator' => 'equals', 'value' => 'other']]);
    $invite = ($this->invite)();
    $this->withSession($this->proof)->post(($this->link)($invite), ['form_answers' => [...$this->answers, 'track' => 'other'], 'phone' => '0241234567'], ['HTTP_HOST' => $this->host])->assertSessionHasErrors('form_answers.other_track');
    $this->post(($this->link)($invite), ['form_answers' => [...$this->answers, 'track' => 'web', 'other_track' => 'inactive answer'], 'phone' => '0241234567'], ['HTTP_HOST' => $this->host])->assertSessionHasNoErrors();
    expect($this->registration->fresh()->form_answers)->not->toHaveKey('other_track');
});

test('a phone-only request accepts an empty answer map', function (): void {
    $this->registration->update(['form_answers' => ['institution' => 'Original University', ...$this->answers]]);
    $invite = ($this->invite)();
    $this->withSession($this->proof)->post(($this->link)($invite), ['form_answers' => [], 'phone' => '0241234567'], ['HTTP_HOST' => $this->host])->assertSessionHasNoErrors();
    expect($this->registration->fresh()->phone)->toBe('0241234567');
});

test('a changed or expired platform proof cannot submit completion', function (): void {
    $invite = ($this->invite)();
    $expired = $this->proof;
    $expired[PlatformAttendeeVerification::SESSION_KEY]['expires_at'] = now()->timestamp;
    $this->withSession($expired)->postJson(($this->link)($invite), ['form_answers' => $this->answers, 'phone' => '0241234567'], ['HTTP_HOST' => $this->host])->assertForbidden();
    expect($invite->fresh()->completed_at)->toBeNull();
});

test('a conditional saved answer that becomes active can be corrected', function (): void {
    EventFormField::create(['tenant_id' => $this->tenant->id, 'event_id' => $this->event->id, 'field_key' => 'track', 'label' => 'Track', 'field_type' => 'select', 'is_required' => true, 'sort_order' => 10, 'options' => [['label' => 'Other', 'value' => 'other'], ['label' => 'Web', 'value' => 'web']]]);
    EventFormField::create(['tenant_id' => $this->tenant->id, 'event_id' => $this->event->id, 'field_key' => 'topic', 'label' => 'Topic', 'field_type' => 'textarea', 'is_required' => true, 'min_length' => 5, 'length_unit' => 'words', 'sort_order' => 11, 'conditional_logic' => ['depends_on_field' => 'track', 'operator' => 'equals', 'value' => 'other']]);
    $this->registration->update(['form_answers' => [...$this->registration->form_answers, 'topic' => 'short']]);
    $invite = ($this->invite)();
    expect($invite->editable_keys)->toContain('topic');
    $this->withSession($this->proof)->post(($this->link)($invite), ['form_answers' => [...$this->answers, 'track' => 'other', 'topic' => 'A proper description of my topic'], 'phone' => '0241234567'], ['HTTP_HOST' => $this->host])->assertSessionHasNoErrors();
});

test('inaccessible priced questions do not prevent completing unrelated information', function (): void {
    EventFormField::create(['tenant_id' => $this->tenant->id, 'event_id' => $this->event->id, 'field_key' => 'paid_extra', 'label' => 'Paid extra', 'field_type' => 'select', 'is_required' => true, 'sort_order' => 10, 'conditional_logic' => ['depends_on_field' => 'institution', 'operator' => 'equals', 'value' => 'Different school'], 'options' => [['label' => 'Extra', 'value' => 'extra', 'price' => 5000]]]);
    $invite = ($this->invite)();
    expect($invite->editable_keys)->not->toContain('paid_extra');
    $this->withSession($this->proof)->post(($this->link)($invite), ['form_answers' => $this->answers, 'phone' => '0241234567'], ['HTTP_HOST' => $this->host])->assertSessionHasNoErrors();
});

test('hidden phone collection stays hidden and cannot be changed through completion', function (): void {
    $this->event->update(['registration_settings' => ['phone' => 'hidden']]);
    $invite = ($this->invite)();
    $this->withSession($this->proof)->get(($this->link)($invite), ['HTTP_HOST' => $this->host])->assertInertia(fn ($page) => $page->where('application.needs_phone', false)->where('application.phone_required', false));
    $this->post(($this->link)($invite), ['form_answers' => $this->answers], ['HTTP_HOST' => $this->host])->assertSessionHasNoErrors();
    expect($this->registration->fresh()->phone)->toBeNull();
});

test('completion emails are transactional and do not consume marketing email credits', function (): void {
    $before = $this->tenant->usage()->get()->toArray();
    ($this->invite)();
    expect($this->tenant->usage()->get()->toArray())->toBe($before);
    Mail::assertQueued(EventApplicationCompletionRequested::class);
});

test('expired and stale links show recovery instructions without an editable form', function (): void {
    $invite = ($this->invite)();
    $invite->update(['expires_at' => now()]);
    $this->withSession($this->proof)->get(($this->link)($invite), ['HTTP_HOST' => $this->host])->assertSuccessful()->assertInertia(fn ($page) => $page->where('application.unavailable', true)->missing('application.fields')->missing('application.answers'));
});

test('an invalid optional answer may be cleared while its original stays archived', function (): void {
    EventFormField::create(['tenant_id' => $this->tenant->id, 'event_id' => $this->event->id, 'field_key' => 'school_email', 'label' => 'School email', 'field_type' => 'email', 'is_required' => false, 'sort_order' => 10]);
    $this->registration->update(['form_answers' => [...$this->registration->form_answers, 'school_email' => 'invalid address']]);
    $invite = ($this->invite)();
    $this->withSession($this->proof)->post(($this->link)($invite), ['form_answers' => [...$this->answers, 'school_email' => ''], 'phone' => '0241234567'], ['HTTP_HOST' => $this->host])->assertSessionHasNoErrors();
    expect($this->registration->fresh()->form_answers)->not->toHaveKey('school_email');
    expect($invite->fresh()->original_answers['school_email'])->toBe('invalid address');
});

test('reviewers can read the original answer after an applicant expands it', function (): void {
    $invite = ($this->invite)();
    $this->withSession($this->proof)->post(($this->link)($invite), ['form_answers' => $this->answers, 'phone' => '0241234567'], ['HTTP_HOST' => $this->host])->assertSessionHasNoErrors();
    $sections = app(\App\Services\Events\RegistrationApplication::class)->describe($this->registration->fresh())['sections'];
    $history = collect($sections)->firstWhere('title', 'Earlier answers (before completion)');
    expect($history['answers'])->toContain(['label' => 'learning_goals', 'value' => 'A short original answer']);
});

test('the completion email explains verification and uses the platform host without displaying fees', function (): void {
    $invite = ($this->invite)();
    Mail::assertQueued(EventApplicationCompletionRequested::class, function ($mail) use ($invite): bool {
        $html = $mail->render();
        expect($html)->toContain('/application/'.$invite->id, 'verify', 'seven days')->not->toContain('GHS', '600.00');

        return true;
    });
});

test('an invalid recorded priced option requires organiser review instead of an unusable completion link', function (): void {
    EventFormField::create(['tenant_id' => $this->tenant->id, 'event_id' => $this->event->id, 'field_key' => 'paid_extra', 'label' => 'Paid extra', 'field_type' => 'select', 'is_required' => false, 'sort_order' => 10, 'options' => [['label' => 'Extra', 'value' => 'extra', 'price' => 5000]]]);
    $this->registration->update(['form_answers' => [...$this->registration->form_answers, 'paid_extra' => 'old-invalid-option']]);
    expect(fn () => ($this->invite)())->toThrow(ValidationException::class);
    expect(EventApplicationCompletion::count())->toBe(0);
    Mail::assertNothingQueued();
});
