<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * The damage ranking (GitHub issue #319): a second leaderboard beside the score, for the captains who fight.
 *
 * Every ship keeps four running totals for the round, in columns of the ships table: ships it destroyed, enemy
 * fighters it destroyed, damage it did to planets (planet fighters destroyed) and planets it took. The damage score is
 * a weighted sum of the four. The weights and the switch are settings on Admin -> Settings -> Rankings
 * (rankings.damage.*), so the ranking can be tuned without a code change.
 *
 * Counted: kills and fighters from ship fights (the attacker and the ship that was attacked both count what they
 * shot), planet fighters destroyed by an attack or a bombing run, planets captured, and ships destroyed by someone's
 * planet or sector defences (the owner is credited). A killer that is an NPC counts too. Never counted: a ship that
 * destroys itself (self-destruct), and defences that answer to nobody (rogue mines and fighters).
 *
 * The totals belong to the round: a new universe clears them (clear()), while self-destruct and the Ironman restart
 * leave them alone because they are a record of what the captain did. They come with the database update
 * add_damage_ranking; until it is applied every write does nothing, the ranking is hidden and the game plays on.
 */
final class DamageRanking
{
    /** Counter key => column of ships. */
    public const COLUMNS = [
        'ships_destroyed' => 'round_ships_destroyed',
        'fighters_destroyed' => 'round_fighters_destroyed',
        'planet_damage' => 'round_planet_damage',
        'planets_taken' => 'round_planets_taken',
    ];

    /** Counter key => the weight setting that scales it (after rankings.damage.). */
    private const WEIGHTS = [
        'ships_destroyed' => 'weight_ship',
        'fighters_destroyed' => 'weight_fighter',
        'planet_damage' => 'weight_planet_damage',
        'planets_taken' => 'weight_planet_taken',
    ];

    /** The shipped weights, used when the config has none. */
    public const DEFAULT_WEIGHTS = ['weight_ship' => 100, 'weight_fighter' => 1, 'weight_planet_damage' => 1, 'weight_planet_taken' => 50];

    public function __construct(private Database $db, private array $config) {}

    /** Whether the database update that adds the four columns has been applied. */
    public function available(): bool
    {
        try {
            foreach (self::COLUMNS as $column) {
                if (!$this->db->hasColumn('ships', $column)) {
                    return false;
                }
            }
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Whether the ranking is shown: switched on in the settings and the database update is there. */
    public function enabled(): bool
    {
        return (bool)($this->config['rankings']['damage']['enabled'] ?? true) && $this->available();
    }

    /** @return array<string,int> weight setting name => weight, for every counter */
    public function weights(): array
    {
        $set = (array)($this->config['rankings']['damage'] ?? []);
        $out = [];
        foreach (self::DEFAULT_WEIGHTS as $name => $default) {
            $out[$name] = max(0, (int)($set[$name] ?? $default));
        }
        return $out;
    }

    /** The damage score of a set of totals, keyed by counter key (a missing total is 0). */
    public function score(array $totals): int
    {
        $weights = $this->weights();
        $sum = 0;
        foreach (self::WEIGHTS as $key => $weight) {
            $sum += max(0, (int)($totals[$key] ?? 0)) * $weights[$weight];
        }
        return $sum;
    }

    /** The same sum as SQL over the ships table (weights are whole numbers from the settings, so they are written in directly). */
    public function scoreSql(string $alias = 's'): string
    {
        $weights = $this->weights();
        $prefix = $alias === '' ? '' : $alias . '.';
        $parts = [];
        foreach (self::COLUMNS as $key => $column) {
            $parts[] = $prefix . $column . ' * ' . $weights[self::WEIGHTS[$key]];
        }
        return '(' . implode(' + ', $parts) . ')';
    }

    /** The select list that adds the four totals and the damage score to a query over ships (empty before the update). */
    public function selectSql(string $alias = 's'): string
    {
        if (!$this->available()) {
            return '';
        }
        $prefix = $alias === '' ? '' : $alias . '.';
        $cols = [];
        foreach (self::COLUMNS as $column) {
            $cols[] = $prefix . $column;
        }
        return ', ' . implode(', ', $cols) . ', ' . $this->scoreSql($alias) . ' AS damage_score';
    }

    // ------------------------------------------------------------------ writing

    /** The ship destroyed another ship. Called for every kill that has someone to credit; a ship never earns one from itself. */
    public function shipDestroyed(int $killerId, int $victimId): void
    {
        if ($killerId === $victimId) {
            return;
        }
        $this->add($killerId, 'ships_destroyed', 1);
    }

    /** The ship destroyed $n enemy fighters in a ship fight. */
    public function fightersDestroyed(int $shipId, int $n): void
    {
        $this->add($shipId, 'fighters_destroyed', $n);
    }

    /** The ship destroyed $n fighters of a planet. */
    public function planetDamage(int $shipId, int $n): void
    {
        $this->add($shipId, 'planet_damage', $n);
    }

    /** The ship captured a planet. */
    public function planetTaken(int $shipId): void
    {
        $this->add($shipId, 'planets_taken', 1);
    }

    private function add(int $shipId, string $key, int $n): void
    {
        if ($n <= 0 || $shipId <= 0 || !$this->available()) {
            return;
        }
        $column = self::COLUMNS[$key];
        $this->db->execute("UPDATE ships SET $column = $column + :n WHERE ship_id = :id", ['n' => $n, 'id' => $shipId]);
    }

    /** A new round starts every total over (the ships stay on a reset that keeps the players). */
    public static function clear(Database $db): void
    {
        $sets = [];
        foreach (self::COLUMNS as $column) {
            if ($db->hasColumn('ships', $column)) {
                $sets[] = "$column = 0";
            }
        }
        if ($sets) {
            $db->execute('UPDATE ships SET ' . implode(', ', $sets));
        }
    }

    // ------------------------------------------------------------------ reading

    /**
     * The four totals and the damage score from a row that holds the round_* columns (a ships row, or a rankings row).
     * @return array{ships_destroyed: int, fighters_destroyed: int, planet_damage: int, planets_taken: int, score: int}
     */
    public function fromRow(array $row): array
    {
        $totals = [];
        foreach (self::COLUMNS as $key => $column) {
            $totals[$key] = (int)($row[$column] ?? 0);
        }
        return $totals + ['score' => $this->score($totals)];
    }

    /**
     * One ship's totals, or null while the ranking is hidden (switched off, or the database update is not applied).
     * @return ?array{ships_destroyed: int, fighters_destroyed: int, planet_damage: int, planets_taken: int, score: int}
     */
    public function of(int $shipId): ?array
    {
        if (!$this->enabled()) {
            return null;
        }
        $row = $this->db->fetchOne('SELECT ' . implode(', ', self::COLUMNS) . ' FROM ships WHERE ship_id = :id', ['id' => $shipId]);
        return $row ? $this->fromRow($row) : null;
    }
}
