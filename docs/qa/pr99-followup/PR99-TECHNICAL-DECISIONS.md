# PR #99 follow-up: technical decisions

Each decision names what it rests on and what would change it.

## PR99-01 Dinner placement

- A dinner is placed only inside open gaps of the day as it stands after anchors, bookings, locked items and buffers. Each start time is tried in 15-minute steps up to the end of the dinner window. The full dining duration (at least 75 minutes) and travel to the next located stop, plus the minimum gap, must fit.
- Only places with verified opening hours are offered as dinner. Unknown hours give `no_dining_inventory`, not a guess ("never schedule outside verified opening hours").
- The requested dinner does not count against the pace limit. DIN09 asserts that the other visits still respect it.
- The existing "Dinner" placeholder that `insertMeals` can leave after an early `day_end` is older behaviour and is unchanged. D01 asserts on experience items only.

## PR99-02 Remaining daily budget

- `daily_budget_minor` is a hard cap for known costs during generation. It is party-wide: the per-person price times the party size.
- An unknown price is `PriceStatus::Unknown`. It is allowed but never counted as zero, and the day is reported `unverified`.
- A price in another currency is `Incomparable`: allowed, never converted, and reported. No FX source exists in the product.
- Confirmed bookings are deducted once, from the booking's own total (`unit_price_minor × quantity`), keyed so the same booking is never deducted twice.
- The catalogue has no per-group price field, so BUD04 is proven through booking totals. Adding a `price_basis` column would be a schema change outside this PR.

## PR99-03 Travel limit before truncation

- `TravelConstraint` runs on the whole candidate pool in `RecommendationService`, before ranking, the result limit and the primary choice. The controller only explains the result.
- Routing is bounded by the existing nearest-first candidate query (`max_candidates` 400) and reuses the estimates `CandidateBuilder` already makes, so no extra routing calls are added.
- Origins:
  - precise / approximate (the traveller's location): applied;
  - city-only / none: `origin_unknown`;
  - no mapped candidate could be timed: `routing_unavailable`;
  - a single unknown time: that candidate is excluded and counted.
- Modes: walking and public transport are modelled. A walking limit excludes transit legs. A driving limit returns `mode_unsupported` rather than answering with walking times.
- The parser matched "walk" before "walking" and left "ing" as a search term. This is fixed and tested.

## PR99-04 Operation-bound recovery and fencing

- Recovery uses `GET trips/{trip}/generation-operations/{operation}`, keyed exactly like the request (actor | trip | operation id), or a replay of the same operation id. "The current itinerary changed" is no longer evidence.
- `IdempotencyLease` holds a random token in the key row. Generation records its result through the lease inside the same transaction that publishes the plan, after verification and before `is_current` moves. A worker whose token was replaced gets `LeaseLost`, rolls back, and returns `409 generation_superseded`. It cannot mark its successor's operation failed.
- Takeover of a stale key, and retaking a failed key, are compare-and-swap updates that claim the row in the same statement.
- Lock order is trip row, then key row. Takeover touches only the key row and holds no other lock, so there is no cycle. No network call happens inside either lock.
- The lease is not renewed during a build. A build is bounded well under 300 s. If one ever runs longer, a retry can take over, and the original is fenced rather than double-publishing.
- Bookings are unchanged: no lease and no expiry.

## PR99-05 Child ages

- One optional numeric box per child, ages 0 to 17. Blank means not given. Only given ages are sent, and the server never assumes an age.
- Server rules:
  - more ages than children is refused;
  - fewer children drops the extra ages;
  - no children clears them;
  - an update that omits ages keeps them.
- The per-request context snapshot stored every child's age with each recommendation. It now stores `child_ages_given` (a count). The journey remains the single place ages live. The app has no analytics, and ages are not logged.
- The plan review adds `child_age_suitability`. Venues with no stated age limit are named as unknown, never assumed suitable. The age is not repeated in the evidence.

## PR99-06 Dining eligibility

- Eligible: `kind` food / restaurant, or category restaurant / dining.
- Never a dinner: markets, street food, dessert, bakery, ice cream, patisserie, food tours, cooking classes, grocery.
- `food_experience` alone is not evidence, because the seeded category also covers tours and markets.
- Romance is scored by the existing `JourneyPurposeFit` goal match (`romance_score`). DIN05 proves it changes the pick.
- Goal states: met (evidence), partially met (romance stated, venue below 70), unmet (reason given), unverified (unknown hours).

## G23 double tap

- `isPending` only changes on the next render, so the build guards now use a ref set before anything is awaited.
- `useBuildItinerary` also joins an identical build already in flight.

## Known limits (accepted, documented)

- OSM `amenity=cafe` and `restaurant` share the kind `food`, so a café can be offered as dinner if it has evening hours.
- Driving times are not modelled.
- Pint already fails on main for `ItineraryPlanner.php`, `DiscoveryController.php` and `routes/api.php`. Pint is not part of CI. Files this PR touched that were clean on main are clean now.

## PR99-07 and PR99-08 Durable, honest recovery (25 Dec 2026)

- The device keeps only a small record per account and trip, and the server decides what it means. `PR99-GENERATION-RECOVERY-DESIGN.md` has the full design.
- AsyncStorage was used because the app already depends on it and the record is not secret.
- Recovery never sends a build. Resending without a tap could build a plan nobody wants any more.
- `Journey::planningRevision()` is a hash of the answers, not a counter, so it needs no column and does not move when a title is edited.
- `POST /trips` reuses a trip only when the client asks (`reuse_existing`), so older apps behave as before.
- A refusal counts only if the API wrote it, whatever the status code.

## PR99-09 Saying what a travel limit did

- The API reports facts (`applied`, `reason`, counts), and the app chooses the words.
- An absent report means an older server, so the app makes no claim.
- The app never asks for location by itself.

## PR99-10 and PR99-11 Testing

- Faults are made outside the product: in the browser's network layer, with a database lock, and with a local proxy for the simulator. There are no test routes.
- No native test framework was added. `PR99-NATIVE-ACCEPTANCE.md` gives the reasons.
