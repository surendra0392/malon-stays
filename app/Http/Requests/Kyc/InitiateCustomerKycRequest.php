<?php

declare(strict_types=1);

namespace App\Http\Requests\Kyc;

use App\Enums\CustomerKycDocumentType;
use App\Enums\CustomerKycMethod;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InitiateCustomerKycRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'document_type' => ['required', 'string', Rule::in(CustomerKycDocumentType::values())],
            'verification_method' => ['required', 'string', Rule::in(CustomerKycMethod::values())],
            'consent_accepted' => ['required', 'accepted'],
            'return_url' => ['nullable', 'string', 'max:480'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ];
    }
}
