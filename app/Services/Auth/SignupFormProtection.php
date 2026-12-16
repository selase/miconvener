<?php

declare(strict_types=1);

namespace App\Services\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Throwable;

final class SignupFormProtection
{
    public function issue(Request $request): string
    {
        $nonce = $request->session()->get('signup_form_nonce');
        if (! is_string($nonce)) {
            $nonce = Str::random(40);
            $request->session()->put('signup_form_nonce', $nonce);
        }

        return Crypt::encryptString(json_encode(['nonce' => $nonce, 'issued_at' => now()->timestamp], JSON_THROW_ON_ERROR));
    }

    public function valid(Request $request, mixed $challenge): bool
    {
        try {
            if (! is_string($challenge)) {
                return false;
            }
            $data = json_decode(Crypt::decryptString($challenge), true, 512, JSON_THROW_ON_ERROR);
            $nonce = $request->session()->get('signup_form_nonce');

            return is_array($data) && is_string($nonce) && is_string($data['nonce'] ?? null)
                && hash_equals($nonce, $data['nonce']) && is_int($data['issued_at'] ?? null)
                && now()->timestamp - $data['issued_at'] >= 2 && now()->timestamp - $data['issued_at'] <= 7200;
        } catch (Throwable) {
            return false;
        }
    }
}
