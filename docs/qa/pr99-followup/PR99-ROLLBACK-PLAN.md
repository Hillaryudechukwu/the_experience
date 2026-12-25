# PR #99 follow-up: rollback plan

> **Historical.** This covers PR99-01 to PR99-06 at the commits it names. The final pass (PR99-07 to PR99-11, code at `cca845b`) is in `PR99-FINAL-ROLLBACK-PLAN.md`, which is current where the two differ.

There are no migrations, so rollback is a code revert. No data repair is needed.

## Whole PR

Revert the merge commit and redeploy the API, then the web build. Stored data stays valid:
- `idempotency_keys` rows created with a lease token simply carry an extra `lease` key in `response`, which the old code ignores;
- journeys keep `child_ages`, which the old code already reads.

## Per part (revert the named commit only)

| Part | Commit | Effect of reverting |
|---|---|---|
| Dinner / budget / dining | 40cc125 | Back to score-only budgets and the previous dinner rules |
| Travel before truncation | 4b3c5d5 | Back to filtering after the limit (false empties return) |
| Operation recovery and lease | 2411f29 + 54811da | Revert together. Ship the mobile revert with it, or the app calls a missing endpoint and falls back to resending the same id, which the server still replays |
| Child ages | 6ce84dd | Onboarding stops asking; stored ages remain and are still used |
| Double-tap guard | 4470320 | Double taps can build twice again: do not revert alone |
| Review suitability, scenarios | 41ce04c | `child_age_suitability` disappears from the review; tests only otherwise |

## Mobile

A store build that includes 2411f29 calls the status endpoint. If the API is rolled back underneath it, the call 404s. The app treats that as unknown and resends the same operation id, so it stays safe. Store builds older than this PR are unaffected.

## Verify after a rollback

Run the API suite on both engines and the browser suite. Then generate a plan twice with the same operation id and check that one itinerary exists.
