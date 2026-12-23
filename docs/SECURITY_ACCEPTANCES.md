# Security risk acceptances

## Expo SDK 57 transitive npm advisories

- **Accepted:** 23 October 2026
- **Owner:** Engineering
- **Review by:** 31 January 2027, or sooner when Expo SDK 58 is adopted or a
  compatible upstream patch is published
- **Scope:** production dependency graph in `mobile/package-lock.json`

As of 23 December 2026 the production graph resolves to six upstream advisories
(2 high, 4 moderate): two through Expo Router, three in `css-what` through
`react-native-svg` (since 10 December), and, since 23 December, one in `plist`
through the Expo config plugins' Xcode project editor. No critical advisory is accepted.
`GHSA-vfj7-8cjw-p6xm` (`braces`), accepted on 23 October, is no longer reported
against the locked `braces@3.0.3` and has left the baseline. `GHSA-86w9-cpqp-85rv`
(`node-forge`) left the baseline on 1 November 2026, when a compatible patched
`node-forge` was locked with `npm audit fix --omit=dev`. `GHSA-mrhx-c7xc-m3w5`
(`zod`) and `GHSA-gcqx-w48m-w2h4` (`deepmerge`) left it with the SDK 57 patch
update on 5 November 2026, `GHSA-3g3m-2fjr-6pw4` (`glob`) is no longer
reported as of 17 November 2026, and `GHSA-fc5q-39xc-vjpf` (`picomatch`) is no
longer reported as of 1 December 2026. Later the same day
`GHSA-ghv9-86vm-4v8m` (`cross-spawn`), `GHSA-qxr8-q827-836c` (`glob`),
`GHSA-c859-jr93-m5j4` / `GHSA-g3hv-75wg-m249` (`minimatch`),
`GHSA-6jpm-p5cq-9q44` (`terser`) and `GHSA-37g9-w4hg-h9qr` (`ws`) were fixed by
locking patched transitive versions (`cross-spawn` 7.1.2, `glob` 14.0.7,
`minimatch` 11.0.10 via override, `terser` 5.51.4, `ws` 7.5.14). On
10 December 2026 `GHSA-4x64-245j-54h4`, `GHSA-2xp8-p559-r942` and
`GHSA-9j36-46c5-8qff` (`css-what`, through `react-native-svg` → `css-select`)
were fixed by locking `css-what` 8.1.0 via override; no `react-native-svg`
release yet depends on a fixed version, and the code is only loaded from
`react-native-svg/css`, which the app does not import. `css-what` 8 is
ESM-only while `css-select` 5 `require`s it: before adopting `SvgCss`/`SvgXml`,
check it under Jest and the EAS build image's Node, and drop the override once
`react-native-svg` depends on a fixed `css-select`. On 23 December 2026 six
`domutils` advisories through the same `react-native-svg` → `css-select@5`
path (`GHSA-42h4-gpjh-8xhf`, `GHSA-67qx-9g9r-35qr` high; `GHSA-qx47-vpjg-465w`,
`GHSA-f3vc-4w2g-4762`, `GHSA-5pwf-qwq7-cwxj`, `GHSA-pvqx-4ghw-x6gp` moderate)
were fixed the same way, by locking `domutils` 4.1.2 via override. `domutils` 4
is also ESM-only while `css-select` 5 `require`s it; `require()` of it works
on Node 22 (CI) and the web and iOS exports build, and the same `SvgCss` /
`SvgXml` check and override removal apply. None of those are
accepted. The baseline is:

| Advisory | Severity | Dependency path | Decision |
|---|---:|---|---|
| `GHSA-vcc3-ghjq-m6fr` | moderate | Expo Router → `query-string` → `decode-uri-component` | Temporarily accepted. The parser is runtime-reachable through web/deep-link query strings, but the compatible SDK 57 Router release still carries it. Upgrade at the review trigger above. |
| `GHSA-qr28-fpjm-wq7f` | high | Expo Router → `query-string@7` → `decode-uri-component@0.2.2` | Temporarily accepted (added 1 November 2026). Quadratic-time decoding of long percent-encoded runs; the same runtime path as `GHSA-vcc3-ghjq-m6fr`, reachable only through query strings on web and deep links, so the worst case is a slow parse on the traveller's own device. The fix is in `decode-uri-component` 0.5.1, which `query-string@7` (pinned by Expo Router 57) does not accept; Expo Router 58 belongs to SDK 58. |
| `GHSA-4x64-245j-54h4` | moderate | `react-native-svg` → `css-select@5` → `css-what@6.2.2` | Temporarily accepted (added 10 December 2026). Raw CSS delimiters re-emitted from selectors. css-what is only used by react-native-svg's CSS parser (`SvgCss` / `SvgCssUri`), which the app never imports, and the app renders no untrusted SVG. |
| `GHSA-2xp8-p559-r942` | moderate | `react-native-svg` → `css-select@5` → `css-what@6.2.2` | Temporarily accepted (added 10 December 2026). Stack overflow on deeply nested selectors; same unused parser path as above. |
| `GHSA-9j36-46c5-8qff` | moderate | `react-native-svg` → `css-select@5` → `css-what@6.2.2` | Temporarily accepted (added 10 December 2026). Stack exhaustion when serialising nested selector ASTs; same unused parser path. The fix is css-what 8.1.0, which is ESM-only and outside the `css-what@^6` range that `css-select@5` requires with `require()`, so an override is not safe; revisit when react-native-svg moves to `css-select@7`. |
| `GHSA-rwwr-mcmf-whxp` | high | `expo-splash-screen` → `@expo/config-plugins` → `xcode@4` → `simple-plist@1.3.1` → `plist@3.1.1` | Temporarily accepted (added 23 December 2026). Uncontrolled recursion when parsing a crafted property list. plist runs only during `expo prebuild` / EAS build, when the config plugins edit the generated Xcode project and `Info.plist` from files in this repository; it is not bundled into the app and parses no traveller or network input, so the worst case is a failed build on a tampered checkout. The fix is plist 5.0.1, which is ESM-only, while `simple-plist` loads it with `require()`, so an override could break iOS prebuild. Revisit with Expo SDK 58 or when `xcode` / `simple-plist` move to a fixed plist; if an override is tried first, prove an iOS prebuild and EAS build with it before removing this entry. |

Controls and evidence:

- `shell-quote` is locked to 1.12.0, removing the previous critical advisory.
- Expo, Expo Router, Location, Notifications and Metro runtime are on the
  latest compatible SDK 57 patch set (`npx expo install --check`).
- `npm run audit:production` fails CI on any critical or any advisory outside
  this exact six-advisory baseline. It also reports when an accepted advisory
  disappears so the baseline can be reduced.
- `npm audit fix --force` is prohibited for this acceptance: its proposed
  versions cross the supported Expo/React Native compatibility boundary.
