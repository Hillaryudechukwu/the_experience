# PR #99 follow-up: release readiness

**Engineering verdict: READY TO MERGE**, subject to the owner's review. Every P1 is implemented and covered by tests that fail without the fix. Both API engines, the browser suite and CI are green. No new audit exceptions were added. Device-only checks are listed below as BLOCKED, not passed.

Merging, deploying and store submission are the owner's decisions. This document does not approve them.

## Checklist

| Item | State |
|---|---|
| P1 PR99-01 to 05 | Implemented and tested |
| P2 PR99-06 | Implemented and tested |
| G22 / G23 web | Tested in the real UI |
| G23 device-only | BLOCKED: needs a device run |
| API PostgreSQL / MariaDB | 906 / 906 each (local); CI green |
| Browser | 362 / 362 local; CI green |
| Migrations | None. All new fields are additive JSON: `travel_constraint`, `child_age_suitability`, `child_ages_given`, `diagnostics.budget` / `dinner` |
| New endpoint | `GET trips/{trip}/generation-operations/{operation}`, subscriber-only, actor- and trip-scoped |
| Older app builds | Keep working: they ignore the new fields. They keep their old recovery, which can adopt a plan made elsewhere after a dropped answer, until they update. The server still never builds twice for one operation id |
| Privacy | No child names or birth dates. Ages are kept on the journey only, not in snapshots or logs, and the app has no analytics |
| Audit | Matches the existing accepted baseline (3 high), unchanged |

## Platform recommendations (for the owner)

- **Web:** fit to ship after merge. Everything web-facing was exercised in the browser suite against a real API.
- **iOS:** ship after a short device pass on the trip screen:
  - double tap;
  - background the app mid-build and return;
  - switch Wi-Fi to cellular mid-build;
  - the number pad on the child-age boxes.
  The code paths are shared with web and tested there; the device behaviours are not.
- **Android:** the same device pass as iOS, plus the back gesture during a build.

## Watch after release

- `409 generation_superseded` and `generation_in_progress` rates.
- Calls to the status endpoint, and how often they return `completed` (proof that recovery is being used).
- `travel_constraint.reason` distribution (`origin_unknown`, `routing_unavailable`, `mode_unsupported`).
- Share of plans whose `daily_budget` goal is `unverified` (unknown prices).
