<?php

declare(strict_types=1);

namespace App\Http\Requests\Payments;

use Illuminate\Foundation\Http\FormRequest;

class VerifyPaymentRequest extends FormRequest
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
            'order_id' => ['required_without_all:cashfree_order_id,razorpay_order_id', 'nullable', 'string', 'max:255'],
            'cashfree_order_id' => ['required_without_all:order_id,razorpay_order_id', 'nullable', 'string', 'max:255'],
            'payment_id' => ['nullable', 'string', 'max:255'],
            'razorpay_order_id' => ['nullable', 'string', 'max:255'],
            'razorpay_payment_id' => ['nullable', 'string', 'max:255'],
            'razorpay_signature' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function resolvedOrderId(): string
    {
        $validated = $this->validated();

        return (string) ($validated['order_id']
            ?? $validated['cashfree_order_id']
            ?? $validated['razorpay_order_id']
            ?? '');
    }

    public function resolvedPaymentId(): ?string
    {
        $validated = $this->validated();
        $id = $validated['payment_id'] ?? $validated['razorpay_payment_id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    public function resolvedSignature(): ?string
    {
        $validated = $this->validated();
        $sig = $validated['razorpay_signature'] ?? null;

        return is_string($sig) && $sig !== '' ? $sig : null;
    }
}
