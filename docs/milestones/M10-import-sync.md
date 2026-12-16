# M10 · Nightly import and sync

**Branch**: `m10-import-sync` · **Read**: `architecture.md` (Event import, Time, Data model: events, shops, import_runs), `docs/pokedata.md`, `product.md` (Notifications: event changed, possibly cancelled)

## Goal
Real Portuguese events arrive every night, safely.

## Scope
- The `EventSource` interface (`app/Contracts/`), the source-neutral `ImportedEvent`, and `PokedataClient` as its first implementation (mapping from `docs/pokedata.md`, tested on the M03 fixtures). A future source is a new class and one binding (Bruno, 26 Nov; supersedes "No source interface").
- Shop coordinates and district (M09): fill `shops.latitude`/`longitude` from pokedata's `latitude`/`longitude` (strings: cast, empty becomes null; 8 shops send two sets, decide which wins), and `shops.district` from pokedata's `state`, mapped onto Portugal's 18 districts plus Madeira and Açores with accents restored ("Setubal" → "Setúbal", "Santarem" → "Santarém", "Evora" → "Évora"); an unknown value stays null.
- Entry fee (M09 Slice 3c adds `events.cost_cents`): parse pokedata's free-text `cost` ("5€", "6.5", "7 euros", "6,5", "€10") into cents; text it cannot read stays null.
- Shop matching and creation. Name + city is unreliable (spellings vary, `docs/pokedata.md`); decide here whether the pokedata `league` ID is the key.
- `SyncEvents` action and the `events:sync {--dry-run}` command that runs it, implementing every step in `architecture.md`, writing `import_runs`.
- Save each event through the model (`create`/`save`), never `upsert()` or bulk `update()`: the `Event` saving hook recomputes `ends_at` (`decisions.md`, M04 review).
- Abort rules: exception, empty result, result under half the previous good run. Admins are notified (mail) on abort.
- On significant change: update, set `changed_at`, clear confirmations, dispatch a `StillGoingNotification` job with reason "changed" (the mail itself can be a simple stub until M12).
- Possibly-cancelled flagging and clearing; dispatch `PossiblyCancelled` (stub until M12).
- Scheduler entry nightly at 03:30 Europe/Lisbon, `withoutOverlapping`, `onOneServer`.
- Admin page listing import runs (simple table).

## Acceptance criteria
1. Empty DB + fixture: every event created once; running again creates and updates nothing.
2. Fixture variant with a changed start time: event updated, its going answers unconfirmed, notification job dispatched once per affected account. A changed title updates silently.
3. Fixture variant missing an event: it is flagged possibly cancelled with its answers kept; when it reappears the flag clears.
4. HTTP failure, empty response, and a response under half the last run each abort with no changes, an `aborted` run row, and an admin mail.
5. Matching order works: same Guid from a player-submitted event merges instead of duplicating.
6. Local times convert to UTC correctly, including a DST boundary date.
7. `--dry-run` reports counts and writes nothing.
8. No real HTTP in tests (`Http::fake` with fixtures).
