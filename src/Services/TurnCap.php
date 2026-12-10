<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * How close a ship's stored turns are to the cap (game.max_turns), and when they will be full (issue #91).
 *
 * New turns stop at the cap, so a player who is away loses them without a word. The main and status pages show a
 * notice from game.turn_warning_pct of the cap, and a player can opt in to one inbox message when the bank fills.
 */
final class TurnCap
{
    public const DEFAULT_WARNING_PCT = 90;
    /** Minutes between turn_generation runs (GameSchedule registers it every 2 minutes). */
    public const TICK_MINUTES = 2;

    public function __construct(
        private Database $db,
        private array $config,
        private ?EventService $events = null,
        private ?PressService $press = null
    ) {}

    public function max(): int
    {
        return max(1, (int)($this->config['game']['max_turns'] ?? 2500));
    }

    public function warningPct(): int
    {
        return max(1, min(100, (int)($this->config['game']['turn_warning_pct'] ?? self::DEFAULT_WARNING_PCT)));
    }

    /** Turns added every TICK_MINUTES, after any server event's turn multiplier. */
    public function perTick(): float
    {
        $rate = (float)($this->config['scheduler']['turns'] ?? 2);
        if ($this->events) {
            $rate *= max(0.0, $this->events->modifier('turn_multiplier', 1.0));
        }
        return $rate;
    }

    /**
     * @return array{turns: int, max: int, pct: int, state: string, minutes_to_full: ?int, full_in: ?string, warning_pct: int}
     * state: 'ok', 'near' (at or above the warning share) or 'full'. minutes_to_full is null when full or when no
     * turns are being added.
     */
    public function status(array $ship): array
    {
        $turns = max(0, (int)($ship['turns'] ?? 0));
        $max = $this->max();
        $pct = (int)floor(min($turns, $max) * 100 / $max);
        $state = $turns >= $max ? 'full' : ($pct >= $this->warningPct() ? 'near' : 'ok');
        $minutes = null;
        $perTick = $this->perTick();
        if ($state !== 'full' && $perTick > 0) {
            $minutes = (int)ceil(($max - $turns) / $perTick) * self::TICK_MINUTES;
        }
        return [
            'turns' => $turns, 'max' => $max, 'pct' => $pct, 'state' => $state,
            'minutes_to_full' => $minutes, 'full_in' => $minutes === null ? null : self::duration($minutes),
            'warning_pct' => $this->warningPct(),
        ];
    }

    /** "45 min", "3 h", "3 h 20 min", "2 d 4 h". */
    public static function duration(int $minutes): string
    {
        $minutes = max(0, $minutes);
        if ($minutes < 60) {
            return $minutes . ' min';
        }
        if ($minutes < 1440) {
            $h = intdiv($minutes, 60);
            $m = $minutes % 60;
            return $h . ' h' . ($m >= 5 && $h < 10 ? ' ' . $m . ' min' : '');
        }
        $d = intdiv($minutes, 1440);
        $h = intdiv($minutes % 1440, 60);
        return $d . ' d' . ($h > 0 ? ' ' . $h . ' h' : '');
    }

    /** The notice line for the main and status pages, or null while turns are below the warning share. */
    public static function notice(array $s): ?string
    {
        if ($s['state'] === 'full') {
            return sprintf('Turns are full (%s of %s): new turns are being lost until you use some.',
                number_format($s['turns']), number_format($s['max']));
        }
        if ($s['state'] === 'near') {
            return sprintf('Turns are nearly full: %s of %s%s.', number_format($s['turns']), number_format($s['max']),
                $s['full_in'] !== null ? ', full in about ' . $s['full_in'] : '');
        }
        return null;
    }

    public function setReminder(int $shipId, bool $on): void
    {
        $this->db->execute('UPDATE ships SET turns_full_reminder = :on, turns_full_notified = FALSE WHERE ship_id = :id',
            ['on' => $on ? 'true' : 'false', 'id' => $shipId]);
    }

    /**
     * Scheduler task: one inbox message to each opted-in captain whose turns just reached the cap. The flag is reset
     * once the turns drop below the cap again, so the next time the bank fills sends another.
     */
    public function remind(): string
    {
        $max = $this->max();
        $this->db->execute('UPDATE ships SET turns_full_notified = FALSE WHERE turns_full_notified = TRUE AND turns < :max',
            ['max' => $max]);
        $ships = $this->db->fetchAll(
            'SELECT ship_id, turns FROM ships
             WHERE turns_full_reminder = TRUE AND turns_full_notified = FALSE AND turns >= :max
               AND ship_destroyed = FALSE AND is_npc = FALSE',
            ['max' => $max]
        );
        foreach ($ships as $ship) {
            $this->db->execute('UPDATE ships SET turns_full_notified = TRUE WHERE ship_id = :id', ['id' => (int)$ship['ship_id']]);
            $this->press?->notify((int)$ship['ship_id'], 'Your turns are full',
                sprintf('Your ship has %s turns, the most it can store, so new turns are being lost until you use some. '
                    . 'You asked for this reminder on the Status page, where you can turn it off.', number_format($max)));
        }
        return 'Turns-full reminders sent: ' . count($ships);
    }
}
