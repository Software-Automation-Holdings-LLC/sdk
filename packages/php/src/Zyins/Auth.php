<?php

declare(strict_types=1);

namespace Isa\Sdk\Zyins;

use InvalidArgumentException;

/**
 * Credential for the ZyINS API. The ISA Platform recognizes three
 * dialects:
 *
 *  - `Authorization: Bearer isa_(live|test)_<secret>` — server-to-server.
 *  - `Authorization: License <b64(keycode:email)>` — agent tools
 *    (BPP web/desktop/online). Body HMAC follows in a downstream PR.
 *  - `Authorization: Session <sessionId>` — embedded forms. Body HMAC
 *    with the session secret follows in a downstream PR.
 *
 * The class refuses an empty token at construction; an unrecognized
 * prefix is permitted (forward-compatibility for future modes) and
 * surfaced via {@see Auth::isRecognizedPrefix()}.
 */
final class Auth
{
    public const PREFIX_LIVE = 'isa_live_';
    public const PREFIX_TEST = 'isa_test_';

    public const SCHEME_BEARER = 'Bearer';
    public const SCHEME_LICENSE = 'License';
    public const SCHEME_SESSION = 'Session';

    public function __construct(
        public string $token,
        public string $scheme = self::SCHEME_BEARER,
        // Session-mode credentials carry the HMAC signing secret here;
        // null for Bearer / License modes. Previously this field was
        // dropped at construction — the proxy.call boundary now requires
        // it so the surgical fix is to preserve it through Auth.
        public ?string $sessionSecret = null,
        // License-mode signing material. Mutable so activation can adopt a
        // freshly issued key without rebuilding the client.
        public ?string $licenseKey = null,
        public ?string $orderId = null,
        public ?string $email = null,
        public ?string $deviceId = null,
    ) {
        if (trim($this->scheme) === '') {
            throw new InvalidArgumentException('Isa\\Sdk\\Zyins\\Auth refuses an empty scheme');
        }
        if (preg_match('/[\x00-\x1F\x7F\s]/', $this->scheme) === 1) {
            throw new InvalidArgumentException('Isa\\Sdk\\Zyins\\Auth refuses a scheme containing invalid characters');
        }

        if (trim($this->token) === '') {
            throw new InvalidArgumentException('Isa\\Sdk\\Zyins\\Auth refuses an empty token');
        }
        // Reject control characters (incl. CR / LF / tab) anywhere in the
        // token — they would corrupt the Authorization header and have
        // historically been used in header-injection attacks.
        if (preg_match('/[\x00-\x1F\x7F]/', $this->token) === 1) {
            throw new InvalidArgumentException('Isa\\Sdk\\Zyins\\Auth refuses a token containing control characters');
        }
    }

    /**
     * Build a License-mode credential.
     *
     * Production verifies `base64("<licenseKey>:<orderId>:<email>")`. The
     * three-part payload is produced when a license key is known; the legacy
     * two-part payload is kept for callers that only have the keycode.
     */
    public static function license(
        string $keycode,
        string $email,
        ?string $licenseKey = null,
        ?string $orderId = null,
        ?string $deviceId = null,
    ): self {
        if ($keycode === '') {
            throw new InvalidArgumentException('Isa\\Sdk\\Zyins\\Auth::license requires a non-empty keycode');
        }
        if ($email === '') {
            throw new InvalidArgumentException('Isa\\Sdk\\Zyins\\Auth::license requires a non-empty email');
        }
        $order = $orderId ?? $keycode;
        $payload = $licenseKey !== null && $licenseKey !== ''
            ? $licenseKey . ':' . $order . ':' . $email
            : $keycode . ':' . $email;

        return new self(
            token: base64_encode($payload),
            scheme: self::SCHEME_LICENSE,
            licenseKey: $licenseKey,
            orderId: $order,
            email: $email,
            deviceId: $deviceId,
        );
    }

    /** True iff this credential signs license requests. */
    public function isLicense(): bool
    {
        return $this->scheme === self::SCHEME_LICENSE;
    }

    /**
     * Signature headers for a license-mode request, or [] when this
     * credential carries no signing material.
     *
     * @return array<string,string>
     */
    public function licenseHeaders(string $method, string $requestUri, string $body): array
    {
        if (!$this->isLicense() || $this->licenseKey === null || $this->deviceId === null) {
            return [];
        }

        return LicenseSignature::headers(
            licenseKey: $this->licenseKey,
            orderId: $this->orderId ?? '',
            email: $this->email ?? '',
            deviceId: $this->deviceId,
            method: $method,
            requestUri: $requestUri,
            body: $body,
        );
    }

    /**
     * Build a Session-mode credential. The session secret is held by
     * the caller; the signing strategy that consumes it ships in a
     * follow-on PR.
     */
    public static function session(string $sid, string $sessionSecret): self
    {
        $sidIsEmpty = ($sid === '');
        $secretIsEmpty = ($sessionSecret === '');
        if ($sidIsEmpty) {
            throw new InvalidArgumentException('Isa\\Sdk\\Zyins\\Auth::session requires a non-empty session id');
        }
        if ($secretIsEmpty) {
            throw new InvalidArgumentException('Isa\\Sdk\\Zyins\\Auth::session requires a non-empty session secret');
        }
        return new self(
            token: $sid,
            scheme: self::SCHEME_SESSION,
            sessionSecret: $sessionSecret,
        );
    }

    /** True iff this credential is session-mode (proxy.call eligible). */
    public function isSession(): bool
    {
        return $this->scheme === self::SCHEME_SESSION;
    }

    /**
     * Whether the token uses one of the documented bearer prefixes.
     * Useful for surfacing "did you paste the wrong key?" warnings.
     */
    public function isRecognizedPrefix(): bool
    {
        return str_starts_with($this->token, self::PREFIX_LIVE)
            || str_starts_with($this->token, self::PREFIX_TEST);
    }

    public function isLive(): bool
    {
        return str_starts_with($this->token, self::PREFIX_LIVE);
    }

    public function isTest(): bool
    {
        return str_starts_with($this->token, self::PREFIX_TEST);
    }

    public function authorizationHeader(): string
    {
        return $this->scheme . ' ' . $this->token;
    }
}
