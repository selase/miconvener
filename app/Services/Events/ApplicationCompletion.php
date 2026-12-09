<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Enum\TenantStatusEnum;
use App\Mail\Events\EventApplicationCompletionRequested;
use App\Models\Event;
use App\Models\EventApplicationCompletion;
use App\Models\EventFormField;
use App\Models\EventRegistration;
use App\Models\User;
use App\Services\Tenancy\TenantHostMatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

final class ApplicationCompletion
{
    public function __construct(private readonly RegistrationPricingService $pricing) {}

    public function request(EventRegistration $registration, User $reviewer): EventApplicationCompletion
    {
        return $registration->getConnection()->transaction(function () use ($registration, $reviewer): EventApplicationCompletion {
            $event = Event::withoutGlobalScopes()->whereNull('deleted_at')->lockForUpdate()->findOrFail($registration->event_id);
            $registration = EventRegistration::withoutGlobalScopes()->where('tenant_id', $event->tenant_id)->where('event_id', $event->id)->lockForUpdate()->findOrFail($registration->id);
            $this->assertOpen($registration, $event);
            $fields = $this->fields($event);
            $editable = $this->editableKeys($event, $fields, (array) $registration->form_answers);
            foreach ($fields->whereIn('field_key', $editable) as $field) {
                if (collect($field->options ?? [])->contains(fn ($option): bool => ($option['price'] ?? 0) !== 0 || ! empty($option['is_override']))) {
                    $parent = $field->conditional_logic['depends_on_field'] ?? $field->conditional_logic['depends_on'] ?? null;
                    $needsResolution = $field->is_required || ! EventFormField::isBlankAnswer($registration->form_answers[$field->field_key] ?? null);
                    if ($needsResolution && ($field->isConditionMet((array) $registration->form_answers) || in_array($parent, $editable, true))) {
                        throw ValidationException::withMessages(['application' => 'This form contains a missing question that changes the fee. Review its pricing before requesting completion.']);
                    }
                    $editable = array_values(array_diff($editable, [$field->field_key]));
                }
            }
            if ($editable === [] && ! ($event->effectiveRegistrationSettings()['collect_phone'] && blank($registration->phone))) {
                throw ValidationException::withMessages(['application' => 'This application has no missing information to complete.']);
            }
            EventApplicationCompletion::where('registration_id', $registration->id)->whereNull('completed_at')->update(['expires_at' => now()]);
            $invite = EventApplicationCompletion::create([
                'tenant_id' => $registration->tenant_id,
                'event_id' => $event->id,
                'registration_id' => $registration->id,
                'requested_by' => $reviewer->id,
                'recipient_hash' => $this->recipientHash($registration),
                'form_hash' => $this->formHash($event, $fields),
                'editable_keys' => $editable,
                'original_answers' => (array) $registration->form_answers,
                'original_phone' => $registration->phone,
                'expires_at' => now()->addDays(7),
            ]);
            $url = request()->getScheme().'://'.app(TenantHostMatcher::class)->baseDomain().route('attendee.my.events.application', ['registration' => $registration->id, 'completion' => $invite->id], false);
            Mail::to($registration->email)->queue((new EventApplicationCompletionRequested($registration, $url))->afterCommit());

            return $invite;
        }, 3);
    }

    /** @return array<string, mixed> */
    public function status(EventRegistration $registration, bool $canRequest = false): array
    {
        $latest = EventApplicationCompletion::where('registration_id', $registration->id)->where('tenant_id', $registration->tenant_id)->latest('created_at')->latest('id')->first();

        return [
            'can_request' => $canRequest && $registration->status === EventRegistration::STATUS_PENDING_APPROVAL && ! $registration->isImported(),
            'status' => $latest === null ? 'none' : ($latest->completed_at !== null ? 'completed' : ($latest->expires_at->isPast() ? 'expired' : 'pending')),
            'requested_at' => $latest?->created_at?->toIso8601String(),
            'expires_at' => $latest?->expires_at->toIso8601String(),
            'completed_at' => $latest?->completed_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function payload(EventRegistration $registration, EventApplicationCompletion $invite): array
    {
        $event = $registration->event;
        $this->assertCurrent($registration, $invite, $event, allowCompleted: true);
        if ($invite->completed_at !== null) {
            return ['event_name' => $event->name, 'completed' => true];
        }

        return [
            'event_name' => $event->name,
            'applicant_name' => $registration->full_name,
            'option_name' => $registration->ticketType?->name,
            'completed' => false,
            'phone' => $registration->phone,
            'needs_phone' => $event->effectiveRegistrationSettings()['collect_phone'] && blank($registration->phone),
            'phone_required' => $event->effectiveRegistrationSettings()['require_phone'],
            'answers' => (array) $registration->form_answers,
            'fields' => $this->fields($event)->map(fn (EventFormField $field): array => [
                'id' => $field->id,
                'field_key' => $field->field_key,
                'field_type' => $field->field_type,
                'label' => $field->label,
                'help_text' => $field->help_text,
                'is_required' => $field->is_required,
                'options' => collect($field->options ?? [])->map(fn ($option): array => ['label' => $option['label'], 'value' => $option['value']])->all(),
                'conditional_logic' => $field->conditional_logic,
                'min_length' => $field->min_length,
                'max_length' => $field->max_length,
                'length_unit' => $field->length_unit,
                'max_characters' => $field->characterLimit(),
                'editable' => in_array($field->field_key, $invite->editable_keys, true),
            ])->all(),
            'submit_url' => route('attendee.my.events.application.submit', ['registration' => $registration->id, 'completion' => $invite->id], false),
        ];
    }

    /** @param array{form_answers: array<array-key, mixed>, phone?: string|null} $input */
    public function complete(EventRegistration $registration, EventApplicationCompletion $invite, array $input): void
    {
        $registration->getConnection()->transaction(function () use ($registration, $invite, $input): void {
            $event = Event::withoutGlobalScopes()->whereNull('deleted_at')->lockForUpdate()->findOrFail($registration->event_id);
            $registration = EventRegistration::withoutGlobalScopes()->where('tenant_id', $event->tenant_id)->where('event_id', $event->id)->lockForUpdate()->findOrFail($registration->id);
            $invite = EventApplicationCompletion::where('tenant_id', $registration->tenant_id)->where('event_id', $event->id)->where('registration_id', $registration->id)->lockForUpdate()->findOrFail($invite->id);
            $fields = $this->fields($event);
            $this->assertCurrent($registration, $invite, $event, fields: $fields);
            $posted = $input['form_answers'];
            if (array_diff(array_keys($posted), $invite->editable_keys) !== [] || collect($posted)->contains(fn ($value): bool => is_array($value) || is_object($value))) {
                throw ValidationException::withMessages(['form_answers' => 'Only the missing application answers may be updated.']);
            }
            $answers = array_replace((array) $registration->form_answers, $posted);
            $cleaned = $this->pricing->validateAndCleanAnswers($event, $answers, $fields);
            $completedAnswers = (array) $registration->form_answers;
            foreach ($fields->whereIn('field_key', $invite->editable_keys) as $field) {
                if (! $field->isConditionMet($answers)) {
                    continue;
                }
                if (array_key_exists($field->field_key, $cleaned)) {
                    $completedAnswers[$field->field_key] = $cleaned[$field->field_key];
                } else {
                    unset($completedAnswers[$field->field_key]);
                }
            }
            $updates = ['form_answers' => $completedAnswers];
            if (blank($registration->phone) && $event->effectiveRegistrationSettings()['collect_phone']) {
                $phone = mb_trim((string) ($input['phone'] ?? ''));
                if ($event->effectiveRegistrationSettings()['require_phone'] && $phone === '') {
                    throw ValidationException::withMessages(['phone' => 'Enter your phone number.']);
                }
                $updates['phone'] = $phone !== '' ? $phone : null;
            } elseif (array_key_exists('phone', $input) && $input['phone'] !== $registration->phone) {
                throw ValidationException::withMessages(['phone' => 'Your recorded phone number cannot be changed here.']);
            }
            $registration->update($updates);
            $invite->update(['completed_at' => now()]);
        }, 3);
    }

    public function recipientHash(EventRegistration $registration): string
    {
        return hash_hmac('sha256', $registration->id.'|'.PlatformAttendeeVerification::normalise($registration->email), config('app.key'));
    }

    private function assertOpen(EventRegistration $registration, Event $event): void
    {
        if ($registration->status !== EventRegistration::STATUS_PENDING_APPROVAL || $registration->isImported() || ! $event->isPublished() || ! $event->requires_approval || $event->tenant?->status === TenantStatusEnum::BANNED) {
            throw ValidationException::withMessages(['application' => 'This application is no longer awaiting information. Contact the organiser.']);
        }
    }

    /** @param Collection<int, EventFormField>|null $fields */
    private function assertCurrent(EventRegistration $registration, EventApplicationCompletion $invite, Event $event, bool $allowCompleted = false, ?Collection $fields = null): void
    {
        abort_unless($invite->registration_id === $registration->id && $invite->tenant_id === $registration->tenant_id && hash_equals($invite->recipient_hash, $this->recipientHash($registration)) && $invite->expires_at->isFuture(), 404);
        if ($allowCompleted && $invite->completed_at !== null) {
            return;
        }
        $this->assertOpen($registration, $event);
        if ($invite->completed_at !== null || $invite->form_hash !== $this->formHash($event, $fields ?? $this->fields($event)) || $invite->original_answers !== (array) $registration->form_answers || $invite->original_phone !== $registration->phone) {
            throw ValidationException::withMessages(['application' => 'This completion request is no longer current. Ask the organiser for a new link.']);
        }
    }

    /** @return Collection<int, EventFormField> */
    private function fields(Event $event): Collection
    {
        return EventFormField::withoutGlobalScopes()->where('tenant_id', $event->tenant_id)->where('event_id', $event->id)->ordered()->get();
    }

    /** @param Collection<int, EventFormField> $fields */
    private function formHash(Event $event, Collection $fields): string
    {
        return hash('sha256', json_encode([$event->effectiveRegistrationSettings(), $fields->map(fn (EventFormField $field): array => $field->only(['id', 'label', 'field_key', 'field_type', 'is_required', 'options', 'conditional_logic', 'sort_order', 'min_length', 'max_length', 'length_unit']))], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  Collection<int, EventFormField>  $fields
     * @param  array<string, mixed>  $answers
     * @return list<string>
     */
    private function editableKeys(Event $event, Collection $fields, array $answers): array
    {
        $invalid = [];
        foreach ($fields as $field) {
            $candidate = clone $field;
            $candidate->conditional_logic = null;
            try {
                $this->pricing->validateAndCleanAnswers($event, $answers, collect([$candidate]));
            } catch (ValidationException $exception) {
                $invalid[] = $field->field_key;
            }
        }

        return $fields->reject(fn (EventFormField $field): bool => $field->isHeading())
            ->filter(fn (EventFormField $field): bool => EventFormField::isBlankAnswer($answers[$field->field_key] ?? null) || in_array($field->field_key, $invalid, true))
            ->pluck('field_key')->all();
    }
}
