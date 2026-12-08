<?php

declare(strict_types=1);

namespace App\Http\Requests\Kyc;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

class WithdrawKycConsentRequest extends FormRequest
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
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ];
    }
}
