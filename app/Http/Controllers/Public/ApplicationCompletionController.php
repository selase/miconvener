<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Http\Requests\Attendee\CompleteApplicationRequest;
use App\Models\EventApplicationCompletion;
use App\Models\EventRegistration;
use App\Services\Events\ApplicationCompletion;
use App\Services\Events\PlatformAttendeeVerification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ApplicationCompletionController extends Controller
{
    public function __construct(private readonly ApplicationCompletion $completion, private readonly PlatformAttendeeVerification $verification) {}

    public function show(Request $request, string $registration, string $completion): Response
    {
        if ($this->verification->verifiedEmail($request->session()) === null) {
            return redirect('/my?'.http_build_query(['return_to' => route('attendee.my.events.application', ['registration' => $registration, 'completion' => $completion], false)]))
                ->header('Cache-Control', 'private, no-store');
        }
        [$record, $invite] = $this->resolve($request, $registration, $completion);

        try {
            $application = $this->completion->payload($record, $invite);
        } catch (ValidationException|HttpException $exception) {
            $application = [
                'event_name' => 'Your application',
                'unavailable' => true,
                'message' => 'This completion request has expired or is no longer current. Contact the organiser for a new link. Your existing application is saved.',
            ];
        }
        $response = Inertia::render('Public/Events/CompleteApplication', ['application' => $application])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function update(CompleteApplicationRequest $request, string $registration, string $completion): RedirectResponse
    {
        [$record, $invite] = $this->resolve($request, $registration, $completion);
        $this->completion->complete($record, $invite, $request->completionData());

        return redirect()->route('attendee.my.events.application', ['registration' => $registration, 'completion' => $completion])
            ->with('success', 'Your application is complete and awaiting review.')
            ->header('Cache-Control', 'private, no-store');
    }

    /** @return array{EventRegistration, EventApplicationCompletion} */
    private function resolve(Request $request, string $registration, string $completion): array
    {
        $email = $this->verification->verifiedEmail($request->session());
        abort_if($email === null, 403);
        $record = EventRegistration::withoutGlobalScopes()->forEmail($email)->with([
            'event' => fn ($query) => $query->withoutGlobalScopes()->whereNull('deleted_at')->with('tenant'),
            'ticketType' => fn ($query) => $query->withoutGlobalScopes(),
        ])->findOrFail($registration);
        abort_if($record->event === null, 404);
        $invite = EventApplicationCompletion::where('registration_id', $record->id)->where('tenant_id', $record->tenant_id)->where('event_id', $record->event_id)->findOrFail($completion);

        return [$record, $invite];
    }
}
