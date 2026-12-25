# PR #99 follow-up: remediation report

> **Historical.** This covers PR99-01 to PR99-06 at the commits it names. The final pass (PR99-07 to PR99-11, code at `cca845b`) is in `PR99-FINAL-REMEDIATION-REPORT.md`, which is current where the two differ.

Branch `fix/generation-review-agreement`, PR [#99](https://github.com/Hillaryudechukwu/the_experience/pull/99). No replacement PR, no new branch, no force push, no merge, no deploy.

## Commits added on top of 6843e63

| Commit | What |
|---|---|
| 40cc125 | PR99-01 / 02 / 06: effective dinner windows, remaining budget in minor units, dining evidence |
| 4b3c5d5 | PR99-03: travel limit applied before ranking and the result limit; walking parse fix |
| 2411f29 | PR99-04: operation-status endpoint, fenced lease, mobile recovery from the server only |
| 6ce84dd | PR99-05: optional child ages in onboarding; server consistency; ages out of snapshots |
| 54811da | Subscription coverage test registers the new status route (CI found it) |
| e3d4037 | G22 rapid search switching; the clear control gets a button role |
| 4470320 | G23 build safety; double tap no longer builds two plans |
| 41ce04c | Child-age suitability in the review; scenarios A, B and C; DIN05 |
| a2c39f5 | Pint on files this PR touched that were clean on main |

## What each requirement now does, and how it is proven

- **PR99-01 (P1).** Dinner is placed only in real gaps after anchors, bookings, locks, travel and buffers. It respects the full dining duration and verified hours, stepping start times through the window. Tests D01–D09.
- **PR99-02 (P1).** The planner spends from the remaining daily budget in integer minor units.
  - Unknown prices are allowed, never treated as zero, and reported.
  - Other currencies are never converted.
  - Bookings are deducted once.
  Tests BUD01–BUD10 and unit tests.
- **PR99-03 (P1).** Travel eligibility runs on the whole candidate pool before ranking and truncation. Coverage metadata covers origin, mode, considered, eligible and excluded counts. Routing failures degrade honestly; driving is reported as unsupported. Tests SEARCH01–SEARCH11 plus the mode tests.
- **PR99-04 (P1).** Recovery is bound to the operation, never inferred from the current itinerary. A superseded worker cannot publish. Tests GEN01–GEN11, including two real cross-process tests on PostgreSQL and MariaDB.
- **PR99-05 (P1).** Optional child ages are handled end to end. Tests FAM01–FAM09, where FAM09 drives the real onboarding UI against a freshly seeded API.
- **PR99-06 (P2).** Food affinity alone is no longer enough; non-meal food places are excluded. Romance changes the pick (DIN05), and goal states come from evidence. Tests DIN01–DIN09.
- **G22.** 10 browser tests in the real search screen, one against the real seeded API.
- **G23.** 9 browser tests in the real trip screen plus the API-level GEN tests. Device-only scenarios are BLOCKED (no device run).
- **Scenarios A / B / C.** `TravellerScenarioTest` plus G01/G02.

## Defects found by the new tests and fixed here

1. A double tap on "Build my itinerary" built two plans. `isPending` lags a render. On the ready screen it could also create two trips.
2. "within 20 minutes walking" left "ing" as a search term.
3. The search clear control was not announced as a button.
4. A new route was missing from the paywall coverage registry (CI).
5. The context snapshot copied every child's age into each per-request record.

## Results (tested commit a2c39f5 unless stated)

| Suite | Result |
|---|---|
| API full, PostgreSQL 16 (local, `experience_test_gen`), at 54811da | 906 / 906, 3554 assertions, 502 s |
| API full, MariaDB (docker, port 3307), at 54811da | 906 / 906, 3554 assertions, 753 s |
| Focused after 41ce04c (scenarios, dinner, generation, review, commercial, gap-fix, concurrent edit, child ages) | 141 / 141 |
| Playwright full, fresh export, real seeded API on 8098, at 4470320 | 362 / 362 (phone + small phone), 0 skipped |
| Mobile: `expo install --check`, `audit:production`, `tsc` | clean; audit matches the existing accepted baseline (3 high), no new exceptions |
| GitHub Actions at 4470320 | api, api-mariadb, mobile, browser: all pass |

The browser API used an isolated database, `experience_test_pr99_browser`, seeded with `migrate:fresh --seed`. Port 8099 belongs to another session and was left alone. External providers were empty or stubbed exactly as in CI.

## Performance (same 300-venue fixture, 3 runs, main vs branch)

| Measure | main cc768da | branch |
|---|---|---|
| Generation, 3 days | 1.67–1.73 s | 1.70–1.77 s |
| Queries per generation | 75–76 | 87–88 |
| Peak memory | 66.5 MB | 66.5 MB |
| Routing estimates per generation | not recorded on main | 974 (estimator, in-process) |
| Search "History within 20 minutes" | 38 ms, **0 results** (false empty) | 122 ms, 12 results |
| Other searches | 131–138 ms, 23 queries | 132–134 ms, 23 queries |

The +12 queries come from:
- loading held bookings' experiences once;
- the dinner pass;
- the lease lock at publish.

None scales with the catalogue. Locks: one extra row lock (the operation key) inside the existing trip transaction.

## Not done, and why

- **G23 device scenarios:** backgrounding, restart and lost connections have since passed on the iOS simulator. A real network switch, cellular, physical iPhones and Android are still BLOCKED (`PR99-NATIVE-ACCEPTANCE.md`).
- **Per-group catalogue pricing:** no schema field, so it is covered through booking totals only.
- **Café vs restaurant:** indistinguishable in OSM `food`.
- **Lease heartbeat during a build:** not needed while builds stay well under 300 s; fenced if they do not.
