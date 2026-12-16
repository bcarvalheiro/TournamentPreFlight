# pokedata.ovh

What pokedata.ovh returns for Portugal, learned from real requests in the M03 spike. The importer (M10) follows this file.

- Public API help: https://pokedata.ovh/events/api/help
- Fixtures: `tests/Fixtures/pokedata/` (raw responses, unedited)

## Request contract

The importer makes **one** request:

```
GET https://pokedata.ovh/events/api/_tcg/_country/PT
```

- No `_start`: the API starts at today by default. No `_end`: it returns everything it knows ahead (on 18 Nov 2026, up to 28 Feb 2027).
- One response holds every event (850 on 18 Nov 2026). There is no paging in the public API.
- Response: `200`, `application/json`, a plain JSON list of event objects. No events gives `[]`.
- **The request alone is not enough: the importer must filter the response** (next section).

## Filter contract

A bare `_tcg` filters nothing. Its response is byte-for-byte identical to `_country/PT` (630,869 bytes, 18 Nov 2026; repeated twice, `cf-cache-status: DYNAMIC`, so not a cached copy; the order `_country/PT/_tcg` gives the same). It contains video game (VG) and GO events.

Keep an event only if one of these holds:

| `type` | `product` | Keep as |
| --- | --- | --- |
| `nonpremier TCG` | (field absent) | casual (League and Friendly) |
| `League Challenge` | `tcg` | challenge |
| `League Cup` | `tcg` | cup |
| prerelease (name not seen yet, see below) | to confirm | prerelease |

Drop everything else, including:

| `type` | `product` | Count on 18 Nov 2026 |
| --- | --- | --- |
| `nonpremier VG` | (field absent) | 22 |
| `League Challenge` | `vg` / `go` | 6 / 2 |
| `League Cup` | `vg` / `go` | 2 / 2 |

`product` exists only on League Challenge and League Cup. **Filtering on `type` alone would import 12 VG and GO tournaments as TCG.**

Counts kept on 18 Nov 2026: 777 casual, 29 challenge, 10 cup (816 of 850).

### Why not the narrowed request

`_tcg/cups/challenges/pre/_country/PT` does filter by product: it returned exactly the 39 cups and challenges with `product: tcg`. But the API has no sub-option for friendlies, and `_tcg/ftcg/_country/PT` (the website's name for friendlies) returns `[]`: an unknown sub-option matches nothing. So friendlies come only from the bare `_tcg`, which needs the filter above.

## Tournament types

| pokedata `type` | Website label | Our type |
| --- | --- | --- |
| `nonpremier TCG` | TCG Friendly | casual |
| `League Challenge` (`product: tcg`) | TCG League Challenge | challenge |
| `League Cup` (`product: tcg`) | TCG League Cup | cup |
| not seen yet | Pre Release | prerelease |

- **Prerelease** is a type of its own (Bruno, 18 Nov 2026). None were listed on 18 Nov because prereleases only run before a new set is released; the website showed 0. Its `type` and `product` values are unknown until one appears: check before relying on the mapping.
- **Casual**: pokedata uses `nonpremier TCG` for both League nights and Friendlies (Bruno, 18 Nov 2026). Some carry League names ("Liga semanal - Terça Feira", "Liga Pokémon TCG Semanal Competitive"), most have no name. They map to one **casual** type: League and Friendly are collapsed (Bruno, 18 Nov 2026), since they mean the same to most players.
- **Known risk**: a bigger tournament can be sanctioned as `nonpremier TCG`, and we would list it as casual. Needs more digging (later).
- The website also has `premier` and `mss` filters (see below). Neither appeared in the Portugal data; values unknown.

## Event-specific URL and tournament ID

`pokemon_url` is either:

- event-specific, ending in the official tournament ID: `https://www.pokemon.com/us/pokemon-trainer-club/play-pokemon-tournaments/26-11-001729/`. All 51 cups and challenges (39 of them TCG) and 53 of the 777 casual events on 18 Nov 2026: 104 in all, 92 among the 816 kept;
- or the generic locator page `https://www.pokemon.com/us/pokemon-trainer-club/play-pokemon-tournaments//` (note the double slash), carrying no information. Treat it as missing.

Every event has a `guid` (for example `0aaf9ad5-8100-42c8-ae2c-98ab878999be`), the same value the website uses.

## The website's own endpoint (not used)

The pokedata.ovh website does not call the public API. It sends:

```
POST https://www.pokedata.ovh/events/tableapi/index_table.php
Content-Type: application/json

{"past":false,"country":"PT","city":"","shop":"","league":"","states":"[]","postcode":"",
 "cups":true,"challenges":true,"vcups":false,"vchallenges":false,"prereleases":true,
 "premier":false,"go":false,"gocup":false,"mss":false,"ftcg":true,"fvg":false,"fgo":false,
 "latitude":"","longitude":"","radius":"","unit":"km","width":841,"page":0}
```

(all four TCG boxes ticked; `ftcg` is Friendly TCG). The response is JSON labelled `text/html`, 100 events per page, and each event has only `guid`, `type` and `data` (an HTML snippet: `<b>2026-11-18 15:00 - TCG Friendly</b><br />@ DECKOUT<br />Almancil - Faro<br />PT`).

Compared with the public API on 18 Nov 2026: all 100 events on page 0 are in the API response. The 13 API events in the same date range missing from page 0 are 9 VG/GO cups and challenges (rightly excluded) and 4 friendlies at the page boundary (26 Nov 15:00). Same data, so the website is the API minus non-TCG events.

**Not used**: undocumented, internal to the website, paged, and the details are inside HTML (we do not scrape; `decisions.md`, 12 Nov 2026).

## Oddities

- A League Challenge starting at `03:00:00` (22 Nov 2026), probably a data entry error.
- `state` is not standardised (`Lisboa` and `Lisbon` both appear on the website), as the API help warns. We filter by country only.
- The website warns: "Events are retrieved once (but some data is updated afterwards). Beware of edits." Changes to time or shop may not reach pokedata. This matters for the sync's change detection (M10).
- The website's "Last Update" is shown in GMT+1, one hour ahead of Lisbon in winter. Whether `when` is the shop's local time is checked in the field mapping.

## Requests made

All on 18 Nov 2026, one by one with `curl`, User-Agent `Pre-Flight spike`, approved by Bruno.

| # | Request | Result | Saved as |
| --- | --- | --- | --- |
| 1 | `GET /events/api/_tcg/_country/PT` | 200, 850 events | `pt-tcg-upcoming-2026-11-18.json` |
| 2 | `GET /events/api/_country/PT` | 200, identical to 1 | `pt-all-games-2026-11-18.json` |
| 3 | `GET /events/api/_tcg/cups/challenges/pre/_country/PT` | 200, 39 events | `pt-tcg-cups-challenges-pre-2026-11-18.json` |
| 4 | `GET /events/api/_tcg/_country/PT/_start/2020-01-01/_end/2020-01-02` | 200, `[]` | `pt-tcg-empty-range.json` |
| 5 | 1 again | identical | not saved |
| 6 | `GET /events/api/_country/PT/_tcg` | identical to 1 | not saved |
| 7 | `GET /events/api/_tcg/ftcg/_country/PT` | 200, `[]` | not saved |
| 8 | website `POST`, Friendly TCG only | 100 friendlies | not saved |
| 9 | website `POST`, all TCG (body above) | 100 events, page 0 | not saved |

11 Dec 2026 (M10 Slice 11, approved by Bruno): one run of `php artisan events:sync` into a throwaway local database (`tournament_preflight_trial`), so the request went through `PokedataClient` exactly as at night.

| # | Request | Result | Saved as |
| --- | --- | --- | --- |
| 10 | `GET /events/api/_tcg/_country/PT` (by `events:sync`) | 200; the sync created 892 events (826 casual, 50 challenge, 16 cup; no prerelease) and 41 shops | not saved (the trial database holds the import) |
| 11 | the same, after the identical-twins rule (M10 Slice 13), into a second fresh database (`tournament_preflight_trial2`) | 200; 856 events created | not saved |
| 10 | 26 Nov 2026: `GET /events/api/_tcg/_country/PT` (User-Agent `Pre-Flight`, approved by Bruno, M10) | 200, 848 events, 812 kept | `pt-tcg-upcoming-2026-11-26.json` |

No error response was produced: invalid filters return `200` with `[]` instead of an error.

## Field mapping

`ImportedEvent` (the importer's plain object, M10) and where each property comes from. One property per fact: no duplicates.

| `ImportedEvent` | Source field | Example | Rule |
| --- | --- | --- | --- |
| `guid` | `guid` | `0aaf9ad5-8100-42c8-ae2c-98ab878999be` | Always present, unique (850 of 850). The one identifier for matching; the website uses the same value |
| `type` | `type` + `product` | `League Cup` + `tcg` | Filter contract above. Values: casual, challenge, cup, prerelease |
| `title` | `name` | `Liga Casual Pokémon` | `null` when `name` is empty (723 of 816 kept events). The app then shows the type and the shop name as the title (Bruno, 18 Nov 2026), so a name added later in pokedata still takes over |
| `startsAt` | `when` | `2026-11-21 15:00:00` | Local time without a zone; parsed as `Europe/Lisbon`, stored as UTC (CarbonImmutable). See Time |
| `officialUrl` | `pokemon_url` | `…/play-pokemon-tournaments/26-11-001729/` | Only when event-specific (92 of the 816 kept events; 104 of all 850); the generic locator URL gives `null` |
| `displayId` | end of `pokemon_url` | `26-11-001729` | The official tournament ID; `null` when the URL is generic |
| `shopName` | `shop` | `VERSUS GAMECENTER LISBOA` | Spelling varies, see Shop |
| `shopAddress` | `street_address` | `ESTR. DE SÃO LUÍS 70, 8000-123 FARO, PORTUGAL` | Free text, format varies |
| `city` | `city` | `Faro` | Without accents (`Portimao`, `Loule`) |
| `leagueId` | `league` | `26062297` | The organiser's league ID; stable where shop names vary. Kept for shop matching, decided later (M04/M10) |
| `costCents` | `cost` | `5€` → 500 | Free text read as euro cents: `5€`, `6.5`, `6,5`, `7 euros`, `5 EUR`, `€10` (decimals with `.` or `,`). Anything else (`grátis`, `5 a 10€`) and empty give `null`, never a guess. All 82 costs on kept events read on 18 Nov 2026 (M10) |
| `district` | `state` | `Setubal` → `Setúbal` | One of the 18 districts, Madeira or Açores, accents restored; English `Lisbon`/`Azores` too. An unknown value gives `null`. All 13 states on 18 Nov 2026 known (M10) |
| `latitude`, `longitude` | `latitude`, `longitude` | `37.0746` | Strings cast to numbers; empty gives `null`, never 0 (M10) |

**Missing, and what we do instead**

- **End time**: pokedata has none. `ImportedEvent` has no `endsAt`; the app estimates the end by type (`product.md`).
- **Postal code**: `postal_code` is always empty. Some addresses contain one; we do not parse it.

## Every field

All values are strings, including coordinates and counts. 850 events on 18 Nov 2026.

| Field | Filled | Example | Used |
| --- | --- | --- | --- |
| `type` | 850 | `nonpremier TCG` | yes, filter and type |
| `product` | 51 (cups and challenges only) | `tcg` | yes, filter |
| `name` | 105 | `Pokémon League Challenge - Algés` | yes, title |
| `date` | 850 | `2026-11-21` | no, `when` has it |
| `time` | 850 | `15:00:00` | no, `when` has it |
| `when` | 850 | `2026-11-21 15:00:00` | yes, startsAt. Always `date` + `time` |
| `guid` | 850 | `0aaf9ad5-…` | yes |
| `pokemon_url` | 850 (104 event-specific) | `…/26-11-001729/` | yes, officialUrl and displayId |
| `shop` | 850 | `DECKOUT` | yes |
| `street_address` | 850 | `R. JOÃO PIRES PINTO 39 1º ANDAR, 8135, PORTUGAL` | yes |
| `city` | 850 | `Almancil` | yes |
| `state` | 850 | `Faro` | yes, district (accents restored; not standardised) |
| `country_code` | 850 | `PT` | no, always `PT` (we ask for it) |
| `latitude`, `longitude` | 850 | `37.0746`, `-7.97926` | yes, the shop's map (M09) |
| `league` | 850 | `26062297` | yes, leagueId |
| `date_added` | 850 | `2026-08-23` | no. When pokedata first saw the event |
| `cost` | 91 | `5€`, `6.5`, `7 euros`, `6,5`, `€10` | yes, costCents (free text parsed) |
| `totalPlayers`, `TCaccounts`, `juniors`, `seniors`, `masters` | always `"0"` | `0` | no |
| `postal_code`, `status`, `category`, `tournament_date`, `tournament_completed`, `Event_website`, `Third_party_registration_website` | always empty | | no |

## Time

- `when` is the start time in the shop's local time, with no zone or offset. The values are what a shop would announce (15:00 for 474 events, 10:30, 19:00, 21:00) and match the times on the website.
- The importer parses `when` as `Europe/Lisbon` and stores UTC.
- **Madeira and Azores: be careful.** On 18 Nov 2026 there were no events on the islands (every `state` was a mainland district). Madeira is on Lisbon time, but the Azores are one hour behind, so an Azores event parsed as Lisbon time would be an hour off. When island events start to appear, check how they look (`state`, `city`, coordinates) and handle the Azores zone then (Bruno, 18 Nov 2026: no special handling until then).
- No end time (see Field mapping).

## Shop

- One `league` ID can appear with two spellings of the shop. All 8 cases on 18 Nov 2026:

  | `league` | Spellings |
  | --- | --- |
  | `26071312` | `ABISSAL GAMES` / `ABYSSAL GAMES` |
  | `6237897` | `VERSUS GAMECENTER` / `VERSUS GAMECENTER LISBOA` |
  | `26060255` | `TBMJ` / `TBMJ COLLECTIBLES` |
  | `44904` | `ARENA PORTO` / `LOJAS ARENA PORTO` |
  | `6241551` | `PLAY YOUTH STORE` / `PLAY YOUTH A LOJA` |
  | `25092901` | `TEMPLARS ARENA LISBOA` / `TEMPLARS ARENA GAMECENTER (LISBOA)` |
  | `25127247` | `DIVERCENTRO` / `DIVERCENTRO LTA.` |
  | `6236586` | `GG LOUNGE` / `GGLOUNGE` |

- 8 shops appear with two addresses or two sets of coordinates.
- So shop name and city alone are not a reliable key. `leagueId` is kept as a candidate; the choice is for M04/M10.
- **One shop, two league IDs** (M10, 26 Nov): TEMPLARS ARENA in Rio de Mouro appears under league `25092901` and league `6243605`, at the same address and coordinates. The only address with two leagues among 51 addresses and 39 leagues. Addresses are a worse key than leagues: 13 leagues show two spellings of their address (`801 r. de santa catarina, porto…, pt` / `801 rua de santa catarina…`). So the league ID is a clue for matching a shop, not its identity (`decisions.md`, 26 Nov). In practice the import keeps them as two shops (`decisions.md`, 16 Dec); Bruno asks the shop.

## Same shop, same time

The official locator lists two kinds of casual entry: **"Liga"** (a shop's standing league play session; in pokedata an unnamed `nonpremier TCG` with the generic locator URL, so no tournament ID) and **"Torneio Amistoso"** (a friendly tournament: named, with a tournament ID). They can share a slot: on 18 Nov, 24 times one league had 2–3 events starting at the same moment, always an unnamed, ID-less one plus one or two named ones with an ID (17 groups all casual; in 7 the named one is a League Challenge or League Cup).

This comes from the locator, not from pokedata: Bruno's screenshot of the locator's Templars page (26 Nov) shows 29 Nov 15:00 three times, one Liga and two identical "Liga Casual Pokémon" friendlies, exactly as pokedata has them. Imported as they are, players would see several cards for one gathering and the headcount would split.

Not every pair is a duplicate, and not every duplicate shares a start time:

- **An hour apart, one outdated.** Templars, 1 Dec: tournament `26-12-000699` at 19:00 (5€) and an unnamed Liga session at 20:00. The shop's own calendar shows only 19:00, 5€; the Liga session's locator description ("Entrada 6€, 20:00–23:00") looks left over from an older schedule. Our times match each entry exactly (in December Lisbon is UTC, so the conversion cannot add an hour).
- **Two genuine options.** Ventura Games, 28 Nov 15:00: a paid league event and a free "Learn to play Pokemon" (`26-11-008060`, cost 0), both sanctioned (Bruno).

### Trial run, 11 Dec (M10 Slice 11)

59 slots at one shop hold two or three events starting together (24 on 18 Nov):

| Kinds in the slot (`#` = has a tournament ID) | Slots |
| --- | --- |
| `casual, casual` (two untitled Liga sessions) | 36 |
| `casual, casual#` (Liga + named friendly) | 10 |
| `casual, challenge#` | 7 |
| `casual, casual, casual#` / `casual, casual, challenge#` | 1 each |
| `casual, cup#` / `casual#, challenge#` / `casual#, cup#` / `casual#, casual#` | 1 each |

**The untitled pairs are pokedata ghosts, not locator entries.** All 38 slots holding two untitled, ID-less events of one type are at two shops: PLAYHUB FARO (34, its daily 15:00 Liga) and PLAGUE LEGACY (4, its Saturday 10:00 Liga). Checked by hand with Bruno on PLAYHUB FARO, Sun 13 Dec 15:00: pokedata has two rows, same league `26092445`, no title, cost or tournament ID; the official locator shows one Liga card, whose page carries `EventDetailGUID=9cad5251-b21a-402a-967b-7c28cb00034d`, one of the two guids. The other (`2a0695b3-2b4a-495b-9c64-2aaf535f4c19`) is no longer on the locator. Plague Legacy, Sat 12 Dec 10:00, the same: the locator shows one Liga (beside the League Challenge), pokedata two. Likely cause: the shop re-created its series and pokedata kept the old copies (question 8). Rule: `decisions.md`, 11 Dec.

**Confirmed after the rule (second run, same day, M10 Slice 13).** 856 events (892 − 38 ghosts + 2 new: one at DECKOUT, one at DRAWSTEP); no untitled twin left; the Liga + named slots unchanged (23 slots: `casual, casual#` 11, `casual, challenge#` 8, four others 1 each); every other shop's count identical. Checked by hand with Bruno: PLAYHUB FARO Fri 18 Dec 15:00 and PLAGUE LEGACY Sat 19 Dec 10:00 each have two pokedata rows, one locator card and one event here, and the locator's `EventDetailGUID` is the guid we kept. On 13 Dec we kept the ghost instead: pokedata does not list the live copy first, so the event adopts whichever twin stays (Slice 12).

**Liga + named event** slots (Liga beside a friendly, Challenge or Cup) are shown as two cards by the locator itself (Plague Legacy, 12 Dec: a Liga and a League Challenge, both 10:00). Still open (`decisions.md`).


## How far to trust it (M10 check, 26 Nov)

- **Edits do arrive.** Between 18 and 26 Nov one start time changed (a League Challenge at Duelos de Honra, 29 Nov, 15:00 → 14:30) and pokedata had the new time. The website's warning ("Events are retrieved once") is not the whole story.
- **No upcoming event disappeared** in those 8 days (0 of about 800). Either nothing was cancelled, or cancellations are not removed: question 8 below.
- **pokedata can be more complete than the locator's own pages.** Tournament `26-12-000699` (Templars, 1 Dec 19:00, league `6243605`) is in pokedata and its official tournament page says *Sanctioned*, but the locator's page for the shop does not list it. Its official location record has no street or city, which may keep it off the shop page. We trust pokedata (Bruno, 26 Nov).

## Questions for the pokedata.ovh author

1. Is this use fine with you: a free, non-commercial fan site for Portugal that requests `/events/api/_tcg/_country/PT` once a night and credits pokedata.ovh?
2. Is there a rate limit or a preferred time of day for requests?
3. How often is the data refreshed from the official locator, and are changes to time, shop or cancellations picked up after the first retrieval ("Events are retrieved once")?
4. A bare `_tcg` returns VG and GO events too. Is that intended? Could the API accept a friendly option like the website's `ftcg` (for example `_tcg/cups/challenges/pre/ftcg`)?
5. What `type` and `product` values do prereleases, and the website's `premier` and `mss` filters, have?
6. Is `when` always the shop's local time? What happens for events in the Azores (UTC−1)?
7. Is `guid` the official Event Locator GUID, and does it stay the same when an event is edited? *Partly answered (11 Dec): yes, it is the locator's `EventDetailGUID` (PLAYHUB FARO, 13 Dec). Whether it survives an edit is still unknown.*
8. When an event is cancelled or removed from the locator, does it disappear from the API or stay with a status? (`status` is always empty today.) *Seen 11 Dec: removed events can stay. PLAYHUB FARO's daily Liga and PLAGUE LEGACY's Saturday Liga appear twice, one copy no longer on the locator. Could removed events be dropped, or marked in `status`?*
9. Tournament `26-12-000699` (Templars Arena Lisboa, 1 Dec 2026) is in the API and sanctioned on its official page, but the official locator's page for the shop does not show it. Have you seen this before? Is one shop under two league IDs (`25092901`, `6243605`) expected?
