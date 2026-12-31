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

    /** Numbers the runs, so a late failure of a finished run never ends the next one. */
    private int $run = 0;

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

    /**
     * Runs one push and pull and reports it to $complete exactly once. A
     * failure of the store, the transport or the resolver while the run is
     * active ends it as Failed and frees the engine; an exception $complete
     * throws is the application's, so it is not reported again and goes on
     * to the caller (App::onError() in a native callback).
     *
     * @param Closure(SyncRunReport): void $complete
     */
    public function synchronize(Closure $complete): void
    {
        if ($this->running) {
            throw new LogicException('A synchronization run is already active.');
        }
        $this->running = true;
        $run = ++$this->run;
        $failed = function (Throwable $error, string $message) use ($run, $complete): void {
            if (!$this->finish($run)) {
                throw $error;
            }
            $this->fail($complete, $message);
        };
        // Every step runs in a callback of the store or the transport, often
        // a native one, where no try block of this method is on the stack. A
        // callback that arrives after its run reported (a transport that threw
        // and then answered anyway) does nothing: the run has its one report.
        $step = fn (Closure $body): Closure => function (mixed ...$arguments) use ($body, $failed, $run): void {
            if (!$this->active($run)) {
                return;
            }
            try {
                $body(...$arguments);
            } catch (Throwable $error) {
                $failed($error, $error->getMessage());
            }
        };
        $store = $this->bindFailures(
            static fn (Throwable $error) => $failed($error, 'Sync store failed: '.$error->getMessage()),
        );

        $step(function () use ($store, $complete, $step, $run): void {
            $store->initialize($step(function () use ($store, $complete, $step, $run): void {
                $store->pending($this->batchSize, $step(function (array $pending) use ($store, $complete, $step, $run): void {
                    /** @var list<SyncOperation> $pending the store's pending() contract */
                    $this->transport->push($pending, $step(function (SyncPushResult $push) use ($store, $complete, $step, $run): void {
                        if ($push->error !== null) {
                            if ($this->finish($run)) {
                                $this->fail($complete, $push->error);
                            }

                            return;
                        }
                        $store->acknowledge($push->acknowledged, $step(function () use ($store, $push, $complete, $step, $run): void {
                            $store->reject($push->rejected, $this->maxAttempts, $step(function () use ($store, $push, $complete, $step, $run): void {
                                $store->cursor($step(function (string $cursor) use ($store, $push, $complete, $step, $run): void {
                                    $this->pullPages(
                                        $store,
                                        $cursor,
                                        0,
                                        0,
                                        $step,
                                        function (
                                            string $next,
                                            int $pulled,
                                            int $conflicts,
                                            ?string $error,
                                        ) use ($push, $complete, $run): void {
                                            if (!$this->finish($run)) {
                                                return;
                                            }
                                            if ($error !== null) {
                                                $this->fail($complete, $error);

                                                return;
                                            }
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
                                }));
                            }));
                        }));
                    }));
                }));
            }));
        })();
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
        // A sign-out is a run of its own: a late failure of the last
        // synchronization no longer matches it and cannot end it.
        $run = ++$this->run;
        $store = $this->bindFailures(function (Throwable $error) use ($failed, $run): void {
            if (!$this->finish($run) || $failed === null) {
                throw $error;
            }
            $failed($error);
        });

        try {
            $store->initialize(function () use ($store, $complete, $run): void {
                $store->clear(function () use ($complete, $run): void {
                    if (!$this->finish($run)) {
                        return;
                    }
                    $complete();
                });
            });
        } catch (Throwable $error) {
            $this->finish($run);

            throw $error;
        }
    }

    /**
     * @param Closure(Closure): Closure $step guards a callback of the run
     * @param Closure(string, int, int, ?string): void $complete
     */
    private function pullPages(
        SyncStore $store,
        string $cursor,
        int $page,
        int $total,
        Closure $step,
        Closure $complete,
    ): void {
        $this->transport->pull(
            $cursor,
            $this->batchSize,
            $step(function (SyncPullResult $result) use ($store, $cursor, $page, $total, $step, $complete): void {
                if ($result->error !== null) {
                    // The stored cursor was refused (tampered, expired or
                    // issued to another account): pull the whole feed once.
                    // The outbox is untouched and an empty cursor cannot be
                    // refused again, so this never loops.
                    if ($result->cursorRejected && $page === 0 && $cursor !== '') {
                        $this->pullPages($store, '', 0, $total, $step, $complete);

                        return;
                    }
                    $complete($cursor, $total, 0, $result->error);

                    return;
                }
                $store->apply(
                    $result->changes,
                    $result->cursor,
                    $this->resolver,
                    $step(function (int $conflicts) use ($store, $result, $page, $total, $step, $complete): void {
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
                                $step,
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
                    }),
                );
            }),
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

    private function active(int $run): bool
    {
        return $this->running && $this->run === $run;
    }

    /** Ends $run; false when it already ended, or another run or sign-out took the engine. */
    private function finish(int $run): bool
    {
        if (!$this->active($run)) {
            return false;
        }
        $this->running = false;

        return true;
    }

    /** @param Closure(SyncRunReport): void $complete */
    private function fail(Closure $complete, string $message): void
    {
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
