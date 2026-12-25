# PR #99: final rollback plan

There are no migrations, so rollback is a code revert. No data needs repair. This plan covers the final pass; `PR99-ROLLBACK-PLAN.md` covers the earlier commits.

## Signs that a rollback is needed

- `itinerary.generation` logs show a rise in `lease_lost` or `duplicate_refused`.
- More `409 journey_changed` than journeys being edited can explain.
- Status calls grow out of proportion to builds.
- Travellers report a plan that never settles.

## What to revert

| Order | Part | Effect |
|---|---|---|
| 1 | App (330e33b, 855abb0, 301dd76) | Web: redeploy the previous build. Stores: ship a new build or an update. The app forgets pending builds on restart again |
| 2 | API (dbcc6a1, 1216f27) | Edits during a build are no longer refused, and `reuse_existing` is ignored |
| 3 | Tests and CI (cca845b; revert it first if CI must stay green) | Revert with the code they cover |
| 00 | PR99-14 (0b6cd91 app; e364bc8 tests). Revert before row 0 | App only. A build overtaken by a newer plan is reported as completed again; the plan on screen stays right |
| 0 | PR99-12/13 (a8aa238 app; 8542c0a API deadlock retry; ee525cf, fdb3428, 3ba33b6 tests) | Reverting the app brings back the late-answer and not-current defects. Revert its tests (generation-stale, itinerary-freshness, E2E09–13) with it. Reverting 8542c0a brings back occasional 500s on concurrent first builds on MariaDB/MySQL. Revert newest first |

The two can be reverted separately:

- **API reverted, new app still out.** The app keeps working. `revision` is missing, so requests are matched on trip and body only. `reuse_existing` is ignored, so a lost answer to trip creation can create a second trip again. A guest who signs in with a build pending is offered the build again.
- **App reverted, new API still out.** Older apps ignore every new field.

## Left behind

- **Device:** records under `experience.generation.v1:`. Older code never reads them, and a later version checks them with the server first. They hold nothing personal.
- **Database:** `idempotency_keys` rows keep the shape they had.

## Check afterwards

1. API suite on PostgreSQL and MariaDB.
2. Browser suite against a fresh export.
3. Send one build twice with the same operation id: one itinerary must exist.
4. Rebuild a trip that has a plan, and check that the old plan stays until the new one is saved.

Reverting everything means reverting the merge commit, then redeploying the API and the web build.
