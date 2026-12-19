# WAYOA commercial release runbook

Candidate: uncommitted worktree on `cursor/commercial-readiness` at HEAD `9c89b1a6e3b69886db743da01648477445724973`. Do not deploy, merge, publish stores or write production data from this document alone.

## Preconditions

- Isolated verification used PostgreSQL `experience_test` and MariaDB `experience_test`. Local `experience` on port 8099 stayed unused for writes.
- Isolated API: `http://127.0.0.1:8100`, `BILLING_ENFORCED=false`, provider drivers seeded/rules/estimator.
- Isolated web: `http://127.0.0.1:4174`, bundle `entry-ee2c5c18096a8b37c33e03ae1d042caf.js`.
- Production billing stays closed until `docs/PAID_LAUNCH_OWNER_RUNBOOK.md` is complete.
- Use disposable accounts only. Do not log tokens, receipts, precise location or provider keys.

## Compatible deployment order

1. Human commits the candidate and records the SHA.
2. CI must pass: PostgreSQL suite, MariaDB suite, `npx expo install --check`, `npm run audit:production`, `npx tsc --noEmit`, browser suite against a seeded API.
3. Deploy API. Confirm `/api/trips/{id}` returns `count_label` and review returns `writes: 0`.
4. Smoke an older client against the new API. Summary text must remain readable.
5. Publish the web export built from the same SHA with the production API URL.
6. Produce iOS and Android builds only after native gates pass. Native code changes need a new binary.
7. Leave store listings, prices and `BILLING_ENFORCED` unchanged until owners approve.

Feature flags: billing enforcement remains the paid-access switch. Do not use it to hide a broken journey.

## Rollback

1. If checkout, refund, entitlement or account isolation misbehaves, pause those writes.
2. Redeploy the previous API release. Keep financial and revision history.
3. Republish the previous web bundle.
4. Native rollback is the previous store build.
5. Reconcile pending cancellations, webhooks and store notifications.
6. Smoke R01, R04, E01, A09 and one sandbox booking before reopening writes.

Rollback rehearsal (S09, operations owner): restore a disposable backup into an isolated database, point a non-production API at it, confirm trips and bookings read, then restore the candidate schema. Record owner, time, result. This session did not perform that rehearsal.

## Independent retest commands

```sh
# API, once per engine, isolated databases only
(cd api && DB_CONNECTION=pgsql DB_DATABASE=experience_test php artisan test --compact)
(cd api && DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3307 DB_DATABASE=experience_test DB_USERNAME=experience DB_PASSWORD=experience php artisan test --compact)

# Client
(cd mobile && npx expo install --check && npm run audit:production && npx tsc --noEmit)

# Isolated web, after exporting to mobile/dist-commercial and serving 4174
(cd mobile && PLAYWRIGHT_BROWSERS_PATH="$HOME/Library/Caches/ms-playwright" npx playwright test -c playwright.isolated.config.ts)
```

Read-only catalogue:

```sh
(cd api && php artisan experience:catalogue-family-report bangkok --json)
```

Confirm the process database before any migrate. Never run `migrate:fresh` against `experience` or production.

## Monitoring

Watch count mismatches, review failures, stale-edit conflicts, checkout errors, duplicate financial effects, pending cancellations, entitlement failures and Kids/Free catalogue anomalies. Pause immediately on data loss, duplicate charges or account leakage.

## Named ownership

| Gate | Role |
|---|---|
| S06 CI and deployed identity | Release engineering |
| S09 restore, rollback, incident | Operations |
| S10 pricing, policy, deletion, support | Product and privacy |
| S11 web decision | Web release owner |
| S12 iOS decision | iOS release owner |
| S13 Android decision | Android release owner |
| R02 catalogue curation | Discovery and data |
| E03 / S01 / S02 | Billing QA |
| G02 / S03 / S04 | Accessibility QA |

## Manual native scripts

Record platform, redacted build identifier, account alias, expected result, observed result and screenshot with personal data removed. Browser mocks cannot pass these cases.

### S01 Apple sandbox restore

Prerequisites: signed iOS candidate, Apple sandbox tester, second device or reinstall, API pointed at a non-production billing environment.  
Actions: note initial entitlement; purchase or use an existing sandbox month; delete and reinstall or open the second device; sign in as the same account; tap Restore; relaunch; refresh web; open Plan. Repeat expiry, cancel-with-paid-through, wrong account, offline retry.  
Expected: the correct account regains access; no second charge; the other account gains nothing.

### S02 Google Play sandbox restore

Same sequence on a Play sandbox account and second device or reinstall.

### S03 VoiceOver

iPhone candidate, VoiceOver on, default and enlarged text. Journey: Home, search, map list or named pin, Plan, first-view conflict, dismiss sheet, Bookings, restore/help. Expected: named actions, logical order, no trap, restored focus, announced counts and errors.

### S04 TalkBack

Same journey on an Android candidate.

### R02 production replica

Read-only. Record published, family_tagged, free_flag, sources, writes 0. Compare Kids and Free IDs with the unfiltered set. If family tags are missing, prepare a human-reviewed correction. Do not tag every venue family. Do not write production rows from engineering without that review.

## Financial reconciliation

Pending cancellations stay pending until the supplier confirms. Replay uses the original idempotency key. A changed quote needs a new consent. Delayed success webhooks must cancel once. Reconcile sandbox supplier records after any rehearsal. This session’s isolated sandbox booking was cancelled; live supplier reconciliation remains an owner task.
