# Task36A — persistent fight enemies (local implementation evidence)

Base: `301c1d101aeeec57290b51bba78084299b43ce37`.
Branch: `feature/enemies-task-36a-enemy-snapshots`.
Live remote main matched the base before creating an isolated worktree. The stale
main checkout and existing worktrees were preserved.

## Contract

`CombatEnemyResolver` is the only persisted-enemy decoding boundary. New fights
insert validated version1 JSON with the encounter, under existing aggregate
locks. Synchronization and terminal updates never update that column. Existing
owned fights are returned before consulting placement or templates; the unique
insert loser reloads the winning persisted row.

The snapshot freezes source/depth, enemy level/family/rarity, empty affixes,
identity/display, action allowance, both action definitions, Block, four
resistances and `cave_brute_v1`. Existing HP, timing, reward and loot-source
columns remain authoritative. Pending action snapshots remain authoritative.
Future item rolls are **not** frozen; global item generation is unchanged.

SQL NULL means pinned accepted Cave Brute behavior, independent of the current
catalogue, in active/victory/defeat states. Unknown legacy keys, absent storage
fields, JSON null, invalid shapes/types/bounds/versions/identities/policies and
unsupported actions are errors. Legacy rows are not rewritten.

Placement remains stationary deep_cave_01 (20,12), B, orthogonal range1. New
metadata explicitly sets map depth1 separately from enemy level1, Humanoids,
Normal. No selection/scaling/new skill/AI/affix/boss mechanics were introduced.
Freeze operates on a freshly decoded working copy per decision.

## Synthetic snapshot

This is synthetic configuration data, not a production row:

```json
{
  "version": 1,
  "source": {"id":"deep_cave_01_cave_brute","map_key":"deep_cave_01","map_file":"deep_cave.json","x":20,"y":12,"depth":1},
  "level":1,"family":"Humanoids","rarity":"Normal","affixes":[],"policy":"cave_brute_v1",
  "enemy": {
    "key":"cave_brute","name":"Cave Brute","glyph":"B","action":2,
    "actions": {
      "smash":{"key":"smash","name":"Smash","kind":"attack","damage_type":"physical","duration_seconds":1.5,"server_only":{"cooldown_seconds":3,"prototype_damage":18}},
      "fire_slam":{"key":"fire_slam","name":"Fire Slam","kind":"skill","damage_type":"fire","duration_seconds":2,"server_only":{"cooldown_seconds":6,"prototype_damage":24}}
    },
    "block":{"key":"basic_block","name":"Basic Block","server_only":{"prototype_chance_percent":20,"prototype_reduction_percent":50}}
  },
  "resistances":{"fire":0,"lightning":0,"cold":0,"poison":0}
}
```

## Tests and counts

- Baseline `php tests/run.php`: **1070 passed, 0 failed**.
- Initial new tests: **1070 passed, 2 failed**, missing persistence resolver.
- Final PHP: **1082 passed, 0 failed**: all1070 retained, 12 snapshot cases added.
- Non-browser JS: **139 passed, 0 failed**: all138 retained, one safe-identity
  rendering case added. Suite counts: progression4, combat33, exploration30,
  item21, passive13, skill13, Details11, Task33 14.
- PHP lint: all changed/new PHP files passed.
- `node --check`: changed runtime JS, changed HUD suite and new browser suite passed.
- `git diff --check`: passed.

New cases cover an actual fixture sequence of creation, Fire Slam queueing,
live template/resistance/reward/placement edits, state reload, placement-free
movement resume/projection, victory/close and a new fight using the new template.
They also cover legacy terminal states, vocabulary/level boundaries, malformed
payloads, per-command rollback, mandatory new snapshots, noncompounding Freeze,
terminal immutability, hidden projection fields and migration source safeguards.

Three older status/resistance scenarios now explicitly persist their synthetic
modified enemy definition instead of relying on live configuration changing a
legacy fight. Shared fixtures model the new storage column explicitly. No old
case was removed.

Existing coverage retained: direct/adjacent contact, account exclusion, replay,
cooldowns/boundaries, statuses, Dodge/unchanged-HP MariaDB guard logic, lethal
transitions, exactly-once rewards/drops/claims, equipment/skills/passives.

## Actual local browser evidence

Commands (all synthetic, no authenticated application or database):

- `node tests/EnemySnapshotBrowserTest.js /tmp/task36a-browser-enemy`:
  **3 checks passed**: escaped server-rendered persisted name, literal HUD/victory
  updates, zero PHP application requests. Uses real game template and fake PHP
  repository state in local Chromium.
- `node tests/PassiveBrowserTest.js /tmp/task36a-browser-passive`: passed six
  level fixtures,40 AJAX unlocks,two-pass transitions,40 markers,six layouts.
- `node tests/SkillBrowserTest.js /tmp/task36a-browser-skills`: passed four class
  trees,24 level/reason states,40 AJAX operations,24 layouts,four combat slots.

Screenshots/results/logs are outside the repository/runtime. Local browser
fixtures are **not** production, authenticated-browser or real MariaDB evidence.

## Migration and remaining gates

015 was free. Migration/verifier were prepared as source and tested as text only.
Neither was executed. The migration has no USE redirection: a future caller must
explicitly select the disposable database and set
`@enemy_snapshot_target_database` to that exact name. The named lock hashes the
actual selected database. Prerequisite014, existing marker, partial column/check,
InnoDB, parent shape and constraint-enforcement checks precede ALTER. No backfill.
The verifier uses read-only SELECT statements.

Not tested: MariaDB SQL execution, migration/verifier behavior against a server,
real process races/locking, database preservation, real reconnect or production
runtime readability. DDL implicitly commits; a partial ALTER requires reviewed
recovery, not a blind rerun. The corrected anonymous block creates no helper routine.

Stop for ChatGPT diff review. A disposable MariaDB rehearsal requires separate
approval. Before any deployment, finish the outstanding Task35 authenticated
browser check and verify web-worker file readability and parent-directory
traversal before/after synchronization. Preserve protected configuration policy.
No production/SSH/sudo/secret access, permissions changes, merge or deployment.

## Second-review corrections (local/source-only)

Starting checkout was clean at `7ac9435c66aa9b92a6bc0f94095a85d42d461b6b`;
remote main remained `301c1d101aeeec57290b51bba78084299b43ce37`.

- Migration015 now uses `BEGIN NOT ATOMIC`: no CREATE/CALL/DROP routine.
  Explicit target validation precedes lock acquisition and the only ALTER;
  prerequisite, duplicate, partial-state and enforcement guards remain before
  ALTER, the marker remains after it, and the exception handler releases the lock.
- The read-only verifier normalizes quotes/whitespace and anchors the entire
  nullable-JSON clause, allowing harmless grouping but no extra predicates,
  negation, reversed logic or another column. JSON_VALID must be a function call.
  It also requires the expected marker and exactly one015-prefixed marker.
- Manual claims load key/snapshot with the existing locked drop/encounter query,
  then resolve it after ownership/victory checks but before any new receipt or
  transfer. Completed-token replay and payload collisions retain their ordering.
- The catalogue-edit sequence now advances to2000ms: original Fire Slam applies
  exactly24 damage once under controlled defence; the next decision queues old
  Smash rules. After closing, the new fight queues99/3000ms/8000ms Fire Slam.
  Placement, resistance and reward assertions remain.
- Legacy defeat now has a dead Champion, NULL active slot, death processing time
  and killer key. The test asserts history lookup and an unchanged historical
  row. Victory has an issued-rewards timestamp; malformed close uses a valid
  victory phase and requires a snapshot-specific DomainException.
- Combined critical/Block events retain existing short-name text/emphasis. If
  the combined message exceeds500 Unicode characters, only the second clause
  is shortened. Tests cover255 ASCII bytes, valid multibyte names and1 damage.

### Correction evidence

Focused regression tests before fixes: **1082 passed,5 failed** (anonymous block,
CHECK verification, manual claim validation/query, oversized critical event).
After fixes: **1087 PHP passed,0 failed**: all1082 retained, five added cases.
Non-browser JavaScript: **139 passed,0 failed**, no added or removed cases.
PHP lint passed for every changed/new PHP file. JavaScript syntax checks passed
for the unchanged combat HUD and snapshot browser suite; `git diff --check` passed.

New claim tests use the existing in-memory claim repository with rollback state
and transaction tracking. Malformed JSON, JSON null, missing storage, mismatched
identity and unsupported version produce snapshot-specific rejection, unchanged
item/drop, no attempted receipt insert, no transfer and clean rollback. Valid
version1 and SQL NULL legacy claims succeed; replay and collision are checked.
These are fixture transaction tests, not proof of real PDO locking or MariaDB rollback.

Verifier tests inspect source, extract its actual anchored pattern and apply a
PHP normalization/pattern model to positive formatting and negative weak,
negated, unrelated, reversed and missing constraints. Missing/conflicting markers
are modeled statically. Migration tests inspect execution order, absence of helpers
and retained guards. **Neither SQL file has been executed against any server.**

Local Chromium reruns (evidence outside repository):
- `node tests/EnemySnapshotBrowserTest.js /tmp/task36a-review2-browser-enemy`:3 checks passed.
- `node tests/PassiveBrowserTest.js /tmp/task36a-review2-browser-passive`:6 levels,40 unlocks,two passes,6 layouts passed.
- `node tests/SkillBrowserTest.js /tmp/task36a-review2-browser-skills`:4 trees,24 states,40 operations,24 layouts passed.

Actual MariaDB execution/formatting, rejection atomicity, locks, concurrency and
reconnect remain untested. Future separately approved rehearsal must compare
routine lists as well as schema, markers and data after every expected rejection
(missing/mismatched target, unavailable lock, duplicate and partial install).
A partial ALTER still requires reviewed recovery. No database rehearsal,
production checks, services, permissions, main promotion or deployment occurred.
Stop for another ChatGPT diff review; all later gates remain unchanged.
