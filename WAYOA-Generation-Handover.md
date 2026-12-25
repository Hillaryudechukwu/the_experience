# WAYOA generation fixes: candidate handover (ISSUE-07 to ISSUE-14)

> **Current status (25 Dec 2026):** this work is in PR #99, with code at `cca845b`. The figures below are historical, from 24 Dec. Current results are in `docs/qa/pr99-followup/PR99-FINAL-REMEDIATION-REPORT.md`.

**Candidate at the time:** local branch `fix/generation-review-agreement`, cut from `main` at `cc768da`. All changes are uncommitted. Nothing was pushed, merged, deployed, emailed or sent to a supplier.
**Date:** 24 Dec 2026.
**Register:** `WAYOA-Generation-Regression-candidate.csv` (G01–G24).

> This is CI-level evidence only. It is **not** commercial sign-off. Checks on physical devices and with live providers were not run, because this environment cannot support them.

## Results at a glance

| Check | Baseline `cc768da` | Candidate |
|---|---|---|
| API suite, PostgreSQL (isolated DB) | 813/813 | 853/853 (3230 assertions) |
| API suite, MariaDB 11.4 (isolated container) | 813/813 | 853/853 (3230 assertions) |
| New API tests run against the baseline code | 33 of 39 fail (the 6 that pass are guard tests) | 40/40 pass (39 plus 1 added after review) |
| Mobile `tsc --noEmit` | – | clean |
| `npx expo install --check` | – | Dependencies are up to date |
| `npm run audit:production` | – | matches the accepted baseline: 3 high, 0 moderate, 0 critical |
| Playwright, full suite, against a fresh export of this candidate | – | 314/314 |

G01–G21 and G24 are PASS. G22 and G23 are NOT RUN: their API parts pass, but the in-app parts have no test that exercises them. Nothing is FAIL or BLOCKED.

## Root cause and fix, per issue

### ISSUE-11: the generated plan disagreed with review (G01–G09)

**Root cause (reproduced).** `CarbonImmutable::parse($dateObject, $tz)` keeps the zone of the object passed in and ignores `$tz`.
- Without explicit `from` and `to`, `ItineraryPlanner::dateRange()` received the Journey's `immutable_date` casts, which are UTC. The whole day was therefore planned on a UTC clock.
- The planner checked opening hours against UTC wall time. Review checked them in Asia/Bangkok.
- Reproduction: Wat Mangkon was placed at 20:45 on 26 Dec, which matches the audit.
- The existing tests passed explicit date strings, which is why none of them caught this.

**Fix.**
- **Local dates:** `localDate()` builds each destination-local day with `createFromFormat('!Y-m-d', …, $tz)`, and converts offset-bearing strings into the destination zone. The global timezone is unchanged, and no hours are added by hand.
- **Shared rules:** planner and review now use the same rule engine, `ScheduleEvaluator::evaluateStops`. The planner gets routing through a per-generation memoised `leg()`.
- **Retries:** each day is retried at most 4 times, excluding experiences that keep failing. Visits that still fail are dropped and recorded under `unfilled` in diagnostics. Constraints are never relaxed.
- **Publish protocol:**
  1. lock the trip;
  2. stale-basis check (itinerary id + edit_revision) → 409 `stale_plan`;
  3. insert the new plan as non-current;
  4. `verifyPersisted` (instants, local dates, hours and overlap read back from the database; no routing);
  5. switch the current plan;
  6. on any failure, roll back → 409 `plan_not_published`, `retryable: true`.
- **No network inside the lock:** acknowledgements are recorded after commit, and they reuse the memoised legs.
- **Metrics in diagnostics:** `elapsed_ms`, `routing_provider_calls` and `routing_legs`.

### ISSUE-07: issue classification (G13, G15)

**Root cause.** `PlanReviewService` counted every non-repeat issue as a timing conflict, so plans whose only evidence was missing travel data were reported as conflicts.

**Fix.**
- New `ReviewCategory` mapping: `hard_conflict`, `travel_unverified`, `hours_unverified`, `flexible_block`, `choice_required`, `needs_review`. An unknown error code counts as a hard conflict. An unknown warning counts as needs_review and stays visible.
- `timing_issue_count` now means confirmed hard conflicts only.
- New additive fields: `hard_conflict_count`, `warning_count`, `conflicted_visit_count`, `category_counts`.
- Mobile labels each issue with its category.

### ISSUE-10: placeholders and day boundaries (G14)

**Root cause.** Meal placeholders were treated as zero-minute stops with no location. Neighbours were also picked across days, which produced fictitious legs, including on the first stop of day two.

**Fix.**
- Neighbours come from the same local day, or from a real overnight stop that runs into it.
- A placeholder is bridged to the nearest known place, and its reserved minutes are counted.
- Each directed leg is reported once, deduplicated on day | from | to | reason. `evidence.leg_entry_ids` keeps both ends of the leg.

### ISSUE-12: closing time in the device zone (G10–G12)

**Root cause.** The experience detail formatted `closes_at` in the device's zone, so a London phone read 11:00 for a Bangkok venue that closes at 18:00. "Open now" also ignored travel time and visit duration.

**Fix.**
- **API:** the presenter works in the venue zone (the place's zone, else the destination's, validated). It returns `timezone`, and `closes_at` is null when the zone is unknown. New `fits_before_close` (now + travel + visit ≤ close). `OpeningHours::closesAt` also covers periods that run past midnight.
- **Mobile:** `closingTime.ts` formats in the venue zone ("Closes 18:00", "tomorrow", a weekday, or neutral copy when the zone is unknown). It also shows a not-enough-time note.

### ISSUE-08: family requirements (G16, G17)

The candidate builder now applies a hard age filter when the journey has child ages: `child_min_age` must be null or no higher than the youngest age. No suitability is invented for legacy journeys that have no ages.

### ISSUE-09: stated goals (G18, G19)

- When dinner is a stated goal and a feasible food option exists in the dinner window, `placeDinner()` places one, labelled "Not booked: check availability".
- `GoalFulfilment` reports each goal as met, unmet or unverified on the review. A meal placeholder never counts as meeting the dinner goal.
- Golden hour is checked against the local sunset window.

### ISSUE-13: search parsing (G20–G22)

The `IntentParser` now reads:
- child ages: digits and words, "aged N", children, teenagers (minimum 13; this is an assumption);
- "within N minutes" as a travel limit, separate from visit length.

It ignores "six-year-old building". Two existing parser bugs were found and fixed: plural "hours" and "minutes" were never parsed, and "free things for children" was misread.

Discovery applies a travel limit only when the origin is known. Otherwise it returns `travel_constraint.applied: false` with reason `origin_unknown` and an explicit notice. No location is invented.

### ISSUE-14: feedback and retry during generation (G23)

- **API:** optional `operation_id`, handled through `IdempotencyGuard`. A replay returns 200 with `meta.replayed`. A build that is still running returns 409 `generation_in_progress`. An in-progress key older than 300 s is taken over, so a crashed build cannot block retries forever. This expiry is opt-in, and bookings never use it.
- **Mobile, retry:**
  - each intended build gets one stable operation id, kept across retries after a lost response;
  - before resending, the app reads the current plan from the server, and resends only when no newer plan is current;
  - if the plan it started from could not be read, the app only resends and never guesses.
- **Mobile, feedback:**
  - the button is disabled and busy, with a re-entry guard, and "Rebuild" is disabled while a build runs;
  - a live region announces "Building your plan…", and after 8 s an honest slow-build message appears;
  - no percentages and no invented stages.

## Independent review, and what changed because of it

A separate read-only review of the diff raised six points:

| # | Finding | Action |
|---|---|---|
| 1 | A crashed build left its idempotency key `in_progress` forever | **Fixed:** opt-in stale takeover; test `test_g23_a_stale_in_progress_generation_key_is_taken_over` |
| 2 | A failure in the after-commit acknowledgements returned 500 after the plan was published; it also called routing again | **Fixed:** failures are reported and swallowed (warnings then show unacknowledged), and the memoised legs are reused |
| 3 | The app could treat an old plan as a recovered build when its cache was stale | **Fixed:** the starting plan is read from the server; if that fails, the app only resends |
| 4 | Deduplicating legs hid the warning on the second stop's row | **Fixed:** `issuesForItem` also matches `evidence.leg_entry_ids` |
| 5 | `timing_issue_count` changed meaning | **Kept**, because the guide asks for this correction in the same response shape. The installed app only types the field. Risk noted below |
| 6 | A replay can return a plan that has since been replaced | **Not changed.** The app refetches the trip after success. Risk noted below |

The review found no network calls inside locks, no timezone or global-default changes, no weakened assertions beyond items 4 and 5, and no personal data or locations in logs.

## Commands and results

```bash
# API: isolated DBs. phpunit forces mail=array, queue=sync, cache=array, routing=estimator, empty provider keys
cd api
DB_DATABASE=experience_test_gen php artisan test --compact                    # PostgreSQL: 853/853 (3230 assertions)
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3307 DB_DATABASE=experience_test_gen \
  DB_USERNAME=experience DB_PASSWORD=*** php artisan test --compact           # MariaDB 11.4: 853/853 (3230 assertions)

# Baseline proof: worktree at cc768da with a cloned vendor + composer dump-autoload, new tests copied in
DB_DATABASE=experience_test_gen2 php artisan test --filter='GenerationReviewAgreementTest|ReviewClassificationTest|DestinationClosingTimeTest|PreferencesAndSearchTest|IntentParserAgeAndTravelTest'
#   -> 33 of 39 fail; pass on baseline (guards): g06 manual DST times, g17 legacy ages, g20 building, g22 x2, overnight neighbour

# Mobile
cd mobile
npx tsc --noEmit                         # clean
npx expo install --check                 # Dependencies are up to date
npm run audit:production                 # matches accepted baseline (3 high)
EXPO_PUBLIC_API_URL=http://127.0.0.1:8099/api npx expo export --platform web --output-dir <scratch>/dist-candidate --clear
npx http-server <scratch>/dist-candidate -p 4178 -s --proxy "http://127.0.0.1:4178?"
TZ=Europe/London npx playwright test -c playwright.candidate.local.config.ts   # 314/314
TZ=America/Los_Angeles npx playwright test -c playwright.isolated.config.ts tests/browser/generation-fixes.spec.ts   # 34/34 (17 tests x 2 viewports)
```

**About an earlier Playwright run.** One run used `playwright.isolated.config.ts`, which points at port 4174. That port is served by an `http-server` from an earlier session with an **old** export, and it produced 16 FIX02 and identity failures. Those failures are not about this candidate. Run against the fresh export, the same specs pass: 76/76, and 314/314 for the full suite. The servers on 4173, 4174 and 8100 were started on 18–19 Dec and were left running.

`playwright.candidate.local.config.ts` was a temporary copy of `playwright.isolated.config.ts` with the base URL changed to `http://127.0.0.1:4178`. It has been deleted. Recreate it to repeat the run.

## Baseline failures left untouched

None: the baseline was 813/813 on both engines. `npm run audit:production` reports that four accepted advisories are now resolved: GHSA-4x64-245j-54h4, GHSA-2xp8-p559-r942, GHSA-9j36-46c5-8qff and GHSA-rwwr-mcmf-whxp. Removing them from the baseline is a separate decision, so the baseline was left unedited and no suppression was added.

## Unsupported or not run

- Physical iOS and Android devices, real device timezones, and screen readers (VoiceOver and TalkBack): **NOT RUN**.
- Live routing, place data, weather and assistant providers: **NOT RUN**. Only test doubles were used.
- The production database and real trips: never touched.
- G22: rapid switch in the app with a stale-result check. **NOT RUN**: there is no test for it.
- G23: tapping twice in a real browser, and a device-level timeout. **NOT RUN**: the guards exist, but no test drives them.
- The repository's `api/CLAUDE.md` asks for `laravel/boost` to be installed. This was **not done**, because it would add a dependency outside the agreed scope.

## Remaining risks

1. Another client may read `timing_issue_count` as "all issues". It now counts confirmed conflicts only; use `warning_count` and `category_counts` for the rest.
2. A replayed generation response can name a plan that has since been superseded. Clients should refetch the trip, as the app already does.
3. In-progress keys expire after 300 s. That assumes a build finishes well within 5 minutes. The `elapsed_ms` metric shows real durations.
4. The parser in `DiscoveryController` resolves "before 7pm" against a UTC `now` (out of scope, not changed).
5. `bookings.tsx` formats `startsAt` without a zone (out of scope).
6. `MissionInterpreter` maps "short walks" to the nature goal (out of scope).
7. `child_friendly_score` is a heuristic. "Teenagers" is treated as a minimum age of 13.
8. The paid-booking and restore writers are covered by existing tests, not new ones.
9. Old plans are not auto-repaired. Historical bad plans keep showing their hard conflicts (G02), which is the intended behaviour.

## PR #99 follow-up (24 Dec 2026)

The final remediation pass is documented in `docs/qa/pr99-followup/`:
- remediation report;
- regression register;
- technical decisions;
- release readiness;
- rollback plan.

In short:
- **PR99-01 / 02 / 06.** Dinner is placed only in real gaps of the traveller's day with verified hours. The remaining daily budget is a hard cap for known costs in minor units; unknown prices are reported, never zero. Markets, dessert shops, food tours and cooking classes are never a dinner.
- **PR99-03.** "Within N minutes" is applied to the whole candidate pool before ranking and the result limit, only from a real origin. Coverage metadata comes with it; driving is reported as unsupported.
- **PR99-04.** Recovery after a lost response asks `GET trips/{trip}/generation-operations/{operation}`; it no longer infers success from a changed itinerary. A fenced lease means a superseded worker cannot publish. This supersedes risk 3 below: a build past 300 s is now fenced rather than double-published.
- **PR99-05.** Onboarding asks for optional child ages, one per child. The server keeps them consistent with the number of children, and per-request snapshots keep only a count.
- **G22 / G23.** Covered in the real UI. The tests found and fixed a double-tap double build and an unlabelled clear control. Device-only scenarios are BLOCKED.

## PR #99 final pass (25 Dec 2026)

- **PR99-07.** A build is remembered across refreshes, crashes and restarts, and never built twice for one tap.
- **PR99-08.** Only a plan that was read back counts as success. A newer plan made elsewhere is kept.
- **PR99-09.** Search says whether a travel limit was applied, and offers a way forward if not.
- **PR99-10.** The app, API and database are tested together on PostgreSQL and MariaDB, in CI.
- **PR99-11.** The iOS simulator pass is done. Android, physical iPhones and spoken screen-reader output are BLOCKED.

Results at `cca845b`: API 918/918 on each database; browser 488 passed and 2 skipped; end to end 9/9 on each database. There are no migrations. Start with `PR99-FINAL-RELEASE-READINESS.md`.

## PR #99 targeted follow-up: PR99-12 and PR99-13 (25 Dec 2026)

- **PR99-12 (P1).** A late successful answer could put an older plan on screen. Every finished build is now confirmed by reading the trip, and the trip cache only moves forward.
- **PR99-13 (P2).** A read-back marked not current was accepted. It now keeps the build pending and is checked again.
- **Found along the way.**
  - A MariaDB deadlock on concurrent first builds is now retried (P2, pre-existing).
  - Browser test A09 failed after 07:00 UTC on 25 Dec 2026, because its fixture is dated that day. It now uses a fixed browser clock.

Results at `3ba33b6`:

| Check | Result |
|---|---|
| API, each database | 925/925 |
| Browser suite | 546 passed, 2 skipped. A09 failed in both projects before its clock fix; afterwards it passed 6 of 6 |
| End to end, each database | 14/14 |
| Repetition | 670/670 service-level, 70/70 PostgreSQL E2E, 140/140 MariaDB E2E |

There are no migrations and no API contract change. Details: `docs/qa/pr99-followup/PR99-12-13-REMEDIATION.md`.

## Rollback

- Before commit: `git checkout main`, and remove the untracked files listed in the PR summary.
- After merge: revert the merge commit. No migrations or schema changes were added.
- The new response fields are additive. `operation_id` is optional, and older apps that omit it keep the old non-idempotent behaviour.
- Generation keys written to `idempotency_keys` under scope `generate-itinerary` are harmless after a revert.

## Proposed PR summary

**Plan generation agrees with review, publishes atomically, and retries safely (ISSUE-07 to ISSUE-14)**

- Plan each day on the destination-local clock. Fixes date casts being read as UTC: Bangkok plans landed outside opening hours.
- Planner and review share one schedule evaluator. Plans are published under lock with a stale check, verification after save, and rollback.
- Review issues get categories; `timing_issue_count` counts confirmed conflicts only. Additive count fields.
- Meal placeholders are bridged, legs deduplicated, and no cross-day neighbours are invented.
- Closing times use the venue zone, plus a `fits_before_close` flag.
- Hard age filter, dinner and golden-hour goals with honest unmet reporting, and a travel limit only when the origin is known.
- Idempotent generation (`operation_id`), with stale-key takeover and safe retry in the app. Honest, accessible feedback while building.

Tests: 40 new API tests and 17 new mobile unit tests (run on both Playwright viewports). Full API suites on PostgreSQL and MariaDB, and the full Playwright suite on a fresh export.

New files to commit:
- `api/app/Domains/Itineraries/{Exceptions/PlanNotPublished.php, Services/GoalFulfilment.php, Services/ReviewCategory.php}`
- the five new API test files
- `mobile/src/lib/{closingTime.ts, generationRequest.ts, useSlowFlag.ts}` and `mobile/tests/browser/generation-fixes.spec.ts`

Leave out the unrelated untracked folders (`mobile/dist-*`, `mobile/store*`, `api/mobile/`, `api/.mcp.json`, `api/boost.json`, `.claude/`, `api/.agents/`, `api/.claude/`, `WAYOA-Commercial-Blockers.md`).

🤖 Generated with [Claude Code](https://claude.com/claude-code)
