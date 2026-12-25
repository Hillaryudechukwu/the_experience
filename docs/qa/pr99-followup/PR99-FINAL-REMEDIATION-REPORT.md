# PR #99: final remediation report

25 Dec 2026. PR [#99](https://github.com/Hillaryudechukwu/the_experience/pull/99), branch `fix/generation-review-agreement`. Tested code: `cca845b`. Everything after it is documentation.

**Summary.** A plan build now survives a refresh, a crash or a restart without building twice, and the app reports success only for a plan it has read back. Searches say whether a travel limit was really applied. Both are tested against the real API on PostgreSQL and MariaDB. Android, physical iPhones and spoken screen-reader output were not tested.

There is no database migration, no new dependency and no new audit exception. Nothing was merged or deployed.

This report covers PR99-07 to PR99-11. `PR99-REMEDIATION-REPORT.md` covers PR99-01 to PR99-06, and its counts are historical.

## Findings

### PR99-07 (P1): builds forgotten on restart

- **Before:** the operation id lived in memory. After a refresh or restart the next tap built a second plan.
- **Root cause:** nothing linked the device to a build in progress once the screen was gone.
- **Now:** the id is saved per account and trip before the request is sent, and settled with the server later. See `PR99-GENERATION-RECOVERY-DESIGN.md`.
- **Also found and fixed:**
  - A guest who signed in lost sight of their build, because the server filed it under the guest.
  - A plan could be published for answers edited during the build.
  - A build whose worker had died showed as running for ever.
  - A lost answer to trip creation made a second trip.

### PR99-08 (P1): success claimed without the plan

- **Before:** recovery showed the cached or empty plan as the new one when the trip could not be read.
- **Root cause:** recovery returned "whatever the trip holds", with no way to say "finished, but not seen".
- **Now:** each outcome has its own type and message. A newer plan is kept and reported. Nothing resolves to an empty success.
- **Also found and fixed:** an error page from a proxy or a Wi-Fi sign-in page was taken as the server's refusal, which dropped the record of a build still running.

### PR99-09 (P2): travel limits silently not applied

- **Before:** the API said why a limit was not applied, and the app ignored it.
- **Now:** the search screen shows the limit, whether it is an estimate, and how many places could not be timed. It offers location, another way of travelling, a longer limit or no limit.
- **Also found and fixed:** the assistant claimed limits it had not applied. The warning text was too pale to read.

### PR99-10: no test joined the app, API and database

- **Now:** nine tests drive the real web export against the real API and check the rows. Faults are made in the browser's network layer and with a database lock, so the product has no test routes. The new `recovery-e2e` CI job runs them on PostgreSQL 16 and MariaDB 11.4. The existing jobs are unchanged.

### PR99-11: native behaviour

- **Now:** 15 of 20 scenarios pass on the iOS 27.3 simulator. Three are BLOCKED and two do not apply. All Android and physical iPhone scenarios are BLOCKED. See `PR99-NATIVE-ACCEPTANCE.md`.

## Results

| Suite | Baseline `da19e52` | Final `cca845b` |
|---|---|---|
| API, PostgreSQL | 910 / 910 | 918 / 918, 3,674 assertions |
| API, MariaDB 11.4 | 910 / 910 | 918 / 918, 3,674 assertions |
| Browser, phone and small phone | 360 passed, 2 skipped | 488 passed, 2 skipped, 0 failed |
| End to end, PostgreSQL / MariaDB | did not exist | 9 / 9 and 9 / 9 |
| E2E01 to E2E07, ten runs in a row | - | 70 / 70 and 70 / 70 |
| Type check, Expo dependency check | clean | clean |
| Production audit | 3 high, accepted | 3 high, the same three |

The API suites were run in parallel parts, each on its own database. The API code tested is byte-identical to the commit. The two skips are an older conditional skip in the date-night swap test, once per viewport.

CI ran on `cca845b`: [run 51710034624](https://github.com/Hillaryudechukwu/the_experience/actions/runs/51710034624). All six jobs passed with the same counts as above. The PR description links the run for the final head.

## New tests, and what they prove

| Tests | On the original code |
|---|---|
| `GenerationRecoveryTest` (6) | All 6 fail |
| `TravelLimitedSearchTest`, 2 new | Both fail |
| `generation-recovery-ui.spec.ts` (11) | All 11 fail |
| `travel-limit.spec.ts` (15) | 14 fail. The other is a unit test of the wording rules |
| `tests/e2e` (9) | All 9 fail |
| `generation-recovery.spec.ts` (37) | Protective: tests a module that did not exist |
| `generation-safety.spec.ts`, 1 new | Protective: passes on both |

## Failures along the way

- **"Leaving the screen mid-build" failed once.** The test left the page milliseconds after the tap, before anything was sent. Saving the id first makes that moment slightly longer. The outcome is safe: nothing was sent, and the button is still there. The test now waits for the send, and a new test covers leaving at once.
- **"After a failed build" failed in two runs under load.** The test tapped again before the refusal arrived, so the tap was ignored as a double tap. It now waits for the refusal.
- Neither test lost an assertion, and both changed versions pass on the original code. The whole file then passed 200 out of 200 under load.
- Earlier failures in the new tests themselves (storage refusal, a second tab, a late travel answer) were fixed before these runs.

## Cost

| | Before | Now |
|---|---|---|
| Requests, normal build | 1 POST | 1 POST |
| Requests at start, nothing pending | - | 0 (one storage read) |
| Requests to recover | could build again | 1 status + 1 trip read |
| Queries per build, first / rebuild | 95 / 102 | 97 / 104 |

Checks on a waiting build slow from every 3 s to every 15 s and stop after 6 minutes, about 35 at most.

## Logging

The API's existing log records `itinerary.generation` (completed, replayed, duplicate refused, lease lost), `itinerary.generation_status` and `search.travel_limit_not_applied`. They hold no ids, ages, places or email addresses. The app has no analytics, so outcomes seen only on the device, such as a superseded plan, are not counted.

## Dependency audit

The three high advisories are GHSA-2xp8-p559-r942, GHSA-9j36-46c5-8qff and GHSA-rwwr-mcmf-whxp. They were accepted before this work, are pinned by `scripts/check-production-audit.mjs`, and are unchanged. No upgrade was forced and no exception was added.

## Known limits

- `POST /journeys` can still create a duplicate if its answer is lost.
- The assistant does not pass child ages to its search.
- Profile changes during a build are not detected.
- Browsers without Web Locks rely on the server to stop two tabs publishing over each other.
- Home shows developer wording when it cannot connect, and breaks words at the largest text sizes.
- Three PHP files (`AssistantToolbox`, `ItineraryPlanner`, `DiscoveryController`) fail Pint, as they did before. Pint is not in CI.

## Follow-up: PR99-12 and PR99-13 (25 Dec 2026)

A late successful answer could put an older plan on screen (PR99-12, P1). A read-back marked not current was accepted (PR99-13, P2). Both are fixed in `a8aa238`. The repeated runs also found a MariaDB publish deadlock, now retried (`8542c0a`), and a date-dependent browser test (A09, `3ba33b6`). Tested code: `3ba33b6`.

Full details: `PR99-12-13-REMEDIATION.md` and `PR99-12-13-REGRESSION.csv`. One row above is now out of date: a normal build is 1 POST plus 1 trip read, and was 1 POST plus 1 trip refetch before. The total is unchanged.

## Follow-up: PR99-14 (25 Dec 2026)

When a newer plan reached the cache while a build was being confirmed, the build was still reported as completed (P2). Fixed in `0b6cd91`, tested at `e364bc8`. Full details: `PR99-14-REMEDIATION.md`.
