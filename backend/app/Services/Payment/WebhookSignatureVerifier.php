<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\DTOs\Payment\WebhookSignatureResult;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Central verifier for payment webhook signatures (PRD-SR-OPS-001).
 *
 * Slots are evaluated in order: current secret, previous secret while it has
 * not expired, then (only when explicitly allowed) the legacy server key.
 * Comparisons are constant-time and logs never include secrets, signatures,
 * or payloads.
 */
final class WebhookSignatureVerifier
{
    private const ISO8601_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/';

    /**
     * @param  array<string, mixed>  $profile
     */
    public function verify(
        string $credentialProfileKey,
        array $profile,
        string $orderId,
        string $statusCode,
        string $grossAmount,
        string $providedSignature,
        ?CarbonInterface $now = null,
    ): WebhookSignatureResult {
        $providedSignature = strtolower(trim($providedSignature));

        if ($providedSignature === '') {
            return new WebhookSignatureResult(false, null, 'missing_signature');
        }

        $now = $now !== null
            ? CarbonImmutable::instance($now)->utc()
            : CarbonImmutable::now('UTC');
        $provider = (string) ($profile['provider'] ?? 'midtrans');
        $current = $this->normalizedSecret($profile['signature_secret_key'] ?? null);
        $previous = $this->normalizedSecret($profile['signature_secret_key_previous'] ?? null);
        $expires = $this->previousExpiresAt($profile, $credentialProfileKey, $provider, $now);
        $signedPayload = $orderId.$statusCode.$grossAmount;

        if ($current !== null
            && hash_equals(hash('sha512', $signedPayload.$current), $providedSignature)) {
            return new WebhookSignatureResult(true, WebhookSignatureResult::SLOT_CURRENT);
        }

        if ($previous !== null
            && $expires['eligible']
            && hash_equals(hash('sha512', $signedPayload.$previous), $providedSignature)) {
            Log::warning('webhook_signature_previous_key_used', [
                'event' => 'webhook_signature_previous_key_used',
                'provider' => $provider,
                'profile' => $credentialProfileKey,
                'matched_key_slot' => WebhookSignatureResult::SLOT_PREVIOUS,
                'previous_expires_at' => $expires['iso'],
            ]);

            return new WebhookSignatureResult(
                true,
                WebhookSignatureResult::SLOT_PREVIOUS,
                'previous_key_active',
            );
        }

        $serverKey = $this->normalizedSecret($profile['server_key'] ?? null);
        $allowServerFallback = (bool) ($profile['allow_server_key_signature_fallback'] ?? false);
        $fallbackKey = null;
        $fallbackReason = null;

        if ($allowServerFallback
            && $serverKey !== null
            && $serverKey !== $current
            && $serverKey !== $previous) {
            $fallbackKey = $serverKey;
            $fallbackReason = $current === null
                ? 'signature_secret_key_missing'
                : 'rotation_fallback_enabled';
        }

        if ($fallbackKey !== null
            && hash_equals(hash('sha512', $signedPayload.$fallbackKey), $providedSignature)) {
            Log::warning('Midtrans webhook verified via server_key fallback.', [
                'credential_profile_key' => $credentialProfileKey,
                'reason' => $fallbackReason,
            ]);

            return new WebhookSignatureResult(
                true,
                WebhookSignatureResult::SLOT_SERVER_KEY_FALLBACK,
                $fallbackReason,
            );
        }

        if ($current === null) {
            Log::warning('webhook_signature_secret_key_missing', [
                'event' => 'webhook_signature_secret_key_missing',
                'provider' => $provider,
                'profile' => $credentialProfileKey,
                'fallback_allowed' => $allowServerFallback,
                'reason' => 'no_matching_signature',
            ]);

            return new WebhookSignatureResult(false, null, 'signature_secret_key_missing');
        }

        return new WebhookSignatureResult(false, null, 'no_matching_signature');
    }

    /**
     * Zero-secret configuration summary for ops:health.
     *
     * @param  array<string, mixed>  $profile
     * @return array{
     *     current_configured: bool,
     *     current_length: int,
     *     previous_configured: bool,
     *     previous_expires_at_configured: bool,
     *     previous_expires_at_valid: bool,
     *     previous_expired: bool,
     *     previous_matches_current: bool,
     *     server_key_fallback_enabled: bool
     * }
     */
    public function inspect(array $profile, ?CarbonInterface $now = null): array
    {
        $now = $now !== null
            ? CarbonImmutable::instance($now)->utc()
            : CarbonImmutable::now('UTC');
        $current = $this->normalizedSecret($profile['signature_secret_key'] ?? null);
        $previous = $this->normalizedSecret($profile['signature_secret_key_previous'] ?? null);
        $rawExpiry = $profile['signature_secret_key_previous_expires_at'] ?? null;
        $expiryValue = is_string($rawExpiry) ? trim($rawExpiry) : '';
        $expiryConfigured = $expiryValue !== '';
        $expiresAt = $expiryConfigured ? $this->parseIso8601($expiryValue) : null;
        $expiryValid = ! $expiryConfigured || $expiresAt !== null;
        $previousExpired = $previous !== null && $expiryConfigured
            && ($expiresAt === null || $now->greaterThanOrEqualTo($expiresAt));

        return [
            'current_configured' => $current !== null,
            'current_length' => $current !== null ? strlen($current) : 0,
            'previous_configured' => $previous !== null,
            'previous_expires_at_configured' => $expiryConfigured,
            'previous_expires_at_valid' => $expiryValid,
            'previous_expired' => $previousExpired,
            'previous_matches_current' => $current !== null
                && $previous !== null
                && hash_equals($current, $previous),
            'server_key_fallback_enabled' => (bool) ($profile['allow_server_key_signature_fallback'] ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>  $profile
     * @return array{eligible: bool, iso: ?string}
     */
    private function previousExpiresAt(
        array $profile,
        string $credentialProfileKey,
        string $provider,
        CarbonImmutable $now,
    ): array {
        $rawExpiry = $profile['signature_secret_key_previous_expires_at'] ?? null;
        $expiryValue = is_string($rawExpiry) ? trim($rawExpiry) : '';

        if ($expiryValue === '') {
            return ['eligible' => true, 'iso' => null];
        }

        $expiresAt = $this->parseIso8601($expiryValue);

        if ($expiresAt === null) {
            Log::error('webhook_signature_previous_expiry_invalid', [
                'event' => 'webhook_signature_previous_expiry_invalid',
                'provider' => $provider,
                'profile' => $credentialProfileKey,
                'reason' => 'invalid_iso8601_utc',
            ]);

            return ['eligible' => false, 'iso' => null];
        }

        return [
            'eligible' => $now->lessThan($expiresAt),
            'iso' => $expiresAt->format('Y-m-d\TH:i:s\Z'),
        ];
    }

    private function parseIso8601(string $value): ?CarbonImmutable
    {
        if (preg_match(self::ISO8601_PATTERN, $value) !== 1) {
            return null;
        }

        try {
            $parsed = new DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }

        $errors = DateTimeImmutable::getLastErrors();

        if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }

        return CarbonImmutable::instance($parsed)->utc();
    }

    private function normalizedSecret(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
