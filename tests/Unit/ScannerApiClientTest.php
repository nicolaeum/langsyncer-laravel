<?php

use Headwires\TranslatorClient\Services\ScannerApiClient;
use Headwires\TranslatorClient\Services\ScannerPlanException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(function () {
    config()->set('translator-internal.scanner.chunk_size', 2);
    Sleep::fake();
});

function rawCandidate(int $n): array
{
    return ['text' => "Save changes {$n}", 'file' => 'resources/views/edit.blade.php', 'line' => $n];
}

function processRawResponse(array $texts, bool $access = true): array
{
    return [
        'has_scanner_access' => $access,
        'preview_limit' => $access ? null : 3,
        'processed' => array_map(fn (string $text): array => ['text' => $text, 'key' => 'edit.buttons.save', 'confidence' => 90], $texts),
        'skipped' => [],
        'stats' => ['total' => count($texts), 'processed' => count($texts), 'skipped' => 0, 'high_confidence' => count($texts), 'medium_confidence' => 0, 'low_confidence' => 0],
    ];
}

test('process-raw sends a scan in batches and merges the answers', function () {
    Http::fakeSequence()
        ->push(processRawResponse(['Save changes 1', 'Save changes 2']))
        ->push(processRawResponse(['Save changes 3']));

    $result = (new ScannerApiClient('https://api.test', 'key'))->processRaw([rawCandidate(1), rawCandidate(2), rawCandidate(3)]);

    expect($result['has_scanner_access'])->toBeTrue()
        ->and(array_column($result['processed'], 'text'))->toBe(['Save changes 1', 'Save changes 2', 'Save changes 3'])
        ->and($result['stats']['total'])->toBe(3);

    Http::assertSentCount(2);
});

test('without the scanner in the plan, only the first batch is sent', function () {
    Http::fakeSequence()->push(processRawResponse(['Save changes 1'], access: false));

    $result = (new ScannerApiClient('https://api.test', 'key'))->processRaw([rawCandidate(1), rawCandidate(2), rawCandidate(3)]);

    expect($result['has_scanner_access'])->toBeFalse()
        ->and($result['processed'])->toHaveCount(1);

    Http::assertSentCount(1);
});

test('a rate-limited batch waits for Retry-After and is sent again', function () {
    Http::fakeSequence()
        ->push(['message' => 'Too Many Attempts.'], 429, ['Retry-After' => '7'])
        ->push(processRawResponse(['Save changes 1']));

    $result = (new ScannerApiClient('https://api.test', 'key'))->processRaw([rawCandidate(1)]);

    expect($result['processed'])->toHaveCount(1);
    Sleep::assertSlept(fn ($duration): bool => $duration->totalSeconds === 7.0);
    Http::assertSentCount(2);
});

test('a batch that keeps failing stops the scan with the server error', function () {
    Http::fake(['*' => Http::response(['message' => 'Server Error'], 500)]);

    expect(fn () => (new ScannerApiClient('https://api.test', 'key'))->processRaw([rawCandidate(1)]))
        ->toThrow(RuntimeException::class);

    Http::assertSentCount(3);
});

test('storing without the scanner in the plan says so', function () {
    Http::fake(['*' => Http::response(['error' => 'scanner_not_in_plan', 'message' => 'Not in plan'], 403)]);

    expect(fn () => (new ScannerApiClient('https://api.test', 'key'))->analyzeAndStore([rawCandidate(1) + ['key' => 'edit.buttons.save']]))
        ->toThrow(ScannerPlanException::class);
});

test('storing sends batches and adds up what was created and skipped', function () {
    Http::fakeSequence()
        ->push(['processed' => 2, 'created' => 2, 'skipped' => 0])
        ->push(['processed' => 1, 'created' => 0, 'skipped' => 1]);

    $candidates = array_map(fn (int $n): array => rawCandidate($n) + ['key' => "edit.buttons.save_{$n}"], [1, 2, 3]);

    $result = (new ScannerApiClient('https://api.test', 'key'))->analyzeAndStore($candidates);

    expect($result)->toMatchArray(['processed' => 3, 'created' => 2, 'skipped' => 1]);

    Http::assertSent(fn (Request $request): bool => count($request['candidates']) <= 2);
});

test('a key no project has says the key is not valid for that server and names it', function () {
    Http::fake(['*' => Http::response(['error' => 'Project not found'], 404)]);

    expect(fn () => (new ScannerApiClient('https://staging.langsyncer.test', 'wrong-key'))->processRaw([rawCandidate(1)]))
        ->toThrow(RuntimeException::class, 'The API key is not valid for https://staging.langsyncer.test');
});

test('a rejected key says the key is not valid for that server', function () {
    Http::fake(['*' => Http::response(['error' => 'Invalid API key'], 401)]);

    expect(fn () => (new ScannerApiClient('https://api.test/', 'wrong-key'))->getPendingApply())
        ->toThrow(RuntimeException::class, 'The API key is not valid for https://api.test.');
});

test('a 404 that is not about the project points at the API URL instead', function () {
    Http::fake(['*' => Http::response(['message' => 'Not Found'], 404)]);

    expect(fn () => (new ScannerApiClient('https://example.test', 'key'))->processRaw([rawCandidate(1)]))
        ->toThrow(RuntimeException::class, 'https://example.test answered 404 Not Found to the scanner API');
});
