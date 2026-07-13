<?php

declare(strict_types=1);

use Capell\FrontendAuthoring\Data\EditableRegionPayloadData;
use Capell\FrontendAuthoring\Enums\EditableRegionInputType;
use Capell\FrontendAuthoring\Support\EditableRegionSigner;
use Illuminate\Support\Facades\Config;
use Symfony\Component\HttpKernel\Exception\HttpException;

function frontendAuthoringSignerPayload(): EditableRegionPayloadData
{
    return new EditableRegionPayloadData(
        model: 'App\\Models\\Translation',
        recordKey: 42,
        field: 'title',
        label: 'Page title',
        type: EditableRegionInputType::Text,
        selector: '#main h1:first-of-type',
        currentUrl: 'https://example.test/about',
        pageUrlId: 7,
        siteId: 1,
        languageId: 1,
        regionKey: 'page.title',
    );
}

function frontendAuthoringSignerEncodeValue(mixed $value): string
{
    return rtrim(strtr(base64_encode(json_encode($value, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
}

/**
 * @param  array<string, mixed>  $envelope
 */
function frontendAuthoringSignerEncodeEnvelope(array $envelope): string
{
    return frontendAuthoringSignerEncodeValue($envelope);
}

it('round-trips a signed payload through encode and decode', function (): void {
    $signer = new EditableRegionSigner;
    $payload = frontendAuthoringSignerPayload();

    $encoded = $signer->encode($payload);

    expect($signer->decode($encoded)->toArray())->toBe($payload->toArray());
});

it('rejects a malformed base64 payload', function (): void {
    $signer = new EditableRegionSigner;

    expect(fn (): EditableRegionPayloadData => $signer->decode('not valid base64 @@@@'))
        ->toThrow(HttpException::class);
});

it('rejects a payload that is not the expected envelope shape', function (): void {
    $signer = new EditableRegionSigner;

    $encoded = frontendAuthoringSignerEncodeValue(['unexpected' => true]);

    expect(fn (): EditableRegionPayloadData => $signer->decode($encoded))
        ->toThrow(HttpException::class);
});

it('rejects encoded payloads that decode to unsupported formats', function (mixed $value): void {
    $signer = new EditableRegionSigner;

    expect(fn (): EditableRegionPayloadData => $signer->decode(frontendAuthoringSignerEncodeValue($value)))
        ->toThrow(HttpException::class);
})->with([
    'null json' => [null],
    'scalar json' => ['payload'],
    'list json' => [['data', 'signature']],
    'non-array data' => [[
        'data' => 'not-an-array',
        'signature' => str_repeat('a', 64),
    ]],
    'missing signature' => [[
        'data' => frontendAuthoringSignerPayload()->toArray(),
    ]],
]);

it('rejects a payload missing required data keys', function (): void {
    $signer = new EditableRegionSigner;

    $incompleteData = ['model' => 'App\\Models\\Translation', 'recordKey' => 1];
    $envelope = [
        'data' => $incompleteData,
        'signature' => hash_hmac('sha256', json_encode($incompleteData, JSON_THROW_ON_ERROR), (string) config('app.key')),
    ];
    $encoded = frontendAuthoringSignerEncodeEnvelope($envelope);

    expect(fn (): EditableRegionPayloadData => $signer->decode($encoded))
        ->toThrow(HttpException::class);
});

it('rejects a payload whose signature does not match the data', function (): void {
    $signer = new EditableRegionSigner;
    $payload = frontendAuthoringSignerPayload();

    $encoded = $signer->encode($payload);

    $decodedEnvelope = frontendAuthoringSignerDecodeEnvelope($encoded);
    $decodedEnvelope['signature'] = str_repeat('0', strlen((string) $decodedEnvelope['signature']));
    $tampered = frontendAuthoringSignerEncodeEnvelope($decodedEnvelope);

    expect(fn (): EditableRegionPayloadData => $signer->decode($tampered))
        ->toThrow(HttpException::class);
});

it('rejects a payload with a truncated signature', function (): void {
    $signer = new EditableRegionSigner;
    $payload = frontendAuthoringSignerPayload();

    $decodedEnvelope = frontendAuthoringSignerDecodeEnvelope($signer->encode($payload));
    $decodedEnvelope['signature'] = substr((string) $decodedEnvelope['signature'], 0, -1);
    $tampered = frontendAuthoringSignerEncodeEnvelope($decodedEnvelope);

    expect(fn (): EditableRegionPayloadData => $signer->decode($tampered))
        ->toThrow(HttpException::class);
});

it('rejects a payload whose data was tampered after signing', function (): void {
    $signer = new EditableRegionSigner;
    $payload = frontendAuthoringSignerPayload();

    $encoded = $signer->encode($payload);

    $decodedEnvelope = frontendAuthoringSignerDecodeEnvelope($encoded);
    $decodedEnvelope['data']['field'] = 'content';
    $tampered = frontendAuthoringSignerEncodeEnvelope($decodedEnvelope);

    expect(fn (): EditableRegionPayloadData => $signer->decode($tampered))
        ->toThrow(HttpException::class);
});

it('uses the decoded Laravel base64 application key for signatures', function (): void {
    Config::set('app.key', 'base64:' . base64_encode(str_repeat('k', 32)));

    $signer = new EditableRegionSigner;
    $payload = frontendAuthoringSignerPayload();
    $encoded = $signer->encode($payload);

    $decodedEnvelope = frontendAuthoringSignerDecodeEnvelope($encoded);

    expect($decodedEnvelope['signature'])
        ->toBe(hash_hmac('sha256', json_encode($payload->toArray(), JSON_THROW_ON_ERROR), str_repeat('k', 32)))
        ->not->toBe(hash_hmac('sha256', json_encode($payload->toArray(), JSON_THROW_ON_ERROR), (string) config('app.key')));
});

it('continues to support plain application keys for signatures', function (): void {
    Config::set('app.key', 'plain-frontend-authoring-key');

    $signer = new EditableRegionSigner;
    $payload = frontendAuthoringSignerPayload();
    $encoded = $signer->encode($payload);

    $decodedEnvelope = frontendAuthoringSignerDecodeEnvelope($encoded);

    expect($decodedEnvelope['signature'])
        ->toBe(hash_hmac('sha256', json_encode($payload->toArray(), JSON_THROW_ON_ERROR), 'plain-frontend-authoring-key'))
        ->and($signer->decode($encoded)->toArray())->toBe($payload->toArray());
});

/** @return array{data: array<string, mixed>, signature: string} */
function frontendAuthoringSignerDecodeEnvelope(string $encoded): array
{
    $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
    $envelope = is_string($decoded) ? json_decode($decoded, true, flags: JSON_THROW_ON_ERROR) : null;

    if (! is_array($envelope) || ! is_array($envelope['data'] ?? null) || ! is_string($envelope['signature'] ?? null)) {
        throw new RuntimeException('Expected a valid editable region envelope.');
    }

    if (array_filter(array_keys($envelope['data']), static fn (mixed $key): bool => ! is_string($key)) !== []) {
        throw new RuntimeException('Expected editable region data keys to be strings.');
    }

    /** @var array<string, mixed> $data */
    $data = $envelope['data'];

    return ['data' => $data, 'signature' => $envelope['signature']];
}
