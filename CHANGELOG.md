# Changelog

## Unreleased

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

### Changes for users

- `SyncStore` gains `clear(Closure $complete)`. Custom store implementations
  must add it; the bundled `SQLiteSyncStore` and `InMemorySyncStore` implement
  it.

## 0.2.2 - 2026-12-02

- Documentation links point to https://pamphp.com. No code changes.

## 0.1.1 - 2026-08-03

- Treat pull page-budget exhaustion as a recoverable failed run instead of
  silently reporting success with server pages still pending.

## 0.1.0 - 2026-08-01

- Initial public release of the documented PAM Native package contract.
- Add bounded input validation, sequential integer protocol enums, automated
  package tests, and PHP 8.4/8.5 continuous integration.
