<?php

declare(strict_types=1);

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Spatie\Health\Commands\RunHealthChecksCommand;

final class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        $schedule->job(new \App\Jobs\Tenancy\DispatchOrganisationInvitationMaintenance)->daily()->name('organisations:maintain-invitations')->withoutOverlapping()->onOneServer();
        $schedule->call(fn () => app(\App\Services\Events\AttendeeImport::class)->purge())->daily()->name('events:purge-import-previews')->withoutOverlapping()->onOneServer();
        $schedule->call(function (): void {
            app(\App\Services\Events\AttendeeImport::class)->recover();
            app(\App\Services\Events\AttendeeImportInvitations::class)->recover();
        })->everyFiveMinutes()->name('events:recover-attendee-imports')->withoutOverlapping()->onOneServer();
        $schedule->call(fn () => app(\App\Services\Events\Profiles\ProfileRetention::class)->sweep())->hourly()->name('events:purge-attendee-profiles')->withoutOverlapping()->onOneServer();
        // Deliberately not every minute. The environment scales to zero and the
        // scheduler wakes it, so a per-minute task holds it awake continuously and
        // the scale-to-zero setting buys nothing. Aligned with payouts:reconcile so
        // both run in the same wake window rather than each causing its own.
        // The heartbeat runs on the same fifteen-minute wake as the checks, so it
        // proves the scheduler is alive without waking the environment more often.
        // /health/scheduler needs this heartbeat even when health checks are paused.
        $schedule->command('health:schedule-check-heartbeat')->everyFifteenMinutes();
        if (config('scheduling.health_checks_enabled')) {
            $schedule->command(RunHealthChecksCommand::class)->everyFifteenMinutes();
        }

        $schedule->command('backup:clean')->daily()->at('01:00');
        $schedule->command('backup:run')->daily()->at('01:30');
        $schedule->command('backup:monitor')->dailyAt('02:00');

        // Recurring events — maintain rolling window of upcoming session occurrences
        $schedule->command('events:generate-recurring-sessions')->dailyAt('02:30')->withoutOverlapping();
        $schedule->command('events:send-occurrence-reminders')->hourly()->withoutOverlapping();
        $schedule->command('venue:deliver-quote-notices')->everyFiveMinutes()->withoutOverlapping();

        // Usage Metering & Billing
        $schedule->command('tenants:audit-storage')->dailyAt('03:00');
        $schedule->command('tenants:audit-db')->dailyAt('03:30');
        /*
         * Plan gates read the tenant's own feature rows and treat a missing row
         * as permitted, so that a tenant never loses a capability to a sync
         * that has not run. The cost is that a newly added feature key is free
         * for everyone until it has. This closes that window nightly instead of
         * leaving it to whoever remembers.
         */
        $schedule->call(fn () => \App\Models\CommunityAudienceAddress::query()->where('expires_at', '<', now())->delete())->hourly()->name('community:prune-audience-previews')->withoutOverlapping();
        $schedule->command('tenants:sync-features')->dailyAt('03:45')->withoutOverlapping();
        $schedule->command('community:inbox-prune')->dailyAt('04:15')->withoutOverlapping()->onOneServer();
        $schedule->command('community:messages-dispatch')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
        $schedule->call(fn () => app(\App\Services\Marketplace\StoreFulfilmentNotices::class)->retryQueued())->name('commerce-ready-notices')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
        $schedule->call(fn () => app(\App\Services\Marketplace\StoreReceipts::class)->retryQueued())->name('commerce-receipts')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
        $schedule->command('commerce:reconcile')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
        $schedule->command('giving:send-reminders')->hourly()->withoutOverlapping()->onOneServer();
        $schedule->command('dues:process')->hourly()->withoutOverlapping()->onOneServer();
        $schedule->command('usage:process-rollups --period=hour')->hourly();
        $schedule->command('usage:process-rollups --period=day')->daily();
        $schedule->command('usage:prune')->dailyAt('04:00');
        $schedule->command('model:prune', ['--model' => [\App\Models\PlatformAttendeeAccessCode::class, \App\Models\PlatformPhoneAccessCode::class, \App\Models\PlatformPhoneSendReservation::class]])->dailyAt('04:00');
        $schedule->command('usage:check-alerts')->dailyAt('09:00'); // Check limits daily
        $schedule->command('tenants:reset-usage --feature=event_registrations')->monthlyOn(1, '00:05');
        $schedule->command('tenants:reset-usage --feature=email_credits')->monthlyOn(1, '00:10');
        $schedule->command('tenants:reset-usage --feature=sms_credits')->monthlyOn(1, '00:15');

        // Own-gateway Paystack tenants route the platform commission through a
        // subaccount they own; confirm it still points at us before it costs a sale.
        $schedule->command('fx:refresh --force')->hourly()->withoutOverlapping();
        $schedule->command('payments:verify-commission-splits')->dailyAt('05:30')->withoutOverlapping();

        // Invoicing
        $schedule->command('billing:generate-invoices')->monthlyOn(1, '05:00');
        $schedule->command('billing:process-renewals')->dailyAt('07:00')->withoutOverlapping();
        $schedule->command('billing:daily-summary')->dailyAt('07:30');

        // Settlement — chase payouts whose transfer webhook never arrived, so a
        // lost webhook cannot strand money that has already left the platform.
        $schedule->command('payouts:reconcile')->everyFifteenMinutes()->withoutOverlapping();

        // Conference reminders. Shares the fifteen-minute wake window with the
        // health checks and payout reconciliation rather than causing its own,
        // and is fine-grained enough for rules whose offset is set in minutes.
        // EventNotificationRule::isDue() is what keeps a missed run recoverable
        // and a finished event's rule quiet.
        $schedule->command('app:dispatch-automated-notifications')
            ->everyFifteenMinutes()
            ->withoutOverlapping();

        // Event Deletion Safeguard — permanently purge events whose 6-hour recovery window has elapsed
        $schedule->command('events:purge-deleted')->hourly()->withoutOverlapping();
        // Keeps the demo event running for whoever opens it (no-op without one).
        $schedule->command('demo:keep-live')->hourly()->withoutOverlapping();
        // A paid verification lasts a year.
        $schedule->command('marketplace:expire-verifications')->dailyAt('03:15');
        // Organiser sending domains switch on/off as SES finds their DNS records.
        $schedule->command('mail:check-sending-domains')->everyFifteenMinutes()->withoutOverlapping();
        // The SMS provider has no delivery webhook, so delivery is asked for.
        // On the shared fifteen-minute wake: a per-minute task would hold the
        // hibernating app awake.
        $schedule->command('sms:sync-delivery')->everyFifteenMinutes()->withoutOverlapping();

        // Compliance
        $schedule->call(fn () => app(\App\Services\Marketplace\StoreCollectionPasses::class)->purge())->dailyAt('04:15')->name('store-collection-pass-purge')->withoutOverlapping();
        $schedule->command('compliance:purge-expired')->dailyAt('05:30');
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
