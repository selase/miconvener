<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Support\TenantHandle;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

final class RegisterAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:255'], 'last_name' => ['required', 'string', 'max:255'],
            'organization_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'plan' => ['required', 'string', 'exists:packages,slug'], 'slug' => TenantHandle::rules(),
            'contact_website' => ['prohibited'],
            'signup_challenge' => ['bail', 'required', 'string', 'max:4096', function (string $attribute, mixed $value, Closure $fail): void {
                if (! app(\App\Services\Auth\SignupFormProtection::class)->valid($this, $value)) {
                    $fail('Please reload the signup page and try again.');
                }
            }],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return TenantHandle::messages() + ['signup_challenge.required' => 'Please reload the signup page and try again.'];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(mb_trim($this->input('email')))]);
        }
    }
}
