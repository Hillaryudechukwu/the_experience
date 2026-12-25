# PR #99: native acceptance (PR99-11)

A web pass does not count as a native pass, and a simulator does not count as a phone. Anything that could not be run is BLOCKED or NOT RUN, never PASS.

## Environment

| | iOS | Android |
|---|---|---|
| Device | iPhone 18 Pro **simulator** | None available |
| OS | iOS 27.3 | - |
| Build | `uk.co.synteric.experience`, Debug, Xcode 27.3, native code as at `48604b6`, JavaScript from the working tree | - |
| Commit | Working tree that became `cca845b`. See "Changes during the pass" | - |
| API and data | Real Laravel API, PostgreSQL `experience_test_e2e_work`, generated accounts | - |
| Date | 25 Dec 2026 | - |

This machine has no Android SDK, emulator or phone, and no physical iPhone.

**How faults were made.** The app talked to the real API through a small local proxy that could drop a request, or drop the answer after the server had committed. A second process held the trip's publish lock to keep a build running. Neither is part of the product. Evidence is the proxy's request log, the record in the app's storage, and rows read from the database.

**No new native test framework was added.** The rules live in shared TypeScript that the unit, browser and end-to-end suites already cover. Detox or Maestro would add a dependency, a macOS runner and a second set of flows to keep, which this fix does not justify.

## iOS simulator

| ID | Scenario | Status | Actual result and evidence |
|---|---|---|---|
| NATIVE01 | Rapid taps on Build | PASS | 3 taps: 1 POST (`idem-1798162123611-zi2x0jh2s`), 1 operation, 1 itinerary. The first attempt FAILED, see defect 1 |
| NATIVE02 | Rapid taps on Rebuild | PASS | 3 taps with every answer lost: one operation id on all 3 network attempts, exactly 1 new itinerary (version 2) |
| NATIVE03 | Background during a build | PASS | Record `submitted` in storage while the build was held; the build finished on the server with the app in the background |
| NATIVE04 | Return after it finished | PASS | Plan shown, record deleted, no second POST |
| NATIVE05 | Terminate after the server committed | PASS | Process killed. Record stayed in storage, itinerary in the database |
| NATIVE06 | Cold start with it unresolved | PASS | 1 status check and a trip read, no POST; record deleted; still 1 itinerary for that operation |
| NATIVE07 | Wi-Fi to cellular during a build | BLOCKED | The simulator uses the Mac's network. Needs a physical iPhone with a SIM |
| NATIVE08 | Connection off, then on | PASS | Connection cut mid-build and the server finished. The app showed "We couldn't reconnect…", then recovered by itself with 1 status check. Done by stopping the proxy, not with airplane mode |
| NATIVE09 | Leave the trip and return | PASS | Moved to Explore during NATIVE08, then back: the right message, then the right plan |
| NATIVE10 | Android back | NOT APPLICABLE | Android only |
| NATIVE11 | Child ages on the number pad | PASS | Boxes stay visible and Done closes the pad. Moving between boxes lost Done: fixed, see defect 3 |
| NATIVE12 | Child aged 0 | PASS | Saved as `child_ages [0, 7]` |
| NATIVE13 | Change the number of children | PASS | 2 to 1 to 2: child 1 kept 0, child 2 came back empty |
| NATIVE14 | Whole journey with VoiceOver | BLOCKED | The simulator has no VoiceOver. Labels, roles and disabled states were read from the accessibility tree and are correct, which is not a VoiceOver pass |
| NATIVE15 | TalkBack | NOT APPLICABLE | Android only |
| NATIVE16 | Announcements during a slow build and recovery | BLOCKED | The code now announces on iOS (defect 4), but no spoken output could be checked |
| NATIVE17 | Enlarged text | PASS | At `accessibility-extra-large`, the plan and recovery messages wrap in full and Check again stays usable. Home has older problems at this size, listed below |
| NATIVE18 | Existing plan during a failed build | PASS | The previous plan stayed on screen and usable through lost answers and a full API outage |
| NATIVE19 | Session expiry | PASS | Session revoked on the server with a build pending. Cold start showed a guest and none of the build; the record stayed. Signing in again recovered it with reads only |
| NATIVE20 | Switch accounts | PASS | A signed out with a build pending and B signed in. B saw nothing of it and never asked for A's trip; A's record stayed |

**Also checked:** a double tap on the onboarding screen with the build's answer lost gave 1 trip and 1 itinerary. When the plan was ready but the trip would not load, the app said exactly that (RECON02).

NATIVE17's status covers the generation journey only.

## Android

| ID | Status | Needs |
|---|---|---|
| NATIVE01 to NATIVE09 | BLOCKED | Emulator or phone; a phone with a SIM for NATIVE07 |
| NATIVE10 | BLOCKED | Back button and back gesture during a build |
| NATIVE11 to NATIVE13 | BLOCKED | Emulator or phone |
| NATIVE14 | NOT APPLICABLE | iOS only |
| NATIVE15, NATIVE16 | BLOCKED | A device with TalkBack |
| NATIVE17 to NATIVE20 | BLOCKED | Emulator or phone |

## Physical iPhone

Everything is BLOCKED: no device. Run at least NATIVE05, 06, 07, 08, 14 and 16 before a store release.

## Defects this pass found

1. **An unreadable refusal was treated as final.** With a very long build, the test server put stray text into a 409 answer. The app could not read it, took it as a refusal, deleted its record and said the build had failed while it was still running. A proxy or Wi-Fi sign-in page could cause the same. Now only an answer the API wrote can settle a build. Two regression tests were added.
2. **The recovery warning was hard to read:** amber on pale amber, under 2:1 contrast. Warnings now use the normal text colour.
3. **The Done bar vanished** when moving straight from one age box to the next. Each box now has its own; checked on the simulator.
4. **VoiceOver was not told** about a running build, a slow build or an unapplied travel limit: live regions do not work on iOS. These are now announced in code.
5. **A re-added age box lost its Done bar** (found in the re-run below). Removing a child and adding it back left the new box without Done. The boxes now use React Native's own Done toolbar; fixed in `b2f5b18` and checked on the simulator.

## Changes during the pass

- NATIVE01, 03 and 04 to 06 ran after fix 1. NATIVE02 ran before fix 2, and the others after it.
- NATIVE12 was run in full after fix 3.
- Fix 4 came last. After it, the app was relaunched and one rebuild succeeded; the matrix was not repeated.

## Re-run on the simulator (25 Dec 2026, afternoon)

NATIVE01, 03 to 06, 08, 09 and 11 to 13 were run again, with the PR99-12 late answer and the PR99-13 unconfirmed plan. All passed after fix 5. The JavaScript came from the working tree while PR99-14 was being written in the same checkout, so those results are not pinned to `b2f5b18`. Details: `PR99-IOS-SIMULATOR-PASS.md`, "Re-run".

## Older problems seen, not changed here

- At the largest text sizes, Home breaks words in the middle ("mornin/g") and clips the profile initials.
- Home still shows developer wording with the API address when it cannot connect.
