# PR #99: final release readiness

25 Dec 2026, code at `cca845b`. These are engineering recommendations. The decisions belong to the owner, and green CI does not approve a commercial release.

| Decision | Recommendation | Why |
|---|---|---|
| Engineering | **GO** | PR99-01 to 09 are fixed and tested on both databases; PR99-10 is in CI. PR99-11 is partly blocked by missing devices |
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
