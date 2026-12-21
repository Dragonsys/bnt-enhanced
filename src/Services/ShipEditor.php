<?php
declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\Ship;
use BNT\Models\ShipCapacity;
use BNT\Models\ShipType;
use BNT\Models\Upgrade;

/**
 * Admin -> Players -> Edit -> Ship: change a ship's name, type, sector, component levels, cargo, weapons and devices.
 * Everything is checked before anything is saved: whole numbers, the ship's capacities at its new levels, device
 * limits and that the sector exists. Only the fields that changed are written.
 */
final class ShipEditor
{
    /** The highest component level the editor sets: the game's own limit. */
    public const LEVEL_MAX = Upgrade::MAX_LEVEL;

    /** The largest value an INTEGER column holds. */
    private const INT_MAX = 2147483647;

    /** Cargo columns, all counted in the holds. Energy also has its own limit from the power level. */
    public const CARGO = ['ship_ore' => 'Ore', 'ship_organics' => 'Organics', 'ship_goods' => 'Goods', 'ship_energy' => 'Energy',
        'ship_colonists' => 'Colonists'];

    /** Weapon columns and the capacity each is checked against. */
    public const WEAPONS = ['ship_fighters' => ['Fighters', 'fighters'], 'torps' => ['Torpedoes', 'torps'],
        'armor_pts' => ['Armour points', 'armor_pts']];

    public function __construct(private Database $db, private array $config) {}

    /** The ship's limits and device caps, for the form's hints. */
    public function hints(array $ship): array
    {
        $devices = [];
        foreach (DeviceService::DEVICES as $key => $d) {
            if ($key === 'survey_probe' && !$this->db->hasColumn('ships', $d['column'])) {
                continue;   // the database update add_blind_navigation has not been applied yet (#246)
            }
            $devices[$d['column']] = ['name' => $d['name'], 'kind' => $d['kind'], 'max' => DeviceService::configuredMax($this->config, $key)];
        }
        return ['limits' => ShipCapacity::limits($ship), 'devices' => $devices];
    }

    /**
     * Check and save the submitted ship fields. Fields missing from $input keep their value.
     * @return array{success: bool, errors: string[], changed: array<string, array{0: mixed, 1: mixed}>}
     */
    public function apply(int $shipId, array $input): array
    {
        $ship = $this->db->fetchOne('SELECT * FROM ships WHERE ship_id = :id', ['id' => $shipId]);
        if (!$ship) {
            return ['success' => false, 'errors' => ['Player not found'], 'changed' => []];
        }
        $errors = [];
        $new = [];

        // A field the editor does not save is reported, never dropped without a word (issue #215).
        $known = $this->knownFields();
        foreach (array_keys($input) as $key) {
            if (!in_array((string)$key, $known, true)) {
                $errors[] = 'The field "' . mb_substr((string)$key, 0, 40) . '" is not one the ship editor saves';
            }
        }

        if (array_key_exists('ship_name', $input)) {
            $name = is_scalar($input['ship_name']) ? trim((string)$input['ship_name']) : '';
            if (!is_scalar($input['ship_name'])) {
                $errors[] = 'Ship name: enter text';
            } elseif (mb_strlen($name) > 50) {
                $errors[] = 'Ship name: at most 50 characters';
            }
            $new['ship_name'] = $name === '' ? null : $name;
        }
        if (array_key_exists('ship_type', $input)) {
            $type = is_scalar($input['ship_type']) ? (string)$input['ship_type'] : '';
            if (!ShipType::isValid($type)) {
                $errors[] = 'Ship type: choose one of ' . implode(', ', ShipType::TYPES);
            }
            $new['ship_type'] = $type;
        }
        if (array_key_exists('sector', $input)) {
            $sector = self::whole($input['sector'], 'Sector', 1, self::INT_MAX, $errors);
            if ($sector !== null && !$this->db->fetchOne('SELECT 1 AS x FROM universe WHERE sector_id = :s', ['s' => $sector])) {
                $errors[] = "Sector: there is no sector $sector";
            }
            $new['sector'] = $sector;
        }
        // Each class has its own highest level per component (issue #84).
        $class = ShipType::isValid((string)($new['ship_type'] ?? '')) ? (string)$new['ship_type'] : (string)$ship['ship_type'];
        foreach (Upgrade::getComponents() as $col => $info) {
            if (array_key_exists($col, $input)) {
                $new[$col] = self::whole($input[$col], $info['name'] . ' level', 0, ShipType::cap($class, $col, $this->config), $errors);
            }
        }
        foreach (self::CARGO as $col => $label) {
            if (array_key_exists($col, $input)) {
                $new[$col] = self::whole($input[$col], $label, 0, PHP_INT_MAX, $errors);
            }
        }
        foreach (self::WEAPONS as $col => [$label]) {
            if (array_key_exists($col, $input)) {
                $new[$col] = self::whole($input[$col], $label, 0, self::INT_MAX, $errors);
            }
        }
        $hints = $this->hints($ship);
        foreach ($hints['devices'] as $col => $d) {
            if ($d['kind'] === 'flag') {
                if (array_key_exists($col . '_present', $input)) {   // a checkbox sends nothing when unticked
                    $new[$col] = !empty($input[$col]);
                }
            } elseif (array_key_exists($col, $input)) {
                $new[$col] = self::whole($input[$col], $d['name'], 0, (int)$d['max'], $errors);
            }
        }
        if ($errors) {
            return ['success' => false, 'errors' => $errors, 'changed' => []];
        }

        // Capacities at the new levels, for the new loads.
        $after = array_merge($ship, $new);
        $limits = ShipCapacity::limits($after);
        $cargo = 0;
        foreach (array_keys(self::CARGO) as $col) {
            $cargo += (int)$after[$col];
        }
        $cargo += (int)($after['ship_contraband'] ?? 0);
        if ($cargo > $limits['holds']) {
            $errors[] = sprintf('Cargo: %s units do not fit the %s holds of a %s with hull level %d', number_format($cargo),
                number_format($limits['holds']), $after['ship_type'], (int)$after['hull']);
        }
        if ((int)$after['ship_energy'] > $limits['energy']) {
            $errors[] = sprintf('Energy: %s is more than the %s power level %d stores', number_format((int)$after['ship_energy']),
                number_format($limits['energy']), (int)$after['power']);
        }
        $levelFor = ['fighters' => ['computer', 'Computer'], 'torps' => ['torp_launchers', 'Torpedo Launchers'], 'armor_pts' => ['armor', 'Armor']];
        foreach (self::WEAPONS as $col => [$label, $limit]) {
            if ((int)$after[$col] > $limits[$limit]) {
                [$levelCol, $levelName] = $levelFor[$limit];
                $errors[] = sprintf('%s: %s is more than the %s that %s level %d allows', $label, number_format((int)$after[$col]),
                    number_format($limits[$limit]), $levelName, (int)$after[$levelCol]);
            }
        }
        if ($errors) {
            return ['success' => false, 'errors' => $errors, 'changed' => []];
        }

        $changed = [];
        foreach ($new as $col => $value) {
            $old = $ship[$col];
            $same = is_bool($value) ? (bool)$old === $value : (string)$old === (string)$value;
            if (!$same) {
                $changed[$col] = [$old, $value];
            }
        }
        if (isset($changed['sector'])) {
            // A ship moved by an admin leaves the planet it was on.
            if ($ship['on_planet'] && $ship['on_planet'] !== 'f') {
                $changed['on_planet'] = [$ship['on_planet'], false];
            }
            if ((int)$ship['planet_id'] !== 0) {
                $changed['planet_id'] = [$ship['planet_id'], 0];
            }
        }
        if ($changed) {
            $data = [];
            foreach ($changed as $col => [, $value]) {
                $data[$col] = is_bool($value) ? ($value ? 't' : 'f') : $value;
            }
            (new Ship($this->db))->update($shipId, $data);
        }
        return ['success' => true, 'errors' => [], 'changed' => $changed];
    }


    /** The names of the form fields the editor saves, besides the CSRF token. */
    private function knownFields(): array
    {
        $fields = ['csrf_token', 'ship_name', 'ship_type', 'sector', ...array_keys(Upgrade::getComponents()),
            ...array_keys(self::CARGO), ...array_keys(self::WEAPONS)];
        foreach (DeviceService::DEVICES as $d) {
            array_push($fields, $d['column'], $d['column'] . '_present');
        }
        return $fields;
    }

    /** A whole number between $min and $max, or null with an error. Also used by the player form. */
    public static function whole(mixed $value, string $label, int $min, int $max, array &$errors): ?int
    {
        $text = is_scalar($value) ? trim((string)$value) : '';
        if (!preg_match('/^-?\d{1,18}$/', $text)) {
            $errors[] = "$label: enter a whole number";
            return null;
        }
        $n = (int)$text;
        if ($n < $min || $n > $max) {
            $errors[] = sprintf('%s: must be between %s and %s', $label, number_format($min), number_format($max));
            return null;
        }
        return $n;
    }
}
