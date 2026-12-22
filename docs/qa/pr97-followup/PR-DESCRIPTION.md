## Plan check: show only advice for the schedule on screen, and make failures recoverable

Follow-up to #97 (FIX01, FIX02). Based on `3a1fa63`.

**FIX01: stale or mismatched advice**
- The review API now names `trip_id`, `itinerary_id` and `revision`. It also accepts optional `itinerary_id` and `revision`, and returns the existing `409 stale_revision` when the plan has moved on, including when a save lands while the check is running. The IDs are compared only; they never select a plan.
- "Keep all visits" is refused for a stale identity, without writing.
- The client has one identity guard covering account scope, trip, itinerary and revision (revision 0 included). The banner, rows, review sheet and acknowledgement all use it.
- On a mismatch the client re-reads the trip once and rechecks once. If they still disagree it shows "Refresh plan check" instead of looping.

**FIX02: failure states**
- New additive `status` field: `complete`, `partial`, `failed` or `no_plan`.
- A thrown check returns `failed` with `retryable` and an opaque `error_id`. It is logged once, without the exception message.
- The client offers retry for a failed result, a 503 and offline. Only one request is in flight at a time, and progress is announced.
- An old all-clear never survives a failure. Partial results keep their conflicts.

**R02:** the family report also emits venue IDs and category assignments. It is still read-only.

**Tests**
- API: 13 new tests in `CommercialReadinessTest` (12 failed before the fix).
- Browser: `plan-check.spec.ts`, which uses route mocks (8 of 10 failed on the old client).
- Unit: `plan-check-identity.spec.ts`.

**Local CI equivalent on the uncommitted tree**
- PostgreSQL: 813/813.
- MariaDB 11.4: 812 passed + 1 PostgreSQL-only skip.
- `tsc` and `expo install --check` pass.
- Browser: 280/280.
- `audit:production` **fails** on the new advisory GHSA-rwwr-mcmf-whxp (`plist` via `expo-splash-screen`). This change does not touch packages; release engineering needs to decide.

**Deploy order:** API, then web, then native. Rollback runs in reverse. No migrations.

This PR does not authorise production deployment. See `docs/qa/pr97-followup/` for the tracker, the register recheck, the device scripts and the open gates.

🤖 Generated with [Claude Code](https://claude.com/claude-code)
