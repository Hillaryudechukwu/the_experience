# PR #99 follow-up: release readiness

> **Historical.** This covers PR99-01 to PR99-06 at the commits it names. The final pass (PR99-07 to PR99-11, code at `cca845b`) is in `PR99-FINAL-RELEASE-READINESS.md`, which is current where the two differ.

**Engineering verdict at the time: READY TO MERGE**, subject to the owner's review. Every P1 is implemented and covered by tests that fail without the fix. Both API engines, the browser suite and CI are green. No new audit exceptions were added. Device-only checks are listed below as BLOCKED, not passed.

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

- **Web:** see the final document for the current conditions. Everything web-facing was exercised in the browser suite against a real API.
- **iOS:** the simulator pass (PR99-IOS-SIMULATOR-PASS.md) found two problems, both now fixed on this branch:
  - Built with Xcode 27, the app crashed at launch on iOS 27. Fixed by turning on `enableSceneSupport`.
  - The number pad hid the child-age box while typing.

  Double tap, backgrounding, connection loss and recovery after a lost answer all passed. A real Wi-Fi to cellular switch on a physical phone is still open, as is the developer-facing offline text on Home.
- **Android:** the same device pass as iOS, plus the back gesture during a build.

## Watch after release

- `409 generation_superseded` and `generation_in_progress` rates.
- Calls to the status endpoint, and how often they return `completed` (proof that recovery is being used).
- `travel_constraint.reason` distribution (`origin_unknown`, `routing_unavailable`, `mode_unsupported`).
- Share of plans whose `daily_budget` goal is `unverified` (unknown prices).
