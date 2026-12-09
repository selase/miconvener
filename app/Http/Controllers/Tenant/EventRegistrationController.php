<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Contracts\PaymentGateway;
use App\Exceptions\PaymentFailedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\UpdateEventRegistrationRequest;
use App\Mail\Events\EventRegistrationConfirmed;
use App\Mail\Events\EventRegistrationOfflineRejected;
use App\Mail\Events\EventRegistrationRejected;
use App\Mail\Events\EventRegistrationVerifyEmail;
use App\Models\Event;
use App\Models\EventLedgerEntry;
use App\Models\EventRegistration;
use App\Models\EventRegistrationTransfer;
use App\Models\MerchantTransaction;
use App\Models\Tenant;
use App\Models\TenantPaymentGateway;
use App\Services\Finance\FeeCalculator;
use App\Services\Finance\LedgerService;
use App\Services\Notifications\EventRuleTriggerService;
use App\Services\Payment\PaystackGateway;
use App\Services\Payment\StripeConnect;
use App\Services\Tenancy\FeatureMeteringService;
use App\Services\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final class EventRegistrationController extends Controller
{
    /**
     * Paystack's refund error code when the transaction was already
     * reversed before this attempt (e.g. the organizer refunded it manually
     * on the Paystack dashboard). The customer already has their money
     * back, so it is not a cancellation failure.
     */
    private const string PAYSTACK_TRANSACTION_ALREADY_REVERSED = 'transaction_reversed';

    /**
     * Ledger sentinel used in place of a provider refund id when Paystack
     * reports the transaction was already reversed, since that response
     * carries no fresh refund id for us to record.
     */
    private const string REFUND_ALREADY_REVERSED_MARKER = 'already_reversed';

    /**
     * One registration's answers, grouped as the form presented them, for the
     * reviewer deciding whether to approve it.
     */
    public function application(string $subdomain, string $event, string $registration): JsonResponse
    {
        $this->authorize('read event');
        $eventModel = $this->findEvent($this->getTenant()->id, $event);
        $registrationModel = $eventModel->registrations()->with('ticketType:id,name')->where('id', $registration)->firstOrFail();

        return response()->json(app(\App\Services\Events\RegistrationApplication::class)->describe($registrationModel) + ['completion' => app(\App\Services\Events\ApplicationCompletion::class)->status($registrationModel, request()->user()->can('update event'))])
            ->header('Cache-Control', 'private, no-store');
    }

    public function requestCompletion(string $subdomain, string $event, string $registration): JsonResponse
    {
        $this->authorize('update event');
        $eventModel = $this->findEvent($this->getTenant()->id, $event);
        $record = $eventModel->registrations()->findOrFail($registration);
        $service = app(\App\Services\Events\ApplicationCompletion::class);
        $service->request($record, request()->user());

        return response()->json(['message' => 'Completion email queued for the applicant. The link expires in seven days.', 'completion' => $service->status($record, true)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function approve(string $subdomain, string $event, string $registration): JsonResponse
    {
        $this->authorize('update event');
        $tenant = $this->getTenant();
        $eventModel = $this->findEvent($tenant->id, $event);

        return $eventModel->getConnection()->transaction(function () use ($eventModel, $registration): JsonResponse {
            $registrationModel = $eventModel->registrations()->where('id', $registration)->lockForUpdate()->firstOrFail();

            Event::query()->whereKey($eventModel->id)->lockForUpdate()->firstOrFail();
            app(\App\Services\Events\MemberBenefitLifecycle::class)->assertEligible($registrationModel);

            if ($registrationModel->status !== EventRegistration::STATUS_PENDING_APPROVAL) {
                return response()->json(['message' => 'This registration is not awaiting approval.'], 422);
            }

            $this->confirmOrInviteToPay($registrationModel, 'approved');
            if ($registrationModel->status === EventRegistration::STATUS_PENDING_APPROVAL) {
                return response()->json(['message' => 'No place is available. This registration is still awaiting approval.'], 422);
            }

            return response()->json(['message' => 'Registration approved.']);
        });
    }

    public function reject(Request $request, string $subdomain, string $event, string $registration): JsonResponse
    {
        $this->authorize('update event');
        $tenant = $this->getTenant();
        $eventModel = $this->findEvent($tenant->id, $event);
        $registrationModel = $eventModel->registrations()->where('id', $registration)->firstOrFail();

        if ($registrationModel->status !== EventRegistration::STATUS_PENDING_APPROVAL) {
            return response()->json(['message' => 'This registration is not awaiting approval.'], 422);
        }

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $registrationModel->update([
            'status' => EventRegistration::STATUS_REJECTED,
            'approval_note' => $validated['note'] ?? null,
        ]);

        Mail::to($registrationModel->email)->queue(new EventRegistrationRejected($registrationModel));

        return response()->json(['message' => 'Registration rejected.']);
    }

    public function approveOfflinePayment(string $subdomain, string $event, string $registration): JsonResponse
    {
        $this->authorize('update event');
        $tenant = $this->getTenant();
        $eventModel = $this->findEvent($tenant->id, $event);

        return DB::transaction(function () use ($tenant, $eventModel, $registration): JsonResponse {
            /** @var EventRegistration $registrationModel */
            $registrationModel = $eventModel->registrations()
                ->where('id', $registration)
                ->lockForUpdate()
                ->firstOrFail();

            if ($registrationModel->isConfirmed()) {
                return response()->json(['message' => 'This registration is already confirmed.'], 422);
            }

            if ($registrationModel->isCancelled()) {
                return response()->json(['message' => 'A cancelled registration cannot be approved.'], 422);
            }

            if (($registrationModel->member_benefit_required || app(\App\Services\Events\MemberBenefitLifecycle::class)->sharesInventory($eventModel) || app(\App\Services\Events\AdmissionClaims::class)->applies($eventModel)) && $registrationModel->status !== EventRegistration::STATUS_PENDING_PAYMENT) {
                return response()->json(['message' => 'This member registration must be approved or promoted before its payment can issue a ticket.'], 422);
            }

            Event::query()->whereKey($eventModel->id)->lockForUpdate()->firstOrFail();
            app(\App\Services\Events\MemberBenefitLifecycle::class)->assertEligible($registrationModel);

            app(\App\Services\Events\MemberBenefitLifecycle::class)->assertOfflineAvailable($registrationModel);

            $effectiveAmount = $registrationModel->effectiveChargedAmount();
            if ($effectiveAmount <= 0) {
                return response()->json(['message' => 'Free registrations do not require offline payment approval.'], 422);
            }

            if (! in_array($registrationModel->offline_payment_status, [
                EventRegistration::OFFLINE_STATUS_PENDING_VERIFICATION,
                EventRegistration::OFFLINE_STATUS_PENDING_PROOF,
                EventRegistration::OFFLINE_STATUS_REJECTED,
            ], true)) {
                return response()->json(['message' => 'This registration is not awaiting offline payment verification.'], 422);
            }

            $fees = app(FeeCalculator::class)->for($eventModel, $effectiveAmount);
            $platformFee = $fees->platformFee;
            if ($registrationModel->member_benefit_required) {
                $lifecycle = app(\App\Services\Events\MemberBenefitLifecycle::class);
                if (! $lifecycle->hasCapacity($registrationModel) || ! $lifecycle->priceMatches($registrationModel)) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['membership' => 'The member price or available capacity changed. Review the recorded offline amount before approving; no extra payment has been taken.']);
                }
                $platformFee = app(\App\Services\Events\MemberBenefitQuotes::class)->pricing($registrationModel)['fees']['platform_fee'];
            }

            if ((app(\App\Services\Events\MemberBenefitLifecycle::class)->sharesInventory($eventModel) || app(\App\Services\Events\AdmissionClaims::class)->applies($eventModel)) && ! app(\App\Services\Events\MemberBenefitLifecycle::class)->hasCapacity($registrationModel)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['registration' => 'No place is available. Keep this payment evidence for organiser review.']);
            }

            $reference = $registrationModel->payment_reference ?: 'OFFLINE-'.$registrationModel->id;

            $registrationModel->email_verified_at ??= now();
            $registrationModel->issueTicket();
            $registrationModel->fill([
                'status' => EventRegistration::STATUS_CONFIRMED,
                'payment_method' => $registrationModel->payment_method ?: EventRegistration::PAYMENT_METHOD_OFFLINE_BANK,
                'offline_payment_status' => EventRegistration::OFFLINE_STATUS_APPROVED,
                'offline_payment_verified_at' => now(),
                'offline_payment_verified_by' => auth()->id(),
                'payment_reference' => $reference,
            ]);
            $registrationModel->save();

            app(LedgerService::class)->recordOfflineTicketSale(
                $eventModel,
                $registrationModel,
                $effectiveAmount,
                $platformFee,
                $reference,
                'offline',
                $reference
            );

            app(FeatureMeteringService::class)->recordUsage($tenant, 'event_registrations');
            app(FeatureMeteringService::class)->recordUsage($tenant, 'email_credits');
            app(EventRuleTriggerService::class)->registrationCompleted($registrationModel);
            app(\App\Services\Webhooks\WebhookDispatcherService::class)->dispatchOfflinePaymentApproved($registrationModel);

            Mail::to($registrationModel->email)->queue(new EventRegistrationConfirmed($registrationModel));

            return response()->json([
                'message' => 'Offline payment verified and registration confirmed.',
                'registration' => $registrationModel,
            ]);
        });
    }

    public function rejectOfflinePayment(Request $request, string $subdomain, string $event, string $registration): JsonResponse
    {
        $this->authorize('update event');
        $tenant = $this->getTenant();
        $eventModel = $this->findEvent($tenant->id, $event);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        return DB::transaction(function () use ($eventModel, $registration, $validated): JsonResponse {
            /** @var EventRegistration $registrationModel */
            $registrationModel = $eventModel->registrations()
                ->where('id', $registration)
                ->lockForUpdate()
                ->firstOrFail();

            if ($registrationModel->isConfirmed()) {
                return response()->json(['message' => 'A confirmed registration cannot be rejected.'], 422);
            }

            if (! in_array($registrationModel->offline_payment_status, [
                EventRegistration::OFFLINE_STATUS_PENDING_VERIFICATION,
                EventRegistration::OFFLINE_STATUS_PENDING_PROOF,
            ], true)) {
                return response()->json(['message' => 'This registration is not awaiting offline payment verification.'], 422);
            }

            $reason = $validated['reason'] ?? $validated['note'] ?? 'Payment proof could not be verified against statement.';

            $registrationModel->update([
                'offline_payment_status' => EventRegistration::OFFLINE_STATUS_REJECTED,
                'offline_payment_notes' => $reason,
            ]);

            Mail::to($registrationModel->email)->queue(
                new EventRegistrationOfflineRejected($registrationModel, $reason)
            );

            return response()->json(['message' => 'Offline payment rejected and attendee notified.']);
        });
    }

    public function downloadProof(string $subdomain, string $event, string $registration): SymfonyResponse
    {
        $this->authorize('read event');
        $tenant = $this->getTenant();
        $eventModel = $this->findEvent($tenant->id, $event);

        /** @var EventRegistration $registrationModel */
        $registrationModel = $eventModel->registrations()
            ->where('id', $registration)
            ->firstOrFail();

        if (! $registrationModel->offline_payment_proof_path) {
            abort(404, 'No payment proof uploaded.');
        }

        $expectedPrefix = "events/{$registrationModel->event_id}/proofs/";
        if (! str_starts_with($registrationModel->offline_payment_proof_path, $expectedPrefix) || str_contains($registrationModel->offline_payment_proof_path, '..')) {
            abort(403, 'Invalid proof storage path.');
        }

        $disk = Event::uploadDisk();
        if (! Storage::disk($disk)->exists($registrationModel->offline_payment_proof_path)) {
            abort(404, 'Proof file not found on storage.');
        }

        $mime = Storage::disk($disk)->mimeType($registrationModel->offline_payment_proof_path) ?: 'application/octet-stream';
        $ext = pathinfo($registrationModel->offline_payment_proof_path, PATHINFO_EXTENSION);

        return Storage::disk($disk)->response(
            $registrationModel->offline_payment_proof_path,
            "payment-proof-{$registrationModel->id}.{$ext}",
            [
                'Content-Type' => $mime,
                'Cache-Control' => 'private, no-store',
            ]
        );
    }

    public function memberPayments(Request $request, string $subdomain, string $event): JsonResponse|\Inertia\Response
    {
        $this->authorize('read event');
        $tenant = $this->getTenant();
        $eventModel = Event::withoutGlobalScopes()->where('tenant_id', $tenant->id)->findOrFail($event);
        if (! $request->wantsJson()) {
            return \Inertia\Inertia::render('Tenant/Events/MemberPaymentReview', [
                'event' => ['id' => $eventModel->id, 'name' => $eventModel->name, 'slug' => $eventModel->slug, 'archived' => $eventModel->trashed()],
                'can_manage' => $request->user()->can('update event'),
            ]);
        }
        $sources = \App\Models\EventMemberBenefitAttempt::withoutGlobalScopes()->where('tenant_id', $tenant->id)
            ->whereHas('registration', fn ($query) => $query->where('event_id', $eventModel->id))
            ->with('registration:id,full_name')->latest()->orderByDesc('id')->paginate(10)->withQueryString()
            ->through(fn ($source): array => [
                'id' => $source->id, 'registration_id' => $source->registration_id, 'registration_name' => $source->registration->full_name,
                'recipient_url' => app(\App\Services\Events\PlatformAttendeeWorkspaceAuthorizer::class)->workspaceUrl($source->registration),
                'reference' => $source->reference, 'provider' => $source->provider, 'settlement_mode' => $source->settlement_mode,
                'amount' => $source->charged_amount, 'currency' => $source->currency, 'state' => $source->state, 'review_reason' => $source->review_reason,
                'is_extra_capture' => $source->is_extra_capture, 'paid_at' => $source->paid_at?->toIso8601String(), 'created_at' => $source->created_at->toIso8601String(),
                'refund_reference' => $source->refund_reference,
                'can_refund' => in_array($source->state, ['fulfilled', 'paid_review', 'paid_extra'], true) && $source->booked_at !== null && $source->gateway_fee_amount !== null,
                'observed_payment' => $source->observed_payment,
            ]);

        return response()->json($sources)->header('Cache-Control', 'private, no-store');
    }

    public function refundMemberPayment(\App\Http\Requests\Tenant\ReconcileEventMemberPaymentRequest $request, string $subdomain, string $event, string $attempt): JsonResponse
    {
        $this->authorize('update event');
        $eventModel = Event::withoutGlobalScopes()->where('tenant_id', $this->getTenant()->id)->findOrFail($event);
        $source = \App\Models\EventMemberBenefitAttempt::withoutGlobalScopes()->where('tenant_id', $eventModel->tenant_id)
            ->whereHas('registration', fn ($query) => $query->where('event_id', $eventModel->id))->findOrFail($attempt);
        $source = app(\App\Services\Events\MemberBenefitRefunds::class)->request($source);

        return response()->json(['state' => $source->state, 'message' => 'Refund requested on the original payment. It remains held until the provider confirms the outcome.']);
    }

    public function reconcileMemberPayment(\App\Http\Requests\Tenant\ReconcileEventMemberPaymentRequest $request, string $subdomain, string $event, string $attempt): JsonResponse
    {
        $this->authorize('update event');
        $eventModel = Event::withoutGlobalScopes()->where('tenant_id', $this->getTenant()->id)->findOrFail($event);
        $source = \App\Models\EventMemberBenefitAttempt::withoutGlobalScopes()->where('tenant_id', $eventModel->tenant_id)
            ->whereHas('registration', fn ($query) => $query->where('event_id', $eventModel->id))->findOrFail($attempt);
        if (in_array($source->state, ['refund_pending', 'refund_unknown', 'refunded'], true)) {
            $source = app(\App\Services\Events\MemberBenefitRefunds::class)->reconcile($source, $request->validated('provider_refund_id'));
        } else {
            $verified = app(\App\Services\Events\MemberBenefitGateways::class)->verify($source);
            if (($verified['status'] ?? null) === 'success') {
                app(\App\Services\Events\MemberBenefitPayments::class)->confirm($source, $verified);
            } elseif (($verified['status'] ?? null) === 'failed') {
                app(\App\Services\Events\MemberBenefitPayments::class)->recordFailure($source, $verified);
            }
            $source->refresh();
        }

        return response()->json(['state' => $source->state, 'review_reason' => $source->review_reason, 'message' => 'The original provider was checked. No new charge or refund was sent.']);
    }

    public function cancel(string $subdomain, string $event, string $registration): JsonResponse
    {
        $this->authorize('update event');
        $tenant = $this->getTenant();
        $eventModel = $this->findEvent($tenant->id, $event);

        $memberRegistration = $eventModel->registrations()->whereKey($registration)->firstOrFail();
        abort_unless(\App\Services\Events\EventStaffScope::canCancelRegistration(request()->user(), $memberRegistration), 403);
        if ($memberRegistration->member_benefit_required && ! $memberRegistration->isOfflinePayment()) {
            $source = \App\Models\EventMemberBenefitAttempt::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('registration_id', $memberRegistration->id)
                ->where('is_extra_capture', false)->whereIn('state', ['fulfilled', 'paid_review', 'refund_pending', 'refund_unknown', 'refunded'])->first();
            if ($source !== null) {
                $source = app(\App\Services\Events\MemberBenefitRefunds::class)->request($source);

                return response()->json(['state' => $source->state, 'message' => 'The member ticket is cancelled and its original payment refund is awaiting provider confirmation.']);
            }
        }

        return DB::transaction(function () use ($tenant, $eventModel, $registration): JsonResponse {
            // Lock the row for the whole check-refund-write sequence so a
            // concurrent cancel request on the same registration (double
            // click, two admin sessions) blocks here instead of racing past
            // the status check and issuing a second Paystack refund.
            $registrationModel = $eventModel->registrations()->where('id', $registration)->lockForUpdate()->firstOrFail();
            abort_unless(\App\Services\Events\EventStaffScope::canCancelRegistration(request()->user(), $registrationModel), 403);

            $cancellable = [EventRegistration::STATUS_CONFIRMED, EventRegistration::STATUS_CHECKED_IN, EventRegistration::STATUS_WAITLISTED];
            if (! in_array($registrationModel->status, $cancellable, true)) {
                return response()->json(['message' => 'This registration cannot be cancelled.'], 422);
            }

            $wasPaid = $registrationModel->status !== EventRegistration::STATUS_WAITLISTED
                && $registrationModel->amount > 0
                && $registrationModel->payment_reference !== null;

            if ($wasPaid) {
                if ($registrationModel->isOfflinePayment()) {
                    // Offline ticket payment: money was collected directly out-of-band by the organizer.
                    // Reverse the platform commission on the ledger so organizer payable isn't unfairly charged.
                    app(LedgerService::class)->reverseOfflineTicketCommission($eventModel, $registrationModel);
                } else {
                    $refundFailure = $this->refundPaidRegistration($tenant, $registrationModel);
                    if ($refundFailure !== null) {
                        return $refundFailure;
                    }
                }
            }

            $freesUpASpot = $registrationModel->status !== EventRegistration::STATUS_WAITLISTED;
            $ticketTypeId = $registrationModel->ticket_type_id;

            $registrationModel->update(['status' => EventRegistration::STATUS_CANCELLED]);

            if ($freesUpASpot) {
                $this->promoteFromWaitlist($eventModel, $ticketTypeId);
            }

            return response()->json(['message' => 'Registration cancelled.']);
        });
    }

    /**
     * Corrects who a registration belongs to: a mistyped address, a misspelt
     * name. An attendee's history is keyed to their email, so this is also the
     * way back for someone registered under the wrong one. The model's
     * activity log records what changed.
     */
    public function update(UpdateEventRegistrationRequest $request, string $subdomain, string $event, string $registration): JsonResponse
    {
        $this->authorize('update event');
        $tenant = $this->getTenant();
        $eventModel = $this->findEvent($tenant->id, $event);

        return $eventModel->getConnection()->transaction(function () use ($request, $tenant, $eventModel, $registration): JsonResponse {
            $registrationModel = $eventModel->registrations()->where('id', $registration)->lockForUpdate()->firstOrFail();

            Event::query()->whereKey($eventModel->id)->lockForUpdate()->firstOrFail();

            $emailChanged = mb_strtolower(mb_trim($request->validated('email'))) !== mb_strtolower(mb_trim($registrationModel->email));
            if ($registrationModel->member_benefit_required && $emailChanged) {
                $hasPayment = \App\Models\EventMemberBenefitAttempt::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('registration_id', $registrationModel->id)->whereNotIn('state', ['failed', 'refunded'])->exists();
                if ($registrationModel->ticket_code !== null || $hasPayment) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['email' => 'A member-benefit recipient cannot be replaced after ticket issuance or while payment is unresolved. Resolve the original ticket or payment first.']);
                }
                \App\Models\EventMemberBenefitQuote::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('registration_id', $registrationModel->id)->where('state', 'quoted')->update(['state' => 'invalidated']);
                $registrationModel->fill(['member_benefit_access_version' => $registrationModel->member_benefit_access_version + 1, 'member_benefit_identity' => null, 'member_benefit_quote_id' => null, 'email_verified_at' => null]);
            }

            if ($registrationModel->isImported() && $emailChanged) {
                $registrationModel->email_verified_at = null;
                $registrationModel->rotateTicketCredentials();
            }

            $previousEmail = $registrationModel->email;
            $registrationModel->update($request->validated());

            if ($registrationModel->email !== $previousEmail) {
                $this->followTheAddress($tenant, $registrationModel);
            }

            return response()->json(['message' => 'Registration updated.']);
        });
    }

    /**
     * Everything the old address still held has to follow the correction.
     *
     * A transfer code sits in an inbox that is no longer the holder's, so it is
     * spent rather than left live. And an attendee who never confirmed their
     * address is no better off for the fix while the link they need is in the
     * inbox that was wrong -- so it goes out again, to the new one. A verified
     * registration is left alone: the organizer is vouching for the change, and
     * clearing the verification would hide a paid attendee's ticket from them.
     */
    private function followTheAddress(Tenant $tenant, EventRegistration $registration): void
    {
        EventRegistrationTransfer::query()
            ->where('registration_id', $registration->id)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        if ($registration->isImported() || $registration->hasVerifiedEmail()) {
            return;
        }

        app(FeatureMeteringService::class)->recordUsage($tenant, 'email_credits');
        Mail::to($registration->email)->queue(new EventRegistrationVerifyEmail($registration));
    }

    /**
     * Attempts the automatic Paystack refund for a paid registration being
     * cancelled. Returns null on success (caller proceeds to cancel); returns
     * a JsonResponse to short-circuit cancel() when the refund cannot be
     * issued, so a cancellation is never silently completed without a refund.
     */
    private function refundPaidRegistration(Tenant $tenant, EventRegistration $registrationModel): ?JsonResponse
    {
        $paystack = $this->refundGatewayFor($tenant, $registrationModel);

        if (! $paystack) {
            $message = $tenant->isPlatformDefaultSettlement()
                ? 'Cannot cancel: the platform has not configured its own settlement credentials to process the refund.'
                : 'Cannot cancel: no active payment gateway is configured to process the refund.';

            return response()->json(['message' => $message], 422);
        }

        try {
            $refundId = $paystack->refund($registrationModel->payment_reference);
        } catch (PaymentFailedException $e) {
            if ($e->providerCode !== self::PAYSTACK_TRANSACTION_ALREADY_REVERSED) {
                Log::error('Automatic refund on registration cancellation failed', [
                    'tenant' => $tenant->id,
                    'registration' => $registrationModel->id,
                    'error' => $e->getMessage(),
                ]);

                return response()->json(['message' => 'Cancellation aborted: the refund could not be processed. '.$e->getMessage()], 502);
            }

            // The money is already back with the customer, which is exactly
            // what cancelling this registration wanted, so treat it as a
            // successful refund rather than blocking cancellation forever.
            Log::info('Automatic refund on registration cancellation found the transaction already reversed on Paystack; completing cancellation', [
                'tenant' => $tenant->id,
                'registration' => $registrationModel->id,
            ]);

            $refundId = self::REFUND_ALREADY_REVERSED_MARKER;
        }

        $this->recordRefundInLedger($tenant, $registrationModel, $refundId);

        return null;
    }

    /**
     * A Stripe charge is refunded on the tenant's connected account; anything
     * else was taken through Paystack.
     */
    private function refundGatewayFor(Tenant $tenant, EventRegistration $registration): ?PaymentGateway
    {
        if (str_starts_with((string) $registration->payment_reference, 'pi_')) {
            $row = app(StripeConnect::class)->connectedGateway($tenant);

            return $row ? app(StripeConnect::class)->gatewayFor($row) : null;
        }

        return $tenant->isPlatformDefaultSettlement()
            ? $this->platformRefundGateway()
            : $this->tenantRefundGateway($tenant);
    }

    private function tenantRefundGateway(Tenant $tenant): ?PaystackGateway
    {
        $gateway = TenantPaymentGateway::where('tenant_id', $tenant->id)
            ->where('provider', 'paystack')
            ->where('is_active', true)
            ->first();

        return $gateway ? new PaystackGateway(['secret_key' => $gateway->api_key_encrypted]) : null;
    }

    private function platformRefundGateway(): ?PaystackGateway
    {
        $secret = config('services.settlement.paystack.secret_key');

        return $secret ? new PaystackGateway(['secret_key' => $secret]) : null;
    }

    /**
     * Mirrors the refund into the merchant ledger so the Finance dashboard's
     * volumes stay correct and the already-refunded charge no longer offers a
     * live Refund button. A missing original transaction row is logged rather
     * than raised — the money has already moved, so the cancellation must not
     * be rolled back over a bookkeeping gap.
     */
    private function recordRefundInLedger(Tenant $tenant, EventRegistration $registrationModel, string $refundId): void
    {
        $transaction = MerchantTransaction::where('tenant_id', $tenant->id)
            ->where('provider_transaction_id', $registrationModel->payment_reference)
            ->first();

        $chargeEntry = EventLedgerEntry::where('tenant_id', $tenant->id)
            ->where('type', EventLedgerEntry::TYPE_CHARGE)
            ->where('provider_reference', $registrationModel->payment_reference)
            ->first();

        if (! $transaction && ! $chargeEntry) {
            Log::warning('Automatic refund succeeded but no matching transaction or ledger entry was found to reconcile', [
                'tenant' => $tenant->id,
                'registration' => $registrationModel->id,
                'payment_reference' => $registrationModel->payment_reference,
                'refund_id' => $refundId,
            ]);

            return;
        }

        if ($transaction) {
            MerchantTransaction::create([
                'tenant_id' => $tenant->id,
                'provider' => $transaction->provider,
                'provider_transaction_id' => $this->hasNoProviderRefundId($refundId) ? 'REF_'.$transaction->provider_transaction_id : $refundId,
                'amount' => $transaction->amount,
                'currency' => $transaction->currency,
                'status' => 'succeeded',
                'type' => 'refund',
                'description' => 'Refund for '.$transaction->provider_transaction_id,
                'customer_email' => $transaction->customer_email,
                'meta' => ['refund_id' => $refundId],
            ]);

            $transaction->update(['status' => 'refunded']);
        }

        if ($chargeEntry) {
            $ref = $this->hasNoProviderRefundId($refundId) ? 'REF_'.$chargeEntry->provider_reference : $refundId;

            // The organizer's own gateway paid this refund out of their own
            // balance, so only the platform's commission is left to reverse.
            $reverse = $tenant->isPlatformDefaultSettlement() ? 'recordRefund' : 'recordOwnGatewayRefund';

            $arguments = [
                $registrationModel->event,
                $registrationModel,
                $chargeEntry->gross_amount,
                $chargeEntry->commission_amount,
                $ref,
                (int) $chargeEntry->gateway_fee_amount,
                (string) $chargeEntry->provider,
            ];

            if ($reverse === 'recordOwnGatewayRefund') {
                $cancelled = $registrationModel->event->status === Event::STATUS_CANCELLED;
                $arguments = [...$arguments, null, ! $cancelled || config('services.commission_split.return_on_cancelled_event')];
            }

            app(LedgerService::class)->{$reverse}(...$arguments);
        }
    }

    /**
     * True when the refund id is a local sentinel rather than a real
     * provider-issued refund id, meaning ledger rows must fall back to a
     * derived reference instead of recording it verbatim.
     */
    private function hasNoProviderRefundId(string $refundId): bool
    {
        return in_array($refundId, ['pending', self::REFUND_ALREADY_REVERSED_MARKER], true);
    }

    private function confirmOrInviteToPay(EventRegistration $registration, string $reason): void
    {
        app(\App\Services\Events\MemberBenefitLifecycle::class)->release($registration, $reason);
    }

    private function promoteFromWaitlist(Event $event, ?string $ticketTypeId): void
    {
        app(\App\Services\Events\MemberBenefitLifecycle::class)->promoteWaiting($event, $ticketTypeId);
    }

    private function findEvent(string $tenantId, string $eventId): Event
    {
        return Event::where('tenant_id', $tenantId)->where('id', $eventId)->firstOrFail();
    }

    private function getTenant()
    {
        $tenant = app(TenantContext::class)->getTenant();
        if (! $tenant) {
            abort(403, 'Tenant context not resolved.');
        }

        return $tenant;
    }
}
