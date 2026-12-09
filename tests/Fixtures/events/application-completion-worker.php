<?php

declare(strict_types=1);

use App\Http\Controllers\Tenant\EventFormFieldController;
use App\Models\EventApplicationCompletion;
use App\Models\EventRegistration;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Events\ApplicationCompletion;
use App\Services\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['cache.default' => 'array', 'mail.default' => 'array']);
Mail::fake();
$input = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
$tenant = Tenant::query()->findOrFail($input['tenant']);
app(TenantContext::class)->setTenant($tenant);
setPermissionsTeamId($tenant->id);
$user = User::withoutGlobalScopes()->findOrFail($input['actor']);
Auth::setUser($user);
Gate::authorize('update event');
$registration = EventRegistration::withoutGlobalScopes()->findOrFail($input['registration']);
$invitation = EventApplicationCompletion::query()->findOrFail($input['invitation']);
$db = $registration->getConnection();
$db->select("select set_config('application_name', ?, false)", ['application-completion-'.$input['action']]);
$db->statement("SET lock_timeout = '30s'");

if ($input['action'] === 'schema') {
    $request = Request::create('/events/'.$input['event'].'/form-fields/'.$input['field'], 'PUT', [
        'label' => 'Track', 'field_key' => 'track', 'field_type' => 'select', 'is_required' => true,
        'options' => [['label' => 'Engineering', 'value' => 'engineering', 'price' => 5000]],
    ]);
    $request->setUserResolver(fn (): User => $user);
    $app->instance('request', $request);
    $response = app(EventFormFieldController::class)->update($request, $tenant->slug, $input['event'], $input['field']);
    if ($response->getStatusCode() !== 200) {
        throw new RuntimeException('Schema controller refused the update.');
    }
    echo 'UPDATED';
} elseif ($input['action'] === 'complete') {
    try {
        app(ApplicationCompletion::class)->complete($registration, $invitation, ['form_answers' => ['track' => 'engineering']]);
        throw new RuntimeException('A stale completion unexpectedly succeeded.');
    } catch (ValidationException $exception) {
        if (($exception->errors()['application'][0] ?? null) !== 'This completion request is no longer current. Ask the organiser for a new link.') {
            throw $exception;
        }
        echo 'STALE';
    }
} else {
    throw new RuntimeException('Unknown completion worker action.');
}
