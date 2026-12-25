# PR #99: final release readiness

25 Dec 2026, code at `e364bc8` (updated after PR99-14; first issued at `cca845b`). These are engineering recommendations. The decisions belong to the owner, and green CI does not approve a commercial release.

| Decision | Recommendation | Why |
|---|---|---|
| Engineering | **GO** | PR99-01 to 09 and 12 to 14 are fixed and tested on both databases; PR99-10 is in CI. PR99-11 is partly blocked by missing devices |
| Merge to `main` | **GO** | CI must be green on the final head, and the owner should review. No migration |
| Staging | **GO** | Deploy the API first, then the web build |
| Production web | **CONDITIONAL GO** | Needs a staging check with live routing and opening-hours data; tests used seeded data |
| iOS store | **CONDITIONAL GO** | Needs a physical iPhone run of NATIVE05 to 08, 14 and 16. The simulator pass is good, but has no VoiceOver or cellular |
| Android store | **NO-GO** | Nothing has been run on Android |
| Commercial sign-off | **NO-GO** | Needs the device results, a live-provider check and the owner's acceptance |

## Before production web

1. Deploy to staging, API first.
2. Build a plan, refresh during the build, and check that one plan appears.
3. Search "History within 20 minutes" with and without location.
4. Check that `itinerary.generation` log lines appear and hold no personal data.

## Before a store release

- **iOS:** run the listed scenarios on a phone with a SIM and VoiceOver on.
- **Android:** run NATIVE01 to 20, including the back gesture and TalkBack.

## Compatibility

Older apps work with the new API, and the new app works with the older API. Details are in the design document.

## Watch after release

- The rate of `duplicate_refused`, `replayed` and `lease_lost`.
- `409 journey_changed` responses.
- Status calls compared with builds.
- The reasons in `search.travel_limit_not_applied`.

## PR99-12 and PR99-13

- **Staging check.** Open the same trip in two browsers, build in one, rebuild in the other, and check that the first never shows the older plan.
- **What to watch.** Reports of "couldn't confirm the latest version" that do not clear once the traveller is online.
- **MariaDB/MySQL.** A first build no longer fails with a deadlock under concurrent builds. Watch for `Deadlock found` in the API log; it should now appear only if all three attempts fail.

## PR99-14

Fixed in `0b6cd91`. A build's outcome now follows the plan the app kept, so a newer plan is no longer reported as this build's success. It is an app-only change with no new requests.

- **Not re-checked:** a physical iPhone, Android and screen readers. An iOS simulator re-run used an in-progress version of this change, not `0b6cd91` (`PR99-IOS-SIMULATOR-PASS.md`, "Re-run"). The decisions above are unchanged.

## Simulator re-run

The iOS simulator matrix passed again after one fix: a re-added child-age box lost its Done bar, fixed in `b2f5b18`. The decisions above are unchanged; the iOS store still needs the physical iPhone run.
- **Staging check.** The two-browser check above also covers this. The first browser should say the plan was updated elsewhere.
