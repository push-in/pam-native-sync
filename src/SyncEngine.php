<?php

declare(strict_types=1);

namespace Pam\Native\Sync;

use Closure;
use LogicException;
use Pam\Native\Sync\Contracts\ConflictResolver;
use Pam\Native\Sync\Contracts\ReportsStoreFailures;
use Pam\Native\Sync\Contracts\SyncStore;
use Pam\Native\Sync\Contracts\SyncTransport;
use Throwable;

final class SyncEngine
{
    private bool $running = false;

    public function __construct(
        private readonly SyncStore $store,
        private readonly SyncTransport $transport,
        private readonly ConflictResolver $resolver = new PolicyConflictResolver(),
        private readonly int $batchSize = 100,
        private readonly int $maxAttempts = 8,
        private readonly int $maxPullPages = 100,
    ) {
        if ($batchSize < 1 || $batchSize > 1_000
            || $maxAttempts < 1 || $maxAttempts > 100
            || $maxPullPages < 1 || $maxPullPages > 10_000) {
            throw new LogicException('Invalid sync engine limits.');
        }
    }

    /** @param array<string, mixed> $payload @param Closure(SyncOperation): void $complete */
    public function upsert(
        string $collection,
        string $recordIdentifier,
        array $payload,
        int $baseVersion,
        Closure $complete,
    ): void {
        $this->enqueue(
            $collection,
            $recordIdentifier,
            SyncOperationKind::Upsert,
            $payload,
            $baseVersion,
            $complete,
        );
    }

    /** @param Closure(SyncOperation): void $complete */
    public function delete(
        string $collection,
        string $recordIdentifier,
        int $baseVersion,
        Closure $complete,
    ): void {
        $this->enqueue(
            $collection,
            $recordIdentifier,
            SyncOperationKind::Delete,
            [],
            $baseVersion,
            $complete,
        );
    }

    /** @param Closure(SyncRunReport): void $complete */
    public function synchronize(Closure $complete): void
    {
        if ($this->running) {
            throw new LogicException('A synchronization run is already active.');
        }
        $this->running = true;
        $store = $this->bindFailures(
            fn (Throwable $error) => $this->fail($complete, 'Sync store failed: '.$error->getMessage()),
        );

        try {
            $store->initialize(function () use ($store, $complete): void {
                $store->pending($this->batchSize, function (array $pending) use ($store, $complete): void {
                    $this->transport->push($pending, function (SyncPushResult $push) use ($store, $pending, $complete): void {
                        if ($push->error !== null) {
                            $this->fail($complete, $push->error);

                            return;
                        }
                        $store->acknowledge($push->acknowledged, function () use ($store, $push, $pending, $complete): void {
                            $store->reject($push->rejected, $this->maxAttempts, function () use ($store, $push, $pending, $complete): void {
                                $store->cursor(function (string $cursor) use ($store, $push, $pending, $complete): void {
                                    $this->pullPages(
                                        $store,
                                        $cursor,
                                        0,
                                        0,
                                        function (
                                            string $next,
                                            int $pulled,
                                            int $conflicts,
                                            ?string $error,
                                        ) use ($push, $pending, $complete): void {
                                            if ($error !== null) {
                                                $this->fail($complete, $error);

                                                return;
                                            }
                                            $this->running = false;
                                            $complete(new SyncRunReport(
                                                $push->rejected === []
                                                    ? SyncRunState::Succeeded
                                                    : SyncRunState::Partial,
                                                count($push->acknowledged),
                                                $pulled,
                                                $conflicts + $push->conflicts,
                                                $next,
                                            ));
                                        },
                                    );
                                });
                            });
                        });
                    });
                });
            });
        } catch (Throwable $error) {
            $this->fail($complete, $error->getMessage());
        }
    }

    /**
     * Forgets everything the signed-in account left on this device: pending
     * operations, replicated records and cursors. Call it before another
     * account signs in, otherwise its first run pushes the previous account's
     * pending operations with the new token and resumes from the previous
     * account's cursor. Pending operations are discarded, not sent; call
     * synchronize() first if they must reach the server.
     *
     * When the store fails (a full disk, a locked database), nothing is
     * signed out: $complete is not called, the engine stays usable and the
     * error goes to $failed, or is thrown to App::onError() without it.
     *
     * @param Closure(): void $complete
     * @param (Closure(Throwable): void)|null $failed
     */
    public function signOut(Closure $complete, ?Closure $failed = null): void
    {
        if ($this->running) {
            throw new LogicException(
                'A synchronization run is active; wait for its report before signing out.',
            );
        }
        $this->running = true;
        $store = $this->bindFailures(function (Throwable $error) use ($failed): void {
            $this->running = false;
            if ($failed === null) {
                throw $error;
            }
            $failed($error);
        });

        try {
            $store->initialize(function () use ($store, $complete): void {
                $store->clear(function () use ($complete): void {
                    $this->running = false;
                    $complete();
                });
            });
        } catch (Throwable $error) {
            $this->running = false;

            throw $error;
        }
    }

    /** @param Closure(string, int, int, ?string): void $complete */
    private function pullPages(
        SyncStore $store,
        string $cursor,
        int $page,
        int $total,
        Closure $complete,
    ): void {
        $this->transport->pull(
            $cursor,
            $this->batchSize,
            function (SyncPullResult $result) use ($store, $cursor, $page, $total, $complete): void {
                if ($result->error !== null) {
                    // The stored cursor was refused (tampered, expired or
                    // issued to another account): pull the whole feed once.
                    // The outbox is untouched and an empty cursor cannot be
                    // refused again, so this never loops.
                    if ($result->cursorRejected && $page === 0 && $cursor !== '') {
                        $this->pullPages($store, '', 0, $total, $complete);

                        return;
                    }
                    $complete($cursor, $total, 0, $result->error);

                    return;
                }
                $store->apply(
                    $result->changes,
                    $result->cursor,
                    $this->resolver,
                    function (int $conflicts) use ($store, $result, $page, $total, $complete): void {
                        $nextTotal = $total + count($result->changes);
                        if ($result->hasMore) {
                            if ($page + 1 >= $this->maxPullPages) {
                                $complete(
                                    $result->cursor,
                                    $nextTotal,
                                    $conflicts,
                                    "Sync pull exceeded {$this->maxPullPages} pages; resume from the committed cursor.",
                                );

                                return;
                            }
                            $this->pullPages(
                                $store,
                                $result->cursor,
                                $page + 1,
                                $nextTotal,
                                static function (
                                    string $cursor,
                                    int $pulled,
                                    int $nestedConflicts,
                                    ?string $error,
                                ) use ($complete, $conflicts): void {
                                    $complete(
                                        $cursor,
                                        $pulled,
                                        $conflicts + $nestedConflicts,
                                        $error,
                                    );
                                },
                            );

                            return;
                        }
                        $complete($result->cursor, $nextTotal, $conflicts, null);
                    },
                );
            },
        );
    }

    /**
     * The store for one run or sign-out: a store that reports failures hands
     * them to $failed, so a failed operation finishes the run instead of
     * leaving it active forever.
     *
     * @param Closure(Throwable): void $failed
     */
    private function bindFailures(Closure $failed): SyncStore
    {
        return $this->store instanceof ReportsStoreFailures
            ? $this->store->withFailureHandler($failed)
            : $this->store;
    }

    /** @param Closure(SyncRunReport): void $complete */
    private function fail(Closure $complete, string $message): void
    {
        $this->running = false;
        $complete(new SyncRunReport(SyncRunState::Failed, 0, 0, 0, '', $message));
    }

    /** @param array<string, mixed> $payload @param Closure(SyncOperation): void $complete */
    private function enqueue(
        string $collection,
        string $recordIdentifier,
        SyncOperationKind $kind,
        array $payload,
        int $baseVersion,
        Closure $complete,
    ): void {
        $operation = new SyncOperation(
            bin2hex(random_bytes(16)),
            $collection,
            $recordIdentifier,
            $kind,
            $payload,
            $baseVersion,
            (int) floor(microtime(true) * 1_000),
        );
        $this->store->initialize(
            fn () => $this->store->enqueue(
                $operation,
                fn () => $complete($operation),
            ),
        );
    }
}
