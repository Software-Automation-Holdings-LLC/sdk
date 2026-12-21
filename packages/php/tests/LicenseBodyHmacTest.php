<?php

declare(strict_types=1);

namespace Isa\Sdk\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Isa\Sdk\Zyins\LicenseSignature;
use Isa\Sdk\Zyins\Options\LicenseAuth;

/**
 * License request signing must match the Go reference byte for byte:
 * the HMAC key is the device id, and the Authorization payload is
 * base64("<licenseKey>:<orderId>:<email>").
 */
final class LicenseBodyHmacTest extends TestCase
{
    private const LICENSE_KEY = 'lk-test-secret';
    private const ORDER_ID = 'ORD-42';
    private const EMAIL = 'agent@example.com';
    private const DEVICE_ID = 'device-abc';
    private const BODY = '{"a":1}';
    private const TS = 1_700_000_000_000;

    private static function canonical(): string
    {
        return "POST\n/v1/prequalify\n" . self::TS . "\n" . self::BODY;
    }

    public function testSignsWithTheDeviceIdAndEmitsTheSixHeaderBundle(): void
    {
        $auth = LicenseAuth::fromKeycode(
            'ABC-123-XYZ',
            self::EMAIL,
            self::LICENSE_KEY,
            self::ORDER_ID,
            self::DEVICE_ID,
        );

        $signed = $auth->signBody('POST', '/v1/prequalify', self::BODY, self::TS);

        self::assertSame(
            hash_hmac('sha256', self::canonical(), self::DEVICE_ID),
            $signed['X-Device-Signature'],
            'signature must be keyed by the device id',
        );
        self::assertSame(self::DEVICE_ID, $signed['X-Device-ID']);
        self::assertSame('POST', $signed['X-License-Method']);
        self::assertSame('/v1/prequalify', $signed['X-License-URI']);
        self::assertSame((string) self::TS, $signed['X-License-Timestamp']);

        $payload = base64_decode(substr($signed['Authorization'], strlen('License ')), true);
        self::assertSame(
            self::LICENSE_KEY . ':' . self::ORDER_ID . ':' . self::EMAIL,
            $payload,
            'Authorization carries licenseKey:orderId:email',
        );
    }

    public function testDoesNotEmitTheRejectedLicenseSignatureHeader(): void
    {
        $auth = LicenseAuth::fromKeycode('ABC-123-XYZ', self::EMAIL, self::LICENSE_KEY, null, self::DEVICE_ID);

        $signed = $auth->signBody('POST', '/v1/prequalify', self::BODY, self::TS);

        self::assertArrayNotHasKey('X-License-Signature', $signed);
    }

    public function testOrderIdDefaultsToTheKeycode(): void
    {
        $auth = LicenseAuth::fromKeycode('ABC-123-XYZ', self::EMAIL, self::LICENSE_KEY, null, self::DEVICE_ID);

        $signed = $auth->signBody('POST', '/v1/prequalify', self::BODY, self::TS);

        $payload = base64_decode(substr($signed['Authorization'], strlen('License ')), true);
        self::assertSame(self::LICENSE_KEY . ':ABC-123-XYZ:' . self::EMAIL, $payload);
    }

    public function testSignatureCoversTheBodyBytes(): void
    {
        $auth = LicenseAuth::fromKeycode('ABC-123-XYZ', self::EMAIL, self::LICENSE_KEY, null, self::DEVICE_ID);

        $first = $auth->signBody('POST', '/v1/prequalify', self::BODY, self::TS);
        $second = $auth->signBody('POST', '/v1/prequalify', '{"a":2}', self::TS);

        self::assertNotSame($first['X-Device-Signature'], $second['X-Device-Signature']);
    }

    public function testRefusesToSignWithoutADeviceId(): void
    {
        $auth = LicenseAuth::fromKeycode('ABC-123-XYZ', self::EMAIL, self::LICENSE_KEY);

        $this->expectException(InvalidArgumentException::class);
        $auth->signBody('POST', '/v1/prequalify', self::BODY, self::TS);
    }

    public function testRefusesToSignWithoutALicenseKey(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LicenseSignature::headers(
            licenseKey: '',
            orderId: self::ORDER_ID,
            email: self::EMAIL,
            deviceId: self::DEVICE_ID,
            method: 'POST',
            requestUri: '/v1/prequalify',
            body: self::BODY,
            timestampMs: self::TS,
        );
    }
}
