<?php

declare(strict_types=1);

use App\Mail\Auth\SetUpRecoveryCodesMail;
use App\Mail\Billing\AgreedPriceMail;
use App\Mail\Billing\BillingDailySummaryMail;
use App\Mail\Billing\CommissionSplitBrokenMail;
use App\Mail\Billing\GhanaPriceAdjusted;
use App\Mail\Billing\GhanaTopUpFailedAlert;
use App\Mail\Billing\PaymentFailedMail;
use App\Mail\Billing\PaymentReceiptMail;
use App\Mail\Billing\RenewalReminderMail;
use App\Mail\Billing\SubscriptionEndedMail;
use App\Mail\Billing\SubscriptionEndingMail;
use App\Mail\CommunityMessage;
use App\Mail\DuesReceipt;
use App\Mail\DuesReminder;
use App\Mail\EnterpriseEnquiryReceived;
use App\Mail\Events\AbstractDecisionNotificationMail;
use App\Mail\Events\AutomatedNotificationMail;
use App\Mail\Events\EventApplicationCompletionRequested;
use App\Mail\Events\EventBlastMail;
use App\Mail\Events\EventRegistrationConfirmed;
use App\Mail\Events\EventRegistrationNeedsApproval;
use App\Mail\Events\EventRegistrationOfflineProofSubmitted;
use App\Mail\Events\EventRegistrationOfflineRejected;
use App\Mail\Events\EventRegistrationPaymentInvite;
use App\Mail\Events\EventRegistrationPendingApproval;
use App\Mail\Events\EventRegistrationPendingVerification;
use App\Mail\Events\EventRegistrationRejected;
use App\Mail\Events\EventRegistrationVerifyEmail;
use App\Mail\Events\EventRegistrationWaitlisted;
use App\Mail\Events\EventTicketLink;
use App\Mail\Events\EventTicketTransferCode;
use App\Mail\Events\EventTicketTransferred;
use App\Mail\Events\OccurrenceReminderMail;
use App\Mail\Events\PlatformAttendeeAccessCodeMail;
use App\Mail\Events\SpeakerPortalInvitationMail;
use App\Mail\Events\UrgentServiceRequestRaised;
use App\Mail\GivingReceipt;
use App\Mail\GivingReminder;
use App\Mail\Marketplace\BookingConfirmationGuest;
use App\Mail\Marketplace\NewQuoteRequestNotification;
use App\Mail\Marketplace\NewVenueBookingNotification;
use App\Mail\Marketplace\QuoteProposalReady;
use App\Mail\Marketplace\QuoteSentNotification;
use App\Mail\Marketplace\VenueApprovalNotice;
use App\Mail\Marketplace\VenueQuoteNoticeMail;
use App\Mail\Moderation\TakedownNoticeMail;
use App\Mail\NewEnterpriseLead;
use App\Mail\Platform\TenantSignupMail;
use App\Mail\StoreOrderReceipt;
use App\Mail\Users\ResendAccountPassword;
use App\Mail\Users\SendAccountDetails;
use App\Mail\Venue\RoomRequestDecided;
use App\Mail\WelcomeMail;
use App\Models\Event;
use App\Models\EventAbstract;
use App\Models\EventBlast;
use App\Models\EventRegistration;
use App\Models\EventRegistrationTransfer;
use App\Models\Lead;
use App\Models\MarketplaceQuote;
use App\Models\Shop;
use App\Models\StoreListing;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VenueBooking;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\URL;

beforeEach(function (): void {
    refreshTenantDatabases();
});

/**
 * Renders every mailable in the application.
 *
 * Mail::fake() records a mailable without ever building its view, so the rest
 * of the suite can be green while a template cannot render at all. That is
 * exactly how AutomatedNotificationMail shipped passing `view:` to a markdown
 * template: it fired on schedule, threw "No hint path defined for [mail]", and
 * every reminder was logged as failed instead of delivered.
 *
 * Every failure is collected rather than thrown at the first one, so one run
 * names every broken mailable instead of only the earliest.
 */
test('every mailable renders', function (): void {
    $tenant = Tenant::factory()->create(['slug' => 'render-check']);
    $user = User::factory()->create(['tenant_id' => $tenant->id]);
    $renderToken = str_repeat('a', 64);
    $invitationRole = App\Models\Role::query()->firstOrCreate(['name' => 'Render invite role', 'guard_name' => 'web', 'tenant_id' => null]);
    $organisationInvitation = App\Models\OrganisationInvitation::query()->create([
        'tenant_id' => $tenant->id, 'email' => 'invitee@example.org', 'pending_email' => 'invitee@example.org',
        'role_id' => $invitationRole->id, 'event_ids' => [], 'invited_by' => $user->id,
        'status' => 'pending', 'expires_at' => now()->addDays(7), 'token_hash' => hash('sha256', $renderToken),
        'delivery_payload' => Illuminate\Support\Facades\Crypt::encryptString($renderToken), 'revision' => 1,
    ]);
    $emailChange = App\Models\AccountEmailChange::query()->create([
        'user_id' => $user->id, 'current_email' => $user->email, 'new_email' => 'changed@example.org',
        'security_version' => 0, 'token_hash' => hash('sha256', $renderToken), 'expires_at' => now()->addHour(),
    ]);

    $event = Event::factory()->published()->create([
        'tenant_id' => $tenant->id,
        'name' => 'National Science Congress',
        'slug' => 'render-check-congress',
    ]);

    $registration = EventRegistration::factory()->create([
        'tenant_id' => $tenant->id,
        'event_id' => $event->id,
        'email' => 'ama@stem.org',
        'status' => EventRegistration::STATUS_CONFIRMED,
    ]);

    $blast = EventBlast::factory()->create([
        'tenant_id' => $tenant->id,
        'event_id' => $event->id,
    ]);

    $lead = Lead::factory()->create();

    $session = App\Models\EventSession::factory()->create([
        'tenant_id' => $tenant->id,
        'event_id' => $event->id,
        'title' => 'Keynote Presentation',
    ]);

    $speaker = App\Models\Speaker::create([
        'tenant_id' => $tenant->id,
        'name' => 'Prof. Kwame Nkrumah',
        'email' => 'kwame@science.edu',
    ]);

    $eventSpeaker = App\Models\EventSpeaker::create([
        'tenant_id' => $tenant->id,
        'event_id' => $event->id,
        'speaker_id' => $speaker->id,
        'portal_token' => 'sample-test-token-123456',
    ]);

    $duesMember = App\Models\Member::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Ama Mensah']);
    $duesCharge = App\Models\DuesCharge::factory()->create([
        'tenant_id' => $tenant->id,
        'member_id' => $duesMember->id,
        'membership_type_id' => $duesMember->membership_type_id,
        'status' => App\Enum\DuesChargeStatusEnum::Paid,
        'paid_at' => now(),
        'payment_reference' => 'ref_render_dues',
    ]);

    $givingFund = App\Models\GivingFund::factory()->create(['tenant_id' => $tenant->id]);
    $givingNotice = App\Models\GivingReceiptNotice::factory()->create(['tenant_id' => $tenant->id, 'fund_id' => $givingFund->id, 'snapshot' => [
        'organisation' => $tenant->name, 'fund' => $givingFund->name, 'amount' => 10000, 'currency' => 'GHS',
        'receipt_number' => 'GIVING-RENDER', 'paid_at' => now()->toIso8601String(), 'timezone' => 'Africa/Accra',
    ]]);
    $givingReminder = App\Models\GivingReminder::factory()->create(['tenant_id' => $tenant->id, 'fund_id' => $givingFund->id]);

    // Every real send happens with a tenant resolved, so the templates are
    // rendered the same way here. Whether a queued job actually restores this
    // default is a separate question, covered in TenantAwareQueueUrlTest.
    URL::defaults(['subdomain' => $tenant->slug]);

    $abstract = EventAbstract::create([
        'tenant_id' => $tenant->id,
        'event_id' => $event->id,
        'user_id' => $user->id,
        'code' => 'ABS-0001',
        'title' => 'A Structured Abstract',
        'track' => 'Cardiology',
        'presentation_preference' => 'either',
        'body' => 'Background, methods, results and conclusion.',
        'status' => EventAbstract::STATUS_ACCEPTED_ORAL,
        'decision_notes' => 'Accepted by the committee.',
    ]);

    $transfer = EventRegistrationTransfer::create([
        'tenant_id' => $tenant->id,
        'registration_id' => $registration->id,
        'to_full_name' => 'Kofi Mensah',
        'to_email' => 'kofi@stem.org',
        'code_hash' => hash('sha256', '123456'),
        'expires_at' => now()->addHour(),
    ]);

    $urgentRequest = App\Models\EventServiceRequest::create([
        'tenant_id' => $tenant->id,
        'event_id' => $event->id,
        'registration_id' => $registration->id,
        'type' => App\Models\EventServiceRequest::TYPE_MEDICAL,
        'status' => App\Models\EventServiceRequest::STATUS_OPEN,
        'priority' => App\Models\EventServiceRequest::PRIORITY_URGENT,
        'note' => 'Feeling faint, near the back of the hall.',
    ]);

    $shop = Shop::create([
        'tenant_id' => $tenant->id,
        'name' => 'Grand Arena',
        'slug' => 'grand-arena-'.$tenant->id,
        'email' => 'venue@grandarena.com',
        'phone' => '+233 24 000 0000',
        'address' => 'Independence Ave',
        'city' => 'Accra',
        'region' => 'Greater Accra',
        'verification_status' => 'verified',
        'is_active' => true,
    ]);

    $listing = StoreListing::create([
        'shop_id' => $shop->id,
        'listing_kind' => StoreListing::KIND_VENUE,
        'title' => 'Main Auditorium',
        'slug' => 'main-auditorium-'.$tenant->id,
        'rental_price_pesewas' => 100000,
        'pricing_model' => StoreListing::PRICING_MODEL_PER_DAY,
        'price_visibility' => StoreListing::PRICE_VISIBILITY_PUBLIC,
        'security_deposit_pesewas' => 50000,
        'status' => StoreListing::STATUS_PUBLISHED,
    ]);

    $booking = VenueBooking::create([
        'store_listing_id' => $listing->id,
        'tenant_id' => $tenant->id,
        'shop_id' => $shop->id,
        'booking_reference' => 'BK-RENDER-001',
        'planner_name' => 'Ama Serwaa',
        'planner_email' => 'ama@stem.org',
        'planner_phone' => '+233 24 111 2222',
        'event_type' => 'Science Congress',
        'guest_count' => 100,
        'starts_at' => now()->addDays(7)->setTime(9, 0),
        'ends_at' => now()->addDays(7)->setTime(17, 0),
        'rental_amount_pesewas' => 100000,
        'security_deposit_pesewas' => 50000,
        'total_amount_pesewas' => 150000,
        'deposit_required_pesewas' => 50000,
        'status' => VenueBooking::STATUS_CONFIRMED,
        'payment_status' => VenueBooking::PAYMENT_DEPOSIT_PAID,
    ]);

    $quote = MarketplaceQuote::create([
        'quote_reference' => 'RFQ-RENDER001',
        'tenant_id' => $tenant->id,
        'shop_id' => $shop->id,
        'store_listing_id' => $listing->id,
        'planner_name' => 'Ama Serwaa',
        'planner_email' => 'ama@stem.org',
        'planner_phone' => '+233 24 111 2222',
        'event_title' => 'Science Congress',
        'event_date' => now()->addDays(14),
        'guest_count' => 300,
        'location_address' => 'Accra International Conference Centre',
        'requirements_description' => 'Line array PA and two wireless microphones.',
        'items' => [['description' => 'Line array PA, one day', 'quantity' => 1, 'unit_price_pesewas' => 500000]],
        'subtotal_pesewas' => 500000,
        'total_amount_pesewas' => 500000,
        'deposit_required_pesewas' => 250000,
        'valid_until' => now()->addDays(7),
        'vendor_notes' => 'Includes delivery and a technician.',
        'status' => MarketplaceQuote::STATUS_QUOTED,
    ]);

    // Shape taken from BillingDailySummary's documented return type, so this
    // fails if the producer and the template drift apart.
    $summary = [
        'renewal_run' => ['at' => now()->format('j F Y H:i'), 'stale' => false, 'actions' => ['Renewed 3 plans']],
        'past_due' => [['tenant' => 'Acme', 'plan' => 'Starter', 'grace_ends' => '19 October 2026', 'method' => 'card']],
        'renewing_soon' => [['tenant' => 'Acme', 'plan' => 'Starter', 'on' => '12 October 2026', 'amount' => 'GHS 250.00', 'method' => 'card']],
        'payments' => ['count' => 2, 'totals' => ['GHS 500.00']],
        'failed_jobs' => 0,
        'webhook_failures' => ['processing' => 0, 'signature' => 0],
    ];

    $storeReceipt = App\Models\StoreReceipt::factory()->create(['snapshot' => [
        'seller' => 'Association Store', 'number' => 'STORE-RENDER', 'currency' => 'GHS', 'total_pesewas' => 3000,
        'lines' => [['title' => 'Association notebook', 'quantity' => 1, 'amount_pesewas' => 3000]],
        'collection_terms' => 'Collect at the office.', 'refund_terms' => 'Contact support before collection.',
        'support_contact' => 'support@example.test', 'receipt_terms' => 'Payment receipt, not a VAT invoice.',
    ]]);

    $mailables = [
        'StoreOrderReady' => fn () => new App\Mail\StoreOrderReady(App\Models\StoreFulfilmentNotice::factory()->create()),
        'StoreOrderReceipt' => fn () => new StoreOrderReceipt($storeReceipt),
        'SetUpRecoveryCodesMail' => fn () => new SetUpRecoveryCodesMail('Ama', 'Acme Events', 'https://acme.test/account'),
        'BillingDailySummaryMail' => fn () => new BillingDailySummaryMail($summary),
        'AgreedPriceMail' => fn () => new AgreedPriceMail($tenant, 'Enterprise', 'GHS 2,500.00 a month', false, 'https://acme.test/billing'),
        'CommissionSplitBrokenMail' => fn () => new CommissionSplitBrokenMail($tenant, 'That subaccount is deactivated.', 'https://acme.test/settings/payments'),
        'TenantSignupMail' => fn () => new TenantSignupMail($tenant, TenantSignupMail::STAGE_ONBOARDED),
        'PaymentFailedMail' => fn () => new PaymentFailedMail($tenant, 'GHS 250.00', '12 October 2026', 'https://acme.test/billing', '19 October 2026'),
        'PaymentReceiptMail' => fn () => new PaymentReceiptMail($tenant, 'Starter plan', 'GHS 250.00', 'ref_123', '12 October 2026', 'Visa ending 4242', 'Starter', 'https://acme.test/billing'),
        'RenewalReminderMail' => fn () => new RenewalReminderMail($tenant, 'Starter', 'GHS 250.00', '12 October 2026', false, '19 October 2026', 'https://acme.test/pay'),
        'SubscriptionEndedMail' => fn () => new SubscriptionEndedMail($tenant, 'Starter', 'https://acme.test/billing'),
        'SubscriptionEndingMail' => fn () => new SubscriptionEndingMail($tenant, 'Starter', '12 October 2026', 'https://acme.test/billing'),
        'AbstractDecisionNotificationMail' => fn () => new AbstractDecisionNotificationMail($event, $abstract, 'Congratulations.'),
        'PlatformAttendeeAccessCodeMail' => fn () => new PlatformAttendeeAccessCodeMail('123456'),
        'AutomatedNotificationMail' => fn () => new AutomatedNotificationMail($event, 'Ama Serwaa', 'Two days to go', 'Congress begins in 2 days.', 'https://acme.test/pass', 'View Digital Pass'),
        'EventBlastMail' => fn () => new EventBlastMail($blast, 'Ama Serwaa', $registration->id),
        'EventApplicationCompletionRequested' => fn () => new EventApplicationCompletionRequested($registration, 'https://miconvener.test/my/events/registration/application/completion'),
        'EventRegistrationConfirmed' => fn () => new EventRegistrationConfirmed($registration),
        'EventRegistrationNeedsApproval' => fn () => new EventRegistrationNeedsApproval($registration),
        'EventRegistrationPaymentInvite' => fn () => new EventRegistrationPaymentInvite($registration, 'Your seat is held until payment.'),
        'EventRegistrationPendingApproval' => fn () => new EventRegistrationPendingApproval($registration),
        'EventRegistrationPendingVerification' => fn () => new EventRegistrationPendingVerification($registration, 'https://acme.test/checkout/reg-123'),
        'EventRegistrationOfflineRejected' => fn () => new EventRegistrationOfflineRejected($registration, 'Receipt could not be matched on statement.', 'https://acme.test/checkout/reg-123'),
        'EventRegistrationOfflineProofSubmitted' => fn () => new EventRegistrationOfflineProofSubmitted($registration, 'https://acme.test/console/events/123'),
        'EventRegistrationRejected' => fn () => new EventRegistrationRejected($registration),
        'EventRegistrationVerifyEmail' => fn () => new EventRegistrationVerifyEmail($registration),
        'EventRegistrationWaitlisted' => fn () => new EventRegistrationWaitlisted($registration),
        'OccurrenceReminderMail' => fn () => new OccurrenceReminderMail($event, $session, $registration),
        'SpeakerPortalInvitationMail' => fn () => new SpeakerPortalInvitationMail($event, $speaker, $eventSpeaker),
        'TakedownNoticeMail' => fn () => new TakedownNoticeMail('Acme Events', 'event', 'Free iPhones', false, 'Fraudulent giveaway'),
        'EventTicketLink' => fn () => new EventTicketLink($registration),
        'EventTicketTransferCode' => fn () => new EventTicketTransferCode($transfer, '123456'),
        'EventTicketTransferred' => fn () => new EventTicketTransferred($registration, 'Ama Serwaa', 'Kofi Mensah', 'kofi@stem.org'),
        'UrgentServiceRequestRaised' => fn () => new UrgentServiceRequestRaised($urgentRequest),
        'NewEnterpriseLead' => fn () => new NewEnterpriseLead($lead),
        'GhanaPriceAdjusted' => fn () => new GhanaPriceAdjusted($tenant, 'topped_up', 'Starter plan', 'GHS 288.50', 'https://acme.test/billing'),
        'GhanaTopUpFailedAlert' => fn () => new GhanaTopUpFailedAlert($tenant, 'ref_123', 'top_up_failed', 'Insufficient Funds'),
        'RoomRequestDecided' => fn () => new RoomRequestDecided(VenueBooking::factory()->internal()->create(['purpose' => 'Budget review']), 'declined', 'Closed for maintenance'),
        'EnterpriseEnquiryReceived' => fn () => new EnterpriseEnquiryReceived($lead, ['sales@example.com']),
        'ResendAccountPassword' => fn () => new ResendAccountPassword(['user' => 'Ama', 'email' => 'ama@stem.org', 'password' => 'secret-temp', 'loginUrl' => 'https://acme.test/login']),
        'OrganisationInvitationMail' => fn () => new App\Mail\Users\OrganisationInvitationMail($organisationInvitation->id, 1),
        'VerifyAccountEmailChange' => fn () => new App\Mail\Users\VerifyAccountEmailChange($emailChange->id, Illuminate\Support\Facades\Crypt::encryptString($renderToken)),
        'AccountEmailChanged' => fn () => new App\Mail\Users\AccountEmailChanged($emailChange->id),
        'SendAccountDetails' => fn () => new SendAccountDetails('Ama', 'ama@stem.org', 'secret-temp', 'https://acme.test/login', 'Acme Events'),
        'WelcomeMail' => fn () => new WelcomeMail($user),
        'CommunityContactNotice' => fn () => new App\Mail\CommunityContactNotice('Acme Events'),
        'CommunityMessage' => fn () => new CommunityMessage(App\Models\CommunityMessage::factory()->create(['tenant_id' => $tenant->id]), 'https://render-check.miconvener.test/community/preferences/'.str_repeat('a', 64)),
        'GivingReceipt' => fn () => new GivingReceipt($givingNotice),
        'GivingReminder' => fn () => new GivingReminder($givingReminder, str_repeat('a', 64)),
        'DuesReminder' => fn () => new DuesReminder($duesMember, new Illuminate\Database\Eloquent\Collection([$duesCharge])),
        'DuesReceipt' => fn () => new DuesReceipt($duesMember, new Illuminate\Database\Eloquent\Collection([$duesCharge]), 'ref_render_dues'),
        'BookingConfirmationGuest' => fn () => new BookingConfirmationGuest($booking, 'https://miconvener.test/marketplace/bookings/BK-RENDER-001'),
        'NewVenueBookingNotification' => fn () => new NewVenueBookingNotification($booking, 'https://acme.test/console/venue/inquiries/BK-RENDER-001'),
        'QuoteSentNotification' => fn () => new QuoteSentNotification($booking, 'https://miconvener.test/marketplace/bookings/BK-RENDER-001/checkout'),
        'NewQuoteRequestNotification' => fn () => new NewQuoteRequestNotification($quote, 'https://acme.test/venue/quotes/RFQ-RENDER001'),
        'VenueApprovalNotice' => fn () => new VenueApprovalNotice(App\Models\VenueBookingAction::factory()->create(['booking_id' => $booking->id, 'action' => 'approved', 'hold_expires_at' => now()->addDay()]), 'https://miconvener.test/marketplace/bookings/BK-RENDER-001'),
        'VenueApprovalNotice (declined)' => fn () => new VenueApprovalNotice(App\Models\VenueBookingAction::factory()->create(['booking_id' => $booking->id, 'action' => 'declined', 'decision_reason' => 'Closed for repairs']), 'https://miconvener.test/marketplace/bookings/BK-RENDER-001'),
        'VenueQuoteNoticeMail' => fn () => new VenueQuoteNoticeMail(App\Models\VenueQuoteNotice::factory()->create(), 'https://miconvener.test/marketplace/bookings/BK-RENDER-001'),
        'VenueQuoteNoticeMail (withdrawn)' => fn () => new VenueQuoteNoticeMail(App\Models\VenueQuoteNotice::factory()->create(['kind' => 'withdrawn']), 'https://miconvener.test/marketplace/bookings/BK-RENDER-001'),
        'QuoteProposalReady' => fn () => new QuoteProposalReady($quote, 'https://miconvener.test/marketplace/quotes/RFQ-RENDER001'),
    ];

    $failures = [];

    foreach ($mailables as $name => $make) {
        try {
            $html = $make()->render();

            if (mb_trim($html) === '') {
                $failures[$name] = 'rendered empty';
            }
        } catch (Throwable $e) {
            $failures[$name] = $e->getMessage();
        }
    }

    expect($failures)->toBe([]);
});

test('the render check covers every mailable in the application', function (): void {
    $source = File::get(base_path('tests/Feature/Mail/MailableRenderTest.php'));

    $onDisk = collect(File::allFiles(app_path('Mail')))
        ->filter(fn ($file): bool => str_contains($file->getContents(), 'extends Mailable'))
        ->map(fn ($file): string => $file->getFilenameWithoutExtension())
        ->values();

    // A mailable added without a render case would inherit exactly the blind
    // spot this file exists to close, so the list is checked rather than trusted.
    $uncovered = $onDisk
        ->reject(fn (string $class): bool => str_contains($source, "'".$class."' => fn () => new "))
        ->all();

    expect($uncovered)->toBe([])
        ->and($onDisk->count())->toBeGreaterThan(20);
});
