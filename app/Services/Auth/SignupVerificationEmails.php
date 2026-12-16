<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
        $cache = Cache::store('signup_mail');
        $limiter = new RateLimiter($cache);
        $store = $cache->getStore();
        if (! $store instanceof LockProvider) {
            throw new LogicException('Verification email budgets require a shared locking cache.');
        }
        try {
            $retryAfter = $store->lock('signup-verification-mail:v1:reservation', 10)->block(3, function () use ($recipient, $limiter): int {
                $expired = DB::connection('landlord')->table('signup_verification_mail_cache')->where('expiration', '<=', now()->timestamp)->orderBy('expiration')->limit(100)->pluck('key');
                if ($expired->isNotEmpty()) {
                    DB::connection('landlord')->table('signup_verification_mail_cache')->whereIn('key', $expired)->where('expiration', '<=', now()->timestamp)->delete();
                }
                $retry = 0;
                foreach ([$recipient => 3, self::APPLICATION_KEY => 50] as $key => $limit) {
                    if ($limiter->tooManyAttempts($key, $limit)) {
                        $retry = max($retry, 1, $limiter->availableIn($key));
                    }
                }
                if ($retry > 0) {
                    return $retry;
                }
                $limiter->hit($recipient, 3600);
                $limiter->hit(self::APPLICATION_KEY, 3600);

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
