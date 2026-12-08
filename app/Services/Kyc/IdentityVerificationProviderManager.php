<?php

declare(strict_types=1);

namespace App\Services\Kyc;

use App\Enums\CustomerKycDocumentType;
use App\Enums\CustomerKycMethod;
use App\Services\Kyc\Contracts\IdentityVerificationProvider;
use App\Services\Kyc\Exceptions\InvalidProviderConfigurationException;
use App\Services\Kyc\Providers\DecentroDigiLockerProvider;
use App\Services\Kyc\Providers\DisabledIdentityVerificationProvider;
use App\Services\Kyc\Providers\SandboxTestIdentityVerificationProvider;

class IdentityVerificationProviderManager
{
    public function __construct(
        private readonly DisabledIdentityVerificationProvider $disabledProvider,
        private readonly DecentroDigiLockerProvider $decentroProvider,
        private readonly SandboxTestIdentityVerificationProvider $sandboxProvider,
    ) {}

    public function activeProvider(): IdentityVerificationProvider
    {
        $key = strtolower(trim((string) config('malon.customer_kyc.provider', 'disabled')));

        return $this->provider($key);
    }

    public function provider(string $identifier): IdentityVerificationProvider
    {
        $provider = match ($identifier) {
            'decentro', 'decentro_digilocker' => $this->decentroProvider,
            'sandbox' => $this->sandboxProvider,
            'disabled', '' => $this->disabledProvider,
            default => throw new InvalidProviderConfigurationException("Unsupported KYC provider [{$identifier}]."),
        };

        if (app()->isProduction() && $provider->isTestOnly()) {
            throw new InvalidProviderConfigurationException('Test-only KYC providers are strictly prohibited in production.');
        }

        return $provider;
    }

    public function isDigitalProviderAvailable(): bool
    {
        try {
            return $this->activeProvider()->isAvailable();
        } catch (InvalidProviderConfigurationException) {
            return false;
        }
    }

    /**
     * Return ONLY verification methods and document types that are genuinely operational.
     *
     * @return list<array{
     *     method: string,
     *     label: string,
     *     is_issuer_backed: bool,
     *     provider: string,
     *     operational: bool,
     *     documents: list<array{value: string, label: string, description: string}>
     * }>
     */
    public function availableCatalog(): array
    {
        $catalog = [];

        if ($this->isDigitalProviderAvailable()) {
            $provider = $this->activeProvider();
            foreach ($provider->supportedMethods() as $method) {
                $docs = $provider->supportedDocuments($method);
                if ($docs === []) {
                    continue;
                }

                $catalog[] = [
                    'method' => $method->value,
                    'label' => $method->label(),
                    'is_issuer_backed' => $method->isIssuerBacked(),
                    'provider' => $provider->identifier(),
                    'operational' => true,
                    'documents' => array_map(
                        static fn (CustomerKycDocumentType $doc): array => [
                            'value' => $doc->value,
                            'label' => $doc->label(),
                            'description' => $doc->description(),
                        ],
                        $docs,
                    ),
                ];
            }
        }

        if ((bool) config('malon.customer_kyc.manual_review_enabled', true)) {
            $alternativeDocs = [
                CustomerKycDocumentType::DrivingLicence,
                CustomerKycDocumentType::VoterId,
                CustomerKycDocumentType::IndianPassport,
                CustomerKycDocumentType::ForeignPassport,
            ];

            $catalog[] = [
                'method' => CustomerKycMethod::AlternativeManualReview->value,
                'label' => CustomerKycMethod::AlternativeManualReview->label(),
                'is_issuer_backed' => false,
                'provider' => 'malon_manual_review',
                'operational' => true,
                'documents' => array_map(
                    static fn (CustomerKycDocumentType $doc): array => [
                        'value' => $doc->value,
                        'label' => $doc->label(),
                        'description' => $doc->description(),
                    ],
                    $alternativeDocs,
                ),
            ];
        }

        return $catalog;
    }

    public function supportsDocumentForMethod(CustomerKycMethod $method, CustomerKycDocumentType $document): bool
    {
        foreach ($this->availableCatalog() as $entry) {
            if ($entry['method'] !== $method->value) {
                continue;
            }

            foreach ($entry['documents'] as $docEntry) {
                if ($docEntry['value'] === $document->value) {
                    return true;
                }
            }
        }

        return false;
    }
}
