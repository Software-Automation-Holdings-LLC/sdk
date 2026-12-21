<?php

declare(strict_types=1);

namespace Isa\Sdk\Zyins\Options;

use InvalidArgumentException;
use Isa\Sdk\Zyins\LicenseSignature;

/**
 * License-credential auth supplier.
 *
 * Null keycode/email defer resolution to the legacy factory's env-var
 * fallback (ISA_LICENSE_KEYCODE / ISA_LICENSE_EMAIL). The HMAC key for
 * {@see signBody()} is the device id; the license key only appears in the
 * Authorization payload, matching {@see LicenseSignature}.
 */
final readonly class LicenseAuth implements AuthSupplier
{
    public function __construct(
        public ?string $keycode = null,
        public ?string $email = null,
        public ?string $licenseKey = null,
        public ?string $orderId = null,
        public ?string $deviceId = null,
    ) {
    }

    public function kind(): string
    {
        return 'license';
    }

    /**
     * Construct from explicit keycode + email. `orderId` defaults to the
     * keycode, which is what the other SDKs send.
     */
    public static function fromKeycode(
        string $keycode,
        string $email,
        ?string $licenseKey = null,
        ?string $orderId = null,
        ?string $deviceId = null,
    ): self {
        if ($keycode === '') {
            throw new InvalidArgumentException(
                'LicenseAuth::fromKeycode: keycode must be a non-empty string'
            );
        }
        if ($email === '') {
            throw new InvalidArgumentException(
                'LicenseAuth::fromKeycode: email must be a non-empty string'
            );
        }
        if ($licenseKey !== null && $licenseKey === '') {
            throw new InvalidArgumentException(
                'LicenseAuth::fromKeycode: licenseKey must be a non-empty string'
            );
        }

        return new self($keycode, $email, $licenseKey, $orderId, $deviceId);
    }

    /**
     * Sign one request.
     *
     * @return array<string,string> the six headers from {@see LicenseSignature}
     */
    public function signBody(string $method, string $requestUri, string $body, ?int $timestampMs = null): array
    {
        $licenseKey = LicenseSignature::stripQuotes($this->licenseKey ?? '');
        $keycode = LicenseSignature::stripQuotes($this->keycode ?? '');
        $email = LicenseSignature::stripQuotes($this->email ?? '');
        $orderId = LicenseSignature::stripQuotes($this->orderId ?? '') ?: $keycode;
        $deviceId = LicenseSignature::stripQuotes($this->deviceId ?? '');

        if (trim($keycode) === '' || trim($email) === '') {
            throw new InvalidArgumentException('LicenseAuth::signBody: keycode and email are required');
        }

        return LicenseSignature::headers(
            licenseKey: $licenseKey,
            orderId: $orderId,
            email: $email,
            deviceId: $deviceId,
            method: $method,
            requestUri: $requestUri,
            body: $body,
            timestampMs: $timestampMs,
        );
    }

    /**
     * Construct a deferred-resolution supplier (reads env vars at
     * factory time).
     */
    public static function fromEnv(): self
    {
        return new self(null, null);
    }
}
