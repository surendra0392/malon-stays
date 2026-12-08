<?php

declare(strict_types=1);

namespace App\Http\Requests\Kyc;

use App\Enums\CustomerKycDocumentType;
use App\Models\Admin;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AdminApproveManualKycRequest extends FormRequest
{
    public function authorize(): bool
    {
        $admin = $this->user('admin');

        return $admin instanceof Admin && $admin->hasPermission('customer_kyc.review');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'document_type' => ['required', 'string', Rule::in(CustomerKycDocumentType::values())],
            'verified_name' => ['required', 'string', 'min:2', 'max:150'],
            'evidence_reference' => ['required', 'string', 'min:4', 'max:120'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'masked_identifier' => ['nullable', 'string', 'max:32'],
            'issuer_name' => ['nullable', 'string', 'max:120'],
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                foreach (['evidence_reference', 'reason'] as $field) {
                    $val = $this->input($field);
                    if (is_string($val) && preg_match('/\d{4}[\s\-]?\d{4}[\s\-]?\d{4}/', $val) === 1) {
                        $validator->errors()->add($field, 'Full 12-digit Aadhaar numbers must never be entered into evidence references or notes.');
                    }
                }
            },
        ];
    }
}
