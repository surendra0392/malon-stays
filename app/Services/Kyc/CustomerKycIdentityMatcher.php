<?php

declare(strict_types=1);

namespace App\Services\Kyc;

class CustomerKycIdentityMatcher
{
    /**
     * @var list<string>
     */
    private const HONORIFICS = [
        'mr',
        'mrs',
        'ms',
        'miss',
        'dr',
        'prof',
        'shri',
        'smt',
        'kumari',
        'sri',
    ];

    /**
     * Compare the customer's registered account name with the issuer/provider verified name.
     * Tolerates legitimate casing, honorific, middle-initial, and minor spelling variations
     * while routing material mismatches cleanly for manual resolution.
     *
     * @return array{matched: bool, score: float, reason: string}
     */
    public function match(string $accountName, ?string $verifiedName): array
    {
        if (! is_string($verifiedName) || trim($verifiedName) === '') {
            return [
                'matched' => false,
                'score' => 0.0,
                'reason' => 'missing_verified_name',
            ];
        }

        $normAccount = $this->normalize($accountName);
        $normVerified = $this->normalize($verifiedName);

        if ($normAccount === '' || $normVerified === '') {
            return [
                'matched' => false,
                'score' => 0.0,
                'reason' => 'empty_normalized_name',
            ];
        }

        if ($normAccount === $normVerified) {
            return [
                'matched' => true,
                'score' => 1.0,
                'reason' => 'exact_normalized_match',
            ];
        }

        $accountTokens = explode(' ', $normAccount);
        $verifiedTokens = explode(' ', $normVerified);

        if ($this->tokensMatchFairly($accountTokens, $verifiedTokens)) {
            return [
                'matched' => true,
                'score' => 0.9,
                'reason' => 'token_or_initial_match',
            ];
        }

        $maxLen = max(strlen($normAccount), strlen($normVerified));
        if ($maxLen >= 6) {
            $distance = levenshtein($normAccount, $normVerified);
            $similarity = max(0.0, 1.0 - ($distance / $maxLen));
            if ($similarity >= 0.82) {
                return [
                    'matched' => true,
                    'score' => round($similarity, 3),
                    'reason' => 'minor_spelling_variation',
                ];
            }

            return [
                'matched' => false,
                'score' => round($similarity, 3),
                'reason' => 'material_name_mismatch',
            ];
        }

        return [
            'matched' => false,
            'score' => 0.0,
            'reason' => 'material_name_mismatch',
        ];
    }

    private function normalize(string $name): string
    {
        $clean = strtolower(trim($name));
        $clean = (string) preg_replace('/[^a-z\s]/', ' ', $clean);
        $tokens = array_values(array_filter(explode(' ', $clean), static function (string $t): bool {
            return $t !== '' && ! in_array($t, self::HONORIFICS, true);
        }));

        return implode(' ', $tokens);
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private function tokensMatchFairly(array $a, array $b): bool
    {
        $shorter = count($a) <= count($b) ? $a : $b;
        $longer = count($a) <= count($b) ? $b : $a;

        if ($shorter === [] || $longer === []) {
            return false;
        }

        // Handle middle-name/middle-initial presence: all tokens of shorter appear in longer.
        $allContained = true;
        foreach ($shorter as $token) {
            if (! in_array($token, $longer, true)) {
                $allContained = false;
                break;
            }
        }
        if ($allContained) {
            return true;
        }

        // Handle surname match + first-name initial match when both share exact last token (e.g., "A Sharma" vs "Aarav Sharma").
        $lastA = $a[count($a) - 1];
        $lastB = $b[count($b) - 1];
        $firstA = $a[0];
        $firstB = $b[0];

        if ($lastA === $lastB && strlen($lastA) >= 2 && (strlen($firstA) === 1 || strlen($firstB) === 1)) {
            return $firstA[0] === $firstB[0];
        }

        return false;
    }
}
