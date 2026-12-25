# PR #99 follow-up: iOS simulator pass (25 Dec 2026)

## Environment

- iPhone 18 Pro simulator, iOS 27.3, Xcode 27.3.
- Debug build of `fix/generation-review-agreement` at da19e52, plus the `enableSceneSupport` change below. Ad-hoc signed.
- Isolated seeded API on `experience_test_pr99_browser`, with providers empty or stubbed.

## Finding 1 (blocker, existing before this PR): app crashed at launch on iOS 27

A build made with the iOS 27 SDK stopped at launch. UIKit raised `_UIApplicationEvaluateRuntimeIssueForNoSceneLifecycleAdoption`, a SIGTRAP crash.

Expo's SDK 57 notes say: "Apps built with the iOS 27 SDK must use the UIKit scene-based life cycle, or they do not launch correctly on iOS 27."

Fix, as documented by Expo for SDK 57: `expo-build-properties` → `ios.enableSceneSupport: true` in `mobile/app.json`. Prebuild then:
- adds `UIApplicationSceneManifest` with `EXExpoAppSceneDelegate`;
- makes `AppDelegate` an `ExpoReactNativeFactoryProvider`.

With this change the app launched and ran every check below. Any store build made with Xcode 27 needs it.

## Results

| Check | Result |
|---|---|
| Child-age box appears per child, with explanation and label "Age of child 1 (optional)" | PASS |
| Number pad opens (`number-pad`), 2-digit limit | PASS |
| Out-of-range age (71) shows "Use 0 to 17" and amber border; 6 accepted | PASS |
| Remove child then add again: age box empty (old age not kept) | PASS |
| Journey saved with adults 2, children 1, `child_ages [6]` | PASS |
| Keyboard covered the age box and its error while typing | FAIL at da19e52; **fixed**: the shared `Screen` scroll view uses `automaticallyAdjustKeyboardInsets`, and the error now sits above the box. Re-checked on the simulator: "19", the amber border and "Use 0 to 17" stay visible above the number pad |
| Number pad had no Done key | **Fixed**: an iOS Done bar above the number pad closes it (checked) |
| Double tap on Build / Rebuild: one request, one plan | PASS |
| Background the app mid-build, return: one plan, current, screen correct | PASS |
| API unreachable: alert, existing plan kept, nothing built; retry builds one plan | PASS |
| Server saves plan, connection cut before the answer: app asks the operation status, loads that plan, no resend, no error | PASS |
| Scenario A on device: 2 experiences a day (slow), "No conflicts found" | PASS |

## Finding 2 (existing before this PR, since 24a5b0a): developer error text shown to travellers

When the API cannot be reached, travellers see "Could not reach the API at <server address>. Is the backend running?" (`mobile/src/api/client.ts:339`). A store build would show the production address in it.

## Still not covered

- A real Wi-Fi to cellular switch and real cellular latency: the simulator uses the Mac's network.
- A physical-device run.
- Android: back gesture during a build, and the whole Android pass.

## Re-run (25 Dec 2026, 15:37 to 16:28 UTC)

### Environment

- Same iPhone 18 Pro simulator, iOS 27.3. Debug build made from the branch at `9ecc879`; native code unchanged since `48604b6`.
- JavaScript came from Metro serving this checkout's working tree. **It was not pinned to a commit.** Another session was writing PR99-14 in the same checkout at the time, and the bundle the app loaded at 16:04 already contained that change in progress. PR99-14 was committed at 16:14 (`0b6cd91`). So the generation results below are for in-progress PR99-14 code, not for `0b6cd91` or `b2f5b18` exactly.
- The child-age code is pinned: the `style.tsx` the app ran is the one committed in `b2f5b18`.
- Isolated API on the throwaway PostgreSQL database `experience_test_pr99_stale`, reached through a local relay that could hold a build answer, drop it after the server had saved, drop trip reads, or go offline. The relay logged method, path and status only. A guest account was used.

### Finding 3 (fixed in `b2f5b18`): a re-added child-age box lost its Done bar

Going from 2 children to 1 and back to 2 left the new second box with no Done bar, so the number pad could not be closed. Child 1 kept its bar. The earlier pass added children in one go and moved between existing boxes, so it never removed and re-added one.

Cause (React Native 0.86.3, Fabric): a removed text input is reused for the next one, and it does not re-apply an `inputAccessoryViewID` equal to its old props, which recycling had cleared. An `InputAccessoryView` also only looks for its input when it is added. Giving each box a fresh id was tried and did not fix it on the device.

Fix: the boxes use React Native's own Done toolbar (`returnKeyType="done"` on the iOS number pad). It belongs to each input and is rebuilt on every props update. The custom `InputAccessoryView` was removed.

### Results

| Check | Result |
|---|---|
| NATIVE11: age boxes on the number pad | PASS after the fix. Done on child 1, kept when moving to child 2, and present on child 2 after 2 → 1 → 2. "19" shows "Use 0 to 17" and the amber border above the pad. Before the fix: FAIL on the re-added box |
| NATIVE12: child aged 0 | PASS: saved as adults 2, children 2, `child_ages [0, 7]` |
| NATIVE13: change the number of children | PASS: 2 → 1 → 2 kept child 1's age; child 2 came back empty |
| NATIVE01: three taps on Build | PASS: the button turns "In progress" and is disabled; 1 POST, 1 itinerary |
| NATIVE03 and 04: Home during a build, then return | PASS: the server saved while the app was in the background; plan shown on return; no second POST |
| NATIVE05 and 06: app killed after the server saved, then cold start | PASS: record kept in storage; on launch 1 status check and trip reads, no POST; record deleted; versions 1 and 2 only |
| NATIVE08 and 09: answer lost and connection down, leave the Plan tab and return | PASS: "We couldn't reconnect…" with Check again, previous plan usable. Back online: 1 status check and 1 trip read, version 3 shown, exactly 1 new version, record deleted. While offline the app retried status checks and the same-key POST; none reached the server |
| Plan saved but confirming read lost (PR99-13 notice) | PASS: "Your plan has been created, but we couldn't confirm the latest version…" with Check again, previous plan usable. The app re-checked with trip reads only and showed version 5 once reads worked; no extra POST |
| Late answer after a newer plan (PR99-12) | PASS: the app's answer for version 6 was held while version 7 was published through the real API as the same guest. After the answer was released the plan showed "Version 7"; on the server version 6 stayed historical and version 7 current; record deleted |

Browser specs for the child-age change against a real API: `child-ages.spec.ts` and `trip-build.spec.ts`, 8/8. CI on `b2f5b18`: all nine jobs passed.

### Still not covered

- The generation checks on `b2f5b18` exactly (see Environment).
- A physical iPhone, a real Wi-Fi to cellular switch, VoiceOver, and the whole Android pass.
