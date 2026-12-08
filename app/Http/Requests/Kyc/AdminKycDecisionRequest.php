<?php

declare(strict_types=1);

namespace App\Http\Requests\Kyc;

use App\Models\Admin;
use Illuminate\Foundation\Http\FormRequest;

class AdminKycDecisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('admin') instanceof Admin;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
        ];
    }
}
