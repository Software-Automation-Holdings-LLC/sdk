<?php

declare(strict_types=1);

namespace Isa\Sdk\Zyins;

use InvalidArgumentException;

/**
 * License-HMAC request signing.
 *
 * Wire contract, taken verbatim from the Go reference
 * (`packages/go/core/license/hmac.go`; server side
 * `go/zyins/server/auth_middleware.go` + `device_signature.go`):
 *
 *     Authorization:       License base64("<licenseKey>:<orderId>:<email>")
 *     X-Device-ID:         <deviceId>
 *     X-Device-Signature:  hex(HMAC-SHA256(deviceId, canonical))
 *     X-License-Method:    <METHOD>
 *     X-License-URI:       <path[?query]>
 *     X-License-Timestamp: <unix-ms>
 *     canonical            = "<METHOD>\n<requestURI>\n<timestamp>\n<body>"
 *
 * The HMAC key is the device id. The license key is only ever part of the
 * Authorization payload; keying the signature with it produces a bundle the
 * server rejects.
 */
final class LicenseSignature
{
    public const HEADER_AUTHORIZATION = 'Authorization';
    public const HEADER_DEVICE_ID = 'X-Device-ID';
    public const HEADER_DEVICE_SIGNATURE = 'X-Device-Signature';
    public const HEADER_LICENSE_METHOD = 'X-License-Method';
    public const HEADER_LICENSE_URI = 'X-License-URI';
    public const HEADER_LICENSE_TIMESTAMP = 'X-License-Timestamp';

    /**
     * Build the six-header bundle.
     *
     * @return array<string,string>
     */
    public static function headers(
        string $licenseKey,
        string $orderId,
        string $email,
        string $deviceId,
        string $method,
        string $requestUri,
        string $body,
        ?int $timestampMs = null,
    ): array {
        $licenseKey = self::stripQuotes($licenseKey);
        $orderId = self::stripQuotes($orderId);
        $email = self::stripQuotes($email);
        $deviceId = self::stripQuotes($deviceId);

        if (trim($licenseKey) === '') {
            throw new InvalidArgumentException('LicenseSignature: licenseKey is required');
        }
        if (trim($orderId) === '') {
            throw new InvalidArgumentException('LicenseSignature: orderId is required');
        }
        if (trim($email) === '') {
            throw new InvalidArgumentException('LicenseSignature: email is required');
        }
        if (trim($deviceId) === '') {
            throw new InvalidArgumentException('LicenseSignature: deviceId is required');
        }
        if (trim($method) === '') {
            throw new InvalidArgumentException('LicenseSignature: method is required');
        }
        if (trim($requestUri) === '') {
            throw new InvalidArgumentException('LicenseSignature: requestUri is required');
        }

        $timestamp = (string) ($timestampMs ?? (int) floor(microtime(true) * 1000));
        $canonical = $method . "\n" . $requestUri . "\n" . $timestamp . "\n" . $body;
        $payload = $licenseKey . ':' . $orderId . ':' . $email;

        return [
            self::HEADER_AUTHORIZATION => 'License ' . base64_encode($payload),
            self::HEADER_DEVICE_ID => $deviceId,
            self::HEADER_DEVICE_SIGNATURE => hash_hmac('sha256', $canonical, $deviceId),
            self::HEADER_LICENSE_METHOD => $method,
            self::HEADER_LICENSE_URI => $requestUri,
            self::HEADER_LICENSE_TIMESTAMP => $timestamp,
        ];
    }

    /** Drop one pair of surrounding double quotes; matches Go's StripQuotes. */
    public static function stripQuotes(string $value): string
    {
        if (strlen($value) >= 2 && $value[0] === '"' && $value[strlen($value) - 1] === '"') {
            return substr($value, 1, -1);
        }

        return $value;
    }
}
