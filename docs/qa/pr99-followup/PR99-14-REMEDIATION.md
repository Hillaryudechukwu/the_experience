# PR #99: PR99-14 remediation

25 Dec 2026. PR [#99](https://github.com/Hillaryudechukwu/the_experience/pull/99), branch `fix/generation-review-agreement`. Reviewed head before this work: `9ecc879`. Fix: `0b6cd91`. Tested code: `e364bc8`. Everything after it is documentation.

**Summary.** A build's outcome is now about the plan the app kept, not the one it had just read. When the cache already holds a newer plan, the build is reported as `superseded` by that plan. No request was added. The change is in three app files; the API, database, dependencies and CI are unchanged. It was not run on a physical iPhone or Android. An iOS simulator re-run that afternoon used an in-progress version of this change, not `0b6cd91`; see `PR99-IOS-SIMULATOR-PASS.md`, "Re-run".

## The finding (P2)

After a build, the app reads the trip to confirm it. If a newer plan reached the cache while that read travelled, the cache correctly refused the older one. The recovery service was not told. It reported the refused plan as `completed` and dropped the record.

**Effect.** The traveller saw the right plan but was not told it came from elsewhere. Onboarding opened the trip as if this build had made it.

**Root cause.** `adoptReadTrip` returned nothing, so `reconcilePublishedItinerary` worked out the outcome from the trip it had read.

## Reproduction, before and after

The same scenario on both versions, with the real service, operation store, freshness rules and React Query cache:

| | Before (`9ecc879`) | After (`e364bc8`) |
|---|---|---|
| Plan in the build's answer | A | A |
| Plan in the trip read | A | A |
| Plan kept in the cache | B | B |
| Outcome | `completed` | `superseded` |
| Plan named by the outcome | A | B is current; A is the operation's |
| Record still pending | No | No |
| Build requests | 1 | 1 |

## The fix

| File | Change |
|---|---|
| `mobile/src/lib/itineraryFreshness.ts` | `adoptReadTrip` returns what the app now holds. The rules for choosing are unchanged |
| `mobile/src/lib/generationRecovery.ts` | The outcome and the settling of the record follow that answer |
| `mobile/src/api/generation.ts` | Passes the answer, and the "same account?" check, between the two |

### What adoption returns

| `ItineraryAdoption` | Meaning |
|---|---|
| `adopted` + plan | The trip just read is now in the cache |
| `newer_preserved` + plan | The cache kept a newer plan, or a later edit of the same one |
| `unverified` | The app holds no plan known to be current, or the account changed. Nothing was written |

The decision, the write and the answer happen in one synchronous step, so nothing can change in between.

`adoptTrip`, which nothing else imported, became the private `shouldAdoptTrip`. It holds the same three rules and returns yes or no.

### Three related defects fixed in the same step

- **Another account's cache (ADOPT10).** Cancelling older reads takes a moment. If the account changed in that moment, the old account's trip was written to the new account's cache. The account is now checked again just before the write.
- **A refused read looked like a fresh one (ADOPT16).** Keeping the cached trip re-stamped it as just updated and cleared its "needs refresh" mark. A later, valid read could then be refused. A refused read now writes nothing.
- **A failed cache write (ADOPT09).** The build stayed pending, but as "could not connect", and the next check asked for its status again. It now stays as "created, not confirmed", and the next check only reads the trip.

If the account changes while the record is being settled, the service now also answers `account_changed` (ADOPT11). The hook that calls it already discarded that answer.

## Outcomes

A is the operation's plan.

| Trip read | Cache keeps | Outcome | Record | Tests |
|---|---|---|---|---|
| A | A | completed, or recovered after a lost answer | Settled | ADOPT02, 03 |
| B | B | superseded by B | Settled | STALE01, CURRENT04, E2E09 |
| A | B | superseded by B | Settled | ADOPT01, 04, 17, E2E14 |
| B | C | superseded by C | Settled | ADOPT05 |
| A, edit 1 | A, edit 2 | completed or recovered, with edit 2 | Settled | ADOPT06 |
| Marked not current | Unchanged | recovery_pending | Kept | ADOPT07, CURRENT01, 02 |
| A | Nothing known to be current | recovery_pending | Kept | ADOPT08, 09 |
| Any | Account changed | account_changed | Kept for its owner, unless already being settled | ADOPT10, 11, STALE07 |
| A lower version, read after the cache was written | That version | completed or recovered | Settled | ADOPT13, STALE06b |
| A, with a newer build still open | B | superseded by B | The newer build's record is untouched | ADOPT12 |

**Settling.** A record is dropped only after the kept plan is known. `settleThrough` is unchanged: it drops this operation and older ones, never a newer one.

## Tests

| Suite | Before (`9ecc879`) | After (`e364bc8`) |
|---|---|---|
| `generation-adoption.spec.ts` (new, 15 tests) | 10 fail; 5 pass (guards: ADOPT02, 03, 07, 13, 14) | 15 pass |
| ADOPT17, onboarding screen (new) | Fails in both phone sizes | Passes |
| E2E14, real API and database (new) | Fails on PostgreSQL; MariaDB not run before the fix | Passes on both |
| Browser, two phone sizes | 550 passed, 2 skipped | 582 passed, the same 2 skipped |
| Browser at +7, +180 and +400 days | 550 each | 582 each |
| Recovery end to end | 14 on each database | 15 on each |
| API | 925 on each database, 3,711 assertions | The same (no API change) |
| `tsc`, Expo check, production audit | Clean; 3 accepted high advisories | The same |

ADOPT15 (no extra requests) is asserted with ADOPT02, and ADOPT18 (a later check succeeds) with ADOPT08.

In E2E14, Laravel answers the confirming read with plan 1 and the test holds that answer. A second device then builds plan 2, and the app's own refetch on reconnect brings plan 2 in before the held answer is released. No answer is altered, and no test hook was added to the app. The test moves the browser clock forward one minute and sends the browser's offline and online events, because the app only refetches a trip older than 30 seconds.

**Changes to existing tests.** The stand-in `adopt` callbacks in `generation-recovery.spec.ts` and `generation-stale.spec.ts` now return an answer, as the new contract requires. No assertion changed.

### Repetition

Timing is controlled by held answers and a stepped clock, not by waiting. No retries were allowed.

| Scenario | Runs | Failed |
|---|---|---|
| `generation-adoption.spec.ts`: direct, interrupted, edit, account change and the rest | 15 × 20 | 0 of 300 |
| ADOPT17 | 20 × 2 phone sizes | 0 of 40 |
| E2E14, PostgreSQL | 20 | 0 |
| E2E14, MariaDB | 20 | 0 |

## Requests, measured on both versions

| Scenario | Before: build / status / trip read | After |
|---|---|---|
| Ordinary build | 1 / 0 / 1 | 1 / 0 / 1 |
| Superseded, seen by the read | 1 / 0 / 1 | 1 / 0 / 1 |
| Superseded, seen in the cache (PR99-14) | 1 / 0 / 1 | 1 / 0 / 1 |
| Recovered | 0 / 1 / 1 | 0 / 1 / 1 |
| Cache write fails, then checked again (total) | 1 / 1 / 2 | 1 / 0 / 2 |

## Limits

- "Newer" is judged by the existing rules. If the trip read and another update cross, and the server had just restored a lower version, the app keeps the higher one and says `superseded`. The next trip read corrects it. This was already so for the cache; the outcome now matches it.
- A plan that arrives after the outcome is decided is an ordinary update. The traveller sees it, without the notice.
- Native behaviour was not re-checked. The changed code is shared by all platforms.

## Rollback

Revert `e364bc8`, then `0b6cd91`, and redeploy the web build or ship a new app build. No data needs repair: stored records keep their format, and either version reads the other's.
