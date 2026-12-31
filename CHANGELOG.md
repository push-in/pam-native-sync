# Changelog

## 0.2.3 - 2026-12-31

### Fixed

- A run reports exactly once and always frees the engine. An exception thrown
  by the `synchronize()` closure on a `Succeeded` report used to come back as a
  second, `Failed` report ("Invalid sync response: …"). It now goes to
  `App::onError()` as the app's own exception. A custom store, a
  `ConflictResolver` or a transport that throws inside a native callback
  (`acknowledge`, `reject`, `cursor`, `apply`) used to leave the run active, so
  every later `synchronize()` threw "A synchronization run is already active".
  The run now ends as `Failed` with the exception's message. An SQLite outbox
  row with an unknown `operation_kind` ends the run as `Failed` ("Sync store
  failed: …") instead of reaching `App::onError()` with the engine stuck, and so
  does a `ConflictResolver` or a pulled payload (invalid UTF-8) that throws inside
  the SQLite store. A callback that arrives after its run already reported (a
  transport that threw and then answered) is dropped: it no longer sends a second
  report, frees the next run's lock or ends a sign-out in progress.
- Require PAM Native 1.7 or newer, in `composer.json` and
  `pam-native.plugin.json`. The SQLite store and the sign-out path call
  `App::onError()`, which older releases do not have. CI now also runs the
  contracts with the lowest allowed dependencies.

### Security

- Add `SyncEngine::signOut()`. It deletes the pending outbox, the replicated
  records and every cursor in one transaction, so the next account on a shared
  device does not push the previous account's pending edits with its own token
  or resume from the previous account's cursor. Pending operations are
  discarded; call `synchronize()` first to send them. On PAM Native 1.61+ the
  SQLite store also compacts the database so deleted payloads do not stay
  readable in free pages or the log.
- When the server refuses the stored cursor (HTTP 422 with a `cursor`
  validation error, as pam-native-sync-laravel answers for a cursor of another
  account, a tampered one or an expired one), the run pulls once more from an
  empty cursor instead of failing on every run. The outbox is kept.
  `SyncPullResult` gains `cursorRejected`.

### Fixes

- A failed pull now ends the run as failed with the transport's message.
  It used to raise a `TypeError` from an undefined variable in the engine.
- A native SQLite failure (SQLITE_BUSY, a full disk, an I/O error) during
  `synchronize()` now ends the run with a `Failed` report
  (`Sync store failed: <message>`). The run used to stay active forever: no
  report arrived and every later `synchronize()` threw `LogicException` until
  the app restarted. `signOut()` gains an optional `$failed` closure for the
  same case; without it the error reaches `App::onError()`, and in both cases
  nothing is signed out and the engine stays usable.

### Changes for users

- `SyncStore` gains `clear(Closure $complete)`. Custom store implementations
  must add it; the bundled `SQLiteSyncStore` and `InMemorySyncStore` implement
  it.
- New optional contract `Contracts\ReportsStoreFailures`. A custom store that
  implements it gets a failure handler for each run and sign-out; a store
  without it behaves as before. `SQLiteSyncStore` implements it and is no
  longer declared `readonly` (it is still `final` and its properties are still
  read-only).

## 0.2.2 - 2026-12-02

- Documentation links point to https://pamphp.com. No code changes.

## 0.1.1 - 2026-08-03

- Treat pull page-budget exhaustion as a recoverable failed run instead of
  silently reporting success with server pages still pending.

## 0.1.0 - 2026-08-01

- Initial public release of the documented PAM Native package contract.
- Add bounded input validation, sequential integer protocol enums, automated
  package tests, and PHP 8.4/8.5 continuous integration.
