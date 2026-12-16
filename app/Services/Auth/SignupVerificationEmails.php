<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use LogicException;

final class SignupVerificationEmails
{
    public const string APPLICATION_KEY = 'signup-verification-mail:v1:application';

    public function send(User $user): int
    {
        $email = $user->getEmailForVerification();
        if ($email === '') {
            throw new LogicException('An email address is required for verification.');
        }
        $recipient = 'signup-verification-mail:v1:recipient:'.hash('sha256', mb_strtolower(mb_trim($email)));
        $store = Cache::store('portal_sessions')->getStore();
        if (! $store instanceof LockProvider) {
            throw new LogicException('Verification email budgets require a shared locking cache.');
        }
        try {
            $retryAfter = $store->lock('signup-verification-mail:v1:reservation', 10)->block(3, function () use ($recipient): int {
                $retry = 0;
                foreach ([$recipient => 3, self::APPLICATION_KEY => 50] as $key => $limit) {
                    if (RateLimiter::tooManyAttempts($key, $limit)) {
                        $retry = max($retry, 1, RateLimiter::availableIn($key));
                    }
                }
                if ($retry > 0) {
                    return $retry;
                }
                RateLimiter::hit($recipient, 3600);
                RateLimiter::hit(self::APPLICATION_KEY, 3600);

                return 0;
            });
        } catch (LockTimeoutException) {
            return 1;
        }
        if ($retryAfter > 0) {
            return $retryAfter;
        }

        // Reserve before transport; an interrupted send must not silently regain quota.
        $user->sendEmailVerificationNotification();

        return 0;
    }
}
