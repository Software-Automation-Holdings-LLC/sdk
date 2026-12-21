<?php

declare(strict_types=1);

namespace Isa\Sdk\Zyins\Cases;

use InvalidArgumentException;
use Isa\Sdk\Account\CaseCrypto;
use Isa\Sdk\Account\CaseEnvelope;
use Isa\Sdk\Core\UrlPath;
use Isa\Sdk\Zyins\Exception\IsaException;
use Isa\Sdk\Zyins\RequestOptions;
use Isa\Sdk\Zyins\Transport;

/**
 * Default {@see CaseStorage} adapter — the E2EE Phase 2 contract.
 *
 * Put mints a fresh AES-GCM data key, encrypts the payload client-side
 * with `product` bound as additional authenticated data, posts only the
 * opaque envelope (`product`, `ciphertext`, `iv`, `tag`) to
 * `POST /v1/case`, and returns the base64url key as `recallToken`.
 * Get fetches the envelope from `GET /v1/case/{id}` and decrypts it
 * locally with that token. The server never holds key material, so it
 * cannot read a record and cannot hand one back in the clear.
 *
 * Byte-compatible with the TS canon
 * (`packages/ts/src/zyins/cases/ZeroKnowledgeCaseStorage.ts`) through the
 * shared {@see CaseCrypto} envelope that `$isa->account->cases->share()`
 * also uses.
 *
 * Recall returns `null` on `404` (absent / expired — by design no
 * distinction); any other non-2xx surfaces as an {@see IsaException}.
 *
 * HARD RULE — never log the recall token. It is the capability.
 */
final class ZeroKnowledgeCaseStorage implements CaseStorage
{
    private const CASE_PATH = '/v1/case';

    /** Status code that maps to a `null` record on recall. */
    private const HTTP_NOT_FOUND = 404;

    public function __construct(
        private readonly Transport $transport,
        private readonly CaseCrypto $crypto = new CaseCrypto(),
    ) {
    }

    public function put(CaseRecord $record): CaseStoragePutResult
    {
        if ($record->product === '') {
            throw new InvalidArgumentException(
                'ZeroKnowledgeCaseStorage::put: CaseRecord->product must be non-empty',
            );
        }
        if ($record->payload === null) {
            throw new InvalidArgumentException(
                'ZeroKnowledgeCaseStorage::put: CaseRecord->payload must not be null',
            );
        }
        $sealed = $this->crypto->encrypt($record->product, $record->payload);
        $response = $this->transport->post(self::CASE_PATH, [
            'product' => $record->product,
            'ciphertext' => $sealed->envelope->ciphertext,
            'iv' => $sealed->envelope->iv,
            'tag' => $sealed->envelope->tag,
        ]);
        return new CaseStoragePutResult(
            id: self::pickId($response->data),
            recallToken: $sealed->keyFragment,
        );
    }

    public function get(string $id, ?string $recallToken = null): ?CaseRecord
    {
        if ($id === '') {
            throw new InvalidArgumentException(
                'ZeroKnowledgeCaseStorage::get: id must be non-empty',
            );
        }
        if ($recallToken === null || $recallToken === '') {
            throw new InvalidArgumentException(
                'ZeroKnowledgeCaseStorage::get: requires the recallToken returned from put — '
                . 'records are opaque ciphertext without the per-record key',
            );
        }
        $data = $this->fetchCaseBody($id);
        if ($data === null) {
            return null;
        }
        $product = self::stringField($data, 'product');
        $envelope = new CaseEnvelope(
            ciphertext: self::stringField($data, 'ciphertext'),
            iv: self::stringField($data, 'iv'),
            tag: self::stringField($data, 'tag'),
        );
        return new CaseRecord(
            product: $product,
            payload: $this->crypto->decrypt($product, $envelope, $recallToken),
        );
    }

    /**
     * @return array<int|string,mixed>|null `null` when the case is absent.
     */
    private function fetchCaseBody(string $id): ?array
    {
        $path = self::CASE_PATH . '/' . UrlPath::segment($id);
        // `sendRaw` bypasses the 4xx/5xx exception funnel so a 404 can
        // map cleanly to `null`; any other non-2xx is re-thrown through
        // the shared mapping.
        $raw = $this->transport->sendRaw('GET', $path, null, RequestOptions::default());
        if ($raw->status === self::HTTP_NOT_FOUND) {
            return null;
        }
        if ($raw->status < 200 || $raw->status >= 300) {
            throw Transport::exceptionFromRaw($raw);
        }
        try {
            /** @var mixed $decoded */
            $decoded = json_decode($raw->body, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new IsaException(
                message: 'ZeroKnowledgeCaseStorage::get: response body is not valid JSON: ' . $e->getMessage(),
                errorCode: 'invalid_response',
                previous: $e,
            );
        }
        if (! is_array($decoded)) {
            throw self::invalidResponse('response body is not a case envelope');
        }
        return is_array($decoded['data'] ?? null) ? $decoded['data'] : $decoded;
    }

    /**
     * @param array<int|string,mixed> $data
     */
    private static function pickId(array $data): string
    {
        // Server envelope places the case id under `hash` (legacy) or
        // `id`; honor either so this adapter survives the eventual
        // /v1/case rename without a wire-format flag day.
        $id = $data['id'] ?? $data['hash'] ?? null;
        if (! is_string($id) || $id === '') {
            throw new IsaException(
                message: 'ZeroKnowledgeCaseStorage::put: response missing case id',
                errorCode: 'invalid_response',
            );
        }
        return $id;
    }

    /**
     * @param array<int|string,mixed> $data
     */
    private static function stringField(array $data, string $field): string
    {
        $value = $data[$field] ?? null;
        if (! is_string($value) || $value === '') {
            throw self::invalidResponse("case envelope missing {$field}");
        }
        return $value;
    }

    private static function invalidResponse(string $reason): IsaException
    {
        return new IsaException(
            message: 'ZeroKnowledgeCaseStorage::get: ' . $reason,
            errorCode: 'invalid_response',
        );
    }
}
