# WAYOA Remediation Tracker

Baseline: 18 December 2026 audit (Europe/London). Fixture: Bangkok 25–26 Dec 2026.

| ID | Title | Phase | Owner modules | Status | Evidence |
|----|-------|-------|---------------|--------|----------|
| QA-01 | Confirm date/time before changing a plan | 1 | `AddToPlanSheet`, experience detail, itinerary add API | **verified** | Opening/cancelling sheet writes nothing; confirm POSTs once with `operation_id`; `VisitSchedulingTest` |
| QA-02 | Let travellers correct mistakes | 1 | `StopSheet`, trip UI, update/delete/restore API | **verified** | Move day, undo restore, lock; `VisitSchedulingTest` move + undo |
| QA-03 | Validate the actual visit window | 1 | `VisitWindowValidator`, add/update | **verified** | `VisitWindowValidatorTest` (9 cases) + feature refusal outside hours |
| QA-07 | Resolve repeat visits explicitly | 1 | add flow 409 + sheet choices | **verified** | `test_repeat_visit_requires_an_explicit_choice` |
| QA-08 | Keep counts and views consistent | 1 | trip `stop_count`, day counts from rendered items | **verified** | Move day updates day populations; API `stop_count` |
| QA-09 | Make “Should I change anything?” reliable | 1 | `PlanReviewService`, trip review → replan | **verified** | `test_plan_review_flags_an_invalid_late_visit`; UI never all-clear on failed check |
| QA-04 | Subscription state and paywall recovery | 2 | paywall refresh, entitlement cache on auth | **implemented** | Refresh access CTA + web restore copy; existing entitlement tests; short-viewport padding. Device IAP not re-run here |
| QA-05 | Booking classification and cancellation | 2 | `BookingService::payload`, bookings tab | **verified** | `BookingClassificationTest`; client uses `bucket` + year labels |
| QA-06 | Isolate test supplier data | 2 | `SandboxAccess`, offers/bookings | **verified** | `SandboxIsolationTest`; production hides sandbox from non-testers |
| QA-10 | Search intent and recovery | 3 | search empty states | **implemented** | Free-text empty copy; Playwright case added (not run in this session) |
| QA-11 | Verify map filtering end to end | 3 | CandidateBuilder free chip, map UI | **verified** | `MapFreeFilterTest`; map count/clear/empty |
| QA-12 | Responsive web, a11y, floating controls | 3 | `index.html`, paywall, map/search | **implemented** | Wider desktop `#root`; paywall refresh/scroll; map/search a11y counts. Full viewport matrix not screenshot-verified |

## Baseline / verification commands

| Command | Result |
|---------|--------|
| `php artisan test --compact tests/Unit/VisitWindowValidatorTest.php` | Pass (9) |
| `php artisan test --compact` (focused remediation + itinerary + gate) | Pass (44 tests / 161 assertions) |
| Full `php artisan test --compact` (pre-gate-list update) | 703/704 — only `SubscriptionGateCoverageTest` failed on new routes; list updated and re-verified |
| `cd mobile && npm run typecheck` | Pass |
| Playwright browser suite | Not re-exported/run in this session (CI still optional) |

## Implementation sequence (executed)

1. QA-03 `VisitWindowValidator` + unit tests
2. QA-01 confirm sheet + idempotent add + schedule preview
3. QA-07 repeat-visit 409 + client choices
4. QA-02 actions / undo / move day
5. QA-08 counts from rendered entries + `stop_count`
6. QA-09 `PlanReviewService` + trip review-first UX
7. QA-04 paywall refresh / web restore copy
8. QA-05 booking buckets + cancellation eligibility
9. QA-06 sandbox production boundary
10. QA-10 search empty recovery
11. QA-11 map Free = `is_free` + UI chrome
12. QA-12 responsive shell + paywall readability

## Rollback

- **No schema migrations** were added. Rollback = revert the deploy/commit.
- Config: `SANDBOX_TICKETS_IN_PRODUCTION` (default false). Setting true only for authorised testers in production via `BILLING_TESTER_EMAILS`.
- Idempotency keys reuse the existing `idempotency_keys` table (booking scope family); no new table.

## Release blockers checked

| Risk | Status |
|------|--------|
| Silent plan changes | Mitigated — sheet confirm required; cancel writes zero |
| Loss of user edits | Mitigated — undo token + plan version guard |
| Invalid schedules as valid | Mitigated — validator on add/update + plan review |
| Paid-user lockout | Existing entitlement authority retained; refresh CTA added |
| Incorrect real booking cancel | Server `cancellation.eligible`; history excluded |
| Test inventory to paying customers | Production sandbox gated to testers |

## Outstanding

- Native store IAP restore walk still owner/runbook-dependent.
- Playwright not run against a fresh web export in this session.
- Desktop layout uses a wider phone column (920px), not a true multi-pane desktop shell.
- Ask floating button overlay on non-scrolling map remains a residual layout risk.
- No dry-run classification report command for ambiguous legacy booking rows (policy preserved: never delete/relabel by supplier display text alone).
