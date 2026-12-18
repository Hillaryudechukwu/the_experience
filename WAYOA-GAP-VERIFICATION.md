# WAYOA gap verification matrix

**Candidate:** uncommitted worktree on `cursor/thailand-destination-buildout` at HEAD `381a401f875b32615ac04c05c417c177134e7567`  
**Audit contract:** WAYOA-Technical-Acceptance-Guide.md A01–G03 (34 cases)  
**Statuses:** PASS · FAIL · BLOCKED · NOT RUN  
**Rule:** PASS requires an exact commit or identified candidate, environment, fixture, executable test or manual sequence, expected and observed outcome, and evidence. Written code or a successful compile is not a pass.

This matrix replaces the pre-implementation baseline. Tracker labels from PR #92 were not inherited.

## Candidate and environment

| Item | Recorded value |
|---|---|
| Repository | `/Users/hillaryudechukwu/projects/Experince` |
| Branch / HEAD | `cursor/thailand-destination-buildout` / `381a401f875b32615ac04c05c417c177134e7567` |
| Working tree | Implementation is uncommitted. There is no new SHA. Reviewers must re-run against this worktree, not against a later commit that does not yet exist. |
| API | Laravel 13.32.0, PHP 8.4.15 |
| Client | Expo 57 / `wayoa` 1.0.2 |
| Web candidate | `mobile/dist/_expo/static/js/web/entry-f2931f86b12cab78afb695cc92158692.js`, served at `http://127.0.0.1:4173`, API baked as `http://127.0.0.1:8100/api` |
| Isolated API | `http://127.0.0.1:8100`, database `experience_test`, `BILLING_ENFORCED=false`, provider keys blank |
| Live local API | `http://127.0.0.1:8099` left running and unused for this verification |
| PostgreSQL | local 15, disposable `experience_test` |
| MariaDB | Docker `wayoa-mariadb-gap` 11.4.14 on host port 3307, database `experience_test` |
| Frozen product clock in tests | 2026-12-18; Bangkok trip fixtures 25–26 December 2026 |
| Browser | Playwright Chromium against the exported web build. Native iOS and Android devices were not available. |

`phpunit.xml` does not force `DB_CONNECTION`, so MariaDB runs exported `mysql` settings. Default artisan still points at local `pgsql experience`. Every verification migrate used `DB_DATABASE=experience_test`.

### Suite evidence

| Command | Working directory | Result |
|---|---|---|
| `DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=experience_test DB_USERNAME=hillaryudechukwu DB_PASSWORD= php artisan test --compact` | `api` | 775 passed, 2699 assertions, ended 2026-12-18T18:25:18Z |
| `DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3307 DB_DATABASE=experience_test DB_USERNAME=experience DB_PASSWORD=experience php artisan test --compact` | `api` | 775 passed, 2699 assertions, ended 2026-12-18T18:07:51Z |
| `PLAYWRIGHT_BROWSERS_PATH="$HOME/Library/Caches/ms-playwright" EXPO_PUBLIC_API_URL=http://127.0.0.1:8100/api npm run test:browser` | `mobile` | 206 passed, 2 skipped, 0 failed, ended 2026-12-18T18:03:30Z, bundle `entry-f293…` |
| `npx expo install --check` | `mobile` | up to date |
| `npm run audit:production` | `mobile` | baseline 3 high accepted |
| `npx tsc --noEmit` | `mobile` | exit 0 |

Playwright skips: date-night swap on phone and small phone, fixture-based. An earlier contended MariaDB run that reported 761/775 is invalid evidence; two suites migrated the same MariaDB `experience_test`. The clean MariaDB rerun is the recorded result.

Browser fixtures that needed a seeded city used the isolated 8100 API. After the final PostgreSQL suite, `experience_test` was reseeded with `migrate:fresh --seed` against `experience_test` only, then Gap F01 fixtures were inserted on that same database for the remaining map checks.

### Totals

| Status | Count | Cases |
|---|---|---|
| PASS | 32 | A01–A10, B01–B07, C01–C04, D01–D04, E01, E02, F01–F03, G01, G03 |
| FAIL | 0 | — |
| BLOCKED | 2 | E03, G02 |
| NOT RUN | 0 | — |
| Total | 34 | |

E03 cannot pass from a browser mock. G02 web keyboard, focus, modal, landscape and 200% zoom were observed; native VoiceOver/TalkBack and device enlarged-text were not run, so the case stays BLOCKED.

---

## A · Scheduling

### A01

- **Requirement ID:** A01
- **Root cause:** Manual preview and writes recorded inbound travel and never compared it with the previous finish.
- **Implementation approach:** Shared evaluator applies earliest arrival = previous end + inbound travel + inbound buffer. Preview, add, move, restore and review use the same decision.
- **Files modified:** `api/app/Domains/Itineraries/Services/VisitWindowValidator.php`, `ScheduleEvaluator.php`, `PlanReviewService.php`, `api/app/Http/Controllers/Api/ItineraryItemController.php`
- **Automated test reference:** `VisitWindowValidatorTest::test_inbound_travel_blocks_an_early_arrival_and_accepts_the_exact_minute`; `GapFixAcceptanceTest::test_a01_inbound_travel_blocks_1415_and_accepts_1445`
- **Expected behaviour:** Previous ends 14:00, travel 45 min, zero buffer. 14:15 blocked with a 30-minute deficit. 14:45 accepted.
- **Actual behaviour:** 14:15 returned 422 `unreachable_previous` with shortfall 30. 14:45 created the second stop.
- **Verification evidence:** PostgreSQL and MariaDB suites above; `FixedRoutingProvider(45)`.
- **Outstanding dependencies:** None.
- **Final status:** PASS

### A02

- **Requirement ID:** A02
- **Root cause:** Outbound travel and buffer were omitted on manual writes. Stored previous-leg minutes stayed 0 after a manual add.
- **Implementation approach:** Latest finish = next start − outbound travel − outbound buffer. Route direction is taken from the ordered neighbour pair.
- **Files modified:** `VisitWindowValidator.php`, `ScheduleEvaluator.php`, `ItineraryItemController.php`
- **Automated test reference:** `VisitWindowValidatorTest::test_outbound_buffer_rejects_1529_and_allows_1530`; `GapFixAcceptanceTest::test_a02_onward_travel_and_buffer_reject_1529_and_allow_1530`
- **Expected behaviour:** Visit ends 15:00, onward travel 20 min, buffer 10 min. 15:29 rejected, 15:30 allowed.
- **Actual behaviour:** Both engines passed the unit and feature assertions. `FixedRoutingProvider(20, 45)` supplied the onward leg.
- **Verification evidence:** Dual-engine full suites.
- **Outstanding dependencies:** None.
- **Final status:** PASS

### A03

- **Requirement ID:** A03
- **Root cause:** Unknown hours returned immediately and hid travel and overlap errors.
- **Implementation approach:** Hard constraints are evaluated independently of hours. Acknowledgement applies only to `hours_unconfirmed`.
- **Files modified:** `VisitWindowValidator.php`, `ScheduleEvaluator.php`, `PlanReviewService.php`, `ItineraryItemController.php`
- **Automated test reference:** `VisitWindowValidatorTest::test_unknown_hours_do_not_hide_a_travel_error`; `GapFixAcceptanceTest::test_a03_acknowledging_unknown_hours_does_not_clear_travel_or_create_a_row`; `test_a03_acknowledging_hours_does_not_clear_outbound_or_overlap`; `test_a03_review_keeps_partial_coverage_when_hours_and_travel_conflict`
- **Expected behaviour:** Hours warning and travel or overlap error both remain. No row is created.
- **Actual behaviour:** Acknowledgement left the hard error in place and inserted no row. Review kept partial coverage beside the definite conflict.
- **Verification evidence:** Dual-engine full suites.
- **Outstanding dependencies:** None.
- **Final status:** PASS

### A04

- **Requirement ID:** A04
- **Root cause:** Tentative consent existed, but review had to keep the unverified stop visible after the shared evaluator landed.
- **Implementation approach:** Add still requires hours acknowledgement. Review lists the unverified stop and withholds all-clear.
- **Files modified:** `PlanReviewService.php`, `ItineraryItemController.php`, `mobile/app/(tabs)/trip.tsx`
- **Automated test reference:** `GapFixAcceptanceTest::test_a04_unknown_hours_need_consent_and_review_is_not_all_clear`; `VisitSchedulingTest::test_plan_review_treats_unknown_hours_as_partial_not_as_an_issue`
- **Expected behaviour:** No save without consent. Review identifies the unverified stop. No unqualified all-clear.
- **Actual behaviour:** Unacknowledged add returned 422 and wrote nothing. Acknowledged add created the row. Review `all_clear` was false, coverage `partial`, `unverified` non-empty.
- **Verification evidence:** Dual-engine full suites.
- **Outstanding dependencies:** None.
- **Final status:** PASS

### A05

- **Requirement ID:** A05
- **Root cause:** Hours rules existed, but the 60/61, lunch-split and inclusive last-admission boundaries were not all asserted, and generation did not share the evaluator.
- **Implementation approach:** Keep hours rules on the shared validator. Add the boundary tests. Generation refuses placements the evaluator would block.
- **Files modified:** `VisitWindowValidator.php`, `ScheduleEvaluator.php`, `ItineraryPlanner.php`, `ItineraryReplanner.php`
- **Automated test reference:** `VisitWindowValidatorTest::test_exact_closing_boundary_is_accepted_when_visit_ends_at_close`; `test_a_sixty_one_minute_visit_overruns_a_one_hour_window`; `test_a_visit_cannot_span_a_lunch_closure`; `test_holiday_exception_overrides_weekly_hours`; `test_inclusive_last_admission_accepts_the_boundary_minute`; `test_last_admission_blocks_a_late_start`
- **Expected behaviour:** 09:00 for 60 minutes accepted against 08:00–10:00. 61 minutes, lunch split and holiday closure rejected. Inclusive last admission accepted at the boundary.
- **Actual behaviour:** Those unit assertions passed on both engines. The lunch-split test accepts `visit_overruns_close` or `split_interval`; the required result is rejection of a visit that cannot fit one open window.
- **Verification evidence:** Dual-engine full suites.
- **Outstanding dependencies:** None.
- **Final status:** PASS

### A06

- **Requirement ID:** A06
- **Root cause:** Overnight spill already existed. Destination-local parse silently shifted a London DST gap and guessed a repeated hour.
- **Implementation approach:** `LocalClock` refuses a nonexistent local time and requires an explicit offset for a repeated hour. Controllers parse through that clock.
- **Files modified:** `api/app/Domains/Itineraries/Services/LocalClock.php`, `ItineraryItemController.php`
- **Automated test reference:** `VisitWindowValidatorTest::test_overnight_spillover_accepts_0030_for_sixty_minutes`; `LocalClockTest`; `GapFixAcceptanceTest::test_a06_london_dst_gap_is_refused`
- **Expected behaviour:** 00:30 for 60 minutes accepted on an 18:00–02:00 previous evening. DST gap refused. Repeated hour not guessed.
- **Actual behaviour:** Spillover unit test passed. Gap add on 2026-03-29 01:30 returned 422 and wrote no row. Isolated HTTP add of British Museum at 2026-10-25 01:30 without an offset returned 422 `That local time happens twice because the clocks change. Choose which occurrence you mean.` The same add with `ambiguous_offset=+00:00` passed the clock and was then refused because the museum is closed at 01:30. Offset acceptance of both occurrences is covered by `LocalClockTest`.
- **Verification evidence:** Dual-engine suites; `/tmp/wayoa-g02-scroll-a06.json`.
- **Outstanding dependencies:** None.
- **Final status:** PASS

### A07

- **Requirement ID:** A07
- **Root cause:** Preview, add, move, restore, generation, rebuild and review used separate feasibility paths. Restore skipped hours.
- **Implementation approach:** One evaluator for the writers. Generation and rebuild refuse a closed placement. Review flags existing bad data.
- **Files modified:** `ScheduleEvaluator.php`, `ItineraryPlanner.php`, `ItineraryReplanner.php`, `DateNightPlanner.php`, `PlanReviewService.php`, `ItineraryItemController.php`
- **Automated test reference:** `GapFixAcceptanceTest::test_a07_preview_and_add_share_the_closed_reason`; `test_a07_closed_slot_is_refused_on_move_restore_and_review`; `test_a07_generation_and_rebuild_do_not_place_a_closed_visit`
- **Expected behaviour:** The same invalid fixture produces the same blocking reason. No automatic invalid placement.
- **Actual behaviour:** Preview and add shared the closed reason. Move, restore and review refused the closed slot. Generation and rebuild did not place it.
- **Verification evidence:** Dual-engine full suites.
- **Outstanding dependencies:** None.
- **Final status:** PASS

### A08

- **Requirement ID:** A08
- **Root cause:** Anchor overlap was checked. Adjacent travel to a fixed event was not. Missing travel was treated as verified zero after a manual add.
- **Implementation approach:** Anchors join the neighbour set. Missing coordinates are `travel_unconfirmed`. A routing throw is `travel_unavailable`.
- **Files modified:** `ScheduleEvaluator.php`, `VisitWindowValidator.php`, `ItineraryItemController.php`
- **Automated test reference:** `GapFixAcceptanceTest::test_a08_travel_to_a_fixed_event_is_refused_and_the_anchor_stays`; `test_a08_overlap_and_missing_route_are_refused`; `VisitWindowValidatorTest::test_unavailable_travel_is_distinct_from_unknown_travel`
- **Expected behaviour:** Adjacent travel into a 15:00–16:00 event and a direct overlap are both rejected. The locked event stays. Missing route is uncertainty.
- **Actual behaviour:** Both refusals passed. The anchor row was unchanged. Missing and failed routes stayed distinct from a verified zero.
- **Verification evidence:** Dual-engine full suites.
- **Outstanding dependencies:** None.
- **Final status:** PASS

### A09

- **Requirement ID:** A09
- **Root cause:** Confirm and idempotent replay already existed. Dismissal and lost-response recovery needed a fresh browser run on the candidate bundle. A lost 201 could leave the client thinking the add failed.
- **Implementation approach:** Keep the confirm sheet. Replay an identical `operation_id`. Recover the client from a lost successful response by reloading the trip.
- **Files modified:** `mobile/app/experience/[id].tsx`, `mobile/src/api/hooks.ts`, `ItineraryItemController.php`
- **Automated test reference:** `VisitSchedulingTest::test_double_submit_with_the_same_operation_id_creates_one_entry`; `test_schedule_preview_does_not_write_the_itinerary`
- **Expected behaviour:** Back, Escape and Cancel write nothing. Confirm creates one occurrence. A lost response does not create a second trip.
- **Actual behaviour:** On bundle `entry-f293…` against 8100: Cancel 0 posts, sheet closed; Escape after a 500 ms wait 0 posts, sheet closed; browser Back 0 posts. Confirm returned 201 once. After the first POST was aborted following a server 201, recovery landed on `/trip` with one item, Hampstead Heath and the bathing ponds, and one durable occurrence.
- **Verification evidence:** `/tmp/wayoa-a09-e01.json`; `/tmp/wayoa-a09-e01/`; dual-engine idempotency tests. Escape immediately after reopen can miss because React Native Web closes the modal on keyup; the recorded run waited 500 ms.
- **Outstanding dependencies:** None for web. Native sheet dismissal was not separately device-tested.
- **Final status:** PASS

### A10

- **Requirement ID:** A10
- **Root cause:** Review failure UI existed. Unknown, closed and unavailable were not fully separated, and a failed hours refresh had no dedicated preservation path.
- **Implementation approach:** Distinct codes for unknown hours, closed venues and unavailable travel. Failed review never claims all-clear. Failed hours refresh keeps the previous timestamp.
- **Files modified:** `VisitWindowValidator.php`, `PlanReviewService.php`, `api/app/Domains/Places/Actions/RefreshPlaceHours.php`, `GooglePlaceHoursSource.php`, `TripController.php`
- **Automated test reference:** `GapFixAcceptanceTest::test_a10_unknown_closed_and_failed_review_stay_distinct`; `test_a10_failed_hours_refresh_keeps_the_previous_timestamp`; `test_a10_stale_hours_keep_review_from_claiming_all_clear`; `test_a10_failed_review_is_never_all_clear`
- **Expected behaviour:** Unknown, closed and unavailable stay distinct. Failed refresh preserves the old timestamp. Failed review is not success.
- **Actual behaviour:** Closed returned `closed`. Unknown hours returned `hours_unconfirmed`. A failing router returned `travel_unavailable`. The previous verification timestamp was unchanged. Failed and stale review withheld all-clear.
- **Verification evidence:** Dual-engine full suites. The failing router was bound before the first request.
- **Outstanding dependencies:** Live Google hours refresh was not called. Tests used the adapter boundary.
- **Final status:** PASS

---

## B · Edit integrity

`itineraries.version` remains generation identity (`unique(trip_id, version)`). Ordinary edits use `edit_revision`. `expected_revision` is optional so older clients stay compatible.

### B01

- **Requirement ID:** B01
- **Root cause:** Undo checked generation `version` and `is_current`. An ordinary add did not bump `version`, so undo could restore over a later stop.
- **Implementation approach:** Undo is bound to the post-delete `edit_revision`. A occupied slot conflicts. Rejection does not increment the revision.
- **Files modified:** `ItineraryRevision.php`, `ItineraryItemController.php`, migration `2026_12_18_140000_add_itinerary_edit_revision_and_repeat_acks.php`
- **Automated test reference:** `GapFixAcceptanceTest::test_b01_undo_does_not_overwrite_a_later_stop_in_the_same_slot`
- **Expected behaviour:** After Y occupies X's time, undo of X conflicts, Y stays, X stays absent.
- **Actual behaviour:** The feature test passed on both engines.
- **Verification evidence:** Dual-engine full suites.
- **Outstanding dependencies:** None.
- **Final status:** PASS

### B02

- **Requirement ID:** B02
- **Root cause:** Restore was cache plus insert without a trip lock. Sequential tests cannot prove two connections.
- **Implementation approach:** Lock the current plan, restore once, increment the revision once. Workers use independently committed fixtures.
- **Files modified:** `ConcurrentRestoreTest.php`, `api/tests/Support/concurrent_restore_worker.php`, `ItineraryItemController.php`
- **Automated test reference:** `ConcurrentRestoreTest::test_two_workers_restore_the_same_stop_once`
- **Expected behaviour:** Exactly one restored occurrence and one revision increase. Retry returns a consistent result.
- **Actual behaviour:** The concurrent test passed inside both full suites on PostgreSQL and MariaDB.
- **Verification evidence:** Dual-engine full suites. Concurrent tests truncate in `tearDown` so they do not poison `RefreshDatabase`.
- **Outstanding dependencies:** None.
- **Final status:** PASS

### B03

- **Requirement ID:** B03
- **Root cause:** PATCH had no expected revision. Last write won. After a rebuild accept, a stale edit of an old item still returned 200 until `lockCurrentPlan` rejected a non-current itinerary.
- **Implementation approach:** Writers lock the current plan and reject a stale `expected_revision` or an obsolete itinerary. Accepting a rebuild bumps the newly current plan's `edit_revision`.
- **Files modified:** `ItineraryRevision.php`, `StalePlan.php`, `ItineraryReplanner.php`, `ItineraryItemController.php`, `mobile/src/api/hooks.ts`
- **Automated test reference:** `GapFixAcceptanceTest::test_b03_stale_revision_is_rejected`; `test_b03_a_stale_edit_is_rejected_after_a_rebuild_is_accepted`; `ConcurrentEditTest::test_two_workers_editing_the_same_revision_produce_one_winner`
- **Expected behaviour:** One of two edits against the same revision succeeds. The other receives a stale conflict. The same holds during rebuild.
- **Actual behaviour:** Sequential stale edit returned 409. After rebuild accept, the old item edit was rejected. Concurrent workers produced one winner on both engines.
- **Verification evidence:** Dual-engine full suites.
- **Outstanding dependencies:** Older clients that omit `expected_revision` remain last-write compatible by design.
- **Final status:** PASS

### B04

- **Requirement ID:** B04
- **Root cause:** Actor-scoped undo and operation keys existed. Expired token, wrong account, wrong trip, obsolete plan and altered payload were not all asserted.
- **Implementation approach:** Keep actor scoping. Reject expired undo, account B, wrong trip, obsolete plan and key reuse with a different payload. Account B cannot consume A's undo.
- **Files modified:** `ItineraryItemController.php`, `ItineraryRevision.php`
- **Automated test reference:** `GapFixAcceptanceTest::test_b04_another_account_cannot_use_someone_elses_undo_token`; `test_b04_another_account_cannot_edit_or_read_the_wrong_trip`; `test_b04_undo_is_rejected_after_the_plan_is_rebuilt`; `test_b04_expired_undo_and_altered_operation_do_not_write`; `VisitSchedulingTest::test_the_same_operation_id_from_another_traveller_is_not_replayed`
- **Expected behaviour:** No leakage and no writes. Wrong account cannot consume A's undo.
- **Actual behaviour:** Those tests passed on both engines.
- **Verification evidence:** Dual-engine full suites.
- **Outstanding dependencies:** None.
- **Final status:** PASS

### B05

- **Requirement ID:** B05
- **Root cause:** Day `stop_count` is derived from rendered items. The 3→4→3→4→3 sequence was not proven across reload, second read, map coordinates and share text.
- **Implementation approach:** Keep derived counts. Invalidate trip reads after commit. Assert the sequence on the API and in the browser.
- **Files modified:** `ItineraryItemController.php`, `TripController.php`, `mobile/app/(tabs)/trip.tsx`
- **Automated test reference:** `GapFixAcceptanceTest::test_b05_day_counts_follow_add_remove_undo_and_move`; `VisitSchedulingTest::test_moving_an_item_to_another_day_updates_counts`
- **Expected behaviour:** Friday counts 3→4→3→4→3. Saturday increases by one. Timeline, details, map and share agree.
- **Actual behaviour:** API test: Friday ended at 3, Saturday at 1, second GET agreed, moved item id and lat/lng present. Browser on Gap F01: sequence `[3,4,3,4,3]`, Saturday 1, second Friday 3, titles agreed, map coordinates present, trip showed Friday K1/K2/C1 and Saturday H1, share text listed Friday 10:00/12:00/16:00 and Saturday 11:00 H1, H1 detail opened. H1 was added at 14:00 because the fixture closes at 18:00.
- **Verification evidence:** Dual-engine suites; `/tmp/wayoa-remaining-verify.json`; `/tmp/wayoa-remaining/b05-trip.png`.
- **Outstanding dependencies:** None.
- **Final status:** PASS

### B06

- **Requirement ID:** B06
- **Root cause:** Lock worked. Replace was missing. `booking_id` was unused. Removing a plan link had to stay separate from cancellation.
- **Implementation approach:** Atomic replace. Server refuses edits of locked or booked stops. Unlink does not cancel the booking. Rebuild keeps protected entries until accept.
- **Files modified:** `ItineraryItemController.php`, `ItineraryReplanner.php`, `api/routes/api.php`
- **Automated test reference:** `GapFixAcceptanceTest::test_b06_replace_is_atomic_and_removing_a_link_does_not_cancel_a_booking`; `test_b06_locked_and_booked_stops_cannot_be_moved_or_replaced`; `test_c04_rebuild_keeps_locked_booked_and_fixed_entries_until_accepted`
- **Expected behaviour:** Locks enforced server-side. Replace is atomic. Removing a link does not cancel the booking. Rebuild preserves protected entries.
- **Actual behaviour:** Those tests passed on both engines. `POST /api/itinerary-items/{item}/replace` is the additive route.
- **Verification evidence:** Dual-engine full suites.
- **Outstanding dependencies:** None.
- **Final status:** PASS

### B07

- **Requirement ID:** B07
- **Root cause:** Preview was advisory. Confirm did not revalidate a stale revision. Cache eviction on undo had to fail safely.
- **Implementation approach:** Revalidate on commit. Replay a lost response. A missing undo cache entry fails without recreating a reservation.
- **Files modified:** `ItineraryItemController.php`, `mobile/src/api/hooks.ts`, `mobile/app/experience/[id].tsx`
- **Automated test reference:** `GapFixAcceptanceTest::test_b07_stale_preview_revision_does_not_write`; `VisitSchedulingTest::test_undo_revalidates_hours_and_keeps_the_token_when_restore_is_refused`
- **Expected behaviour:** No stale overwrite or duplicate. User input retained and a recovery action offered.
- **Actual behaviour:** Stale `expected_revision` after a later add returned 409 and left the item count unchanged. A09 browser recovery reloaded the trip after a lost 201.
- **Verification evidence:** Dual-engine suites; `/tmp/wayoa-a09-e01.json`.
- **Outstanding dependencies:** None.
- **Final status:** PASS

---

## C · Repeat intent

### C01

- **Requirement ID:** C01
- **Root cause:** Repeat prompt and `move_existing` existed. Cancel and failed-move preservation needed a fresh assertion.
- **Implementation approach:** Cancel writes nothing. Move keeps one occurrence. A failed move leaves Saturday intact.
- **Files modified:** `ItineraryItemController.php`
- **Automated test reference:** `GapFixAcceptanceTest::test_c01_cancel_writes_nothing_and_move_keeps_one_visit`; `test_c01_failed_move_leaves_the_saturday_visit`; `VisitSchedulingTest::test_repeat_visit_requires_an_explicit_choice`
- **Expected behaviour:** Cancel writes nothing. Move keeps a single occurrence. Failed move leaves Saturday intact.
- **Actual behaviour:** Those tests passed on both engines.
- **Verification evidence:** Dual-engine full suites.
- **Outstanding dependencies:** None.
- **Final status:** PASS

### C02

- **Requirement ID:** C02
- **Root cause:** Review warned on every repeat. Rebuild dropped already-placed experiences, including intentional repeats.
- **Implementation approach:** Persist acknowledgements against selected occurrence IDs. Review suppresses only those. Rebuild keeps acknowledged repeats. A third unapproved visit still prompts.
- **Files modified:** `RepeatAcknowledgementMap.php`, `PlanReviewService.php`, `ItineraryReplanner.php`, migration adding `repeat_acknowledgements`
- **Automated test reference:** `GapFixAcceptanceTest::test_c02_acknowledged_repeats_survive_review`; `test_c02_rebuild_keeps_acknowledged_repeats_and_a_third_visit_prompts`
- **Expected behaviour:** Both intended visits survive review, refresh and rebuild without repeated warnings. A third visit still prompts.
- **Actual behaviour:** Those tests passed on both engines.
- **Verification evidence:** Dual-engine full suites.
- **Outstanding dependencies:** None.
- **Final status:** PASS

### C03

- **Requirement ID:** C03
- **Root cause:** Repeat acceptance was not persisted, so a timing issue could not be shown to survive an accept.
- **Implementation approach:** Accept applies only to the chosen visit IDs. Timing issues remain.
- **Files modified:** `PlanReviewService.php`, `RepeatAcknowledgementMap.php`, `TripController.php`
- **Automated test reference:** `GapFixAcceptanceTest::test_c03_accepting_repeats_leaves_a_timing_issue`
- **Expected behaviour:** After accepting repeats, the timing issue remains. Review actions affect only the chosen visits.
- **Actual behaviour:** The feature test passed on both engines.
- **Verification evidence:** Dual-engine full suites.
- **Outstanding dependencies:** None.
- **Final status:** PASS

### C04

- **Requirement ID:** C04
- **Root cause:** Rebuild already produced a non-current proposal. Cancel and protected-entry preview needed a revision assertion.
- **Implementation approach:** Keep proposal-only rebuild. Cancel leaves the current plan and `edit_revision` unchanged. Locked, booked and fixed entries stay visible until accept.
- **Files modified:** `ItineraryReplanner.php`, `TripController.php`
- **Automated test reference:** `GapFixAcceptanceTest::test_c04_cancelling_a_replan_leaves_the_plan_and_revision`; `test_c04_rebuild_keeps_locked_booked_and_fixed_entries_until_accepted`
- **Expected behaviour:** Changes are shown before apply. Cancel preserves the original plan and revision.
- **Actual behaviour:** After replan without accept, current itinerary id, revision and item count were unchanged. The rebuild preview kept locked, booked and fixed entries.
- **Verification evidence:** Dual-engine full suites.
- **Outstanding dependencies:** None.
- **Final status:** PASS

---

## D · Bookings

### D01

- **Requirement ID:** D01
- **Root cause:** Buckets used terminal state and start versus now. An undated non-terminal booking was treated as upcoming.
- **Implementation approach:** Undated records are labelled `Date needs verification` and are not cancellable. History stays out of upcoming. Client shows year and local time with `en-GB`.
- **Files modified:** `BookingService.php`, `mobile/app/(tabs)/bookings.tsx`
- **Automated test reference:** `BookingClassificationTest::test_payload_separates_upcoming_from_history_by_start_time`; `GapFixAcceptanceTest::test_d01_undated_bookings_are_labelled_and_history_is_not_upcoming`
- **Expected behaviour:** 15 Oct and 7 Nov 2026, cancelled and refunded records are history. Future and ongoing stay upcoming. Unknown date is labelled. History has no cancel action.
- **Actual behaviour:** Classification test placed 15 Oct, 7 Nov, cancelled and refunded in history and refused cancel on the past rows. Undated payload used `Date needs verification` and `cancellation.eligible` false.
- **Verification evidence:** Dual-engine full suites.
- **Outstanding dependencies:** None.
- **Final status:** PASS

### D02

- **Requirement ID:** D02
- **Root cause:** Eligibility was “start not passed” plus provider capability. There was no quote in minor units.
- **Implementation approach:** Quote fee, refund, currency, expiry and supplier reference. Inclusive cutoff. Requote after expiry.
- **Files modified:** `CancellationQuote.php`, `BookingService.php`, `BookingController.php`, `api/routes/api.php`
- **Automated test reference:** `GapFixAcceptanceTest::test_d02_quote_uses_the_cutoff_and_the_fee`; `test_d02_one_second_before_the_cutoff_is_still_cancellable`
- **Expected behaviour:** One second before and exactly at an inclusive cutoff remain cancellable. One second after is not. £26 with a £5 fee refunds £21, stored as 2100 minor units.
- **Actual behaviour:** Quote returned `fee_minor` 500 and `refund_minor` 2100 at the cutoff. One second later `cancellable` was false. Exact cutoff remained cancellable with refund 2100.
- **Verification evidence:** Dual-engine full suites.
- **Outstanding dependencies:** Live supplier terms were not called. Fixtures used sandbox `cancellation_terms`.
- **Final status:** PASS

### D03

- **Requirement ID:** D03
- **Root cause:** Cancel had no quote hash, no pending timeout state, and no late-confirmation reconcile. The product has no booking webhook route.
- **Implementation approach:** Server rejects a changed quote and a non-cancellable policy. Timeout stays pending and does not call the supplier twice. Actor-owned `POST /bookings/{id}/cancellation-reconcile` applies a late confirmation once.
- **Files modified:** `BookingService.php`, `BookingController.php`, `SandboxTicketProvider.php`, `ReportsCancellationStatus.php`, `mobile/app/(tabs)/bookings.tsx`
- **Automated test reference:** `GapFixAcceptanceTest::test_d03_a_changed_quote_is_rejected_and_timeout_stays_pending`; `test_d03_timeout_stays_pending_and_late_confirmation_cancels_once`
- **Expected behaviour:** Server enforces terms. No silent fee increase, duplicate refund or false success.
- **Actual behaviour:** Changed quote returned `quote_changed` and left the booking confirmed. Non-cancellable cancel left the booking confirmed. Timeout left `CancelRequested`, retry did not call the supplier again, pending reconcile stayed pending, late confirmation cancelled once, a second reconcile stayed cancelled, supplier cancel count remained 1.
- **Verification evidence:** Dual-engine full suites. Route scan found no booking callback or webhook URI.
- **Outstanding dependencies:** A future supplier webhook can call the same reconcile path. None exists in this candidate.
- **Final status:** PASS

### D04

- **Requirement ID:** D04
- **Root cause:** Offer and create paths were gated. List, show, live flags and export needed the same production boundary. Legacy ambiguous rows had to be preserved and counted only.
- **Implementation approach:** Ordinary production accounts never receive sandbox inventory. A test account sees it only when the production flag is on. `experience:sandbox-legacy-report --json` prints counts only.
- **Files modified:** `OfferService.php`, `SandboxTicketProvider.php`, `BookingController.php`, `SandboxLegacyReportCommand.php`
- **Automated test reference:** `GapFixAcceptanceTest::test_d04_ordinary_production_accounts_do_not_see_sandbox_bookings`; `test_d04_ordinary_production_accounts_see_no_sandbox_offers_or_export_bookings`; `test_d04_ordinary_production_accounts_cannot_open_sandbox_bookings`; `test_d04_production_flag_reveals_sandbox_and_legacy_rows_are_counted_only`
- **Expected behaviour:** Ordinary account never receives test inventory. Test account sees it only under the intended configuration. Ambiguous legacy rows are preserved. Report prints counts only.
- **Actual behaviour:** Those tests passed. Flag-on production listed sandbox and legacy rows. The report counted 1 sandbox and 1 ambiguous row and did not print the legacy reference or id. The legacy provider value was unchanged.
- **Verification evidence:** Dual-engine full suites. A later read-only report against the default local `experience` database returned zero counts and wrote nothing.
- **Outstanding dependencies:** Production configuration itself was not changed.
- **Final status:** PASS

---

## E · Paid access

### E01

- **Requirement ID:** E01
- **Root cause:** Paywall already returned entitled users, but the intended internal route after an old paywall visit was not proven on the candidate build.
- **Implementation approach:** Server `can_use` remains authoritative. Entitled visitors to `/paywall?next=/trip` return to `/trip`. Inactive users stay gated. Unpaid deep links keep `next`.
- **Files modified:** `mobile/app/paywall.tsx`, `mobile/app/(tabs)/_layout.tsx`, `mobile/src/lib/usePaywallOn402.ts`
- **Automated test reference:** `mobile/tests/browser/paywall.spec.ts` (`an unpaid deep link to Plan stays on the paywall`; entitled paywall leave)
- **Expected behaviour:** Entitled user returns to the intended internal route without repurchase or loop. Inactive user remains gated.
- **Actual behaviour:** Isolated browser: entitled `/paywall?next=%2Ftrip` landed on `/trip`. Playwright: unpaid `/trip` stayed on `/paywall` with `next`. Isolated 8100 has billing unenforced, so unpaid evidence used mocked entitlement or the paywalled Playwright routes.
- **Verification evidence:** `/tmp/wayoa-a09-e01.json`; `/tmp/wayoa-candidate-remaining.json`; Playwright 206/2/0.
- **Outstanding dependencies:** Native store purchase UI was not exercised.
- **Final status:** PASS

### E02

- **Requirement ID:** E02
- **Root cause:** Logout cleared the query cache, but an in-flight entitlement from account A could still land after a switch to B. Cache key now includes `entitlementScope`.
- **Implementation approach:** Sign-in and sign-out bump the scope. Timeout shows a retry. Paid-through, expiry and renewal follow the server.
- **Files modified:** `mobile/src/api/hooks.ts`, `mobile/app/paywall.tsx`, `mobile/app/subscription.tsx`
- **Automated test reference:** `mobile/tests/browser/subscription.spec.ts`; isolated browser sequence on 8100
- **Expected behaviour:** No cross-account result. Clear retry on outage. Backend enforces entitlement at the paid boundary.
- **Actual behaviour:** After A was slow-entitled and the session switched to unpaid B, the app landed on `/paywall`. Timeout showed `We couldn't check your access` and Try again. Recovery opened `/`. Paid-through opened `/`. Expired opened `/paywall`. Renewed `/paywall?next=/trip` opened `/trip`. Accounts were registered on isolated `experience_test` only.
- **Verification evidence:** `/tmp/wayoa-e02-verify.json`; Playwright subscription specs.
- **Outstanding dependencies:** None for web. Native account switch was not device-tested.
- **Final status:** PASS

### E03

- **Requirement ID:** E03
- **Root cause:** Native restore UI exists. This workspace has no App Store or Play sandbox device session.
- **Implementation approach:** Keep platform restore. Record a device runbook. Browser mocks cannot pass this case.
- **Files modified:** none for native restore in this candidate beyond existing restore entry points
- **Automated test reference:** none that can pass E03
- **Expected behaviour:** On each supported native store sandbox, reinstall or use a second device and restore. The correct account regains access.
- **Actual behaviour:** Not executed on iOS or Android.
- **Verification evidence:** No device build, platform screenshot or redacted store receipt was captured.
- **Outstanding dependencies:** iOS sandbox tester, Android licence tester, a store build of this candidate, and a second device or reinstall. Runbook: sign in as the purchasing account, restore, confirm `can_use` from `/billing/entitlement`, repeat on the other platform, record build number and redact the receipt.
- **Final status:** BLOCKED

---

## F · Search and map

Map chips are multi-select OR. Free maps to `is_free`. Kids maps to category `family`. The map surface renders markers and a selected-pin sheet. It has no separate result list.

### F01

- **Requirement ID:** F01
- **Root cause:** Free had API coverage. Kids and Free were not asserted by returned IDs on both API and markers.
- **Implementation approach:** Seed overlapping sets. Assert IDs, not counts.
- **Files modified:** `DiscoveryController.php`, `CandidateBuilder.php` (existing Free mapping retained), `GapFixAcceptanceTest.php`, `mobile/app/(tabs)/map.tsx`
- **Automated test reference:** `GapFixAcceptanceTest::test_f01_kids_and_free_return_the_expected_ids`
- **Expected behaviour:** Kids returns K1 and K2. Free returns K1 and C1. API, markers and rendered results agree despite equal counts.
- **Actual behaviour:** PHPUnit asserted those ID sets. Isolated HTTP returned the same IDs. Browser markers: Kids `[k1,k2]`, Free `[k1,c1]`, label `2 places match your filters`. Control was absent from both filters.
- **Verification evidence:** Dual-engine suites; `/tmp/wayoa-f03-http.json`; `/tmp/wayoa-leftover-verify.json`; `/tmp/wayoa-leftover/f01-kids.png`. Fixture IDs from the first browser run are in `/tmp/wayoa-f01-ids.json` as rewritten after the later reseed.
- **Outstanding dependencies:** None.
- **Final status:** PASS

### F02

- **Requirement ID:** F02
- **Root cause:** Chip combinations, clear, stale responses, return from details, zoom, pan and overlapping selection were not proven by IDs.
- **Implementation approach:** Keep query keys on the filter set. Ignore superseded responses. Clear restores the unfiltered set.
- **Files modified:** `mobile/app/(tabs)/map.tsx`, `mobile/src/api/hooks.ts`
- **Automated test reference:** browser sequence against Gap F01; F01 API test for Kids and Free
- **Expected behaviour:** Remaining chips, combinations, clear, zoom, pan, rapid changes and return from details match declared semantics and bounds. Late responses cannot restore obsolete markers. Overlapping markers remain selectable.
- **Actual behaviour:** Fresh Gap F01 run: unfiltered six IDs; Food `[k2]`; Culture `[c1, control]`; Hidden `[h1]`; Must see `[m1]`; Kids+Free `[k1]`; Clear restored all six. Earlier run: rapid Food ended on K2; delayed Culture then Food ended on K2; sheet opened K2; details opened; Back returned to `/map` with K2. Wheel zoom changed 16 to 18 and kept all six IDs. Pan changed centre and kept six markers inside the recorded bounds. Pin click opened the K1 Kids Free sheet. Leaflet zoom control is off; wheel zoom is the web path.
- **Verification evidence:** `/tmp/wayoa-final-remaining.json`; `/tmp/wayoa-remaining-verify.json`; `/tmp/wayoa-f02-zoom.json`; `/tmp/wayoa-final-remaining/f02-map.png`.
- **Outstanding dependencies:** Native pinch zoom was not device-tested.
- **Final status:** PASS

### F03

- **Requirement ID:** F03
- **Root cause:** Exact-match ranking existed. Thai queries were dropped because `str_word_count` is Latin-only. Nonsense named queries showed budget or time advice. Offline error had to stay distinct from empty.
- **Implementation approach:** Unicode word count. Named queries do not receive budget or time advice. Offline copy stays an error.
- **Files modified:** `IntentParser.php`, `RecommendationService.php`, `SearchRelevanceTest.php`, search UI
- **Automated test reference:** `SearchRelevanceTest::test_museum_siam_ranks_first_when_the_venue_is_in_the_city`; `test_unknown_text_does_not_suggest_loosening_the_budget`; `test_a_local_script_query_does_not_return_unrelated_places`; `mobile/tests/browser/search.spec.ts`
- **Expected behaviour:** Museum Siam ranks first. Nonsense and local script do not invent advice. Error differs from empty. Clear and Back preserve context.
- **Actual behaviour:** HTTP: Museum Siam first; whitespace still Museum Siam; nonsense empty with notice null; Thai empty with notice null. Browser: Museum Siam first; nonsense empty with no budget or time advice; Thai honest empty; Back restored Museum Siam; Clear restored the search home; offline showed `Search did not load` and Try again.
- **Verification evidence:** Dual-engine suites; `/tmp/wayoa-f03-http.json`; `/tmp/wayoa-leftover-verify.json`; `/tmp/wayoa-leftover/f03-offline.png`; Playwright search specs.
- **Outstanding dependencies:** None.
- **Final status:** PASS

---

## G · Layout and accessibility

### G01

- **Requirement ID:** G01
- **Root cause:** A wider shell did not prove that Ask, the tab bar and the paywall left headings and final actions usable at the required viewports.
- **Implementation approach:** Reserve Ask clearance on tab rows. Keep the paywall scrollable. Capture the five viewports on Home, Map, Plan, detail, Bookings and paywall.
- **Files modified:** `mobile/src/components/primitives.tsx`, `mobile/app/(tabs)/index.tsx`, `trip.tsx`, `bookings.tsx`, `map.tsx`, `mobile/tests/browser/layout.spec.ts`
- **Automated test reference:** `mobile/tests/browser/layout.spec.ts`; manual viewport captures
- **Expected behaviour:** No clipped heading or unreachable final action. Ask, store banner, keyboard and tab bar do not obscure controls.
- **Actual behaviour:** Entitled captures at 320×568, 390×844, 515×623, 768×1024 and 1440×900 found `overlappingHeadings: []` and `coveredControls: []` on Home, Map, Plan and Bookings. Detail has no Ask by design; Save and Add to my day were visible at 320. 320 Home heading `What are you working with?` wraps and remains fully readable; measured Ask left 218.09. 320 Map shows the first chips; Kids became reachable by horizontal scroll and applied `1 place match your filters`. 515 Home after scroll left Explore my city fully clickable beside Ask. Paywall end at 320 showed Refresh access, Terms, Privacy and Delete. 1440 Home headings and search were clear of Ask.
- **Verification evidence:** `/tmp/wayoa-g01-tabs.json`; `/tmp/wayoa-g01-tabs/*.png`; `/tmp/wayoa-g01-boxes/320x568-paywall-end.png`; `/tmp/wayoa-final-remaining.json`; `/tmp/wayoa-final-remaining/g01-320-map-kids.png`; `/tmp/wayoa-final-remaining/g01-515-home.png`. Discard unpaid-gated `/tmp/wayoa-g01-boxes` tab captures and the 1440 `Too Many Attempts` frame.
- **Outstanding dependencies:** Native safe-area and keyboard overlay were not device-captured.
- **Final status:** PASS

### G02

- **Requirement ID:** G02
- **Root cause:** Named controls existed. Focus restore, 200% zoom, landscape and screen-reader smoke had not been executed on this candidate.
- **Implementation approach:** Keep labelled actions and focus restore. Record web smoke. Do not treat a browser mock as native assistive-technology evidence.
- **Files modified:** `mobile/app/(tabs)/_layout.tsx`, `map.tsx`, `mobile/src/components/Sheet.tsx` (existing sheet behaviour retained)
- **Automated test reference:** none that covers the full G02 sequence
- **Expected behaviour:** Logical focus, named actions, visible focus, restored focus on close, announced errors and result counts, including enlarged text, 200% zoom, modal dismissal and landscape.
- **Actual behaviour:** Web Tab order started at the store banner, city, profile, search, then Home actions. Focus outline was visible. Closing Date night restored focus to Date night. Map controls had accessible names; unnamed count was 0. Landscape map showed chips, 14 places, Ask and the tab bar. At 200% zoom, Bookings CTA `Find something to book` was reachable after scroll, and Home search was reachable after scrolling the inner view. Tab labels truncated visually to `Ho…`, `Exp…`, `Bo…`, `Pro…` while `aria-label` remained Home, Explore, Plan, Bookings, Profile. Hero clothing text clipped at the right edge. Setting `document.documentElement.style.fontSize` did not enlarge React Native Web text. Native VoiceOver and TalkBack were not run. Map result counts are announced in code through `AccessibilityInfo.announceForAccessibility`; that announcement was not heard on a device.
- **Verification evidence:** `/tmp/wayoa-final-remaining.json`; `/tmp/wayoa-g02-zoom.json`; `/tmp/wayoa-g02-zoom-bookings.png`; `/tmp/wayoa-g02-zoom-bookings-scrolled.png`; `/tmp/wayoa-g02-zoom-home-scrolled.png`; `/tmp/wayoa-final-remaining/g02-landscape-map.png`; `/tmp/wayoa-candidate-remaining.json`.
- **Outstanding dependencies:** iOS VoiceOver smoke, Android TalkBack smoke, and device enlarged-text / display-zoom on a store build. Retest 200% zoom after any tab-bar or hero wrap change.
- **Final status:** BLOCKED

### G03

- **Requirement ID:** G03
- **Root cause:** Desktop remains a compact column. Selection sync had to be shown. A multi-pane redesign is a recommendation unless separately required.
- **Implementation approach:** Keep the compact layout. Verify that selecting a pin opens the matching sheet.
- **Files modified:** none required beyond existing map sheet behaviour
- **Automated test reference:** desktop browser smoke
- **Expected behaviour:** Use space for list and contextual details where practical. Selection stays synchronised.
- **Actual behaviour:** At 1440×900 the map used the wider column. Selecting K1 opened the sheet titled K1 Kids Free with Open experience. Fresh F02 pin selection opened the same sheet pattern.
- **Verification evidence:** `/tmp/wayoa-candidate-final/g03-desktop-map.png`; `/tmp/wayoa-candidate-remaining.json`; `/tmp/wayoa-g01-tabs/1440x900-map.png`; `/tmp/wayoa-final-remaining/f02-map.png`.
- **Outstanding dependencies:** Multi-pane desktop redesign is not required for this case.
- **Final status:** PASS

---

## Fresh technical review

Reviewed the uncommitted diff against A01–G03 after the suites and browser runs.

- Scheduling writers now share `ScheduleEvaluator` and `LocalClock`. Generation, rebuild, date-night, restore and review were included. Missing travel is not treated as verified zero.
- `version` was left as generation identity. `edit_revision` is additive. Old clients may omit `expected_revision`.
- Rebuild accept locks trip, current plan and proposal, then rejects later writes against the obsolete itinerary.
- Repeat acknowledgements are stored on the itinerary and survive review and rebuild for the chosen visits only.
- Cancellation quotes are integer minor units. Timeout stays pending. Late confirmation is actor-owned reconcile because no booking webhook exists.
- Sandbox list, show, offers and export are gated. The legacy report prints counts only.
- Paywall routing uses server `can_use` and preserves `next`. Entitlement cache is account-scoped.
- Kids and Free were proven by IDs. Search empty and error stayed distinct.
- G01 viewports were captured on the candidate web build. G02 and E03 still lack native evidence.

No acceptance assertion was weakened to obtain a green suite. The lunch-split unit test still accepts either overrun code; the visit is rejected.

### Disclosures

- An earlier `php artisan migrate:fresh --seed` in this work ran against the default local `experience` database at 2026-12-18 16:21 UTC. Later verification used `experience_test` only.
- A later read-only `experience:sandbox-legacy-report --json` without `DB_DATABASE=experience_test` hit the default database, returned zero counts and wrote nothing.
- Homebrew MySQL on 3306 was not used.
- Port 8099 and production data were not used for verification writes.
- Nothing was committed, pushed, merged or deployed.

---

## Engineering report

The remaining post-PR #92 gaps were scheduling parity, edit revision, repeat acknowledgement, cancellation quotes, sandbox boundaries, paywall recovery, Kids/Free ID proof, and layout clearance. The candidate implements those on the existing Laravel and Expo architecture.

Independently achieved:

- Shared schedule evaluation across preview, add, move, restore, generation, rebuild and review.
- Additive `edit_revision` and repeat acknowledgements, compatible with old clients.
- Concurrent restore and concurrent edit on PostgreSQL and MariaDB.
- Cancellation quote, pending timeout and reconcile.
- Sandbox isolation and a count-only legacy report.
- Web paywall return, account-scoped entitlement, search and map ID checks.
- Layout clearance and viewport captures on the exported web build.

Not achieved here:

- E03 native store restore.
- G02 native screen-reader and device enlarged-text smoke.

Release hold items from the guide: invalid schedules saved as feasible, lost edits, unapproved cancellation or fees, test inventory leakage, paid lockout, inaccessible essential actions. The automated and web evidence above did not show those failures on this candidate. G02 remains a recorded accessibility gap until device smoke is run. E03 remains a native paid-access gap.

---

## Deployment plan

Do not deploy from this session. When a release is authorised:

1. Confirm the candidate has been committed and CI has re-run on that SHA.
2. Apply `2026_12_18_140000_add_itinerary_edit_revision_and_repeat_acks` first. The columns are additive: `edit_revision` default 0, nullable `repeat_acknowledgements`.
3. Deploy API support next: evaluator, revision locks, quotes, sandbox gates, reconcile route.
4. Deploy web clients that send `expected_revision` and `quote_hash`. Older clients remain accepted.
5. Rebuild iOS and Android store binaries for any client change. This app has no `expo-updates`, so native JS and UI changes need a store build.
6. Keep `experience:sandbox-legacy-report --json` as a count-only production check. Do not print references.
7. Monitor stale-edit 409s, duplicate writes, rejected schedules, pending cancellations and entitlement refresh failures without logging personal data.
8. Run A03, B01–B03, C02, D03, E01, F01 and G01 again on the deployed candidate. Run E03 and G02 on devices before native release.

---

## Rollback strategy

1. Revert application code to the previous compatible release.
2. Leave `edit_revision` and `repeat_acknowledgements` in place. Dropping them is unnecessary for rollback and would discard acknowledgement state.
3. Preserve booking rows and pending cancellations. Reconcile pending provider operations before reopening cancel.
4. If a write regression appears, disable the affected write path rather than rewriting itinerary or booking history.
5. Re-run smoke tests on schedule add, undo, cancel quote and entitlement refresh before reopening.
6. Do not roll back by truncating production tables.

---

## Release recommendations

### Web

Hold a production web release until this worktree is committed, CI is green on that SHA, and a reviewer re-runs A03, B01–B03, C02, D03, E01, F01 and G01. The web candidate can proceed after that review. Record G02 as an open accessibility follow-up: 200% zoom truncates tab labels and hero clothing text, even though search and the Bookings action remain reachable after scroll. Do not treat browser entitlement mocks as native restore evidence.

### iOS

Do not ship an iOS store build from this session. Client changes need a new binary because `expo-updates` is absent. Before App Store release, run E03 restore on an Apple sandbox account and a second device or reinstall, and run G02 with VoiceOver, Dynamic Type and landscape. Native schedule, booking and paywall smoke should follow the same A09, D01 and E01 sequences. Paid access stays blocked on E03 until that device evidence exists.

### Android

Do not ship a Play build from this session. The same store-rebuild rule applies. Before Play release, run E03 restore on a Play licence tester and a second device or reinstall, and run G02 with TalkBack, font scale and landscape. Record build number, platform and redacted evidence separately from the web matrix.

---

## Proposed follow-up, not done here

- Commit only when asked.
- Device runs for E03 and G02.
- Optional tab-label and hero-wrap improvement for 200% zoom, then a fresh G01/G02 capture.
- Reviewer rerun of the seven named cases on the committed SHA.
