<?php

declare(strict_types=1);

namespace App\Http\Requests\Attendee;

use Illuminate\Foundation\Http\FormRequest;

final class CompleteApplicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'form_answers' => ['present', 'array', 'max:200'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['prohibited'],
            'full_name' => ['prohibited'],
            'ticket_type_id' => ['prohibited'],
            'amount' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['form_answers.present' => 'Complete the missing application questions.'];
    }

    /** @return array{form_answers: array<array-key, mixed>, phone?: string|null} */
    public function completionData(): array
    {
        return [
            'form_answers' => $this->array('form_answers'),
            ...($this->has('phone') ? ['phone' => $this->filled('phone') ? $this->string('phone')->toString() : null] : []),
        ];
    }
}
