# Proposed pull request: commercial readiness after PR #96

This is a proposed description only. Nothing in this session was committed, pushed or merged.

## Summary

- Repair Plan day totals at read time so visible rows, count labels, summaries and share text agree after edits.
- Surface plan timing conflicts and repeats on first view through a read-only review keyed to the current itinerary.
- Stop silent Kids/category relaxation, keep unmapped venues discoverable, and give map results named, list-accessible selection.
- Bind search explanations to the submitted query and use one destination clock for greeting and time.
- Recover Plan after a lost add response, and keep tab actions named and reachable at 200 percent zoom.

## Shared services

API changes are additive and keep existing `summary` output for installed clients. PostgreSQL and MariaDB suites both passed 796 tests on this worktree. Deploy API before clients.

## Web

Isolated export `entry-ee2c5c18096a8b37c33e03ae1d042caf.js` passed 236 Playwright tests with 2 fixture skips. R01–R06, A09, F01, G01 and S05 web evidence is recorded. Recommendation: **HOLD** until CI runs on a committed SHA, production catalogue parity is reviewed, and the web release owner signs.

## iOS

No iOS candidate build or Apple sandbox restore ran in this session. Recommendation: **HOLD**.

## Android

No Android candidate build or Play sandbox restore ran in this session. Recommendation: **HOLD**.

## Test plan

- [ ] Commit the candidate and record the SHA
- [ ] Re-run PostgreSQL and MariaDB suites
- [ ] Re-run isolated Playwright against a fresh export
- [ ] Retest A03, B01–B03, C02, D03, E01, F01, G01, R01, R04
- [ ] Run R02 catalogue report on a production replica
- [ ] Run Apple and Google sandbox restore
- [ ] Run VoiceOver and TalkBack
- [ ] Named owners complete S09–S13

## Out of scope for this change

Production catalogue writes, store publication, billing enforcement changes, and commercial authorisation.
