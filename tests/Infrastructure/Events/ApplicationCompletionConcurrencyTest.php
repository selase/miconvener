<?php

declare(strict_types=1);

use App\Models\Event;
use App\Models\EventFormField;
use App\Models\EventRegistration;
use App\Services\Events\ApplicationCompletion;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Process\Process;

uses(DatabaseTruncation::class);

beforeEach(function (): void {
    expect((string) config('database.connections.landlord.database'))->toContain('testing');
    expect(config('database.connections.landlord.driver'))->toBe('pgsql');
    Artisan::call('db:seed', ['--class' => 'RoleSeeder']);
    Artisan::call('db:seed', ['--class' => 'PermissionsSeeder']);
    Mail::fake();
});

afterEach(function (): void {
    $this->truncateDatabaseTables();
});

it('serialises the schema update controller before completion and refuses the stale invitation without changing the application', function (): void {
    [$tenant, $reviewer] = eventHost('completion-race');
    $event = Event::factory()->published()->create(['tenant_id' => $tenant->id, 'requires_approval' => true]);
    $field = EventFormField::create([
        'tenant_id' => $tenant->id, 'event_id' => $event->id, 'field_key' => 'track',
        'label' => 'Track', 'field_type' => 'select', 'is_required' => true, 'sort_order' => 0,
        'options' => [['label' => 'Engineering', 'value' => 'engineering', 'price' => 0]],
    ]);
    $registration = EventRegistration::factory()->create([
        'tenant_id' => $tenant->id, 'event_id' => $event->id, 'status' => 'pending_approval',
        'email' => 'applicant@race.example', 'phone' => '0241234567', 'amount' => 60000,
        'currency' => 'GHS', 'form_answers' => ['removed_question' => 'Retained historical answer'],
    ]);
    $invite = app(ApplicationCompletion::class)->request($registration, $reviewer);
    $original = $registration->fresh()->getAttributes();
    $originalAnswers = $invite->original_answers;
    $configuration = config('database.connections.landlord');
    $environment = [
        'APP_ENV' => 'testing', 'APP_KEY' => (string) config('app.key'),
        'DATABASE_URL' => '', 'DB_CONNECTION' => 'pgsql',
        'DB_DATABASE' => (string) $configuration['database'], 'DB_HOST' => (string) $configuration['host'],
        'DB_PORT' => (string) $configuration['port'], 'DB_USERNAME' => (string) $configuration['username'],
        'DB_PASSWORD' => (string) $configuration['password'], 'TELESCOPE_ENABLED' => 'false', 'PAO_DISABLE' => '1',
    ];
    $workers = [];
    foreach (['schema', 'complete'] as $action) {
        $worker = new Process([PHP_BINARY, base_path('tests/Fixtures/events/application-completion-worker.php')], base_path(), $environment);
        $worker->setTimeout(45)->setInput(json_encode([
            'action' => $action, 'tenant' => $tenant->id, 'actor' => $reviewer->id,
            'event' => $event->id, 'field' => $field->id, 'registration' => $registration->id, 'invitation' => $invite->id,
        ], JSON_THROW_ON_ERROR));
        $workers[$action] = $worker;
    }
    $db = $event->getConnection();
    $db->beginTransaction();
    Event::withoutGlobalScopes()->whereKey($event->id)->lockForUpdate()->firstOrFail();
    try {
        foreach ($workers as $action => $worker) {
            $worker->start();
            $deadline = microtime(true) + 20;
            do {
                $db->select('select pg_stat_clear_snapshot()');
                $waiting = (int) $db->selectOne(
                    "select count(*) as waiting from pg_stat_activity where datname = current_database() and application_name = ? and wait_event_type = 'Lock' and query ilike '%events%for update%'",
                    ['application-completion-'.$action],
                )->waiting;
                if ($waiting > 0 || ! $worker->isRunning()) {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $deadline);
            expect($waiting)->toBe(1, $action.' did not wait on the event lock: '.$worker->getErrorOutput().$worker->getOutput());
        }
        expect($field->fresh()->options[0]['price'])->toBe(0)
            ->and($registration->fresh()->getAttributes())->toBe($original)
            ->and($invite->fresh()->completed_at)->toBeNull();
        $db->commit();
        foreach ($workers as $worker) {
            $worker->wait();
            expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput().$worker->getOutput());
        }
        expect(mb_trim($workers['schema']->getOutput()))->toBe('UPDATED')
            ->and(mb_trim($workers['complete']->getOutput()))->toBe('STALE')
            ->and($field->fresh()->options[0]['price'])->toBe(5000)
            ->and($registration->fresh()->getAttributes())->toBe($original)
            ->and($invite->fresh()->completed_at)->toBeNull()
            ->and($invite->fresh()->original_answers)->toBe($originalAnswers);
    } finally {
        if ($db->transactionLevel() > 0) {
            $db->rollBack();
        }
        foreach ($workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop();
            }
        }
    }
});
