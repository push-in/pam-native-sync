<?php

declare(strict_types=1);

namespace Pam\Native\Sync\Transport;

use Closure;
use JsonException;
use Pam\Native\Http\Http;
use Pam\Native\Http\HttpResponse;
use Pam\Native\Sync\Contracts\SyncTransport;
use Pam\Native\Sync\RemoteChange;
use Pam\Native\Sync\SyncOperation;
use Pam\Native\Sync\SyncOperationKind;
use Pam\Native\Sync\SyncOutcomeStatus;
use Pam\Native\Sync\SyncPullResult;
use Pam\Native\Sync\SyncPushResult;
use Throwable;

/**
 * Protocol-only HTTP adapter. It works with Laravel, PAM HTTP, or any server
 * that implements the documented JSON contract and has no server dependency.
 */
final readonly class HttpSyncTransport implements SyncTransport
{
    /** @param Closure():?string $tokenProvider */
    public function __construct(
        private string $endpoint,
        private string $clientIdentifier,
        private Closure $tokenProvider,
        private int $timeoutMs = 30_000,
    ) {
        if ($endpoint === '' || $clientIdentifier === '' || $timeoutMs < 1) {
            throw new \InvalidArgumentException('Sync transport configuration is invalid.');
        }
    }

    public function push(array $operations, Closure $complete): void
    {
        $payload = array_map(
            static fn (SyncOperation $operation): array => $operation->jsonSerialize(),
            $operations,
        );

        $this->request($payload, '', 1, static function (?array $data, ?string $error) use ($complete): void {
            if ($error !== null) {
                $complete(new SyncPushResult([], [], 0, $error));

                return;
            }

            $acknowledged = [];
            $rejected = [];
            $conflicts = 0;

            foreach ((array) ($data['outcomes'] ?? []) as $outcome) {
                if (!is_array($outcome)) {
                    continue;
                }
                $identifier = (string) ($outcome['id'] ?? '');
                $status = SyncOutcomeStatus::tryFrom((int) ($outcome['status'] ?? 0));
                if ($identifier === '' || $status === null) {
                    continue;
                }
                if ($status === SyncOutcomeStatus::Applied) {
                    $acknowledged[] = $identifier;
                } elseif ($status === SyncOutcomeStatus::Conflict) {
                    $acknowledged[] = $identifier;
                    ++$conflicts;
                } elseif ($status === SyncOutcomeStatus::Rejected) {
                    $rejected[$identifier] = (string) ($outcome['message'] ?? 'Rejected by sync server.');
                }
            }

            $complete(new SyncPushResult($acknowledged, $rejected, $conflicts));
        });
    }

    public function pull(string $cursor, int $limit, Closure $complete): void
    {
        $this->request([], $cursor, $limit, static function (?array $data, ?string $error, bool $cursorRejected = false) use ($complete, $cursor): void {
            if ($error !== null) {
                $complete(new SyncPullResult($cursor, [], false, $error, $cursorRejected));

                return;
            }

            // Only the decoding is guarded: what $complete runs (the store,
            // the resolver, the application's report callback) is not a
            // server error, so its exception goes on to the caller.
            try {
                $result = new SyncPullResult(
                    (string) ($data['cursor'] ?? ''),
                    array_map(
                        static fn (array $change): RemoteChange => new RemoteChange(
                            (string) $change['collection'],
                            (string) $change['recordId'],
                            SyncOperationKind::from((int) $change['kind']),
                            (array) $change['payload'],
                            (int) $change['version'],
                            (int) $change['serverTimestampMillis'],
                        ),
                        (array) ($data['changes'] ?? []),
                    ),
                    (bool) ($data['hasMore'] ?? false),
                );
            } catch (Throwable $exception) {
                $result = new SyncPullResult(
                    $cursor,
                    [],
                    false,
                    'Invalid sync response: '.$exception->getMessage(),
                );
            }
            $complete($result);
        });
    }

    /**
     * @param list<array<string, mixed>> $operations
     * @param Closure(?array<string, mixed>, ?string, bool):void $complete
     */
    private function request(
        array $operations,
        string $cursor,
        int $limit,
        Closure $complete,
    ): void {
        $token = ($this->tokenProvider)();
        $headers = [];
        if (is_string($token) && $token !== '') {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        Http::json(
            'POST',
            $this->endpoint,
            [
                'clientId' => $this->clientIdentifier,
                'cursor' => $cursor === '' ? null : $cursor,
                'limit' => $limit,
                'operations' => $operations,
            ],
            static function (HttpResponse $response) use ($complete): void {
                if (!$response->successful()) {
                    $message = $response->transportFailed()
                        ? $response->error
                        : "Sync server returned HTTP {$response->statusCode}.";
                    $complete(null, $message, self::cursorRejected($response));

                    return;
                }

                try {
                    $data = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
                    if (!is_array($data)) {
                        throw new JsonException('Expected a JSON object.');
                    }
                    $complete($data, null, false);
                } catch (JsonException $exception) {
                    $complete(null, 'Invalid sync JSON: '.$exception->getMessage(), false);
                }
            },
            $headers,
            $this->timeoutMs,
        );
    }

    /**
     * A validation error on the cursor field (HTTP 422, as Laravel and
     * pam-native-sync-laravel answer) means the cursor is unusable.
     */
    private static function cursorRejected(HttpResponse $response): bool
    {
        if ($response->statusCode !== 422) {
            return false;
        }
        try {
            $data = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        return is_array($data)
            && is_array($data['errors'] ?? null)
            && array_key_exists('cursor', $data['errors']);
    }
}
