<?php
declare(strict_types=1);namespace Pam\Native\Sync;
final readonly class SyncPullResult{/** @param list<RemoteChange> $changes @param bool $cursorRejected The server refused the cursor (tampered, expired, or issued to another account); the engine restarts the pull from an empty cursor. */public function __construct(public string $cursor,public array $changes,public bool $hasMore=false,public ?string $error=null,public bool $cursorRejected=false){}}
