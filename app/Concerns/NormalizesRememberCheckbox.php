<?php

declare(strict_types=1);

namespace App\Concerns;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Normalize HTML checkbox strings (including Radix UI's default "on" payload)
 * into native booleans before FormRequest validation runs.
 *
 * @mixin FormRequest
 */
trait NormalizesRememberCheckbox
{
    protected function prepareForValidation(): void
    {
        $remember = $this->input('remember');

        if (! is_string($remember)) {
            return;
        }

        $normalized = match (strtolower(trim($remember))) {
            'on', 'yes', 'true', '1' => true,
            'off', 'no', 'false', '0', '' => false,
            default => $remember,
        };

        if ($normalized !== $remember) {
            $this->merge(['remember' => $normalized]);
        }
    }
}
