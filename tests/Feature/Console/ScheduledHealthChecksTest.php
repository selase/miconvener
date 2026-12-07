<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Collection;

it('registers scheduled health checks at their existing cadence when enabled', function (?bool $enabled): void {
    if ($enabled !== null) {
        config(['scheduling.health_checks_enabled' => $enabled]);
    }

    $healthEvents = registeredScheduleEvents()->filter(isScheduledHealthCheck(...));

    expect($healthEvents->pluck('command')->all())->toBe(['health:check'])
        ->and($healthEvents->pluck('expression')->unique()->values()->all())->toBe(['*/15 * * * *']);
})->with(['default' => [null], 'explicitly enabled' => [true]]);

it('omits only scheduled health checks when disabled', function (): void {
    config(['scheduling.health_checks_enabled' => true]);
    $enabledEvents = registeredScheduleEvents();

    config(['scheduling.health_checks_enabled' => false]);
    $standbyEvents = registeredScheduleEvents();

    expect($standbyEvents->filter(isScheduledHealthCheck(...)))->toBeEmpty()
        ->and($standbyEvents->all())->toBe($enabledEvents->reject(isScheduledHealthCheck(...))->values()->all())
        ->and($standbyEvents->pluck('command')->all())->toContain('backup:clean', 'backup:run', 'backup:monitor', 'commerce:reconcile', 'payouts:reconcile')
        ->and($standbyEvents->where('command', 'health:schedule-check-heartbeat')->pluck('expression')->all())->toBe(['*/15 * * * *']);
});

function registeredScheduleEvents(): Collection
{
    return collect(app(Kernel::class)->resolveConsoleSchedule()->events())
        ->map(function (Event $event): array {
            $artisanCommand = preg_replace('/^.*?artisan[\x27\x22]?\s+/', '', $event->command ?? '');

            return [
                'command' => $artisanCommand,
                'description' => $event->description,
                'expression' => $event->expression,
                'repeatSeconds' => $event->repeatSeconds,
                'timezone' => (string) $event->timezone,
                'withoutOverlapping' => $event->withoutOverlapping,
                'expiresAt' => $event->expiresAt,
                'onOneServer' => $event->onOneServer,
            ];
        });
}

function isScheduledHealthCheck(array $event): bool
{
    return in_array($event['command'], ['health:check'], true);
}
