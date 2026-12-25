<?php
declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Admin -> Planets -> Edit: change a planet's name, owner, sector, colonists, defences, base, stores, production
 * split and defeated flag (issue #216). Everything is checked before anything is saved; only the fields that changed
 * are written. Fields missing from the input keep their value.
 */
final class PlanetEditor
{
    /** The largest value an INTEGER column holds. */
    private const INT_MAX = 2147483647;

    /** Stores, all BIGINT columns. */
    public const STORES = ['ore' => 'Ore', 'organics' => 'Organics', 'goods' => 'Goods', 'energy' => 'Energy', 'credits' => 'Credits'];

    /** The six production shares, in the order the database's own check adds them up. */
    public const PRODUCTION = ['prod_ore' => 'Ore', 'prod_organics' => 'Organics', 'prod_goods' => 'Goods', 'prod_energy' => 'Energy',
        'prod_fighters' => 'Fighters', 'prod_torp' => 'Torpedoes'];

    /** Defences, INTEGER columns. */
    public const DEFENCES = ['fighters' => 'Fighters', 'torps' => 'Torpedoes'];

    /** Checkboxes: each sends nothing when unticked, so the form also sends "<name>_present". */
    public const FLAGS = ['base' => 'Has a base', 'defeated' => 'Defeated'];

    /** The unrest checkbox (issue #149), a flag like the others but only when the database has the column. */
    public const UNREST = 'unrest_enabled';

    /** The market fields of the form (issue #158): a marker, then market_open, market_access, market_refuse_bounty and a price and reserve per good. */
    public const MARKET_PRESENT = 'market_present';

    /**
     * @param array $config the game config; its npc.factions labels name the factions in the owner list
     * @param ?PlanetMarketService $market the service that knows the market rules; one built from the config when not given
     */
    public function __construct(private Database $db, private array $config = [], private ?PlanetIndependenceService $independence = null,
        private ?PlanetMarketService $market = null) {}

    private function market(): PlanetMarketService
    {
        return $this->market ??= new PlanetMarketService($this->db, $this->config);
    }

    /**
     * The Market box of the edit page (issue #158): 'unowned' (a planet needs an owner to run a market), 'off' (the feature
     * is switched off or its database update is missing, with the reason, as the owner's Manage page says it) or 'ready',
     * with the planet's settings.
     * @return array{state: string, reason: ?string, settings: ?array}
     */
    public function marketForm(array $planet): array
    {
        if (empty($planet['owner'])) {
            return ['state' => 'unowned', 'reason' => 'A planet needs an owner to run a market. Give it one above, save, and the market settings show up here.', 'settings' => null];
        }
        $reason = $this->market()->closedReason();
        if ($reason !== null) {
            return ['state' => 'off', 'reason' => $reason, 'settings' => null];
        }
        return ['state' => 'ready', 'reason' => null, 'settings' => $this->market()->settings($planet)];
    }

    /** The service that knows the unrest rules; the one the game runs when given (it can send the owner's warning), else one without press. */
    private function independence(): PlanetIndependenceService
    {
        return $this->independence ??= new PlanetIndependenceService($this->db, $this->config);
    }

    /**
     * The "Restless now" box (issue #149) as the edit page shows it: whether it is available at all (the database update
     * is applied), why it cannot be used on this planet (null when it can), whether it is ticked (the planet is at or
     * past its earliest day) and that day count (14 without a base, 30 with one, from the settings).
     * @return array{shown: bool, blocker: ?string, checked: bool, days: int}
     */
    public function restless(array $planet): array
    {
        $svc = $this->independence();
        $id = (int)$planet['planet_id'];
        $isBase = !empty($planet['base']) && $planet['base'] !== 'f';
        if (!$svc->available()) {
            return ['shown' => false, 'blocker' => null, 'checked' => false, 'days' => $svc->markDays($isBase)];
        }
        $blocker = $svc->unrestBlocker($id);
        return ['shown' => true, 'blocker' => $blocker, 'checked' => $blocker === null && $svc->isPastMark($id), 'days' => $svc->markDays($isBase)];
    }

    /** The planet with its owner's name and kind and its team's name, or null. */
    public function find(int $planetId): ?array
    {
        return $this->db->fetchOne(
            'SELECT p.*, s.character_name AS owner_name, s.is_npc AS owner_is_npc, s.ship_destroyed AS owner_destroyed, t.team_name
             FROM planets p LEFT JOIN ships s ON s.ship_id = p.owner LEFT JOIN teams t ON t.id = p.corp
             WHERE p.planet_id = :id',
            ['id' => $planetId]
        );
    }

    /**
     * Who can own the planet: every ship that is not destroyed, NPCs included, by name; the planet's current owner is
     * always listed so the form can show it, even if that ship has since been destroyed. The faction planet holders
     * (issue #217: the NPCs that own the planets a new universe gives to the factions) come first, so giving a planet
     * to a faction is one pick; each NPC carries its faction's label.
     * @return list<array{ship_id: int, character_name: string, is_npc: bool, ship_destroyed: bool, holder: bool, faction: ?string, faction_label: ?string}>
     */
    public function owners(?int $current): array
    {
        $rows = $this->db->fetchAll(
            "SELECT s.ship_id, s.character_name, s.is_npc, s.ship_destroyed, n.faction,
                    COALESCE((n.state ->> 'planet_holder') = 'true', FALSE) AS holder
             FROM ships s LEFT JOIN npc_profiles n ON n.ship_id = s.ship_id
             WHERE s.ship_destroyed = FALSE OR s.ship_id = :cur
             ORDER BY COALESCE((n.state ->> 'planet_holder') = 'true', FALSE) DESC, LOWER(s.character_name), s.ship_id",
            ['cur' => $current ?? 0]
        );
        $isTrue = static fn($v): bool => !empty($v) && $v !== 'f';
        return array_map(function (array $r) use ($isTrue): array {
            $faction = ($r['faction'] ?? '') !== '' ? (string)$r['faction'] : null;
            return ['ship_id' => (int)$r['ship_id'], 'character_name' => (string)$r['character_name'],
                'is_npc' => $isTrue($r['is_npc']), 'ship_destroyed' => $isTrue($r['ship_destroyed']), 'holder' => $isTrue($r['holder']),
                'faction' => $faction, 'faction_label' => $faction === null ? null : (string)($this->config['npc']['factions'][$faction]['label'] ?? $faction)];
        }, $rows);
    }

    /**
     * The text of one owner option: "Name" for a player, "Name (NPC, Faction)" for an NPC ("Name (NPC)" without a
     * faction), "Name (Faction)" for a faction planet holder, then "(destroyed)" when that is so.
     * @param array{character_name: string, is_npc: bool, ship_destroyed: bool, holder?: bool, faction_label?: ?string} $owner
     */
    public static function ownerLabel(array $owner): string
    {
        $faction = (string)($owner['faction_label'] ?? '');
        $kind = !empty($owner['holder']) ? ($faction !== '' ? " ($faction)" : '')
            : (!empty($owner['is_npc']) ? ' (NPC' . ($faction !== '' ? ", $faction" : '') . ')' : '');
        return $owner['character_name'] . $kind . (!empty($owner['ship_destroyed']) ? ' (destroyed)' : '');
    }

    /**
     * What the editor shows but does not change, as label => text; only the columns the database has (some come from
     * a later database update).
     * @return array<string, string>
     */
    public function readOnly(array $planet): array
    {
        $rows = [];
        $corp = (int)($planet['corp'] ?? 0);
        $rows['Team sharing it'] = $corp > 0 ? 'Team ' . $corp . (($planet['team_name'] ?? '') !== '' ? ' (' . $planet['team_name'] . ')' : '') : 'None';
        if ($this->db->hasColumn('planets', 'derelict')) {
            $rows['Derelict'] = self::yes($planet['derelict'] ?? false);
        }
        if ($this->db->hasColumn('planets', 'independent_since') && !empty($planet['independent_since'])) {
            $rows['Independent since'] = date('Y-m-d H:i', (int)strtotime((string)$planet['independent_since']));
        }
        if ($this->db->hasColumn('planets', 'is_hive')) {
            $rows['Xenobe hive'] = self::yes($planet['is_hive'] ?? false);
        }
        if ($this->db->hasColumn('planets', 'wonder_tier')) {
            $rows['Wonder tier'] = (string)(int)($planet['wonder_tier'] ?? 0);
        }
        if ($this->db->hasColumn('planets', 'faction_side')) {
            $rows['Faction side'] = (string)($planet['faction_side'] ?? '') !== '' ? (string)$planet['faction_side'] : 'None';
        }
        if ($this->db->hasColumn('planets', 'faction_role')) {
            $rows['Faction role'] = (string)($planet['faction_role'] ?? '') !== '' ? (string)$planet['faction_role'] : 'None';
        }
        $rows['Created'] = !empty($planet['created_at']) ? date('Y-m-d H:i', (int)strtotime((string)$planet['created_at'])) : 'Unknown';
        return $rows;
    }

    /**
     * Check and save the submitted planet fields.
     *
     * A new owner takes the planet the way a capture does (Planet::capture): the team share ends, the planet is no
     * longer derelict, and it is no longer defeated. The one exception is the defeated box: if the same save also
     * changes it, the admin's choice stands.
     *
     * @return array{success: bool, errors: string[], changed: array<string, array{0: mixed, 1: mixed}>}
     */
    public function apply(int $planetId, array $input): array
    {
        $planet = $this->db->fetchOne('SELECT * FROM planets WHERE planet_id = :id', ['id' => $planetId]);
        if (!$planet) {
            return ['success' => false, 'errors' => ['Planet not found'], 'changed' => []];
        }
        $errors = [];
        $new = [];

        // A field the editor does not save is reported, never dropped without a word.
        $known = $this->knownFields();
        foreach (array_keys($input) as $key) {
            if (!in_array((string)$key, $known, true)) {
                $errors[] = 'The field "' . mb_substr((string)$key, 0, 40) . '" is not one the planet editor saves';
            }
        }

        if (array_key_exists('planet_name', $input)) {
            if (!is_scalar($input['planet_name'])) {
                $errors[] = 'Name: enter text';
            } else {
                $name = trim((string)$input['planet_name']);
                if ($name === '' || mb_strlen($name) > 100) {
                    $errors[] = 'Name: must be 1 to 100 characters';
                }
                $new['planet_name'] = $name;
            }
        }
        if (array_key_exists('owner', $input)) {
            $new['owner'] = $this->owner($input['owner'], isset($planet['owner']) ? (int)$planet['owner'] : null, $errors);
        }
        if (array_key_exists('sector', $input)) {
            $sector = ShipEditor::whole($input['sector'], 'Sector', 1, self::INT_MAX, $errors);
            if ($sector === 1) {
                $errors[] = 'Sector: planets cannot be placed in sector 1';
            } elseif ($sector !== null && !$this->db->fetchOne('SELECT 1 AS x FROM universe WHERE sector_id = :s', ['s' => $sector])) {
                $errors[] = "Sector: there is no sector $sector";
            }
            $new['sector_id'] = $sector;
        }
        if (array_key_exists('colonists', $input)) {
            $new['colonists'] = ShipEditor::whole($input['colonists'], 'Colonists', 0, PHP_INT_MAX, $errors);
        }
        foreach (self::DEFENCES as $col => $label) {
            if (array_key_exists($col, $input)) {
                $new[$col] = ShipEditor::whole($input[$col], $label, 0, self::INT_MAX, $errors);
            }
        }
        foreach (self::STORES as $col => $label) {
            if (array_key_exists($col, $input)) {
                $new[$col] = ShipEditor::whole($input[$col], $label, 0, PHP_INT_MAX, $errors);
            }
        }
        foreach (array_keys(self::FLAGS) as $col) {
            if (array_key_exists($col . '_present', $input)) {   // a checkbox sends nothing when unticked
                $new[$col] = !empty($input[$col]);
            }
        }
        if ($this->hasUnrest() && array_key_exists(self::UNREST . '_present', $input)) {
            $new[self::UNREST] = !empty($input[self::UNREST]);
        }

        // Restless now: ticking it moves the planet to its earliest day, unticking it calms the planet. Only a change counts.
        $restless = null;
        if ($this->independence()->available() && array_key_exists('restless_now_present', $input)) {
            $svc = $this->independence();
            $want = !empty($input['restless_now']);
            $current = $svc->unrestBlocker($planetId) === null && $svc->isPastMark($planetId);
            if ($want !== $current) {
                if ($want) {
                    $blocker = $svc->unrestBlocker($planetId, $new[self::UNREST] ?? null);
                    if (($new[self::UNREST] ?? null) === false) {
                        $errors[] = 'Restless now: it cannot be ticked while Unrest is unticked in the same save';
                    } elseif ($blocker !== null) {
                        $errors[] = 'Restless now: this planet cannot be made restless, ' . $blocker;
                    } elseif (array_key_exists('owner', $new) && $new['owner'] !== (isset($planet['owner']) ? (int)$planet['owner'] : null)) {
                        $errors[] = 'Restless now: save the new owner first, then make the planet restless';
                    }
                }
                $restless = [$current, $want];
            }
        }

        // Production: hundredths of a percent, so the sum is exact whatever the decimals.
        $prod = [];
        $prodSent = false;
        foreach (self::PRODUCTION as $col => $label) {
            if (array_key_exists($col, $input)) {
                $prodSent = true;
                $prod[$col] = self::percent($input[$col], $label . ' production', $errors);
            } else {
                $prod[$col] = (int)round((float)$planet[$col] * 100);
            }
        }
        if ($prodSent && !in_array(null, $prod, true)) {
            $sum = array_sum($prod);
            if ($sum !== 10000) {
                $errors[] = sprintf('Production: the six shares add up to %s%%, they must add up to exactly 100%%', rtrim(rtrim(number_format($sum / 100, 2, '.', ''), '0'), '.'));
            } elseif (!$this->storedSumIs100($prod)) {
                $errors[] = 'Production: these decimals do not add up to exactly 100 once stored (the database keeps them as single-precision numbers); use whole numbers or change the last digit';
            }
        }
        // The market (issue #158) follows the owner's own rules. With a new owner in the same save it is ignored: the market closes and resets.
        $marketInput = null;
        $ownerStays = !array_key_exists('owner', $new) || $new['owner'] === (isset($planet['owner']) ? (int)$planet['owner'] : null);
        if (array_key_exists(self::MARKET_PRESENT, $input) && isset($planet['owner']) && $ownerStays && $this->market()->active()) {
            $marketInput = self::marketInput($input);
            foreach ($this->market()->check($marketInput)['errors'] as $message) {
                $errors[] = 'Market: ' . $message;
            }
        }
        if ($errors) {
            return ['success' => false, 'errors' => $errors, 'changed' => []];
        }

        $marketChanged = [];
        if ($marketInput !== null) {
            $checked = $this->market()->check($marketInput);
            $marketChanged = self::marketChanges($this->market()->settings($planet), $checked);
            if ($marketChanged) {
                // Saved before the planet, so a refusal here (the planet changed hands meanwhile) leaves everything as it was.
                // The admin saving it does not count as the owner tending the planet.
                $saved = $this->market()->save((int)$planet['owner'], $planetId, $marketInput, false);
                if (!$saved['success']) {
                    return ['success' => false, 'errors' => ['Market: ' . (string)($saved['error'] ?? 'not saved')], 'changed' => []];
                }
            }
        }

        $changed = [];
        foreach ($new as $col => $value) {
            $old = $planet[$col] ?? null;
            if (is_bool($value)) {
                $same = (bool)$old === $value && $old !== 'f';
            } elseif ($col === 'owner') {
                $same = ($old === null ? null : (int)$old) === $value;
            } else {
                $same = (string)$old === (string)$value;
            }
            if (!$same) {
                $changed[$col] = [$old, $value];
            }
        }
        $prodMoved = false;
        foreach ($prod as $col => $hundredths) {
            if ((int)round((float)$planet[$col] * 100) !== $hundredths) {
                $changed[$col] = [$planet[$col], $hundredths / 100];
                $prodMoved = true;
            }
        }
        if ($restless !== null) {
            $changed['restless_now'] = $restless;
        }
        if (array_key_exists('owner', $changed)) {
            $reset = ['corp' => 0, 'defeated' => false];
            if ($this->db->hasColumn('planets', 'derelict')) {
                $reset['derelict'] = false;
            }
            foreach ($reset as $col => $value) {
                if ($col === 'defeated' && isset($changed['defeated'])) {
                    continue;   // the admin changed the box in this very save: that choice stands
                }
                $old = $planet[$col] ?? null;
                $same = is_bool($value) ? (!empty($old) && $old !== 'f') === $value : (int)$old === $value;
                if ($same) {
                    unset($changed[$col]);
                } else {
                    $changed[$col] = [$old, $value];
                }
            }
        }
        if ($changed) {
            $write = $changed;
            unset($write['restless_now']);   // not a column: it moves last_tended_at below
            if ($prodMoved) {
                // All six shares are written together, as the stored values the check above was made on.
                foreach ($prod as $col => $hundredths) {
                    $write[$col] = [$planet[$col], $hundredths / 100];
                }
            }
            if ($write) {
                $this->save($planetId, $write);
            }
            if (isset($changed[self::UNREST]) && $changed[self::UNREST][1] === false
                && $this->db->hasColumn('planets', 'neglect_warned') && $this->db->hasColumn('planets', 'neglect_rolled_at')) {
                // Unrest switched off: forget the warnings and the rolls, so switching it on again starts clean (issue #149).
                $this->db->execute('UPDATE planets SET neglect_warned = 0, neglect_rolled_at = NULL WHERE planet_id = :id', ['id' => $planetId]);
            }
            if (isset($changed[self::UNREST]) && $changed[self::UNREST][1] === true) {
                PlanetIndependenceService::tend($this->db, $planetId);   // unrest switched on again: the clock and the warnings start fresh
            }
            if (array_key_exists('owner', $changed)) {
                PlanetMarketService::close($this->db, $planetId);   // a new owner (or none) starts without a market (issue #158)
            }
            if (array_key_exists('owner', $changed) && $this->db->hasColumn('planets', 'independent_since')) {
                $this->db->execute('UPDATE planets SET independent_since = NULL WHERE planet_id = :id', ['id' => $planetId]);   // a new owner (or none) ends independence (issue #149)
                PlanetIndependenceService::tend($this->db, $planetId);   // and starts the neglect clock
            }
            if (isset($changed['restless_now'])) {
                if ($changed['restless_now'][1]) {
                    $this->independence()->makeRestless($planetId);   // to its earliest day, the owner told at once
                } else {
                    PlanetIndependenceService::tend($this->db, $planetId);   // calmed: fresh clock, warnings and roll
                }
            }
        }
        return ['success' => true, 'errors' => [], 'changed' => $changed + $marketChanged];
    }

    /** The market fields of the form as the market service takes them. Anything that is not plain text is passed on as junk the check refuses. */
    private static function marketInput(array $input): array
    {
        $text = static fn(mixed $v, string $default = ''): string => $v === null ? $default : (is_scalar($v) ? (string)$v : 'x');
        $goods = [];
        foreach (PlanetMarketService::GOODS as $good) {
            $goods[$good] = ['price' => $text($input['market_price_' . $good] ?? null), 'reserve' => $text($input['market_reserve_' . $good] ?? null)];
        }
        return ['open' => !empty($input['market_open']), 'access' => $text($input['market_access'] ?? null, PlanetMarketService::ACCESS_ALL),
            'refuse_bounty' => !empty($input['market_refuse_bounty']), 'goods' => $goods];
    }

    /**
     * What a market save changes, as field => [old, new] for the change log: market_open, market_access,
     * market_refuse_bounty and market_price_<good> and market_reserve_<good>.
     * @param array $before the planet's settings as PlanetMarketService::settings gives them
     * @param array $checked the checked new values from PlanetMarketService::check
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    private static function marketChanges(array $before, array $checked): array
    {
        $out = [];
        foreach (['market_open' => [$before['open'], $checked['open']], 'market_access' => [$before['access'], $checked['access']],
            'market_refuse_bounty' => [$before['refuse_bounty'], $checked['refuse_bounty']]] as $field => $pair) {
            if ($pair[0] !== $pair[1]) {
                $out[$field] = $pair;
            }
        }
        foreach (PlanetMarketService::GOODS as $good) {
            foreach (['price', 'reserve'] as $what) {
                if ((int)$before['goods'][$good][$what] !== $checked['goods'][$good][$what]) {
                    $out['market_' . $what . '_' . $good] = [(int)$before['goods'][$good][$what], $checked['goods'][$good][$what]];
                }
            }
        }
        return $out;
    }

    /** The owner: a ship id of a ship that is not destroyed, or empty for nobody. */
    private function owner(mixed $value, ?int $current, array &$errors): ?int
    {
        $text = is_scalar($value) ? trim((string)$value) : '';
        if ($text === '' || $text === '0') {
            return null;
        }
        $id = ShipEditor::whole($text, 'Owner', 1, self::INT_MAX, $errors);
        if ($id === null || $id === $current) {
            return $id;   // the owner it already has stays, even if that ship has been destroyed since
        }
        $ship = $this->db->fetchOne('SELECT ship_destroyed FROM ships WHERE ship_id = :id', ['id' => $id]);
        if (!$ship) {
            $errors[] = "Owner: there is no ship $id";
        } elseif (!empty($ship['ship_destroyed']) && $ship['ship_destroyed'] !== 'f') {
            $errors[] = "Owner: ship $id has been destroyed";
        }
        return $id;
    }

    /** A number from 0 to 100 with at most two decimals, as hundredths; null with an error otherwise. */
    private static function percent(mixed $value, string $label, array &$errors): ?int
    {
        $text = is_scalar($value) ? trim((string)$value) : '';
        if (!preg_match('/^\d{1,3}(\.\d{1,2})?$/', $text) || (float)$text > 100) {
            $errors[] = "$label: enter a number from 0 to 100 with at most two decimals";
            return null;
        }
        return (int)round((float)$text * 100);
    }

    /**
     * Whether the database's own check (chk_prod_total) accepts these shares: it adds six REAL (single-precision)
     * columns and wants exactly 100, which decimals such as 33.33 do not always give. The same sum is asked of the database.
     * @param array<string, int> $prod hundredths of a percent
     */
    private function storedSumIs100(array $prod): bool
    {
        $params = [];
        $parts = [];
        foreach (array_keys(self::PRODUCTION) as $i => $col) {
            $parts[] = "CAST(:p$i AS REAL)";
            $params["p$i"] = number_format($prod[$col] / 100, 2, '.', '');   // never plain "1" or "0", which the Database class binds as a boolean
        }
        $row = $this->db->fetchOne('SELECT (' . implode(' + ', $parts) . ') = 100 AS ok', $params);
        return $row !== null && !empty($row['ok']) && $row['ok'] !== 'f';
    }

    /** Write the changed columns. Values are bound with their own types, so a name such as "1" stays text. */
    private function save(int $planetId, array $changed): void
    {
        $sets = [];
        $stmtParams = [];
        foreach ($changed as $col => [, $value]) {
            $sets[] = "$col = :$col";
            $stmtParams[$col] = $value;
        }
        $stmt = $this->db->getConnection()->prepare('UPDATE planets SET ' . implode(', ', $sets) . ' WHERE planet_id = :id');
        foreach ($stmtParams as $col => $value) {
            $key = ':' . $col;
            if ($value === null) {
                $stmt->bindValue($key, null, \PDO::PARAM_NULL);
            } elseif (is_bool($value)) {
                $stmt->bindValue($key, $value, \PDO::PARAM_BOOL);
            } elseif (is_int($value)) {
                $stmt->bindValue($key, $value, \PDO::PARAM_INT);
            } elseif (is_float($value)) {
                $stmt->bindValue($key, number_format($value, 2, '.', ''), \PDO::PARAM_STR);
            } else {
                $stmt->bindValue($key, (string)$value, \PDO::PARAM_STR);
            }
        }
        $stmt->bindValue(':id', $planetId, \PDO::PARAM_INT);
        $stmt->execute();
    }

    /** The names of the form fields the editor saves, besides the CSRF token. */
    private function knownFields(): array
    {
        $fields = ['csrf_token', 'planet_name', 'owner', 'sector', 'colonists', ...array_keys(self::DEFENCES), ...array_keys(self::STORES),
            ...array_keys(self::PRODUCTION)];
        foreach (array_keys(self::FLAGS) as $flag) {
            array_push($fields, $flag, $flag . '_present');
        }
        if ($this->hasUnrest()) {
            array_push($fields, self::UNREST, self::UNREST . '_present');
        }
        if ($this->independence()->available()) {
            array_push($fields, 'restless_now', 'restless_now_present');
        }
        // The market fields are always accepted, so a form opened before the database update was undone does not make the save fail; they are ignored then.
        array_push($fields, self::MARKET_PRESENT, 'market_open', 'market_access', 'market_refuse_bounty');
        foreach (PlanetMarketService::GOODS as $good) {
            array_push($fields, 'market_price_' . $good, 'market_reserve_' . $good);
        }
        return $fields;
    }

    /** Whether the database has the per-planet unrest switch (it comes with the database update add_planet_independence). */
    private function hasUnrest(): bool
    {
        return $this->db->hasColumn('planets', self::UNREST);
    }

    private static function yes(mixed $value): string
    {
        return !empty($value) && $value !== 'f' ? 'Yes' : 'No';
    }
}
