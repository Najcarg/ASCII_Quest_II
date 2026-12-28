<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| ASCII Quest - Game Screen
|--------------------------------------------------------------------------
| Purpose:
|   Shows the selected character inside the current map.
|
| This page:
|   1. Checks login/session
|   2. Loads selected character
|   3. Loads map JSON file
|   4. Applies character-specific map overrides
|   5. Sends map/player data to JavaScript
|   6. JavaScript renders smooth map viewport
*/

session_start();

require_once __DIR__ . "/db.php";
require_once __DIR__ . "/map_loader.php";
require_once __DIR__ . "/lib/CharacterStats.php";
require_once __DIR__ . "/lib/EquipmentBootstrap.php";
require_once __DIR__ . "/lib/WarpBootstrap.php";
require_once __DIR__ . "/lib/CombatBootstrap.php";
require_once __DIR__ . "/lib/ItemBootstrap.php";

$pdo = getDb();

/*
|--------------------------------------------------------------------------
| Security: user must be logged in
|--------------------------------------------------------------------------
*/
if (!isset($_SESSION["user_id"])) {
    header("Location: login.php");
    exit();
}

/*
|--------------------------------------------------------------------------
| Security: character must be selected
|--------------------------------------------------------------------------
*/
if (!isset($_SESSION["character_id"])) {
    header("Location: character_select.php");
    exit();
}

/*
|--------------------------------------------------------------------------
| Helper: escape HTML output
|--------------------------------------------------------------------------
*/
function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, "UTF-8");
}

function formatDetailValue(mixed $value, string $format): string
{
    if ($format === "percentage") {
        return (string) $value . "%";
    }

    if ($format === "rate") {
        return number_format((float) $value, 2, ".", "");
    }

    return (string) $value;
}

/*
|--------------------------------------------------------------------------
| Load selected character + class + current map file
|--------------------------------------------------------------------------
*/
$stmt = $pdo->prepare("
    SELECT
        c.id,
        c.character_name,
        c.level,
        c.experience,
        c.stat_points,
        c.strength,
        c.dexterity,
        c.vitality,
        c.energy,
        c.fate,
        c.current_hp,
        c.current_mana,
        c.gold,
        c.current_map_id,
        c.pos_x,
        c.pos_y,
        c.life_state,

        cc.class_name,
        cc.glyph,

        gm.map_name,
        gm.map_file
    FROM characters c
    INNER JOIN character_classes cc
        ON cc.id = c.class_id
    INNER JOIN game_maps gm
        ON gm.id = c.current_map_id
    WHERE c.id = :character_id
      AND c.user_id = :user_id
    LIMIT 1
");

$stmt->execute([
    "character_id" => $_SESSION["character_id"],
    "user_id" => $_SESSION["user_id"],
]);

$character = $stmt->fetch();

if (!$character) {
    unset($_SESSION["character_id"]);
    header("Location: character_select.php");
    exit();
}

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

try {
    $characterStats = EquipmentBootstrap::stats($pdo, $character);
} catch (InvalidArgumentException $e) {
    error_log(
        "CharacterStats error for character " .
        (int) $character["id"] . ": " . $e->getMessage(),
    );

    exit("Unable to load Champion statistics.");
}

try {
    $combatGuard = CombatBootstrap::guard($pdo);
    $combatGuard->assertAllowed(
        CombatAccessGuard::GAME_LOAD,
        (int) $_SESSION["user_id"],
        (int) $character["id"],
    );
    $combatState = CombatBootstrap::service($pdo)->state(
        (int) $_SESSION["user_id"],
        (int) $character["id"],
    );
    $inventoryState = ItemBootstrap::service($pdo)->state(
        (int) $_SESSION["user_id"],
        (int) $character["id"],
        1,
    );
    require_once __DIR__.'/lib/PassiveBootstrap.php';
    $passiveState = PassiveBootstrap::service($pdo)->state((int)$_SESSION['user_id'],(int)$character['id']);
    $skillState = $combatState['skill_state'] ?? SkillBootstrap::service($pdo)->state(
        (int) $_SESSION['user_id'], (int) $character['id'],
    );
} catch (DomainException | OutOfBoundsException $e) {
    unset($_SESSION["character_id"]);
    $_SESSION["flash_message"] = $e->getMessage();
    $_SESSION["flash_type"] = "error";
    header("Location: character_select.php");
    exit();
}

$isCombatMode = $combatState !== [];
$isVictoryLoot = $isCombatMode && ($combatState['status'] ?? null) === 'victory_loot';
$isDefeated = $isCombatMode && ($combatState['status'] ?? null) === 'defeated';
$combatSlotStates = array_column($combatState["player_skills"] ?? [], null, "slot");
$combatSkillOne = null;
if ($isCombatMode) {
    foreach ($combatState["player_skills"] ?? [] as $combatSkill) {
        if (($combatSkill["slot"] ?? null) === "skill_1") {
            $combatSkillOne = $combatSkill;
            break;
        }
    }
}
$combatSkillOneAvailable = ($combatSkillOne["available"] ?? false) === true;
$combatSkillOneStatus = match (true) {
    $combatSkillOne === null => "Unavailable",
    $combatSkillOneAvailable => "Ready",
    ($combatSkillOne["disabled_reason"] ?? null) === "encounter_inactive" => "Combat unavailable",
    ($combatSkillOne["disabled_reason"] ?? null) === "actor_unavailable" => "You cannot act",
    ($combatSkillOne["disabled_reason"] ?? null) === "target_unavailable" => "Target unavailable",
    ($combatSkillOne["disabled_reason"] ?? null) === "actor_busy" => "Action in progress",
    ($combatSkillOne["disabled_reason"] ?? null) === "cooldown" => "Skill recovering",
    ($combatSkillOne["disabled_reason"] ?? null) === "no_actions" => "No Action available",
    ($combatSkillOne["disabled_reason"] ?? null) === "insufficient_turn_time" => "Not enough Turn time",
    default => "Unavailable",
};
$tileTypes = [];
$mapData = [];
$mapWidth = 0;
$mapHeight = 0;
$mapRows = [];
$mapName = "Battle";
$currentWarp = null;
$warpDestinations = [];
$encounterEnemy = null;

if (!$isCombatMode) {

/*
|--------------------------------------------------------------------------
| Load tile type definitions
|--------------------------------------------------------------------------
| glyph         = internal map code, for example #
| display_glyph = visual Unicode symbol, for example ▓
*/
$tileStmt = $pdo->query("
    SELECT
        glyph,
        display_glyph,
        css_class,
        name
    FROM tile_types
");

foreach ($tileStmt->fetchAll() as $tileType) {
    $tileTypes[$tileType["glyph"]] = [
        "display_glyph" => $tileType["display_glyph"],
        "css_class" => $tileType["css_class"],
        "name" => $tileType["name"],
    ];
}

/*
|--------------------------------------------------------------------------
| Load map from JSON file
|--------------------------------------------------------------------------
| Database stores only file name.
| Example:
|   forgotten_cave.json
*/
try {
    $mapData = loadMapFromFile((string) $character["map_file"]);
} catch (RuntimeException $e) {
    error_log("Map loading error: " . $e->getMessage());

    http_response_code(500);
    exit("Map loading failed.");
}

/*
|--------------------------------------------------------------------------
| Map information from JSON
|--------------------------------------------------------------------------
*/
$mapWidth = (int) $mapData["width"];
$mapHeight = (int) $mapData["height"];
$mapRows = $mapData["layout"];
$mapName = (string) $mapData["map_name"];
// Exploration previews validate live placement; persisted fights do not.
$encounterEnemy = $isCombatMode ? null : CombatBootstrap::validatedEncounterForMap(
    (string) $character["map_file"],
    $mapData,
);
if ($encounterEnemy !== null) {
    $enemyDefinition = CombatDefinitionRegistry::fromDefaultConfig()->enemy(
        (string) $encounterEnemy["enemy_key"],
    );
    $encounterEnemy["name"] = (string) ($enemyDefinition["name"] ?? "Enemy");
}

try {
    $warpDefinitions = WarpBootstrap::definitions();
    $warpService = WarpBootstrap::service($pdo, $warpDefinitions);
    $currentWarp = $warpDefinitions->forMapFile(
        (string) $character["map_file"],
    );
    $warpDestinations = $warpService->listDestinations(
        (int) $_SESSION["user_id"],
        (int) $character["id"],
    );
} catch (Throwable $e) {
    error_log("Warp HUD loading error: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to load Warp destinations.");
}

/*
|--------------------------------------------------------------------------
| Apply active character map overrides
|--------------------------------------------------------------------------
| Permanent overrides:
|   expires_at IS NULL
|
| Temporary overrides:
|   expires_at > NOW()
*/
$overrideStmt = $pdo->prepare("
    SELECT pos_x, pos_y, glyph
    FROM character_map_overrides
    WHERE character_id = :character_id
      AND map_id = :map_id
      AND (
          expires_at IS NULL
          OR expires_at > NOW()
      )
");

$overrideStmt->execute([
    "character_id" => $_SESSION["character_id"],
    "map_id" => $character["current_map_id"],
]);

$mapOverrides = $overrideStmt->fetchAll();

foreach ($mapOverrides as $override) {
    $overrideX = (int) $override["pos_x"];
    $overrideY = (int) $override["pos_y"];
    $overrideGlyph = (string) $override["glyph"];

    if (
        isset($mapRows[$overrideY]) &&
        $overrideX >= 0 &&
        $overrideX < strlen($mapRows[$overrideY])
    ) {
        $mapRows[$overrideY][$overrideX] = $overrideGlyph;
    }
}
}

/*
|--------------------------------------------------------------------------
| Player position
|--------------------------------------------------------------------------
*/
$playerX = (int) $character["pos_x"];
$playerY = (int) $character["pos_y"];

/*
|--------------------------------------------------------------------------
| Viewport size
|--------------------------------------------------------------------------
| Full map can be bigger than screen.
| Viewport is visible area around player.
*/
$viewportWidth = 21;
$viewportHeight = 15;

/*
|--------------------------------------------------------------------------
| Resource-bar display values
|--------------------------------------------------------------------------
| CharacterStats remains authoritative for maximum resources. These ratios
| only control the visual fill of the exploration HUD bars.
*/
$currentHp = (int) $character["current_hp"];
$maximumLife = (int) $characterStats["resources"]["max_life"];
$currentMana = (int) $character["current_mana"];
$maximumMana = (int) $characterStats["resources"]["max_mana"];

$hpPercentage = $maximumLife > 0
    ? max(0.0, min(100.0, ($currentHp / $maximumLife) * 100.0))
    : 0.0;
$manaPercentage = $maximumMana > 0
    ? max(0.0, min(100.0, ($currentMana / $maximumMana) * 100.0))
    : 0.0;
$styleVersion = (int) filemtime(__DIR__ . "/css/style.css");
$explorationHudVersion = (int) filemtime(
    __DIR__ . "/js/exploration_hud.js",
);
$gameControlsVersion = (int) filemtime(__DIR__ . "/js/game_controls.js");
$combatHudVersion = (int) filemtime(__DIR__ . "/js/combat_hud.js");
$itemHudVersion = (int) filemtime(__DIR__ . "/js/item_hud.js");
$skillHudVersion = (int) filemtime(__DIR__ . "/js/skill_hud.js");
$passiveHudVersion = (int) filemtime(__DIR__ . "/js/passive_hud.js");

// Derive alive progression from total XP; dead levels remain historical.
$progressionState = CharacterProgression::project($character);
if (isset($combatState['champion']['progression'])) {
    $progressionState = $combatState['champion']['progression'];
}
$rewardProgression = $combatState['loot_phase']['rewards']['progression'] ?? null;

$mainStatLabels = [
    "strength" => ["short" => "STR", "label" => "Strength"],
    "dexterity" => ["short" => "DEX", "label" => "Dexterity"],
    "vitality" => ["short" => "VIT", "label" => "Vitality"],
    "energy" => ["short" => "ENE", "label" => "Energy"],
    "fate" => ["short" => "FATE", "label" => "Fate"],
];

$detailStatGroups = [
    "Core" => [
        ["Maximum Life", "resources.max_life", $characterStats["resources"]["max_life"], "number"],
        ["Maximum Mana", "resources.max_mana", $characterStats["resources"]["max_mana"], "number"],
        ["Attack Damage", "combat.attack_damage_display", $characterStats["combat"]["attack_damage_display"], "number"],
        ["Toughness", "combat.toughness", $characterStats["combat"]["toughness"], "number"],
        ["Spell Power", "combat.spell_power", $characterStats["combat"]["spell_power"], "number"],
        ["Action", "rates.action", $characterStats["rates"]["action"], "number"],
    ],
    "Combat / Chances / Rates" => [
        ["Dodging", "combat.dodging", $characterStats["combat"]["dodging"], "percentage"],
        ["Accuracy", "combat.accuracy", $characterStats["combat"]["accuracy"], "percentage"],
        ["Critical Damage", "combat.critical_damage", $characterStats["combat"]["critical_damage"], "number"],
        ["Critical Chance", "combat.critical_chance", $characterStats["combat"]["critical_chance"], "percentage"],
        ["Attack Rate", "rates.attack_rate", $characterStats["rates"]["attack_rate"], "rate"],
        ["Cast Rate", "rates.cast_rate", $characterStats["rates"]["cast_rate"], "rate"],
        ["Block Rate", "rates.block_rate", $characterStats["rates"]["block_rate"], "rate"],
    ],
    "Resistances" => [
        ["Fire", "resistances.fire", $characterStats["resistances"]["fire"], "percentage"],
        ["Lightning", "resistances.lightning", $characterStats["resistances"]["lightning"], "percentage"],
        ["Poison", "resistances.poison", $characterStats["resistances"]["poison"], "percentage"],
        ["Cold", "resistances.cold", $characterStats["resistances"]["cold"], "percentage"],
    ],
    "Utility / Recovery / Status" => [
        ["Loot Chance", "fortune.loot_chance", $characterStats["fortune"]["loot_chance"], "percentage"],
        ["Gold Find", "fortune.gold_find", $characterStats["fortune"]["gold_find"], "percentage"],
        ["Life Regeneration", "utility.life_regeneration", $characterStats["utility"]["life_regeneration"], "number"],
        ["Mana Regeneration", "utility.mana_regeneration", $characterStats["utility"]["mana_regeneration"], "number"],
        ["Life on Hit", "utility.life_on_hit", $characterStats["utility"]["life_on_hit"], "number"],
        ["Healing Power", "utility.healing_power_percent", $characterStats["utility"]["healing_power_percent"], "percentage"],
        ["Elemental Status Chance Bonus", "utility.elemental_status_chance_percent", $characterStats["utility"]["elemental_status_chance_percent"], "percentage"],
        ["Mana on Hit", "utility.mana_on_hit", $characterStats["utility"]["mana_on_hit"], "number"],
        ["Life per Kill", "utility.life_per_kill", $characterStats["utility"]["life_per_kill"], "number"],
        ["Mana per Kill", "utility.mana_per_kill", $characterStats["utility"]["mana_per_kill"], "number"],
        ["Fire Damage", "utility.fire_damage", $characterStats["utility"]["fire_damage"], "number"],
        ["Lightning Damage", "utility.lightning_damage", $characterStats["utility"]["lightning_damage"], "number"],
        ["Cold Damage", "utility.cold_damage", $characterStats["utility"]["cold_damage"], "number"],
        ["Poison Damage", "utility.poison_damage", $characterStats["utility"]["poison_damage"], "number"],
        ["Bleed Damage", "utility.bleed_damage", $characterStats["utility"]["bleed_damage"], "number"],
        ["Burn Damage", "utility.burn_damage", $characterStats["utility"]["burn_damage"], "number"],
        ["Freeze Damage", "utility.freeze_damage", $characterStats["utility"]["freeze_damage"], "number"],
        ["Shock Damage", "utility.shock_damage", $characterStats["utility"]["shock_damage"], "number"],
        ["Status Effect Chance", "utility.status_effect_chance", $characterStats["utility"]["status_effect_chance"], "percentage"],
    ],
];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ASCII Quest - Game</title>
    <link rel="stylesheet" href="css/style.css?v=<?= $styleVersion ?>">
</head>
<body>

<main class="game-page">
    <section class="game-shell">
        <header class="game-header">
            <div class="game-branding">
                <h1>ASCII Quest</h1>
            </div>

            <nav class="game-nav">
                <a href="character_select.php">Change Character</a>
                <a href="account.php">Main Menu</a>
            </nav>
        </header>

        <section class="game-layout">
            <aside class="hud-panel hud-left-panel" data-tab-group>
                <div class="hud-tabs" role="tablist" aria-label="Champion panels">
                    <button
                        type="button"
                        class="hud-tab is-active"
                        role="tab"
                        aria-selected="true"
                        aria-controls="left-main"
                        data-tab-target="left-main"
                    >Main</button>
                    <button
                        type="button"
                        class="hud-tab"
                        role="tab"
                        aria-selected="false"
                        aria-controls="left-details"
                        data-tab-target="left-details"
                    >Details</button>
                    <button
                        type="button"
                        class="hud-tab"
                        role="tab"
                        aria-selected="false"
                        aria-controls="left-warp"
                        data-tab-target="left-warp"
                    >Warp</button>
                </div>

                <section
                    id="left-main"
                    class="hud-tab-panel hud-main-panel"
                    role="tabpanel"
                    data-tab-panel
                    data-character-id="<?= e($character["id"]) ?>"
                    data-csrf-token="<?= e($_SESSION["csrf_token"]) ?>"
                >
                    <div class="champion-summary">
                        <div class="sidebar-glyph" aria-label="Champion portrait">
                            <?= e($character["glyph"]) ?>
                        </div>

                        <h2><?= e($character["character_name"]) ?></h2>

                        <p>
                            <?= e($character["class_name"]) ?>
                            · Level <span id="playerLevel"><?= e($progressionState["level"]) ?></span>
                        </p>
                    </div>

                    <div class="champion-resources">
                        <div class="resource-status">
                            <div class="resource-status-label">
                                <span>HP</span>
                                <strong id="playerHp"><?= e($currentHp) ?>/<?= e($maximumLife) ?></strong>
                            </div>
                            <div
                                id="playerHpBar"
                                class="status-bar status-bar-hp"
                                role="progressbar"
                                aria-label="Champion Life"
                                aria-valuemin="0"
                                aria-valuenow="<?= e($currentHp) ?>"
                                aria-valuemax="<?= e($maximumLife) ?>"
                            >
                                <span
                                    id="playerHpFill"
                                    class="status-bar-fill"
                                    style="width: <?= e($hpPercentage) ?>%"
                                ></span>
                            </div>
                        </div>

                        <div class="resource-status">
                            <div class="resource-status-label">
                                <span>Mana</span>
                                <strong id="playerMana"><?= e($currentMana) ?>/<?= e($maximumMana) ?></strong>
                            </div>
                            <div
                                id="playerManaBar"
                                class="status-bar status-bar-mana"
                                role="progressbar"
                                aria-label="Champion Mana"
                                aria-valuemin="0"
                                aria-valuenow="<?= e($currentMana) ?>"
                                aria-valuemax="<?= e($maximumMana) ?>"
                            >
                                <span
                                    id="playerManaFill"
                                    class="status-bar-fill"
                                    style="width: <?= e($manaPercentage) ?>%"
                                ></span>
                            </div>
                        </div>

                        <div class="resource-status">
                            <div class="resource-status-label">
                                <span>XP</span>
                                <strong id="playerXp"><?= $progressionState['is_max_level'] ? 'MAX' : e($progressionState['xp_into_level']) . '/' . e($progressionState['xp_for_next_level']) . ' XP' ?></strong>
                            </div>
                            <div
                                id="playerXpBar"
                                class="status-bar status-bar-xp"
                                role="progressbar"
                                aria-label="Champion experience progress"
                                aria-valuemin="0"
                                aria-valuenow="<?= e($progressionState['progress_percent']) ?>"
                                aria-valuemax="100"
                                aria-valuetext="<?= e($progressionState['total_xp']) ?> total XP; <?= $progressionState['is_max_level'] ? 'MAX' : e($progressionState['xp_to_next']) . ' XP to next level' ?>"
                                data-current-xp="<?= e($progressionState['total_xp']) ?>"
                                data-progress-value="<?= e($progressionState['progress_percent']) ?>"
                            >
                                <span
                                    id="playerXpFill"
                                    class="status-bar-fill"
                                    style="width: <?= e($progressionState['progress_percent']) ?>%"
                                ></span>
                            </div>
                        </div>
                    </div>

                    <div class="hud-main-allocation-header">
                        <span>Stat Points</span>
                        <strong id="mainStatPoints"><?= e($character["stat_points"]) ?></strong>
                    </div>

                    <div
                        id="mainAllocationMessage"
                        class="hud-allocation-message"
                        role="status"
                        aria-live="polite"
                        hidden
                    ></div>

                    <section class="hud-main-stats" aria-label="Main Champion statistics">
                        <?php foreach ($mainStatLabels as $statKey => $statLabel): ?>
                            <div class="hud-main-stat-row">
                                <span title="<?= e($statLabel["label"]) ?>">
                                    <?= e($statLabel["short"]) ?>
                                </span>
                                <strong id="mainStat-<?= e($statKey) ?>">
                                    <?= e($characterStats["main"][$statKey]) ?>
                                </strong>
                                <button
                                    type="button"
                                    class="hud-stat-plus"
                                    data-stat-allocate="<?= e($statKey) ?>"
                                    aria-label="Add one point to <?= e($statLabel["label"]) ?>"
                                    <?= !$isCombatMode && (int) $character["stat_points"] > 0 ? "" : "disabled" ?>
                                >+</button>
                            </div>
                        <?php endforeach; ?>
                    </section>
                </section>

                <section
                    id="left-details"
                    class="hud-tab-panel hud-details-panel"
                    role="tabpanel"
                    data-tab-panel
                    hidden
                >
                    <?php foreach ($detailStatGroups as $groupLabel => $groupStats): ?>
                        <section class="hud-detail-group">
                            <h3><?= e($groupLabel) ?></h3>
                            <div class="hud-detail-stat-grid">
                                <?php foreach ($groupStats as [$label, $path, $value, $format]): ?>
                                    <div>
                                        <span><?= e($label) ?></span>
                                        <strong
                                            data-character-stat-path="<?= e($path) ?>"
                                            data-character-stat-format="<?= e($format) ?>"
                                        ><?= e(formatDetailValue($value, $format)) ?></strong>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </section>
                    <?php endforeach; ?>
                </section>

                <section
                    id="left-warp"
                    class="hud-tab-panel hud-warp-panel"
                    role="tabpanel"
                    data-tab-panel
                    data-csrf-token="<?= e($_SESSION["csrf_token"]) ?>"
                    data-current-gold="<?= e($character["gold"]) ?>"
                    data-destinations="<?= e(json_encode(
                        $warpDestinations,
                        JSON_UNESCAPED_UNICODE,
                    )) ?>"
                    hidden
                >
                    <h2>Warp</h2>
                    <div
                        id="warpMessage"
                        class="warp-message"
                        role="status"
                        aria-live="polite"
                        hidden
                    ></div>
                    <div id="warpDestinationList" class="warp-destination-list"></div>
                    <div
                        id="warpConfirmation"
                        class="warp-confirmation"
                        role="dialog"
                        aria-modal="true"
                        aria-labelledby="warpConfirmationText"
                        hidden
                    >
                        <p id="warpConfirmationText"></p>
                        <div class="warp-confirmation-actions">
                            <button id="warpConfirmButton" type="button">Warp</button>
                            <button id="warpCancelButton" type="button">Cancel</button>
                        </div>
                    </div>
                </section>
            </aside>

            <section class="map-area hud-center-panel">
                <?php if ($isCombatMode): ?>
                    <section
                        id="battleHud"
                        class="battle-hud"
                        aria-label="Active combat"
                    >
                        <div class="map-title">Battle</div>
                        <div id="combatActivePanel" <?= $isVictoryLoot ? "hidden" : "" ?>>
                        <div
                            id="combatDefeatState"
                            class="combat-message"
                            role="status"
                            <?= $isDefeated ? "" : "hidden" ?>
                        >DEAD — this Champion was defeated permanently.</div>
                        <div class="battle-turn-heading">
                            <span>Turn</span>
                            <strong id="combatTurnNumber"><?= e($combatState["turn"]["number"]) ?></strong>
                        </div>
                        <div
                            id="combatTurnBar"
                            class="combat-progress combat-turn-bar"
                            role="progressbar"
                            aria-label="Turn progress"
                            aria-valuemin="0"
                            aria-valuenow="0"
                            aria-valuemax="100"
                        >
                            <span id="combatTurnFill" class="combat-progress-fill"></span>
                        </div>

                        <div class="battle-scene">
                            <article id="combatChampion" class="battle-combatant battle-champion">
                                <span class="battle-side-label">Champion</span>
                                <pre class="battle-glyph" aria-hidden="true"><?= e($character["glyph"]) ?></pre>
                                <h2><?= e($character["character_name"]) ?></h2>
                                <p>HP <strong id="combatChampionHp"><?= e($combatState["champion"]["current_hp"]) ?></strong></p>
                            </article>

                            <div class="battle-clash" aria-hidden="true">&gt;&gt; × &lt;&lt;</div>

                            <article id="combatEnemy" class="battle-combatant battle-enemy">
                                <span class="battle-side-label">Enemy</span>
                                <pre id="combatEnemyGlyph" class="battle-glyph" aria-hidden="true"><?= e($combatState["enemy"]["glyph"]) ?></pre>
                                <h2 id="combatEnemyName"><?= e($combatState["enemy"]["name"]) ?></h2>
                                <p>HP <strong id="combatEnemyHp"><?= e($combatState["enemy"]["current_hp"]) ?>/<?= e($combatState["enemy"]["maximum_hp"]) ?></strong></p>
                                <p class="combat-enemy-action">Incoming: <strong id="combatEnemyAction">—</strong></p>
                                <div
                                    id="combatEnemyHpBar"
                                    class="combat-progress combat-enemy-hp-bar"
                                    role="progressbar"
                                    aria-label="Enemy Life"
                                    aria-valuemin="0"
                                    aria-valuenow="<?= e($combatState["enemy"]["current_hp"]) ?>"
                                    aria-valuemax="<?= e($combatState["enemy"]["maximum_hp"]) ?>"
                                >
                                    <span id="combatEnemyHpFill" class="combat-progress-fill"></span>
                                </div>
                            </article>

                            <div id="combatReactionLayer" class="combat-reaction-layer" hidden>
                                <button id="combatBlockButton" class="combat-block-button" type="button">BLOCK</button>
                            </div>
                        </div>

                        <div
                            id="combatMessage"
                            class="combat-message"
                            role="status"
                            aria-live="polite"
                            hidden
                        ></div>

                        <section class="combat-command-panel" aria-label="Combat commands">
                            <div class="combat-command-state">
                                <span>Action <strong id="combatActionCount"><?= e($combatState["turn"]["player_actions_remaining"]) ?></strong></span>
                            </div>
                            <div class="combat-command-grid">
                                <div class="combat-command-slot">
                                    <button id="combatAttackButton" class="combat-action-button combat-attack-button" type="button">
                                        <span class="combat-command-label">Weapon Attack</span>
                                        <strong id="combatAttackName"><?= e($combatState["player_attack"]["name"]) ?></strong>
                                        <small id="combatAttackStatus">Ready</small>
                                    </button>
                                    <div
                                        id="combatCooldownBar"
                                        class="combat-progress combat-cooldown-bar"
                                        role="progressbar"
                                        aria-label="Weapon recovery"
                                        aria-valuemin="0"
                                        aria-valuenow="0"
                                        aria-valuemax="100"
                                    >
                                        <span id="combatCooldownFill" class="combat-progress-fill"></span>
                                    </div>
                                </div>

                                <div class="combat-command-slot">
                                    <button id="combatSkill1Button" class="combat-action-button combat-skill-button" type="button" <?= $combatSkillOneAvailable ? "" : "disabled" ?>>
                                        <span class="combat-command-label">Skill 1</span>
                                        <strong id="combatSkill1Name"><?= e($combatSkillOne["name"] ?? "Empty") ?></strong>
                                        <small id="combatSkill1Status"><?= e($combatSkillOneStatus) ?></small>
                                    </button>
                                    <div
                                        id="combatSkill1CooldownBar"
                                        class="combat-progress combat-skill-cooldown-bar"
                                        role="progressbar"
                                        aria-label="Skill 1 recovery"
                                        aria-valuemin="0"
                                        aria-valuemax="100"
                                        aria-valuenow="<?= $combatSkillOneAvailable ? "100" : "0" ?>"
                                    >
                                        <span id="combatSkill1CooldownFill" class="combat-progress-fill"></span>
                                    </div>
                                </div>

                                <div class="combat-command-slot">
                                    <button id="combatSkill2Button" class="combat-action-button combat-skill-button" type="button" <?= ($combatSlotStates["skill_2"]["available"] ?? false) ? "" : "disabled" ?>>
                                        <span class="combat-command-label">Skill 2</span>
                                        <strong id="combatSkill2Name"><?= e($combatSlotStates["skill_2"]["name"] ?? "Empty") ?></strong>
                                        <small id="combatSkill2Status"><?= ($combatSlotStates["skill_2"]["available"] ?? false) ? "Ready" : "Unavailable" ?></small>
                                    </button>
                                    <div id="combatSkill2CooldownBar" class="combat-progress combat-skill-cooldown-bar" role="progressbar" aria-label="Skill 2 recovery" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                                        <span id="combatSkill2CooldownFill" class="combat-progress-fill"></span>
                                    </div>
                                </div>

                                <div class="combat-command-slot">
                                    <button id="combatSkill3Button" class="combat-action-button combat-skill-button" type="button" <?= ($combatSlotStates["skill_3"]["available"] ?? false) ? "" : "disabled" ?>>
                                        <span class="combat-command-label">Skill 3</span>
                                        <strong id="combatSkill3Name"><?= e($combatSlotStates["skill_3"]["name"] ?? "Empty") ?></strong>
                                        <small id="combatSkill3Status"><?= ($combatSlotStates["skill_3"]["available"] ?? false) ? "Ready" : "Unavailable" ?></small>
                                    </button>
                                    <div id="combatSkill3CooldownBar" class="combat-progress combat-skill-cooldown-bar" role="progressbar" aria-label="Skill 3 recovery" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                                        <span id="combatSkill3CooldownFill" class="combat-progress-fill"></span>
                                    </div>
                                </div>

                                <div class="combat-command-slot">
                                    <button id="combatUltimateButton" class="combat-action-button combat-skill-button" type="button" <?= ($combatSlotStates["ultimate"]["available"] ?? false) ? "" : "disabled" ?>>
                                        <span class="combat-command-label">Ultimate</span>
                                        <strong id="combatUltimateName"><?= e($combatSlotStates["ultimate"]["name"] ?? "Empty") ?></strong>
                                        <small id="combatUltimateStatus"><?= ($combatSlotStates["ultimate"]["available"] ?? false) ? "Ready" : "Unavailable" ?></small>
                                    </button>
                                    <div id="combatUltimateCooldownBar" class="combat-progress combat-skill-cooldown-bar" role="progressbar" aria-label="Ultimate recovery" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                                        <span id="combatUltimateCooldownFill" class="combat-progress-fill"></span>
                                    </div>
                                </div>

                                <div class="combat-command-slot">
                                    <button id="combatPotionButton" class="combat-action-button combat-potion-button" type="button">
                                        <span class="combat-command-label">Potion</span>
                                        <strong id="combatPotionCharges"><?= e($combatState["potion"]["charges_remaining"]) ?>/<?= e($combatState["potion"]["charge_allowance"]) ?></strong>
                                        <small>Use Potion</small>
                                    </button>
                                </div>
                            </div>
                        </section>

                        <section class="combat-effects-panel" aria-label="Active combat effects">
                            <h3>Active Effects</h3>
                            <div id="combatEffects" class="combat-effects-list"></div>
                        </section>
                        </div>

                        <section
                            id="combatVictoryPanel"
                            class="combat-victory-panel"
                            aria-label="Victory rewards and loot"
                            <?= $isVictoryLoot ? "" : "hidden" ?>
                        >
                            <h2>Victory</h2>
                            <p><span id="combatVictoryEnemyName"><?= e($combatState['enemy']['name']) ?></span> has been defeated. Your rewards were issued.</p>
                            <div class="combat-victory-rewards">
                                <span>Gold <strong id="combatVictoryGold"><?= e($combatState['loot_phase']['rewards']['gold'] ?? 0) ?></strong></span>
                                <span>XP gained <strong id="combatVictoryExperience"><?= e($combatState['loot_phase']['rewards']['experience'] ?? 0) ?></strong></span>
                                <span id="combatVictoryLevelUp" <?= ($rewardProgression['new_level'] ?? 0) > ($rewardProgression['old_level'] ?? 0) ? '' : 'hidden' ?>><?= ($rewardProgression['new_level'] ?? 0) > ($rewardProgression['old_level'] ?? 0) ? 'Level Up! ' . e($rewardProgression['old_level']) . ' → ' . e($rewardProgression['new_level']) : '' ?></span>
                            </div>
                            <section id="combatLootRow" class="combat-loot-row" aria-label="Physical item drops">
                                <strong>Physical Drops</strong>
                                <div id="combatPhysicalDrops">No physical item drops.</div>
                            </section>
                            <p>Close / Continue automatically claims any remaining physical drops.</p>
                            <button id="combatCloseButton" class="combat-action-button" type="button">Close / Continue</button>
                        </section>

                    </section>
                <?php else: ?>
                <div class="map-title">
                    <?= e($mapName) ?>
                </div>

                <!--
                |--------------------------------------------------------------------------
                | Game Map Container
                |--------------------------------------------------------------------------
                | JavaScript draws the existing visible map viewport inside this div.
                -->
                <div
                    id="gameMap"
                    class="game-map"
                    style="
                        --viewport-width: <?= e($viewportWidth) ?>;
                        --viewport-height: <?= e($viewportHeight) ?>;
                    "
                ></div>

                <div class="game-help">
                    <span>
                        Position:
                        <strong id="playerPosition"><?= e($playerX) ?>, <?= e($playerY) ?></strong>
                    </span>
                    <span>
                        Viewport: <?= e($viewportWidth) ?> x <?= e($viewportHeight) ?>
                    </span>
                    <span>
                        Full map: <?= e($mapWidth) ?> x <?= e($mapHeight) ?>
                    </span>
                </div>

                <?php endif; ?>
            </section>

            <aside class="hud-panel hud-right-panel" data-tab-group>
                <div class="hud-tabs" role="tablist" aria-label="Item and skill panels">
                    <button
                        type="button"
                        class="hud-tab is-active"
                        role="tab"
                        aria-selected="true"
                        aria-controls="right-items"
                        data-tab-target="right-items"
                        data-details-mode="item"
                    >Items</button>
                    <button
                        type="button"
                        class="hud-tab"
                        role="tab"
                        aria-selected="false"
                        aria-controls="right-skills"
                        data-tab-target="right-skills"
                        data-details-mode="skill"
                    >Skill Tree</button>
                    <button
                        type="button"
                        class="hud-tab"
                        role="tab"
                        aria-selected="false"
                        aria-controls="right-passives"
                        data-tab-target="right-passives"
                        data-details-mode="passive"
                    >Passive Tree</button>
                </div>

                <section
                    id="right-items"
                    class="hud-tab-panel"
                    role="tabpanel"
                    data-tab-panel
                >
                    <section class="hud-item-section">
                        <h2>Equipment</h2>
                        <div class="paper-doll" aria-label="Champion equipment paper doll">
                            <div class="equipment-slot equipment-slot-helm" data-equipment-slot="helm">
                                <span class="equipment-slot-glyph" aria-hidden="true">◇</span>
                                <span>Helm</span>
                            </div>
                            <div class="equipment-slot equipment-slot-gloves" data-equipment-slot="gloves">
                                <span class="equipment-slot-glyph" aria-hidden="true">◇</span>
                                <span>Gloves</span>
                            </div>
                            <div class="equipment-slot equipment-slot-chest" data-equipment-slot="chest">
                                <span class="equipment-slot-glyph" aria-hidden="true">◇</span>
                                <span>Chest</span>
                            </div>
                            <div class="equipment-slot equipment-slot-ring" data-equipment-slot="ring">
                                <span class="equipment-slot-glyph" aria-hidden="true">◇</span>
                                <span>Ring</span>
                            </div>
                            <div class="equipment-slot equipment-slot-weapon" data-equipment-slot="weapon">
                                <span class="equipment-slot-glyph" aria-hidden="true">╱</span>
                                <span>Weapon</span>
                            </div>
                            <div class="paper-doll-body" aria-label="Champion body">
                                <pre aria-hidden="true"> O
/|\
/ \</pre>
                                <span>Body</span>
                            </div>
                            <div class="equipment-slot equipment-slot-offhand" data-equipment-slot="off-hand">
                                <span class="equipment-slot-glyph" aria-hidden="true">▱</span>
                                <span>Off-Hand</span>
                            </div>
                            <div class="equipment-slot equipment-slot-amulet" data-equipment-slot="amulet">
                                <span class="equipment-slot-glyph" aria-hidden="true">◇</span>
                                <span>Amulet</span>
                            </div>
                            <div class="equipment-slot equipment-slot-belt" data-equipment-slot="belt">
                                <span class="equipment-slot-glyph" aria-hidden="true">◇</span>
                                <span>Belt</span>
                            </div>
                            <div class="equipment-slot equipment-slot-charm" data-equipment-slot="charm">
                                <span class="equipment-slot-glyph" aria-hidden="true">◇</span>
                                <span>Charm</span>
                            </div>
                            <div class="equipment-slot equipment-slot-boots" data-equipment-slot="boots">
                                <span class="equipment-slot-glyph" aria-hidden="true">◇</span>
                                <span>Boots</span>
                            </div>
                        </div>
                        <p id="equipmentLockReason" class="inventory-message" role="status"></p>
                        <button id="equipmentAction" class="equipment-action" type="button" hidden disabled></button>

                        <div class="equipment-gold">
                            <span>Gold</span>
                            <strong id="playerGold"><?= e($character["gold"]) ?></strong>
                        </div>
                    </section>

                    <section class="hud-item-section">
                        <h2>Loadout</h2>
                        <div class="loadout-grid">
                            <?php foreach ([
                                "skill_1" => "Skill 1",
                                "skill_2" => "Skill 2",
                                "skill_3" => "Skill 3",
                                "ultimate" => "Ultimate",
                                "potion" => "Potion",
                            ] as $loadoutSlotKey => $slot): ?>
                                <?php if ($loadoutSlotKey !== "potion"): ?>
                                    <div class="loadout-slot" data-loadout-slot="<?= e($loadoutSlotKey) ?>">
                                        <span><?= e($slot) ?></span>
                                        <strong><?= e($skillState['loadout'][$loadoutSlotKey]['name'] ?? 'Empty') ?></strong>
                                    </div>
                                <?php elseif ($loadoutSlotKey === "potion" && $isCombatMode): ?>
                                    <div class="loadout-slot" data-loadout-slot="potion">
                                        <span>Potion</span>
                                        <strong><?= e($combatState["potion"]["key"]) ?></strong>
                                    </div>
                                <?php else: ?>
                                    <div class="loadout-slot" data-loadout-slot="<?= e($loadoutSlotKey) ?>">
                                        <span><?= e($slot) ?></span>
                                        <strong>Empty</strong>
                                    </div>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                    </section>

                    <section class="hud-item-section">
                        <h2>Inventory</h2>
                        <p id="inventoryEmpty" class="hud-section-note" hidden></p>
                        <p id="inventoryMessage" class="inventory-message" role="status"></p>
                        <div class="inventory-grid" aria-label="Champion inventory">
                            <?php for ($slot = 1; $slot <= 25; $slot++): ?>
                                <div
                                    class="inventory-slot"
                                    role="button"
                                    tabindex="0"
                                    data-inventory-slot="<?= e($slot) ?>"
                                    aria-label="Empty inventory slot <?= e($slot) ?>"
                                ></div>
                            <?php endfor; ?>
                        </div>
                        <div class="inventory-pagination" aria-label="Inventory pages">
                            <button id="inventoryPrevious" type="button">Previous</button>
                            <span id="inventoryPageLabel">Page 1 of 1</span>
                            <button id="inventoryNext" type="button">Next</button>
                        </div>
                    </section>
                </section>

                <section
                    id="right-skills"
                    class="hud-tab-panel <?= empty($skillState) ? 'hud-placeholder' : 'skill-tree-panel' ?>"
                    role="tabpanel"
                    data-tab-panel
                    hidden
                >
                    <h2>Skill Tree</h2>
                    <?php if (!empty($skillState)): ?>
                    <button id="skillRefreshButton" class="skill-refresh" type="button">Refresh</button>
                    <p id="skillPoints" class="skill-points">Points <?= e($skillState['points']['available']) ?> · <?= e($skillState['points']['spent']) ?>/<?= e($skillState['points']['earned']) ?> spent</p>
                    <p id="skillMessage" class="skill-message" role="status"></p>
                    <div id="skillTree" class="skill-tree" aria-label="Class skill prerequisites">
                        <pre class="skill-connection skill-connection-fork" aria-label="Root to both branches">┌──────┴──────┐</pre>
                        <pre class="skill-connection skill-connection-ultimate" aria-label="Branch one to ultimate">│</pre>
                        <?php foreach ($skillState['skills'] as $skill): ?>
                        <button type="button" class="skill-node skill-node-<?= e($skill['tree_position']) ?> state-<?= e($skill['state']) ?>" data-skill-key="<?= e($skill['key']) ?>" data-tree-position="<?= e($skill['tree_position']) ?>" aria-pressed="false">
                            <strong data-skill-name><?= e($skill['name']) ?></strong>
                            <small data-skill-state><?= strtoupper(e($skill['state'])) ?></small>
                            <small data-skill-assigned><?= $skill['assigned_slot'] === null ? '' : 'ASSIGNED' ?></small>
                            <?php if ($skill['ultimate']): ?><span class="skill-ultimate-label">[ ULTIMATE ]</span><?php endif; ?>
                        </button>
                        <?php endforeach; ?>
                    </div>
                    <div class="skill-loadout" aria-label="Skill loadout">
                        <?php foreach (['skill_1'=>'1','skill_2'=>'2','skill_3'=>'3','ultimate'=>'ULT'] as $key=>$label): ?>
                        <span><?= e($label) ?>: <strong data-skill-loadout="<?= e($key) ?>"><?= e($skillState['loadout'][$key]['name'] ?? 'Empty') ?></strong></span>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?><p>Skill state unavailable.</p><?php endif; ?>
                </section>

                <section
                    id="right-passives"
                    class="hud-tab-panel passive-tree-panel"
                    role="tabpanel"
                    data-tab-panel
                    hidden
                >
                    <h2>Universal Passive Tree <button id="passiveRefreshButton" class="skill-refresh" type="button">Refresh</button></h2>
                    <?php if (isset($passiveState)): ?>
                    <p id="passivePoints" class="skill-points">Points <?= (int)$passiveState['points']['available'] ?> · <?= (int)$passiveState['points']['spent'] ?>/<?= (int)$passiveState['points']['earned'] ?> spent</p>
                    <p id="passiveProgress" class="passive-progress" role="status"></p>
                    <p id="passiveMessage" class="skill-message" role="status"></p>
                    <div id="passiveBoard" class="passive-board" tabindex="0" aria-label="Universal passive board, twenty sequential rows, four choices each">
                        <?php foreach ($passiveState['rows'] as $row): ?>
                        <div class="passive-row" data-passive-row="<?= (int)$row['row'] ?>">
                            <span class="passive-row-number">Row <?= (int)$row['row'] ?><?= $row['row']===20?' · MAJOR':'' ?></span>
                            <div class="passive-choices">
                                <?php foreach ($row['nodes'] as $node): ?>
                                <button type="button" class="passive-node state-<?= e($node['state']) ?><?= $node['major']?' is-major':'' ?>" data-passive-key="<?= e($node['key']) ?>" aria-pressed="false">
                                    <span class="passive-lane"><?= e(strtoupper($node['lane'])) ?></span>
                                    <strong data-passive-name><?= e($node['name']) ?></strong>
                                    <small data-passive-state><?= e(strtoupper($node['state'])) ?></small>
                                </button>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <?php if ($row['row']<20): ?><div class="passive-row-arrow" aria-hidden="true">↓</div><?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?><p>Passive state unavailable.</p><?php endif; ?>
                </section>
            </aside>
            <section class="hud-lower-row" aria-label="Game information and selection details">
                <?php if ($isCombatMode): ?>
                    <section class="hud-bottom-panel" data-tab-group>
                        <div class="hud-tabs hud-bottom-tabs" role="tablist" aria-label="Combat information panels">
                            <button
                                type="button"
                                class="hud-tab is-active"
                                role="tab"
                                aria-selected="true"
                                aria-controls="combat-battle-info"
                                data-tab-target="combat-battle-info"
                            >Battle Info</button>
                            <button
                                type="button"
                                class="hud-tab"
                                role="tab"
                                aria-selected="false"
                                aria-controls="combat-server-info"
                                data-tab-target="combat-server-info"
                            >Server Info</button>
                            <button
                                type="button"
                                class="hud-tab"
                                role="tab"
                                aria-selected="false"
                                aria-controls="combat-chat"
                                data-tab-target="combat-chat"
                            >Chat</button>
                        </div>

                        <section
                            id="combat-battle-info"
                            class="hud-tab-panel"
                            role="tabpanel"
                            data-tab-panel
                        >
                            <div class="game-log">
                                <div class="game-log-title">Battle History</div>
                                <div id="combatBattleEvents" class="game-log-messages"></div>
                            </div>
                        </section>

                        <section
                            id="combat-server-info"
                            class="hud-tab-panel hud-placeholder hud-bottom-placeholder"
                            role="tabpanel"
                            data-tab-panel
                            hidden
                        >
                            <p>Server information will appear here in a later milestone.</p>
                        </section>

                        <section
                            id="combat-chat"
                            class="hud-tab-panel hud-placeholder hud-bottom-placeholder"
                            role="tabpanel"
                            data-tab-panel
                            hidden
                        >
                            <p>Chat will be implemented in a later milestone.</p>
                            <input class="hud-chat-input" type="text" aria-label="Chat message (not yet available)" placeholder="Chat unavailable" disabled>
                        </section>
                    </section>
                <?php else: ?>
                    <section class="hud-bottom-panel" data-tab-group>
                        <div class="hud-tabs hud-bottom-tabs" role="tablist" aria-label="Exploration information panels">
                            <button
                                type="button"
                                class="hud-tab is-active"
                                role="tab"
                                aria-selected="true"
                                aria-controls="bottom-information"
                                data-tab-target="bottom-information"
                            >Information</button>
                            <button
                                type="button"
                                class="hud-tab"
                                role="tab"
                                aria-selected="false"
                                aria-controls="bottom-server"
                                data-tab-target="bottom-server"
                            >Server Info</button>
                            <button
                                type="button"
                                class="hud-tab"
                                role="tab"
                                aria-selected="false"
                                aria-controls="bottom-chat"
                                data-tab-target="bottom-chat"
                            >Chat</button>
                        </div>

                        <section
                            id="bottom-information"
                            class="hud-tab-panel"
                            role="tabpanel"
                            data-tab-panel
                        >
                            <div class="game-log">
                                <div class="game-log-title">Exploration Information</div>
                                <div id="gameLogMessages" class="game-log-messages">
                                    <!-- JavaScript adds exploration messages here -->
                                </div>
                            </div>
                        </section>

                        <section
                            id="bottom-server"
                            class="hud-tab-panel hud-placeholder hud-bottom-placeholder"
                            role="tabpanel"
                            data-tab-panel
                            hidden
                        >
                            <p>Server information will appear here in a later milestone.</p>
                        </section>

                        <section
                            id="bottom-chat"
                            class="hud-tab-panel hud-placeholder hud-bottom-placeholder"
                            role="tabpanel"
                            data-tab-panel
                            hidden
                        >
                            <p>Chat will be implemented in a later milestone.</p>
                            <input class="hud-chat-input" type="text" aria-label="Chat message (not yet available)" placeholder="Chat unavailable" disabled>
                        </section>
                    </section>
                <?php endif; ?>
                <section class="item-details-panel" aria-labelledby="itemDetailsTitle">
                    <h2 id="itemDetailsTitle">Item Details</h2>
                    <p id="inventoryDetailsEmpty" class="item-details-empty">Select an inventory or equipped item.</p>
                    <section id="inventoryDetails" class="inventory-details" hidden>
                        <strong id="inventoryDetailName"></strong>
                        <span id="inventoryDetailMeta"></span>
                        <span id="inventoryDetailStats"></span>
                    </section>
                    <section id="contextDetails" class="inventory-details" hidden>
                        <div id="contextDetailText">
                            <strong id="contextDetailName"></strong>
                            <span id="contextDetailDescription"></span>
                            <span id="contextDetailStats"></span>
                        </div>
                        <div id="skillDetailActions" class="skill-detail-actions" hidden>
                            <span id="skillActionReason" role="status"></span>
                            <button id="skillUnlockButton" type="button" disabled>Unlock · 1 point</button>
                            <div id="skillAssignmentButtons" class="skill-assignment-buttons">
                                <?php foreach (['skill_1'=>'Skill 1','skill_2'=>'Skill 2','skill_3'=>'Skill 3','ultimate'=>'Ultimate'] as $key=>$label): ?>
                                <button type="button" data-skill-assign="<?= e($key) ?>" disabled><?= e($label) ?></button>
                                <?php endforeach; ?>
                                <button id="skillUnassignButton" type="button" disabled>Unassign</button>
                            </div>
                        </div>
                        <div id="passiveDetailActions" class="passive-detail-actions" hidden>
                            <span id="passiveActionReason" role="status"></span>
                            <button id="passiveUnlockButton" type="button" disabled>Unlock · 1 point</button>
                        </div>
                    </section>
                </section>
            </section>
        </section>

    </section>
</main>

<script>
/*
|--------------------------------------------------------------------------
| ASCII Quest - Initial Game State
|--------------------------------------------------------------------------
| PHP prepares map/player/tile data.
| JavaScript file uses this object to render and control the game.
*/
window.ASCII_QUEST_STATE = {
    mode: <?= json_encode($isCombatMode ? "combat" : "exploration") ?>,
    mapRows: <?= json_encode($mapRows, JSON_UNESCAPED_UNICODE) ?>,

    mapWidth: <?= (int) $mapWidth ?>,
    mapHeight: <?= (int) $mapHeight ?>,

    viewportWidth: <?= (int) $viewportWidth ?>,
    viewportHeight: <?= (int) $viewportHeight ?>,

    playerX: <?= (int) $playerX ?>,
    playerY: <?= (int) $playerY ?>,

    playerGlyph: <?= json_encode(
        (string) $character["glyph"],
        JSON_UNESCAPED_UNICODE,
    ) ?>,
    playerName: <?= json_encode(
        (string) $character["character_name"],
        JSON_UNESCAPED_UNICODE,
    ) ?>,

    tileTypes: <?= json_encode($tileTypes, JSON_UNESCAPED_UNICODE) ?>,

    csrfToken: <?= json_encode(
        (string) $_SESSION["csrf_token"],
        JSON_UNESCAPED_UNICODE,
    ) ?>,
    currentWarp: <?= json_encode($currentWarp, JSON_UNESCAPED_UNICODE) ?>,
    encounterEnemy: <?= json_encode($encounterEnemy, JSON_UNESCAPED_UNICODE) ?>,
    combat: <?= json_encode($combatState, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    inventory: <?= json_encode($inventoryState, JSON_UNESCAPED_UNICODE) ?>,
    progression: <?= json_encode($progressionState, JSON_UNESCAPED_UNICODE) ?>,
    skills: <?= json_encode($skillState ?? null, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
    passives: <?= json_encode($passiveState ?? null, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,

    initialMessages: [
        <?php if ($isCombatMode): ?>
            "Combat is active. Exploration controls are locked."
        <?php else: ?>
            <?= json_encode(
                "You enter " . $mapName . ".",
                JSON_UNESCAPED_UNICODE,
            ) ?>,
            "Use Arrow Keys, W A S D, mouse click, or E to interact."
        <?php endif; ?>
    ]
};
</script>

<script src="js/exploration_hud.js?v=<?= $explorationHudVersion ?>"></script>
<script src="js/item_hud.js?v=<?= $itemHudVersion ?>"></script>
<script src="js/skill_hud.js?v=<?= (int) ($skillHudVersion ?? 1) ?>"></script>
<script src="js/passive_hud.js?v=<?= (int) ($passiveHudVersion ?? 1) ?>"></script>
<?php if ($isCombatMode): ?>
<script src="js/combat_hud.js?v=<?= $combatHudVersion ?>"></script>
<?php endif; ?>
<script src="js/game_controls.js?v=<?= $gameControlsVersion ?>"></script>

</body>
</html>
