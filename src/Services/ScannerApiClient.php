<?php

namespace Headwires\TranslatorClient\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Talks to the LangSyncer scanner API.
 *
 * The package finds the strings; the server decides which ones are worth
 * translating, their keys, placeholders and confidence, and whether the
 * account's plan includes the scanner at all. Large scans travel in batches
 * below the server's per-request limit.
 */
class ScannerApiClient
{
    public const VERSION = '2.0.0';

    /** Attempts per request when the server is rate limiting or failing. */
    private const ATTEMPTS = 3;

    private string $baseUrl;

    private string $apiKey;

    private int $timeout;

    private int $chunkSize;

    public function __construct(?string $baseUrl = null, ?string $apiKey = null)
    {
        $this->baseUrl = rtrim($baseUrl ?? config('translator-internal.api_url', ''), '/');
        $this->apiKey = $apiKey ?? '';
        $this->timeout = (int) config('translator-internal.scanner.api_timeout', 300);
        $this->chunkSize = max(1, (int) config('translator-internal.scanner.chunk_size', 250));

        if (empty($this->apiKey)) {
            throw new \RuntimeException(
                'Translator API key not configured. Provide api_key or set CLI_TRANSLATOR_API_KEY in your .env file.'
            );
        }
    }

    /**
     * Have the server filter the raw candidates and give each one its key,
     * value with placeholders and confidence.
     *
     * Without the scanner in the plan the server answers a short preview; only
     * the first batch is sent then, since the rest would be cut anyway.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array{has_scanner_access: bool, preview_limit: ?int, processed: array, skipped: array, stats: array<string, int>}
     */
    public function processRaw(array $candidates): array
    {
        $result = [
            'has_scanner_access' => true,
            'preview_limit' => null,
            'processed' => [],
            'skipped' => [],
            'stats' => [],
        ];

        foreach (array_chunk($candidates, $this->chunkSize) as $chunk) {
            $data = $this->post('/api/scanner/process-raw', [
                'project_id' => $this->apiKey,
                'candidates' => $chunk,
            ]);

            $result['processed'] = array_merge($result['processed'], $data['processed'] ?? []);
            $result['skipped'] = array_merge($result['skipped'], $data['skipped'] ?? []);

            foreach ($data['stats'] ?? [] as $stat => $count) {
                $result['stats'][$stat] = ($result['stats'][$stat] ?? 0) + (int) $count;
            }

            if (! ($data['has_scanner_access'] ?? false)) {
                $result['has_scanner_access'] = false;
                $result['preview_limit'] = $data['preview_limit'] ?? null;

                break;
            }
        }

        return $result;
    }

    /**
     * Store candidates that already have their keys, for review.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array{processed: int, created: int, skipped: int}
     */
    public function analyzeAndStore(array $candidates): array
    {
        $totals = ['processed' => 0, 'created' => 0, 'skipped' => 0];

        foreach (array_chunk($candidates, $this->chunkSize) as $chunk) {
            $data = $this->post('/api/scanner/analyze-and-store', [
                'project_id' => $this->apiKey,
                'candidates' => $chunk,
                'metadata' => $this->metadata(),
            ]);

            foreach ($totals as $field => $count) {
                $totals[$field] = $count + (int) ($data[$field] ?? 0);
            }
        }

        return $totals;
    }

    /**
     * Have the server rename the candidates' keys with AI, and store them.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array{processed: int, created: int, skipped: int, ai_enhanced: int, quota_used: int, quota_remaining: ?int}
     */
    public function analyzeWithAI(array $candidates): array
    {
        $totals = ['processed' => 0, 'created' => 0, 'skipped' => 0, 'ai_enhanced' => 0, 'quota_used' => 0, 'quota_remaining' => null];

        foreach (array_chunk($candidates, $this->chunkSize) as $chunk) {
            $data = $this->post('/api/scanner/analyze-ai', [
                'project_id' => $this->apiKey,
                'candidates' => $chunk,
                'metadata' => $this->metadata(),
            ]);

            foreach (['processed', 'created', 'skipped', 'ai_enhanced', 'quota_used'] as $field) {
                $totals[$field] += (int) ($data[$field] ?? 0);
            }

            $totals['quota_remaining'] = $data['quota_remaining'] ?? $totals['quota_remaining'];
        }

        return $totals;
    }

    /**
     * Estimate AI quota consumption before analysis.
     *
     * @return array<string, mixed>
     */
    public function estimateQuota(int $candidateCount): array
    {
        return $this->post('/api/scanner/estimate-quota', [
            'project_id' => $this->apiKey,
            'candidate_count' => $candidateCount,
        ]);
    }

    /**
     * Approved changes waiting to be written into the source files.
     *
     * @return array<string, mixed>
     */
    public function getPendingApply(): array
    {
        return $this->decode($this->send(fn (): Response => $this->client()->get('/api/scanner/pending-apply', [
            'project_id' => $this->apiKey,
        ])));
    }

    /**
     * Tell the server which changes were written into the source files.
     *
     * @param  array<int, string>  $reviewIds
     * @return array<string, mixed>
     */
    public function markApplied(array $reviewIds): array
    {
        return $this->post('/api/scanner/mark-applied', [
            'project_id' => $this->apiKey,
            'review_ids' => $reviewIds,
            'applied_by' => gethostname() ?: 'unknown',
        ]);
    }

    /**
     * Test API connection.
     *
     * @return array{success: bool, status: int, message: string}
     */
    public function testConnection(): array
    {
        try {
            $response = $this->client()->get('/api/scanner/ping');

            return [
                'success' => $response->successful(),
                'status' => $response->status(),
                'message' => $response->json('message', 'Connected'),
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'status' => 0,
                'message' => $e->getMessage(),
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function post(string $path, array $payload): array
    {
        return $this->decode($this->send(fn (): Response => $this->client()->post($path, $payload)));
    }

    /**
     * Send a request, trying again while the server is rate limiting or
     * failing: waits for Retry-After when the server gives one, a growing
     * pause otherwise.
     *
     * @param  callable(): Response  $request
     */
    private function send(callable $request): Response
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $request();
            } catch (ConnectionException $exception) {
                if ($attempt >= self::ATTEMPTS) {
                    throw new \RuntimeException('Could not reach LangSyncer: '.$exception->getMessage(), previous: $exception);
                }

                Sleep::for($attempt * 2)->seconds();

                continue;
            }

            $retryable = $response->status() === 429 || $response->serverError();

            if (! $retryable || $attempt >= self::ATTEMPTS) {
                return $response;
            }

            $retryAfter = (int) $response->header('Retry-After');

            Sleep::for($retryAfter > 0 ? $retryAfter : $attempt * 2)->seconds();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        if (! $response->successful()) {
            $this->handleError($response);
        }

        return $response->json() ?? [];
    }

    private function client(): PendingRequest
    {
        $client = Http::baseUrl($this->baseUrl)
            ->withHeaders([
                'X-API-Key' => $this->apiKey,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->timeout($this->timeout);

        // Local development servers use self-signed certificates.
        if ($this->isLocalDevelopment()) {
            $client = $client->withoutVerifying();
        }

        return $client;
    }

    private function isLocalDevelopment(): bool
    {
        $host = (string) parse_url($this->baseUrl, PHP_URL_HOST);

        return $host === 'localhost'
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.localhost');
    }

    /**
     * @return array<string, string>
     */
    private function metadata(): array
    {
        return [
            'source' => 'blade_scanner',
            'timestamp' => now()->toIso8601String(),
            'client_version' => self::VERSION,
        ];
    }

    /**
     * @throws ScannerPlanException when the account's plan does not include the scanner
     * @throws \RuntimeException for any other error
     */
    private function handleError(Response $response): never
    {
        $status = $response->status();
        $body = $response->json() ?? [];

        if ($status === 403 && ($body['error'] ?? null) === 'scanner_not_in_plan') {
            throw new ScannerPlanException(
                'The Code Scanner is not included in your plan. Upgrade it in your LangSyncer subscription settings.'
            );
        }

        // LangSyncer answers 404 "Project not found" when no project has the
        // key: the key is wrong, or it belongs to another LangSyncer server.
        if ($status === 401 || ($status === 404 && ($body['error'] ?? null) === 'Project not found')) {
            throw new \RuntimeException(
                "The API key is not valid for {$this->baseUrl}. Check CLI_TRANSLATOR_API_KEY, "
                .'and that CLI_TRANSLATOR_API_URL points to the LangSyncer server the key was created on.'
            );
        }

        if (in_array($status, [400, 422]) && isset($body['errors'])) {
            $errors = collect($body['errors'])->flatten()->implode(', ');

            throw new \RuntimeException("Validation error: {$errors}");
        }

        $message = match ($status) {
            400 => 'Bad request: '.($body['message'] ?? json_encode($body)),
            403 => 'Access denied. Your API key may not have permission for this operation.',
            404 => "{$this->baseUrl} answered 404 Not Found to the scanner API. Check that CLI_TRANSLATOR_API_URL points to a LangSyncer server.",
            422 => 'Validation error: '.($body['message'] ?? 'Invalid data provided.'),
            429 => 'Rate limit exceeded. Please wait before making more requests.',
            500 => 'Server error. Please try again later.',
            default => $body['message'] ?? "API request failed with status {$status}",
        };

        throw new \RuntimeException($message);
    }
}
