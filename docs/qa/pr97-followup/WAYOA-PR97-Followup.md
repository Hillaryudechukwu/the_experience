# WAYOA PR #97 follow-up: Plan check identity, failure states and release evidence

22 December 2026 · Agent verification only. No human approval is recorded here, and commercial release is **not** approved.

## Candidate identity

| | |
|---|---|
| PR | [Hillaryudechukwu/the_experience#97](https://github.com/Hillaryudechukwu/the_experience/pull/97), open and not merged. |
| Base | `cursor/commercial-readiness` at `3a1fa6399cca70437728d6fa20797e3945304f7e` (PR head, CI run 50791296245) |
| Change | **Uncommitted** worktree. Code diff sha256 `206e2b49b1b07f36a7b8182dbc9314184d9081574de74c1be369ba04927478c6` ([evidence/candidate.patch](evidence/candidate.patch)) |
| Web bundle | `entry-b524c19a9edd26dc0eb6b88af6416b81.js` (local export, not deployed) |
| Migrations | None added |
| Native builds | None built. No iOS build number and no Android version code. |

This is **not a released or releasable build**. S06 stays BLOCKED until the change is committed, CI has run on that SHA, and the deployed builds have been matched to it.

Unrelated local work was left untouched: untracked `dist-*`, `store*`, `.claude`, `api/.agents`, `api/boost.json`, `api/.mcp.json`, `api/mobile/` and `WAYOA-Commercial-Blockers.md`.

## What changed

### FIX01: warnings belong to the displayed schedule

- **API** (`TripController::review`, `acknowledgeRepeats`)
  - Every answer names `trip_id`, `itinerary_id` and `revision`.
  - Optional `itinerary_id` and `revision` parameters name the plan the client is showing. If the saved plan has moved on, the API returns the existing `409 stale_revision` shape.
  - The identity is only compared. The plan is always the caller's own trip's current itinerary, so a client-supplied ID never selects one.
  - After evaluation the itinerary row is read again. If a save landed during the check, the answer is refused as stale, so it never mixes two schedules.
  - "Keep all visits" is refused for a stale identity, without writing.
- **Client** (`mobile/src/api/planCheck.ts`, `hooks.ts`, `app/(tabs)/trip.tsx`)
  - One identity rule (`matchesPlanIdentity`) checks the account scope, trip, itinerary and revision. Revision 0 is compared explicitly. An answer with no itinerary ID or revision counts as unverified.
  - The banner, timeline rows, review sheet and acknowledgement result all go through the same rule. Old advice is dropped when the identity changes.
  - On a mismatch the client waits for a fresh trip read and checks the current identity once. If they still disagree, it shows a recoverable "Refresh plan check" state. There is no loop.
  - A late answer from before sign-in or sign-out is discarded (`PlanScopeChanged`).

### FIX02: assessment failures are recoverable

- **API**
  - New additive `status` field: `complete`, `partial`, `failed` or `no_plan`.
  - A thrown assessment still returns HTTP 200 for older clients, now with `status: failed`, `all_clear: false`, `retryable: true` and an opaque `error_id`.
  - It is logged once as `plan_review_failed`, with the error ID, exception class and file:line only. The exception message is not logged because it can carry SQL bindings or venue names.
  - `coverage` and `all_clear` are unchanged.
- **Client**
  - Both a failed domain result and a transport failure (503, offline) show "We couldn't check this plan, so nothing is marked as clear" plus a retry button.
  - While retrying, the note says "Checking this plan again…" inside a polite live region. The button is disabled with a spinner, so only one request is in flight.
  - An error outranks a cached earlier success, so an old all-clear is never shown after a failure.
  - Failure is never inferred from zero issues or partial coverage. A partial result keeps every known conflict.

### R02 report

`experience:catalogue-family-report --json` now also emits `published_ids`, `family_ids`, `free_ids`, `untagged_ids` and per-venue `category_assignments`. It is still read-only and reports `writes: 0`. No catalogue data was changed.

## Tests added

The tests were proved against the original code first:

- API: 12 of the 13 new tests failed on the original code. The Bangkok regression guard passed, as intended.
- Browser race specs on the original client: 8 of 10 failed. Revision-zero and partial/complete passed, as regression guards should. For the 503 and offline cases, part of the failure is wording: the old screen did offer "Try again" for transport errors.

See [evidence/baseline-client-race.txt](evidence/baseline-client-race.txt).

| Layer | Tests | Kind |
|---|---|---|
| API, both engines | `CommercialReadinessTest::test_fix01_*` (8), `test_fix02_*` (4), `test_bangkok_schedule_warnings_appear_on_the_automatic_get`, extended `test_r02_family_report_is_read_only` | Real database. Integrated seeded Bangkok fixture. Query-log assertion of zero writes. |
| Browser | `plan-check.spec.ts`: 5 FIX01 races and 4 FIX02 failure paths, × 2 viewports | **Route mocks.** They prove the screen's handling of answer order, delays, 409, 503 and offline, not API behaviour. |
| Node, via Playwright | `plan-check-identity.spec.ts` (11) | Pure unit tests: account switch, error outranks old success, budget bound, revision 0. |

Integrated Bangkok regression: the automatic GET with identity returns 5 timing conflicts and 1 repeat without a manual check. Issue dates are Bangkok calendar days, and the day counts are not the stale "3 experiences planned".

Confirming the repeat removes only that warning (5 timing, 0 repeat) in the existing `test_r04_*`. The stale-identity variant is in `test_fix01_stale_repeat_acknowledgement_is_refused_without_writing`.

## CI-equivalent run (mirrors `.github/workflows/ci.yml`)

| Job | Result | Notes |
|---|---|---|
| api (PostgreSQL) | **813 / 813 passed** | Disposable `experience_test_pr97`. Not the shared `experience` database. |
| api-mariadb (11.4) | **812 passed, 1 skipped** | Disposable `mariadb:11.4` container on :3317, `DB_CONNECTION=mysql`, unprivileged user. The skip is the existing PostgreSQL-only nearest-first test, skipped by design. `ConcurrentEditTest` and `ConcurrentRestoreTest` ran. |
| mobile: `expo install --check` | Pass | |
| mobile: `audit:production` | **FAIL (baseline)** | New advisory GHSA-rwwr-mcmf-whxp: `plist` <5.0.1, high, through `expo-splash-screen`. The fix is semver-major. Package files are unchanged by this work. Needs a release-engineering decision; it was not accepted here. |
| mobile: `tsc --noEmit` | Pass | |
| browser | **280 / 280 passed** | Fresh `expo export` served on :4273, against an isolated API on :8199 using a freshly seeded `experience_browser_pr97`. `BILLING_ENFORCED=false`, queue sync, mail array, provider keys blank. |

Deviations from CI:

- `npm ci` was not run, to avoid replacing your local `node_modules`. The installed tree matches the lockfile, which is unchanged.
- Ports were moved because 4173 and 8099 already had servers I did not start. Those servers were not used, apart from one slip: two earlier browser runs read the London destination ID from :8099 (read-only GETs) before I pinned the API address. Those runs were discarded.

## R02 (BLOCKED for representative data)

The comparison ran on an isolated seeded fixture only. No authorised replica was available.

| Query | Result |
|---|---|
| Report | 8 published Bangkok venues, 0 family-tagged, 1 free, 0 untagged; all `seed_demo` |
| Discovery: unfiltered | 8 |
| Discovery: Kids | 0, an empty set with no fallback |
| Discovery: Free | 1, exactly the flagged venue |
| Discovery: Kids + Free | 0 |

Every returned ID is a published Bangkok venue. The K1/K2 vs K1/C1 overlap and the zero-family city are covered by existing tests that passed.

The historical 27 / 27 / 6 counts cannot be reproduced without representative data. The discovery and data owner should run this against the authorised read-only replica:

```sh
cd api && php artisan experience:catalogue-family-report bangkok --json
```

Then compare its `family_ids` and `free_ids` with discovery for the same destination, time, location precision, pagination and filters. Do not tag venues just to reduce counts.

## Rechecked historical passes

| ID | Recheck | Why |
|---|---|---|
| E01 | NOT RUN (half done) | Integrated API with `BILLING_ENFORCED=true` on :8299 and synthetic sandbox subscription rows: the active user got 200 on trip, review and discovery; the expired user got `402 subscription_required` on all three. The browser trace for both accounts is still needed ([evidence/e01-enforced-api.json](evidence/e01-enforced-api.json)). |
| E02 | BLOCKED | No devices or store sandbox accounts. The API refresh and portability tests pass, but they do not prove the client A→B switch. |
| S07 | BLOCKED | No isolated disposable-account environment with an approved test inbox. |
| S08 | BLOCKED | No supplier sandbox credentials; keys were deliberately blank. The booking tests use faked suppliers and are not sandbox evidence. |

## Rollback note

1. **Client first.** Revert `mobile/app/(tabs)/trip.tsx`, `mobile/src/api/hooks.ts` and remove `mobile/src/api/planCheck.ts`.
   - The new client also works against the old API, because the old API already returns `itinerary_id` and `revision`, and `trip_id` is checked only when present. What it loses against the old API is the explicit `failed` status: a thrown check then shows the server's "did not finish" summary as partial, with no retry button.
   - Deploy order is therefore API, then web, then native.
2. **API second.** Revert `TripController.php` and `CatalogueFamilyReportCommand.php`.
   - The new fields and parameters are additive, so the old client keeps working while the new API is live.
   - No migration or data change needs undoing.
3. After any rollback, rerun the two Plan checks: `CommercialReadinessTest --filter='fix01|fix02|bangkok_schedule'` and `plan-check*.spec.ts`. Retain booking and entitlement history. Record the owner, the exact build and what was observed for each surface rolled back.

## Device scripts (for unavailable environments)

Each run records the build, OS, device, date and time, the tester, and redacted evidence (screen recording with account identifiers masked). Never record passwords, receipts or full transaction IDs.

### Apple restore (S01 → E03)

1. Install the signed candidate build from TestFlight on device A, signed into Apple sandbox tester **T1**.
2. Sign in to WAYOA as synthetic account **W1**. Buy the monthly plan with the sandbox account. Confirm that Plan opens and that `GET /billing/entitlement` reports `active`.
3. Delete the app, reinstall the same build, and sign in as W1. Tap **Restore purchases**.
   - Pass: access returns without a second purchase sheet, and the server shows `can_use: true`.
4. Force-quit and relaunch. Access persists.
5. On device B, or after sign-out, sign in as a different WAYOA account **W2** with the same sandbox tester and tap Restore.
   - Pass (negative case): W2 does not receive W1's entitlement, and the server keeps W2 `inactive`.
6. Check App Store Connect sandbox history: one subscription transaction for T1, with no duplicate charge.

### Google restore (S02 → E03)

1. Install the signed candidate (internal testing track) on device A, using a Play license-tester account **G1**.
2. Sign in as W1, buy the monthly plan, and confirm the server shows `active`.
3. On a second device B with G1 signed into Play, install, sign in as W1 and tap Restore.
   - Pass: access returns, there is no new charge, and the server shows `can_use: true`.
4. Restart the app on B. Access persists.
5. Negative case: sign in as W2 on B and tap Restore. W2 does not receive W1's entitlement.
6. The Play Console order list shows one order for G1.

### VoiceOver (S03 → G02)

Run on iOS with VoiceOver on and Larger Text set to the largest accessibility size.

1. On the Map, open a collocated venue from the list. Every pin and row has a name, and the venue sheet is reachable and dismissible with a two-finger scrub. Focus returns to the row afterwards.
2. On Plan, the plan-check note is announced when it changes ("Checking this plan…", then the summary). Open it to reach the review sheet.
3. In the review sheet, each conflict's "Change time" and "Keep all visits" control is named and operable. Dismissing the sheet returns focus to the plan-check note.
4. Simulate a failed check (staging switch or offline). "We couldn't check this plan…" is announced, the retry button is reachable, and "Checking this plan again…" is announced while it works.
5. Open a booking and read its details. Reach Restore purchases.
6. Nothing is truncated or overlapping at the largest text size.

### TalkBack (S04 → G02)

Run on Android with TalkBack on and Font size and Display size at maximum. Repeat the VoiceOver steps 1–6 using TalkBack gestures (swipe to move, double-tap to activate, back gesture to dismiss). Record focus order on the review sheet and confirm that the back gesture closes the sheet without leaving Plan.

## Recommendations

| Surface | Recommendation |
|---|---|
| **Merge** | Do **not** merge yet. First confirm whether merging `main` triggers a public rollout (including hosting webhooks outside GitHub); that is not visible from here. Then commit this change, open it for review, and get green CI on the new head, including the `plist` audit decision. If delivery is isolated, merging into integration after that is reasonable, with the remaining issues tracked. |
| **Staging** | Reasonable after commit and CI. Deploy the API before the web build. Use staging to run the E01 browser trace with enforcement on, plus E02, S07 and S08. |
| **Public web** | **HOLD.** Open gates: S06, E01 (browser half), E02, S07, S08, R02, S09, S10, S11, plus the audit failure. |
| **iOS** | **HOLD.** Shared gates plus E03/S01 and G02/S03, and S12. No signed build exists. |
| **Android** | **HOLD.** Shared gates plus E03/S02 and G02/S04, and S13. No signed build exists. |

## Unresolved gates and owners

| Gate | Owner role |
|---|---|
| S06: commit the candidate, run CI on its SHA, match deployed builds, decide on the `plist` advisory | Release engineering |
| E01 browser trace; E02 per-platform; E03, S01, S02 store restore | Billing QA |
| G02, S03, S04: VoiceOver and TalkBack | Accessibility QA |
| R02: representative replica comparison and any curation approval | Discovery and data owner; catalogue owner |
| S07: disposable accounts and test inbox | Product QA |
| S08: supplier sandbox rehearsal | Payments and suppliers owner |
| S09: restore, rollback and incident rehearsal | Operations owner |
| S10: pricing, renewal, policy, privacy approval | Product and privacy owners |
| S11, S12, S13: dated release decisions | Web, iOS and Android release owners |
| Review of this diff | Planning/API engineer |

Parent cases are not counted as extra defects: S01 and S02 roll up to E03, and S03 and S04 roll up to G02. The 19 tracker rows are follow-up work, not 19 defects.

## Agent notes

- `api/AGENTS.md` asks agents to install Laravel Boost. It was not installed, because doing so would add a dependency to this fix. Boost is already present in `vendor/`.
- `mobile/AGENTS.md` asks for the Expo v57 docs before writing code. The change uses no Expo APIs (React Query and React Native primitives only), so the docs were not consulted.
- Leftover disposable databases: `experience_test_pr97`, `experience_browser_pr97`, `experience_billing_pr97`. Drop them when no longer needed.
