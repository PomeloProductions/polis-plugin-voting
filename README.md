# polis-plugin-voting

An **entity-agnostic head-to-head (pairwise) ranking engine**, delivered as an
in-process [Polis](https://github.com/PomeloProductions/polis-laravel) plugin.

It implements **one** comparison mechanism — show the user two items, record the
winner, repeat. The engine knows nothing about what it ranks: an item is just a
polymorphic `(type, id)` with an optional `list_id`. The consuming app owns the
items (titles, images, metadata); the engine only ever stores and reasons about
ids.

> Phase 1 is the **backend engine only** (this package). No frontend, no app.

## No built-in "systems" — a strategy + two flags

The engine owns **no** notion of user-facing "systems". What used to be three
hard-coded systems (list ranking / cross-list / decision helper) is now a
**consumer abstraction** composed from two independent pieces:

1. **A bindable `BallotCreationStrategy`** decides *which* votables the next
   ballot presents — the candidate pool, pair eligibility (same-list rules, focus
   items, tournament progression) and arity. The package ships
   `DefaultBallotCreationStrategy` (the original smart selection: score-proximity
   weighting, low-comparison boost, pair freshness, focus items and the "find the
   best" tournament). A consumer binds its **own** strategy over the
   `BallotCreationStrategy` contract — the plugin registers a consumer-override-
   aware binding (consumer `App\…` wins, package default otherwise), exactly like
   the engine binding.

2. **Two plain session flags** (via `options`):
   - `ephemeral` (bool, default `false`) — don't persist rankings beyond the
     session (the old `decision_helper` behavior); clears prior ephemeral rows on
     start.
   - `allow_same_list` (bool, default `true`) — whether the default strategy may
     pair two items from the same list. Set `false` for a cross-list
     prioritization (the old `cross_list` behavior).

A consumer composes its own named systems out of a strategy + these flags; the
engine never branches on them.

**`system`** remains as an **optional, free-form metadata label** on a session
(e.g. a tab name) — stored verbatim, never interpreted by the engine.

**Other modifiers** (per session, via `options`): `subset_only`,
`is_comprehensive`, `is_revote`, `is_find_the_best` + `win_goal` (tournament),
`focus` (a fixed item to place), `list_id`. Placement-confidence is built in.

## The generic item / list model

The engine ranks `VotableItem`s:

```php
new VotableItem(type: App\Models\Song::class, id: 42, listId: 7);
```

- **`type` + `id`** — a stable polymorphic identity. Any host-owned entity works.
- **`list_id`** — the generic equivalent of a "list"/"group"/"category" the item
  belongs to (e.g. an album, a platform, a shelf). Optional; only needed when a
  strategy reasons about lists (e.g. `allow_same_list = false` straddling lists).

This is a **polymorphic `(votable_type, votable_id)`** identity, chosen over a
plugin-owned `items` table so the host app never has to sync a mirror of its
entities into the plugin.

### `voting_type` is required everywhere

`voting_type` is a **consumer-defined category label** (e.g. a tab name like
`"favourites"` or `"to_play"`). It is **required** on every start-session and
rankings call — the engine never guesses one — and it scopes rankings so the
same item can be ranked independently under different categories. It is opaque to
the engine: a `varchar`, not an enum. (The HSC-specific values like
`played`/`finished`/`top_picks` are app-layer concerns and deliberately do **not**
live in this package.)

## Data model (plugin-owned tables)

Three tables, auto-loaded via the plugin migration mechanism. Set
`config('plugin.voting.defaults.table_prefix')` to namespace them if a host app
already owns a `voting_sessions` table.

- **`item_rankings`** — one row per `owner` + `votable` + `voting_type`:
  `wins`, `total_comparisons`, `aggregate_score` (the win rate), `global_rank`,
  `list_rank`, `placement_locked_at`, `first/last_compared_at`.
- **`voting_sessions`** — a single pass: the required `voting_type`, the optional
  `system` label + `is_ephemeral`/`allow_same_list` flags, polymorphic `owner` +
  optional `focus_votable` + `list_id`, the modifiers, the smart-selection state,
  the group/list-pass progression JSON, and the
  find-the-best tournament state.
- **`ballots`** — one recorded decision over a **set** of votables: `status`
  (`pending` / `decided` / `skipped`), `is_auto_resolved`, `group`, the
  normalised `pair_key` (the order-independent dedup handle for the set, used for
  the fast "already compared" lookup), `first_shown_votable_*` (for undo),
  soft-deleted on revote. Head-to-head is the 2-item case; ranked-choice is the
  N-item case.
- **`ballot_items`** — one votable within a ballot carrying its `score` (**the
  vote** — winner `1`, loser `0` for head-to-head; a positional score per item
  for ranked-choice), plus `was_first_shown` and `position`. There is no winner
  column: the winner is simply the highest-scoring item.

Owner is **polymorphic** too (`owner_type` + `owner_id`), so the engine ranks per
any owner entity — a `User` is just one option.

## The API surface

Routes mount under the prefix the plugin declares (default `voting`, middleware
`api-v1`):

| Method + URI | Flow |
|---|---|
| `POST voting/sessions` | **start** a session (`voting_type` + `items[]` required; `system` optional) |
| `GET  voting/sessions/{session}/next` | **next comparison** (the pair to show, or `null`) |
| `POST voting/sessions/{session}/vote` | **cast a vote** (`winner` + `loser`) |
| `POST voting/sessions/{session}/skip` | skip the presented pair |
| `POST voting/sessions/{session}/complete` | complete + lock placements (persistent sessions) |
| `GET  voting/rankings` | **rankings** for an `owner` + `voting_type`, best first |

The same four core flows are available directly on the
[`VotingEngineContract`](src/Contracts/VotingEngineContract.php)
(`startSession` / `nextComparison` / `recordVote` / `rankings`, plus `skip` /
`completeSession` / `sessionProgress`).

## Wiring it into a consumer app

1. Require the package:

   ```bash
   composer require polis/plugin-voting
   ```

2. Enable the plugin (the only wiring needed — the polis-laravel
   `PluginManager` applies its routes, migrations, binding and config):

   ```php
   // config/plugins.php
   return [
       'enabled' => [
           \Polis\Plugin\Voting\VotingPlugin::class,
       ],
   ];
   ```

3. Run migrations (`php artisan migrate`) — the plugin's tables load
   automatically through the plugin migration path.

4. (Optional) Override the engine with your own implementation by binding
   `App\Services\Voting\HeadToHeadVotingService` — the plugin's binding is
   consumer-override-aware, so your class wins.

5. (Optional) Make the HTTP controller bind sessions to your authenticated
   principal by overriding `VotingSessionController::resolveOwner()`.

## The pure calculators

The ranking math lives in standalone, dependency-free calculators under
[`src/Services`](src/Services) — unit-tested in isolation:

- `AggregateScoreCalculator` — win rate + score-change magnitude.
- `ComparisonPairKey` — canonical order-independent `pair_key` for a set of votables.
- `RankAssigner` — standard competition ranking with ties.
- `PlacementConfidenceCalculator` — coverage + stability of a ranking.
- `ScoreProximityWeighting` — the smart pair-selection weights.
- `GroupProgressCalculator` — per-list convergence / progress + the lock decision.

## Tests

Per the fleet test standards:

- **Unit** (`phpunit.xml`, `--testsuite=Unit`) — the pure calculators and the
  plugin contract (incl. the `BallotCreationStrategy` binding). No DB.
- **Integration** (`phpunit-app.xml`, `--testsuite=Integration`) — the engine
  against a real DB, incl. persistent/ephemeral/cross-list sessions and the
  bindable ballot strategy.
- **Feature** (`phpunit-app.xml`, `--testsuite=Feature`) — one file per endpoint,
  every validation error asserted.

```bash
composer install
composer test:unit      # Unit suite
composer test:app       # Integration + Feature against a dummy consumer app
composer stan           # PHPStan level 5
composer pint           # formatting
```

## License

MIT.
