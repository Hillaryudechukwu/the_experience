# PR #99: PR99-12 and PR99-13 remediation

25 Dec 2026. PR [#99](https://github.com/Hillaryudechukwu/the_experience/pull/99), branch `fix/generation-review-agreement`. Reviewed head before this work: `fb48bc4`. Tested code: `3ba33b6`. Everything after it is documentation.

**Summary.** The app now shows a finished build only after reading the trip back and finding that build's plan is the current one. A late answer, a replayed answer, or a read-back marked not current can no longer put an older plan on screen. The trip cache also moves only forward. A build still costs two requests. The repeated runs also exposed a MariaDB deadlock, which is now retried. There is no migration, no new dependency, no new audit exception and no API contract change. Nothing was merged or deployed. Android, physical iPhones and screen readers were not tested in this pass.

## Findings

### PR99-12 (P1): a late successful answer could restore an older plan

`GenerationRecoveryService.send()` adopted the plan in the POST answer whenever it said `is_current: true`. That flag is true when the server writes the answer, not when it arrives. A slow answer could still be on its way after another device published, and the app would then show the older plan as the trip's. The screen's own trip refetch corrected it a moment later, but the plan had been shown and the outcome reported as `completed`.

**Root cause.** The service treated the build's answer as the trip's state, with no authoritative read, and the cache write had no ordering.

**Fix.**

- Every finished build, answered or recovered, now goes through one step, `reconcilePublishedItinerary(actor, record, expectedItineraryId, source)`.
- That step writes the operation's itinerary id to the record, reads the trip, and adopts only a current plan:
  - `completed` (answered) or `recovered` (after a lost answer) when the trip holds the operation's plan;
  - `superseded` when the trip has moved on;
  - `recovery_pending: not_retrieved`, with the record kept, when the trip cannot be read or is inconsistent.
- The cache write is monotonic (`src/lib/itineraryFreshness.ts`):
  - any trip read still in flight is cancelled first;
  - a cache older than this read is replaced;
  - a cache written by a read that finished after this one started is replaced only by a plan that is plainly newer: a higher `version`, or for the same plan a higher or equal `edit_revision`.

Versions alone cannot order two reads. Accepting an older rebuild proposal makes a lower version current again (API-CURRENT-06).

### PR99-13 (P2): a read-back marked not current was accepted

`readBack()` checked only that the trip had a plan. A plan marked `is_current: false` was adopted, and the outcome reported as `recovered` or `superseded`.

**Fix.** The same reconciliation step refuses such a trip. The record is kept as `recovery_pending: not_retrieved`, and the next check reads again. A plan without the flag (an older API) is accepted, because the trip endpoint returns only the current plan.

### Found along the way: MariaDB deadlock on publish (P2, pre-existing)

- **What happened.** Repeated end-to-end runs on MariaDB hit `1213 Deadlock found` twice in about 170 runs, as HTTP 500 on `generate-itinerary`.
- **Cause.** The publish transaction's empty reads (`max(version)`, the locked current plan) take InnoDB gap locks. Trips get time-ordered ids, so new trips sit side by side at the end of the index, and the first builds of two different trips can deadlock on insert.
- **Impact.** The app recovered as designed: it resent with the same operation id and made one plan. The traveller waited longer, and E2E06 failed on the request count.
- **Fix.** The transaction gets three attempts (`DB::transaction($callback, 3)`). Laravel retries only concurrency errors. The rollback removes the fenced operation result too, so a retry cannot double-publish.
- **Result.** 0 deadlocks in 140 runs afterwards. PostgreSQL is not affected.
- **Not changed.** `ItineraryItemController` and `ItineraryReplanner::accept` use similar locking without a retry; this pass did not change them.

### Found along the way: A09 depended on the date

`commercial.spec.ts` A09 plans a 07:00 stop on 25 December 2026. After 07:00 UTC today the app correctly stops offering that slot, so A09 failed on every build, including `fb48bc4`. The test now sets the browser clock to 05:00 that day. Its assertions are unchanged.

Other browser fixtures also contain fixed 2026 dates. To find out whether any of them depend on the day the suite runs, the whole browser suite was run with both the test process's clock and the browser's clock moved forward. The tooling was local and is not committed.

| Shift | Result |
|---|---|
| +7 days | 548 passed, 2 skipped |
| +30 days | 548 passed, 2 skipped |
| +180 days (London summer time) | 548 passed; the date-night test fails in both phone sizes |
| +400 days | 548 passed; the date-night test fails in both phone sizes |

Date night is the only failure. It already uses a relative day (`DATE_NIGHT_DAY`, three days ahead), so under the shift it asks the real, unshifted API for a day half a year or more away. That is a limit of the simulation, not of the fixture.

This check now runs in CI as the `browser-date-shift` job, 7, 180 and 400 days ahead:

- **How it works.** `tests/browser/support/date-shift.cjs` moves the clock of Playwright's runner, its workers and every browser context. The web export and the static server keep real time.
- **Guard.** `date-shift.spec.ts` fails the run if either clock did not move, so a Playwright upgrade cannot turn it into a run that checks nothing.
- **Excluded.** Date night is tagged `@server-clock` and left out, because the API's clock is not moved.
- **Local result.** 550 of 550 at each offset; the normal suite is unchanged at 550 passed and 2 skipped.

No other fixture date changes an outcome, because the app does not compare those dates with today. They are left fixed on purpose. Relative dates would make those tests less repeatable: London times would move by an hour in summer, and weekday labels would change.

## Invariants

| ID | Invariant | Held by |
|---|---|---|
| INV01 | A plan the server does not report as current is never shown as the trip's plan | `reconcilePublishedItinerary`, `adoptTrip`; CURRENT01, 02, 09 |
| INV02 | A finished build is shown only after an authoritative trip read | `send()` always reconciles; STALE01, 02, E2E09 |
| INV03 | An older plan never replaces a newer one in the cache | `adoptReadTrip`; STALE06, 06c, 09, E2E09, E2E12 |
| INV04 | An unconfirmed build keeps its record and is checked again, never rebuilt | `keep()`; STALE03, 04, 13, 14, CURRENT10, 11, E2E11 |
| INV05 | Completed, recovered and superseded stay distinct | `source` argument; STALE02, CURRENT03, 04 |
| INV06 | Settling an operation never removes a newer pending one | `settleThrough` keeps newer records; STALE10 |
| INV07 | A change of account mid-check changes nothing for the new account | `actor.isCurrent()` before and after adopt; STALE07 |
| INV08 | Trips never share plans | Keyed by trip; STALE08 |
| INV09 | The client never writes publication state | No new request; API-CURRENT-05 |
| INV10 | Operation ids keep their meaning; one id, one plan | Unchanged; E2E10 (same id resent, nothing new), E2E01–08 |

## Tests

All IDs are in `PR99-12-13-REGRESSION.csv`.

| Suite | Before (fb48bc4) | After (3ba33b6) |
|---|---|---|
| `generation-stale.spec.ts`, 24 tests | 14 fail, 10 pass (guards) | 24 pass |
| `itinerary-freshness.spec.ts`, 6 tests | Module did not exist | 6 pass. A mutation without the cancel fails STALE09; without the guard, STALE06, 06c and CURRENT09 fail |
| API-CURRENT-01..07 | Pass (the server already kept this contract; these lock it in) | Pass on PostgreSQL and MariaDB |
| E2E09–13, real API | E2E09, 11, 12 fail; E2E10, 13 pass (guards) | Pass on PostgreSQL and MariaDB |
| E2E01–08 and the trip-creation test | Pass | Pass on both databases |

**Full runs on `3ba33b6`.**

- **API.** 925 of 925 on PostgreSQL and 925 of 925 on MariaDB. That is the previous 918 plus 7 new tests.
- **Generation agreement (G01–G24, including Bangkok).** 20 of 20.
- **Bangkok / Paris / London filter.** 9 of 9.
- **Browser suite against a fresh export.** 546 passed, 2 skipped (the existing date-night skip, both projects), 2 failed: A09 in both projects. A09 fails on `fb48bc4` too; it was fixed in `3ba33b6` and re-run 6 of 6.
- **Mobile checks.** `tsc` clean. `expo install --check` up to date. Production audit matches the accepted baseline (3 high, unchanged).
- **Not re-run locally.** `npm ci` (no lockfile change). CI runs it.

### Repetition

| Scenario | Runs | Result |
|---|---|---|
| Recovery, STALE, CURRENT and freshness specs | 67 tests × 10 | 670 of 670 |
| E2E05, 06, 09–13 on PostgreSQL | × 10 | 70 of 70 |
| Whole recovery E2E suite on MariaDB, after the deadlock fix | 14 × 10 | 140 of 140 |

## Changes to existing tests

| Test | Change | Why |
|---|---|---|
| `generation-recovery.spec.ts` adopt helper | Reads `found.trip` only | The service now hands over only a trip it has read |
| `generation-recovery.spec.ts` request costs | A normal build is `[1, 0, 1]`, not `[1, 0, 0]` | The confirming trip read now happens inside the service, in place of the screen's refetch. The app's total is unchanged (E2E13 passes before and after) |
| Three matchers for the not-retrieved notice (UI spec ×2, E2E06) | New wording | The copy was changed as requested; the notice and its action are the same |
| A09 | Fixed browser clock | Date dependency, as above |

No test was deleted or skipped, and no timeout was raised.

## Performance

| Requests | Before | After |
|---|---|---|
| Normal build | 1 POST + 1 trip GET (refetch after success) | 1 POST + 1 trip GET (confirming read) |
| Nothing pending at start | 0 | 0 |
| Recovery after a lost answer | 1 status + 1 trip GET | 1 status + 1 trip GET |
| Trip unreadable, per check | 1 trip GET | 1 trip GET (CURRENT11), with the same bounded polling as before |

Server queries per build are unchanged. A deadlock retry repeats the publish transaction, and only on MariaDB/MySQL under contention.

## Error handling

| Situation | Outcome | Record | Traveller sees |
|---|---|---|---|
| Answer arrives, trip holds this plan | completed | Deleted | The plan |
| Answer arrives, trip holds a newer plan | superseded | Deleted | Newer plan, "Your plan was updated elsewhere. We've kept the latest version available for you." / View latest plan |
| Answer arrives, trip read fails (offline, 5xx) | recovery_pending: not_retrieved | Kept, with itinerary id | "Your plan has been created, but we couldn't confirm the latest version. We'll check again when you reconnect." / Check again |
| Trip plan marked not current, missing, another trip's or malformed | recovery_pending: not_retrieved | Kept | Same |
| Trip read 401 | recovery_pending: signed_out | Kept | Sign in |
| Trip read 404 from the API | failed (TripGone) | Deleted | The reason |
| Account changes during the read | account_changed | Kept for its owner | Nothing for the new account |
| Answer lost | status check, then the same reconciliation | Kept until settled | As above |

## Privacy and security

- **Logging.** Nothing new is logged. The record still holds only ids, the state and a fingerprint.
- **Authentication and access.** No authentication, subscription or policy code changed. API-CURRENT-07 confirms that another traveller gets 404 on both the trip and the operation.
- **Test-only code.** The rendered-version recorder is a Playwright init script, and `holdAnswer` is in the test harness. Neither ships in the app, and there is no new endpoint.

## Self-review

1. **Is PR99-12 fixed at its root?** Yes. No answer is shown without a trip read, and the cache write is ordered.
2. **Is PR99-13 fixed?** Yes. `is_current === false` keeps the record and shows nothing.
3. **Is there one reconciliation path?** Yes, `reconcilePublishedItinerary`, used by `send()` and `lookUp()`.
4. **Are completed, recovered and superseded still distinct?** Yes, through `source` and the id comparison.
5. **Is recovery_pending kept when unverified?** Yes, in every branch that cannot confirm.
6. **Can settling drop a newer operation?** No. `settleThrough` keeps newer records (STALE10).
7. **Is the cache monotonic?** Yes, except a cache older than the read, which is replaced by design (accept-proposal case).
8. **Does the client modify server state?** No.
9. **Is a historical plan ever promoted?** No.
10. **Do request counts rise?** No. The refetch after success was replaced by the confirming read.
11. **Do older APIs still work?** Yes. Without `is_current`, `version` or `edit_revision` the plan is accepted (STALE12, CURRENT08).
12. **Do new apps work against older apps' API, and the reverse?** The API is unchanged, apart from the deadlock retry.
13. **Were meaningful assertions weakened?** No. The changes are listed above, with reasons.
14. **Were tests skipped or timeouts raised?** No.
15. **Were dependencies added?** No. `@tanstack/react-query` was already a dependency.
16. **Is anything personal logged?** No.
17. **What is still untested?** Android, physical iPhone, VoiceOver, TalkBack, and live providers.
18. **What could still go wrong?**
    - A trip read that always fails leaves the notice up until the traveller is back online. That is intended, and polling is bounded.
    - The deadlock retry is limited to 3 attempts.
    - Other publish paths have no retry.

## Known limits

- The app has no analytics, so superseded or unconfirmed outcomes are not counted in production.
- The date-shift check moves only the app and the test process, not the API. Tests tagged `@server-clock` (date night) are left out of it.
- Regressions beyond what these tests cover remain possible.
