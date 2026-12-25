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
