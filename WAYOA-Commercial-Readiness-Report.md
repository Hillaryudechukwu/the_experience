# WAYOA commercial readiness report

**Date:** 19 December 2026  
**Candidate:** uncommitted worktree on `cursor/commercial-readiness` at HEAD `9c89b1a6e3b69886db743da01648477445724973` (merge of PR #96). There is no new commit SHA. Reviewers must re-run against this dirty tree.  
**Web bundle:** `mobile/dist-commercial/_expo/static/js/web/entry-ee2c5c18096a8b37c33e03ae1d042caf.js` served at `http://127.0.0.1:4174`, API baked to `http://127.0.0.1:8100/api`.  
**Versions:** Laravel 13.32.0, PHP 8.4.15, Expo 57, app `1.0.3`, itinerary engine `itinerary-v1.2`.  
**Safety:** no deploy, merge, store publish, production write, or `experience` / port 8099 write. Isolated verification used `experience_test`. Port 8099 Bangkok remained `01a289f4-eef4-7328-9b58-2efa277267c7`.

This report does not authorise commercial release. Named human owners keep the final GO.

## 1. Root causes and implemented solutions

**R01.** Plan rendered persisted `day.summary` beside a live item count. After a manual add those two sentences disagreed. `ItineraryDayPresenter` now derives `stop_count`, `experience_count`, `anchor_count`, `count_label` and a repaired summary at read time. Known count templates are regenerated from visible items. Mixed days use `N stops including M experiences`. Free-day narratives stay as written. Share text uses the same count label. Failed adds leave counts unchanged.

**R02.** Kids maps to category `family`. `RecommendationService` previously relaxed an empty category filter and returned the unfiltered city. That silent relaxation is gone. An explicit category miss now says nothing matched that filter. Isolated Bangkok has 14 published venues and 0 family tags, so Kids correctly returns empty. F01 Kids returns K1 and K2. Ingest tags `family` only for zoo and theme park. Catalogue rows were not rewritten. Production 27/27/6 data was inaccessible.

**R03.** Map pins used bare scores, overlapping pins were hard to open, and unmapped venues were dropped by an inner join on places. Pins now have venue names. A synchronised list includes unmapped venues. Coincident pins open a chooser. `CandidateBuilder` keeps published venues with no place. The map iframe is removed from tab order.

**R04.** Review existed only after a manual press, and GET/POST review had to stay read-only. Plan now fetches `usePlanCheck` on first view. Review returns timing and repeat counts, `writes: 0`, and issue rows. Repeat acknowledgement does not clear timing issues.

**R05.** Search copy said “Searching everything in this city.” The API now echoes `interpreted.query`. The client binds that submitted text and city.

**R06.** The clock used destination time while the greeting used the device hour. Greeting, clock, date and day-part copy now share `context.local_time` and the destination IANA zone.

**A09 residual.** A lost 201 wrote the stop, then Plan still showed the pre-add cache. `useAddTripItem` invalidates the trip query on settle, and recovery invalidates again before navigating to Plan.

**S05 residual.** At 200% zoom / 195px width, tab labels truncated. Below 300px the bar shows icons with full accessible names. Narrow maps drop the Ask reserve so titles remain readable.

## 2. Modified files and architectural decisions

Read-time repair was chosen over a production summary rewrite. No schema migration was added. Existing presenter, review and discovery contracts gained additive fields.

Created:
- `api/app/Domains/Itineraries/Services/ItineraryDayPresenter.php`
- `api/app/Console/Commands/CatalogueFamilyReportCommand.php`
- `api/tests/Unit/ItineraryDayPresenterTest.php`
- `api/tests/Feature/CommercialReadinessTest.php`
- `mobile/tests/browser/commercial.spec.ts`
- `mobile/playwright.isolated.config.ts`

Modified: `TripController`, `PlanReviewService`, `ItineraryPlanner`, `RecommendationService`, `DiscoveryController`, `CandidateBuilder`, `IntentParser`, `api/routes/api.php`, `GapFixAcceptanceTest`, `SearchRelevanceTest`, `IntentParserTest`, `ContextualGuidanceTest`, `trip.tsx`, `map.tsx`, `index.tsx`, `search.tsx`, `experience/[id].tsx`, `(tabs)/_layout.tsx`, `hooks.ts`, `types.ts`, `format.ts`, `share.ts`, `Sheet.tsx`, `MapCanvas.tsx`, `MapCanvas.native.tsx`, `search.spec.ts`.

Decisions:
- Backend remains the authority for counts, filters, review writes and entitlement.
- Category filters are hard filters. Distance may still relax, and the response says so.
- Unmapped venues stay in discovery and appear in the list.
- Native restore and screen-reader cases stay blocked without devices.
- Catalogue correction stays a human-reviewed dry run. This task wrote no production taxonomy.

## 3. Automated and manual test evidence

| Command | Result |
|---|---|
| PostgreSQL `php artisan test --compact` on `experience_test` | 796 passed, 2835 assertions, ended 2026-12-19T17:24:00Z |
| MariaDB 11.4 Docker port 3307 | 796 passed, 2835 assertions, ended 2026-12-19T17:23:48Z |
| Isolated Playwright on `entry-ee2c5c…` against 4174/8100 | 236 passed, 2 skipped, 0 failed, ended 2026-12-19T17:16:39Z |
| `npx tsc --noEmit` | exit 0 |
| `npx expo install --check` | up to date |
| `npm run audit:production` | baseline 3 high, 0 moderate, 0 critical |

Playwright skips: date-night swap on phone and small phone, because the seeded city offered no swap for any slot.

Concurrency: `ConcurrentRestoreTest` and `ConcurrentEditTest` ran inside both full suites on real engines.

Manual / integrated isolated checks after the post-suite reseed:
- R01 London Friday: `5 stops including 3 experiences`
- R04 first view: `5 timing conflicts and 1 repeat to review`; ack → `5 timing conflicts`; temple resolve → `4 timing conflicts`; reload unchanged; writes 0
- F01 Kids K1/K2 and Free K1/C1 by ID and rendered list
- R05 Museum Siam query echo; nonsense query empty
- R06 exact fixture: Bangkok `21:46` and `Good evening`
- B05 API Friday 3→4→3→4→3; share preview carried the same count label
- A09 dismissals wrote 0; confirm and lost-response recovery showed both stops
- G01 five viewports; last actions reachable by scroll where first paint is short
- S08 sandbox book/replay same id; cancel/replay cancelled
- Catalogue family reports writes 0

Mocked browser results and integrated API results are distinct. Playwright commercial specs mock some API payloads. F01, R04, R06 exact clock, A09, B05, G01 and S08 also used the isolated live API.

GAP 32/34 and earlier 775/206 suites are historical. They are not this-candidate evidence.

## 4. Completed acceptance register

Candidate copy: `WAYOA-Commercial-Signoff-candidate.csv`. Original criteria were preserved. 53 unique IDs.

| Status | Count | IDs |
|---|---|---|
| PASS | 40 | A01–A10, B01–B07, C01–C04, D01–D04, E01, E02, F01–F03, G01, G03, R01, R03–R06, S05, S07, S08 |
| FAIL | 0 | — |
| BLOCKED | 13 | E03, G02, R02, S01–S04, S06, S09–S13 |
| NOT RUN | 0 | — |

Human approval remains pending on every row. PASS means this candidate’s observed evidence matched the expected result. It is not a named-owner GO.

## 5. Remaining defects and dependencies

| Item | Status | Next action | Role |
|---|---|---|---|
| R02 production catalogue parity | BLOCKED | Run `experience:catalogue-family-report bangkok --json` on a production replica. Curate genuine family venues only. | Discovery and data owner |
| E03 / S01 / S02 store restore | BLOCKED | Apple and Google sandbox restore on a signed build, second device or reinstall | Billing QA |
| G02 / S03 / S04 native accessibility | BLOCKED | VoiceOver and TalkBack plus enlarged text on essential journeys | Accessibility QA |
| S06 candidate identity and CI | BLOCKED | Commit the candidate, run CI, match deployed API/web/native IDs | Release engineering |
| S09 restore/rollback rehearsal | BLOCKED | Rehearse backup restore and rollback in isolation | Operations owner |
| S10 pricing, policy, deletion, support | BLOCKED | Record dated owner approval | Product and privacy owners |
| S11–S13 platform decisions | BLOCKED | Named dated GO or HOLD | Release owners |
| S05 residual | residual | Home weather line can wrap tightly at 195px; last actions remain reachable | Accessibility QA |
| Catalogue correction | pending human review | Dry-run proposal only; no production write | Data owner |
| Deployment | pending | Compatible API first, then clients | Release engineering |

No independently achievable required code fix remains open on this worktree. Native, production-catalogue, CI-on-SHA, owner and deployment gates remain.

## 6. Deployment and rollback instructions

Do not deploy from this session.

Compatible order after a human commit:
1. Confirm CI green on the candidate SHA for PostgreSQL, MariaDB, typecheck, audit and browser.
2. Deploy API first. New fields are additive: `count_label`, structured counts, review summaries, `interpreted.query`.
3. Confirm an older installed client still reads `summary` and existing trip payloads.
4. Export and publish the web bundle that matches the same SHA.
5. Ship iOS and Android binaries separately after E03 and G02 evidence. This app has no `expo-updates` OTA path for native code.
6. Keep `BILLING_ENFORCED` unchanged until the paid-launch owner runbook is complete.
7. After deploy, smoke R01, R04, F01, A09, E01 and a sandbox booking on disposable accounts.

Rollback:
1. Pause checkout, cancellation and entitlement writes if money, access or account isolation is wrong.
2. Revert API to the previous compatible release. Keep booking, payment and itinerary revision rows.
3. Revert the web bundle to the previous export.
4. Native rollback is a previous store build. Do not attempt to rewrite receipts.
5. Reconcile pending cancellations and store notifications before reopening writes.
6. Re-run smoke tests. Do not restore production from this verification database.

## 7. Production monitoring requirements

Monitor without personal data, tokens, receipts or precise location:
- Plan count mismatches between `count_label`, visible rows and share text
- Review failures and first-view check unavailability
- Stale-edit 409 rates
- Rejected schedules and restore conflicts
- Checkout errors, duplicate booking keys, pending cancellations, quote-hash refusals
- Entitlement refresh failures, cross-account restore 409s, unpaid 402s
- Kids/Free result-count anomalies against catalogue family totals
- Search empty vs error rates

Page immediately on data loss, duplicate financial effects, account leakage, or paid lockout. Pause the affected write path, preserve history, reconcile pending supplier work, then retry.

## 8. Separate platform release decisions

**Web.** Implementation for R01–R06 and web commercial flows is in this worktree. Web evidence covers isolated API, exported bundle and Playwright. HOLD until S06 CI-on-SHA, R02 production catalogue review, S09–S11 owner gates, and a named web owner decision.

**iOS.** Shared API fixes will apply after API deploy, but this session produced no iOS candidate build. E03, S01, S03, G02, S06 and S12 are unproven. HOLD.

**Android.** Same shared-service position as iOS. S02, S04, E03, G02, S06 and S13 are unproven. HOLD.

## 9. GO or HOLD

| Platform | Recommendation |
|---|---|
| Web | **HOLD** |
| iOS | **HOLD** |
| Android | **HOLD** |

HOLD remains because mandatory proof is missing for production catalogue parity, native store restore, native accessibility, CI on a committed SHA, operational rehearsal and named owner approval. Independent implementation and isolated verification on this worktree are complete.

## Native and owner scripts

Full scripts live in `WAYOA-Commercial-Release-Runbook.md`.

**E03 / S01 Apple.** Signed candidate build, sandbox Apple ID A, second device or reinstall. Record redacted build, initial entitlement, restore, relaunch, web refresh, intended paid route, expiry, paid-through cancel, wrong account. No raw receipt.

**E03 / S02 Google.** Same sequence on a Play sandbox account and second device.

**G02 / S03 VoiceOver.** Home, search, map result, Plan, conflict review, sheet dismiss, booking status, restore/help. Record names, order, announcements, enlarged text.

**G02 / S04 TalkBack.** Same journey on Android.

**R02 production.** Read-only replica report. Compare unfiltered, Kids and Free IDs. Human curation only.

**S06.** Commit, push only if asked, run CI, record SHA, bundle hash, API version, iOS build, Android versionCode.

**S09–S13.** Named owners execute the paid-launch owner runbook and sign the register.
