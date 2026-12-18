<?php

namespace App\Services\Ml;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Talks to the tidebox-ml service (ml/, docs/ml.md) over HTTP with the
 * shared token.
 *
 * Every ML feature asks configured() first: an empty TIDEBOX_ML_URL turns
 * them all off. A small circuit breaker keeps a stopped service from
 * slowing the app down: after FAILURES_TO_REST failed calls in a row the
 * client rests for REST_SECONDS and reports the service as resting, then
 * tries again.
 */
class MlClient
{
    /** The service API version this client speaks. */
    public const API_VERSION = 1;

    public const FAILURES_TO_REST = 3;

    public const REST_SECONDS = 300;

    private const INFO_KEY = 'cloudspace:ml:info';

    private const BREAKER_KEY = 'cloudspace:ml:breaker';

    public function configured(): bool
    {
        return filled(config('tidebox.ml.url')) && filled(config('tidebox.ml.token'));
    }

    /** Whether calls are being held back after repeated failures. */
    public function resting(): bool
    {
        $breaker = Cache::get(self::BREAKER_KEY);

        return is_array($breaker) && ($breaker['until'] ?? 0) > time();
    }

    /**
     * The service's state, for the settings page and the doctor:
     * {state: disabled|ok|unreachable|unauthorized|incompatible|resting,
     *  info: the /v1/info answer or null, error: a short reason or null}.
     *
     * @return array{state: string, info: array<string, mixed>|null, error: string|null}
     */
    public function status(bool $fresh = false): array
    {
        if (! $this->configured()) {
            return ['state' => 'disabled', 'info' => null, 'error' => null];
        }

        if ($fresh) {
            Cache::forget(self::INFO_KEY);
            Cache::forget(self::BREAKER_KEY);
        } elseif ($this->resting()) {
            return ['state' => 'resting', 'info' => null, 'error' => null];
        }

        try {
            $info = $this->info();
        } catch (MlUnavailable $e) {
            return [
                'state' => $e->getCode() === 401 ? 'unauthorized' : 'unreachable',
                'info' => null,
                'error' => $e->getMessage(),
            ];
        }

        if ((int) ($info['api_version'] ?? 0) !== self::API_VERSION) {
            return ['state' => 'incompatible', 'info' => $info, 'error' => null];
        }

        return ['state' => 'ok', 'info' => $info, 'error' => null];
    }

    /**
     * GET /v1/info, kept for a minute.
     *
     * @return array<string, mixed>
     */
    public function info(): array
    {
        $cached = Cache::get(self::INFO_KEY);

        if (is_array($cached)) {
            return $cached;
        }

        $response = $this->call(fn (PendingRequest $http) => $http->timeout(5)->get('/v1/info'));
        $info = (array) $response->json();
        Cache::put(self::INFO_KEY, $info, 60);

        return $info;
    }

    /**
     * Tasks the service can run now (state "available" in /v1/info).
     *
     * @return list<string>
     */
    public function availableTasks(): array
    {
        $status = $this->status();

        if ($status['state'] !== 'ok') {
            return [];
        }

        $tasks = [];

        foreach ((array) ($status['info']['tasks'] ?? []) as $task) {
            if (($task['state'] ?? null) === 'available' && MlTasks::valid((string) ($task['key'] ?? ''))) {
                $tasks[] = (string) $task['key'];
            }
        }

        return $tasks;
    }

    /**
     * POST /v1/analyze: the picture and the tasks wanted. Returns
     * {width, height, results: {task: ...}, skipped: {task: state}}.
     *
     * @param  list<string>  $tasks
     * @return array{width: int, height: int, results: array<string, mixed>, skipped: array<string, string>}
     *
     * @throws MlUnavailable when the service cannot be used
     * @throws MlRejected when it refused this picture
     */
    public function analyze(string $bytes, string $filename, array $tasks): array
    {
        $response = $this->call(fn (PendingRequest $http) => $http
            ->attach('image', $bytes, $filename)
            ->post('/v1/analyze', ['tasks' => implode(',', $tasks)]), rejectable: true);

        $body = (array) $response->json();

        return [
            'width' => (int) ($body['width'] ?? 0),
            'height' => (int) ($body['height'] ?? 0),
            'results' => (array) ($body['results'] ?? []),
            'skipped' => array_map('strval', (array) ($body['skipped'] ?? [])),
        ];
    }

    /**
     * The vector of a search text, in the same space as the "clip" picture
     * vectors: {model, vector}. Short timeout: someone is waiting.
     *
     * @return array{model: string, vector: list<float>}
     *
     * @throws MlUnavailable when the service cannot be used
     */
    public function embedText(string $text): array
    {
        $response = $this->call(fn (PendingRequest $http) => $http
            ->timeout(15)
            ->post('/v1/text-embed', ['text' => $text]));

        $vector = array_map('floatval', (array) $response->json('vector'));

        if ($vector === []) {
            throw new MlUnavailable('The ML service sent no vector.');
        }

        return ['model' => (string) $response->json('model'), 'vector' => $vector];
    }

    /**
     * Runs one call through the breaker. 4xx answers about the picture
     * (when $rejectable) become MlRejected and do not count as failures;
     * everything else that is not a 2xx is a failure.
     *
     * @param  callable(PendingRequest): Response  $send
     */
    private function call(callable $send, bool $rejectable = false): Response
    {
        if (! $this->configured()) {
            throw new MlUnavailable('The ML service is not configured.');
        }

        if ($this->resting()) {
            throw new MlUnavailable('The ML service is resting after repeated failures.');
        }

        $http = Http::baseUrl((string) config('tidebox.ml.url'))
            ->withToken((string) config('tidebox.ml.token'))
            ->acceptJson()
            ->connectTimeout(3)
            ->timeout(max(5, (int) config('tidebox.ml.timeout', 60)));

        try {
            $response = $send($http);
        } catch (ConnectionException $e) {
            $this->failure();

            throw new MlUnavailable('The ML service cannot be reached.', 0, $e);
        } catch (Throwable $e) {
            $this->failure();

            throw new MlUnavailable('The ML service call failed: '.$e->getMessage(), 0, $e);
        }

        if ($response->successful()) {
            Cache::forget(self::BREAKER_KEY);

            return $response;
        }

        $code = (string) ($response->json('code') ?? '');

        if ($response->status() === 401) {
            $this->failure();

            throw new MlUnavailable('The ML service refused the token.', 401);
        }

        if ($rejectable && in_array($response->status(), [413, 422], true) && $code !== 'unknown_task') {
            throw new MlRejected($code ?: 'rejected', (string) ($response->json('message') ?? 'The picture was refused.'));
        }

        $this->failure();

        throw new MlUnavailable('The ML service answered '.$response->status().($code !== '' ? " ({$code})" : '').'.', $response->status());
    }

    private function failure(): void
    {
        $breaker = Cache::get(self::BREAKER_KEY);
        $failures = (is_array($breaker) ? (int) ($breaker['failures'] ?? 0) : 0) + 1;

        Cache::put(self::BREAKER_KEY, [
            'failures' => $failures,
            'until' => $failures >= self::FAILURES_TO_REST ? time() + self::REST_SECONDS : 0,
        ], self::REST_SECONDS * 2);
    }
}
