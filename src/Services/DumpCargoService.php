<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Dump cargo (GitHub issue #264): a captain throws ore, organics, goods, energy or colonists out of the hold. It costs
 * dump_cargo.turns (1 by default), is not allowed in Federation space, and what is thrown out drifts in the sector as
 * debris (a salvage field, see SalvageService::addDebris) that any ship there can scoop for a turn, until it expires like
 * a wreck. Colonists are salvageable too, so dumped colonists can be picked up again. Dumping colonists is spacing
 * people: it costs dump_cargo.colonist_penalty alignment points (0 turns that off).
 */
final class DumpCargoService
{
    /** Request key => ships column. */
    public const COMMODITIES = ['ore' => 'ship_ore', 'organics' => 'ship_organics', 'goods' => 'ship_goods',
        'energy' => 'ship_energy', 'colonists' => 'ship_colonists'];

    public const DEFAULT_TURNS = 1;
    public const DEFAULT_PENALTY = 10;

    public function __construct(
        private Database $db,
        private SalvageService $salvage,
        private SectorRules $sectors,
        private AlignmentService $alignment,
        private array $config = []
    ) {}

    /** Turns one dump costs (dump_cargo.turns, 0-10, 1 by default). */
    public function turns(): int
    {
        return max(0, min(10, (int)($this->config['dump_cargo']['turns'] ?? self::DEFAULT_TURNS)));
    }

    /** Alignment points dumping colonists costs (dump_cargo.colonist_penalty, 0-1000, 10 by default). */
    public function colonistPenalty(): int
    {
        return max(0, min(1000, (int)($this->config['dump_cargo']['colonist_penalty'] ?? self::DEFAULT_PENALTY)));
    }

    /** Hours the debris lasts, as shown to players. */
    public function debrisHours(): int
    {
        return $this->salvage->debrisHours();
    }

    /** Why this ship cannot dump here, or null when it can. */
    public function refusal(array $ship): ?string
    {
        if (!empty($ship['ship_destroyed']) && $ship['ship_destroyed'] !== 'f') {
            return 'Your ship is destroyed';
        }
        if ($this->sectors->isFederation((int)$ship['sector'])) {
            return 'You cannot dump cargo in Federation space';
        }
        return null;
    }

    /** What the ship page shows: the cost, the penalty, the limits and why a dump is refused now (or null). */
    public function view(array $ship): array
    {
        return ['turns' => $this->turns(), 'colonist_penalty' => $this->colonistPenalty() > 0 && $this->alignment->enabled() ? $this->colonistPenalty() : 0,
            'hours' => $this->debrisHours(), 'refusal' => $this->refusal($ship)];
    }

    /**
     * Dump cargo. $amounts maps ore, organics, goods, energy and colonists to positive whole numbers (zero or missing
     * leaves that commodity alone). Nothing is changed unless the whole request is valid.
     * @param array<string, mixed> $amounts
     * @return array{success: bool, message?: string, dumped?: array, turns_spent?: int, alignment_change?: int, debris_id?: ?int, error?: string, code?: string}
     */
    public function dump(array $ship, array $amounts): array
    {
        $fail = static fn(string $error, string $code): array => ['success' => false, 'error' => $error, 'code' => $code];

        $want = [];
        foreach ($amounts as $key => $value) {
            if (!isset(self::COMMODITIES[$key])) {
                return $fail("You cannot dump '$key'. Choose from: " . implode(', ', array_keys(self::COMMODITIES)), 'INVALID_COMMODITY');
            }
            if (is_string($value)) {
                $value = trim($value);
                if ($value === '') {
                    continue;
                }
            }
            if (is_int($value) ? $value < 0 : !(is_string($value) && ctype_digit($value) && strlen($value) <= 15)) {
                return $fail("The amount of $key must be a whole number, 0 or more", 'INVALID_AMOUNT');
            }
            if ((int)$value > 0) {
                $want[$key] = (int)$value;
            }
        }
        if (!$want) {
            return $fail('Choose an amount of at least one commodity to dump', 'NOTHING_TO_DUMP');
        }

        $shipId = (int)$ship['ship_id'];
        $turns = $this->turns();
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $me = $this->db->fetchOne('SELECT * FROM ships WHERE ship_id = :id FOR UPDATE', ['id' => $shipId]);
            $refuse = null;
            if (!$me) {
                $refuse = ['Your ship is destroyed', 'SHIP_DESTROYED'];
            } elseif (($why = $this->refusal($me)) !== null) {
                $refuse = [$why, !empty($me['ship_destroyed']) && $me['ship_destroyed'] !== 'f' ? 'SHIP_DESTROYED' : 'FEDERATION_SPACE'];
            } elseif ((int)$me['turns'] < $turns) {
                $refuse = ['Not enough turns: dumping cargo costs ' . $turns . ' turn' . ($turns === 1 ? '' : 's'), 'INSUFFICIENT_TURNS'];
            } else {
                foreach ($want as $key => $n) {
                    if ($n > (int)$me[self::COMMODITIES[$key]]) {
                        $refuse = ["You only have " . number_format((int)$me[self::COMMODITIES[$key]]) . " $key", 'INSUFFICIENT_CARGO'];
                        break;
                    }
                }
            }
            if ($refuse !== null) {
                if ($own) {
                    $pdo->rollBack();
                }
                return $fail($refuse[0], $refuse[1]);
            }

            $sets = ['turns = turns - :turns', 'turns_used = turns_used + :turns2'];
            $params = ['turns' => $turns, 'turns2' => $turns, 'id' => $shipId];
            foreach ($want as $key => $n) {
                $col = self::COMMODITIES[$key];
                $sets[] = "$col = $col - :$key";
                $params[$key] = $n;
            }
            $this->db->execute('UPDATE ships SET ' . implode(', ', $sets) . ' WHERE ship_id = :id', $params);
            $debrisId = $this->salvage->addDebris((int)$me['sector'], $want);
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $change = 0;
        $penalty = $this->colonistPenalty();
        if (isset($want['colonists']) && $penalty > 0) {
            $before = (int)$me['alignment'];
            $after = $this->alignment->apply($shipId, -$penalty, 'dump_colonists');
            $change = $after === null ? 0 : $after - $before;
        }

        $parts = [];
        foreach ($want as $key => $n) {
            $parts[] = number_format($n) . " $key";
        }
        $message = 'You dumped ' . implode(', ', $parts) . ' into space. It drifts in this sector as debris any ship can scoop up, for about '
            . $this->debrisHours() . ' hours.'
            . ($turns > 0 ? " It cost $turns turn" . ($turns === 1 ? '' : 's') . '.' : '')
            . ($change < 0 ? ' Spacing colonists cost you ' . abs($change) . ' alignment.' : '');
        return ['success' => true, 'message' => $message, 'dumped' => $want, 'turns_spent' => $turns,
            'alignment_change' => $change, 'debris_id' => $debrisId];
    }
}
