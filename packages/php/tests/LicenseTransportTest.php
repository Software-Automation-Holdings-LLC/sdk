<?php

declare(strict_types=1);

namespace Isa\Sdk\Tests;

use GuzzleHttp\Psr7\Response;
use Isa\Sdk\Zyins\Auth;
use Isa\Sdk\Zyins\IdempotencyKeySource;
use Isa\Sdk\Zyins\Transport;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;

/**
 * The transport must put the license signature on the wire. A signer that no
 * transport calls is the defect this covers.
 */
final class LicenseTransportTest extends TestCase
{
    private const LICENSE_KEY = 'lk-test-secret';
    private const DEVICE_ID = 'device-abc';

    public function testLicenseModeRequestsCarryTheSignatureBundle(): void
    {
        $captured = null;
        $http = new class ($captured) implements ClientInterface {
            /** @var RequestInterface|null */
            public $last = null;

            public function __construct(&$captured)
            {
                $this->captured = &$captured;
            }

            /** @var RequestInterface|null */
            public $captured = null;

            public function sendRequest(RequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                $this->captured = $request;

                return new Response(200, ['Content-Type' => 'application/json'], '{"data":{}}');
            }
        };

        $transport = new Transport(
            http: $http,
            auth: Auth::license(
                'ABC-123-XYZ',
                'agent@example.com',
                self::LICENSE_KEY,
                'ORD-42',
                self::DEVICE_ID,
            ),
            keys: new class implements IdempotencyKeySource {
                public function next(): string
                {
                    return 'idem-1';
                }
            },
            baseUrl: 'https://example.test',
            apiVersion: '2026-01-01',
            userAgent: 'test',
        );

        $transport->post('/v1/prequalify', ['a' => 1]);

        $request = $http->captured;
        self::assertNotNull($request, 'transport did not send a request');
        self::assertSame(self::DEVICE_ID, $request->getHeaderLine('X-Device-ID'));
        self::assertNotSame('', $request->getHeaderLine('X-Device-Signature'));
        self::assertSame('POST', $request->getHeaderLine('X-License-Method'));
        self::assertSame('/v1/prequalify', $request->getHeaderLine('X-License-URI'));
        self::assertNotSame('', $request->getHeaderLine('X-License-Timestamp'));

        $authorization = $request->getHeaderLine('Authorization');
        self::assertStringStartsWith('License ', $authorization);
        self::assertSame(
            self::LICENSE_KEY . ':ORD-42:agent@example.com',
            base64_decode(substr($authorization, strlen('License ')), true),
        );
    }
}
