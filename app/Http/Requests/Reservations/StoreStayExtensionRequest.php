<?php

declare(strict_types=1);

namespace App\Http\Requests\Reservations;

use Illuminate\Foundation\Http\FormRequest;

class StoreStayExtensionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'duration_type' => ['required', 'string', 'in:daily,weekly,monthly'],
            'submission_token' => ['nullable', 'string', 'max:120'],
            'expected_total_amount_minor' => ['nullable', 'integer', 'min:0'],
            'quote_hash' => ['nullable', 'string', 'max:128'],
        ];
    }
}
