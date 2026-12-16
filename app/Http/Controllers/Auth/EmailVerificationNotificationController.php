<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Providers\RouteServiceProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class EmailVerificationNotificationController extends Controller
{
    /**
     * Send a new email verification notification.
     *
     * @return RedirectResponse
     */
    public function store(Request $request)
    {
        if ($request->user()->hasVerifiedEmail() && $request->user()->pending_signup) {
            return redirect()->route('register.complete');
        }
        if ($request->user()->hasVerifiedEmail()) {
            return redirect()->intended(RouteServiceProvider::HOME);
        }

        $retryAfter = app(\App\Services\Auth\SignupVerificationEmails::class)->send($request->user());

        return back()->with('status', $retryAfter > 0 ? 'verification-throttled' : 'verification-link-sent')
            ->with('verification_retry_after', $retryAfter);
    }
}
