# PR #99: how plan generation survives interruptions

Covers PR99-07 (durable operations) and PR99-08 (honest reconciliation). No database migration is needed.

## The problem

A build's operation id is what lets the server return the plan it already made instead of making another. The app held that id only in memory, so a refresh, a crash or a restart lost it and the next tap built a second plan. Recovery also reported success after a failed trip read, showing a cached or empty plan as if it were the new one.

## Rules

1. The id is saved on the device **before** the request is sent.
2. The device's record is a hint. The server decides what an operation did.
3. Only a plan that was read back, and is the one this operation made, counts as success.
4. While an outcome is unknown, the record is kept and nothing new is built.
5. Recovery never sends a build by itself. Only a tap does.

## Where it lives

| Part | File |
|---|---|
| Records, claims, expiry | `mobile/src/lib/generationOperations.ts` |
| Build, look up, read back | `mobile/src/lib/generationRecovery.ts` |
| Retry of one send | `mobile/src/lib/generationRequest.ts` |
| Hooks, polling, foreground check | `mobile/src/api/generation.ts` |
| Create trip + build, shared by both screens | `mobile/src/lib/useBuildPlan.ts` |
| What the traveller reads | `mobile/src/components/GenerationNotice.tsx` |
| Operation status, trip reuse | `api/app/Http/Controllers/Api/TripController.php` |
| Refusing a plan for edited answers | `ItineraryPlanner::persist`, `Journey::planningRevision` |

## What is stored

Key: `experience.generation.v1:<account>|<trip>`, in AsyncStorage (localStorage on web).

Fields: schema version, operation id, account scope, trip id, request fingerprint, journey revision, state, three timestamps and, once known, the itinerary id.

Never stored: tokens, passwords, email addresses, names, child ages, locations, request bodies or plan contents. A test asserts the exact field list.

## Which request is it

- **Request fingerprint:** a hash of the body with sorted keys, so field order does not matter.
- **Journey revision:** an opaque hash from the server of the answers a plan is built from. It moves when dates, party, budget or commitments change, and not when the title does.
- The same trip, fingerprint and revision reuse the id. A difference gets a new id.

The server key is `sha256(account | trip | operation id)` in `idempotency_keys`. These rows are never pruned, so the server always outlives the device's 7-day record.

## States

```mermaid
stateDiagram-v2
    [*] --> prepared: tap, id saved
    prepared --> submitted: request sent
    submitted --> completed_pending_reconciliation: plan returned (PR99-12: always confirmed)
    submitted --> in_progress: server still building
    submitted --> recovery_pending: no answer, or signed out
    in_progress --> completed_pending_reconciliation: server says completed
    recovery_pending --> completed_pending_reconciliation: server says completed
    recovery_pending --> submitted: server has nothing, traveller taps again (same id)
    completed_pending_reconciliation --> [*]: trip read back, recovered or superseded
    completed_pending_reconciliation --> completed_pending_reconciliation: trip will not load, or its plan is not current
    submitted --> [*]: refused by the API, nothing changed
```

## Lost answer, then a restart

```mermaid
sequenceDiagram
    participant T as Traveller
    participant A as App
    participant D as Device storage
    participant S as API
    T->>A: Build
    A->>D: save operation id
    A->>S: POST generate-itinerary (id)
    S->>S: build, verify, publish, record id
    S--xA: answer lost
    Note over A: app closed
    T->>A: open the app
    A->>D: read record
    A->>S: GET generation-operations/id
    S-->>A: completed, itinerary X
    A->>S: GET trip
    S-->>A: trip with plan X
    A->>D: delete record
    A-->>T: plan X
```

## Outcomes

| Outcome | When | Record | Traveller sees |
|---|---|---|---|
| completed / recovered | The trip, read after the build, holds the operation's plan as current (completed: its answer arrived; recovered: it was lost) | Deleted | The plan |
| superseded | The operation finished, but the trip, read after it, holds another current plan | Deleted | "Your plan was updated elsewhere. We've kept the latest version available for you." / View latest plan |
| in_progress | The server is still building | Kept | Still being built |
| recovery_pending: unreachable | No answer, or an answer the API did not write | Kept | "We couldn't reconnect to check your plan", Check again |
| recovery_pending: not_retrieved | Finished, but the trip will not load, or its plan is missing, not current, malformed or another trip's | Kept, with the itinerary id | "Your plan has been created, but we couldn't confirm the latest version. We'll check again when you reconnect." / Check again |
| recovery_pending: signed_out | The sign-in expired | Kept | Sign in |
| recovery_pending: not_started | The server has nothing for this id | Kept | Build again (same id) |
| not_saved | The device cannot save the record | None; nothing was sent | Asked whether to build without a safety net |
| failed | The API refused, or the trip is gone | Deleted if the refusal settles it | The reason; the previous plan stays |

An error page from a proxy or a Wi-Fi sign-in page is not the API's answer, whatever its status code. It leaves the outcome unknown.

## Accounts

- Records are filed by account, and only the signed-in account's are read.
- Each call notes who is signed in. If that changes before the answer arrives, the answer is dropped.
- An expired sign-in keeps the record. Signing in again as the same person recovers it.
- A guest who signs in keeps their pending build. The API accepts the guest's operation for the account the guest became, and for nobody else.
- Signing out as a guest, deleting an account and resetting the device delete the records.

## Tabs

A claim runs under a Web Lock, so two tabs asking for the same build share one id. Without Web Locks both tabs could claim. The server then still builds once per id and publishes under the trip lock, so the worst case is one plan replacing the other, never two current plans. When one tab settles a record, the other reads the trip again.

## Server side

- **Fence on answers.** The planner notes the journey revision before planning and compares it again under lock before publishing. An edit during the build gives `409 journey_changed`, and the previous plan stays.
- **Dead workers.** An operation in progress for over 300 s is reported as `stale`. Sending the same id takes it over, and the lease stops the old worker publishing.
- **Trip creation.** `reuse_existing: true` on `POST /trips` returns the journey's trip if there already is one, so a lost answer cannot create a second.

## Expiry and cost

- Records expire after 7 days. An expired record is still checked with the server before anything new is built.
- Checks happen when the app starts, returns to the foreground or opens a trip, and then every 3 s up to 15 s, every 5 s up to 60 s, and every 15 s up to 6 minutes. After that only on request. That is at most about 35 checks for one build.
- iOS itself may retry a dropped GET on the network layer, so a server can see up to three connection attempts per check.

| Situation | Requests |
|---|---|
| Normal build | 1 POST, as before |
| Nothing pending | 0 (one storage read) |
| Recovery | 1 status + 1 trip read, 0 POST |
| Offline | Checks fail fast; the record stays |

Queries measured on PostgreSQL: a build runs 2 more than before (97 against 95 for a first build, 104 against 102 for a rebuild). Creating or reading a trip and reading an operation's status are unchanged.

## Older apps and servers

- Older apps ignore `revision`, `stale` and the new 409 code, and do not send `reuse_existing`. They behave as before.
- A new app on an older API gets a 404 from the status route, confirms the trip exists, and offers to resend the same id.

## Limits

- Saving the id first takes a few milliseconds. Leaving the page in that instant means nothing was sent; the build button is still there.
- Changes to the traveller's profile (pace, interests) are not part of the journey revision.
- `POST /journeys` has no protection against a lost answer.
- Accounts that signed in before this version are filed under a one-way fingerprint of their token until they next sign in. If that session expires with a build pending, signing in again does not find the record. The trip still shows its plan.

## Confirming a finished build (PR99-12, PR99-13, PR99-14)

A build's answer names the plan it made. It does not say which plan the trip holds when the answer arrives. So every finished build, answered or recovered, goes through one step, `reconcilePublishedItinerary` in `src/lib/generationRecovery.ts`:

1. Write the operation's itinerary id to the record (`completed_pending_reconciliation`), so a restart resumes here without resending.
2. Read the trip.
3. Settle nothing if the read fails, names another trip, has no plan, or has a plan marked `is_current: false`. Keep the record as `recovery_pending: not_retrieved`.
4. Otherwise offer the trip to the cache, which answers with the plan the app now holds: the one just read, or a newer one it kept.
5. If no plan is known to be current, or the write failed, keep the record as in step 3. If the account changed, write nothing and answer `account_changed`.
6. Otherwise settle the record (and only older ones). The outcome is about the plan the app holds: `completed` or `recovered` if it is the operation's plan, and `superseded` if it is not.

**Invariant (PR99-14):** an outcome never names a plan the cache refused. The trip read says what the server held; the cache decides what the app keeps; the outcome and the settling follow the cache.

The cache write (`src/lib/itineraryFreshness.ts`) only moves forward:

- it cancels any trip read in flight;
- it replaces a cache older than this read;
- it replaces a cache written by a read that finished meanwhile only with a plainly newer plan: a higher `version`, or for the same plan a higher or equal `edit_revision`.

A refused read writes nothing, so the cache does not look more recently updated than it is.

Version alone cannot order reads, because accepting an older rebuild proposal makes a lower version current (API-CURRENT-06).

The confirming read replaces the trip refetch the screen used to make after a build, so a build still costs one POST and one trip read. The client never writes publication state and never promotes a plan.

```mermaid
sequenceDiagram
    participant A as App (device 1)
    participant S as API
    participant B as Device 2
    A->>S: POST generate-itinerary (op 1)
    S->>S: publish plan v1 (current)
    S-->>A: 201 plan v1, is_current true (slow)
    B->>S: POST generate-itinerary (op 2)
    S->>S: publish plan v2 (current)
    Note over A: answer arrives late
    A->>S: GET trip
    S-->>A: trip with plan v2
    A->>A: superseded: show v2, never v1
```

The confirming read can itself be overtaken (PR99-14):

```mermaid
sequenceDiagram
    participant A as App (device 1)
    participant K as Trip cache
    participant S as API
    participant B as Device 2
    A->>S: POST generate-itinerary (op 1)
    S-->>A: 201 plan v1
    A->>S: GET trip (confirming)
    S-->>A: trip with plan v1 (slow)
    B->>S: POST generate-itinerary (op 2)
    S->>S: publish plan v2 (current)
    K->>S: GET trip (refetch on reconnect)
    S-->>K: trip with plan v2
    Note over A: confirming read arrives
    A->>K: offer v1
    K-->>A: kept v2
    A->>A: settle op 1, superseded by v2
```
