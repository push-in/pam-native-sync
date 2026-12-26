<?php
declare(strict_types=1);namespace Pam\Native\Sync\Contracts;
use Closure;use Throwable;
/** A store whose operations can fail natively (SQLITE_BUSY, a full disk, an I/O error). SyncEngine binds a handler for each run and each sign-out, so a failure ends it instead of leaving the engine active. A store without this interface keeps its own failure behaviour. */
interface ReportsStoreFailures{/** Returns a copy of the store that hands every failed operation to $failed instead of throwing; that operation's $complete closure is then never called. @param Closure(Throwable):void $failed */public function withFailureHandler(Closure $failed):static;}
