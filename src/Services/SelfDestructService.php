<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\Ship;

/**
 * Self-destruct (GitHub issue #273). A captain who has wrecked their game, with deep debt, a Wanted status or a ship that
 * cannot move, can scuttle the ship and start over, on the web (Status -> Self-destruct) or with POST /api/v1/game/self-destruct.
 *
 * What it does, in one transaction with the ship and its bank account locked:
 *  - the ship becomes a brand-new ship of the same type: the starting credits, turns, energy, fighters and armour, every
 *    component at level 0, no cargo, devices or skills, back in sector 1 (Ship::startOverFields, the list the Ironman restart
 *    uses too, so a new player's start lives in one place). Alignment, Wanted status and infamy are back to a new player's;
 *    the saved upgrade target and any refit in progress are dropped; damaged components are repaired;
 *  - the IGB account is emptied: the balance and any loan are gone, so debt goes with it;
 *  - bounties on the ship are cancelled and nobody collects them (BountyService::cancelOn: a player bounty closes the way an
 *    expired one does, refunding its placer's share; Federation and Pirate Havens bounties are deleted);
 *  - every planet the captain owns breaks away, as in planet independence (PlanetIndependenceService::breakAwayAllOf);
 *  - the captain's sector fighters and mines and their trade routes are removed (nobody else should inherit them, and
 *    the routes point at a ship and planets that are gone);
 *  - the ship is marked as having had its free rebuild just now, so a death soon after gets no free rebuild, and gets no
 *    respawn shield; newbie protection is left as it was;
 *  - the news says so (type self_destruct), and last_self_destruct_at starts the cooldown.
 * The ship does not drop salvage (a scuttled ship leaves no wreck to pass cargo through). The account, name, login, team,
 * messages, contacts, bank history, mission progress, explored map and Hall of Fame records stay.
 *
 * Refused for: NPCs, a game with it switched off (self_destruct.enabled), a Sudden Death / Ironman round (a knocked-out
 * captain has their own restart), a destroyed ship, a ship that attacked or was attacked within
 * self_destruct.combat_lockout_hours (24), an account that did it within self_destruct.cooldown_days (7), and a database
 * without the update add_self_destruct. The captain also has to type the ship's name (the ship name, or the captain's name
 * when the ship has none), in any case.
 */
final class SelfDestructService
{
    public const DEFAULT_LOCKOUT_HOURS = 24;
    public const DEFAULT_COOLDOWN_DAYS = 7;

    public function __construct(
        private Database $db,
        private array $config,
        private Ship $ships,
        private BountyService $bounties,
        private PlanetIndependenceService $planets,
        private ComponentDamage $damage,
        private UniverseModifiers $modifiers
    ) {}

    // ------------------------------------------------------------------ settings

    /** The admin's on/off switch (Admin -> Settings -> Self-destruct). */
    public function enabled(): bool
    {
        return (bool)($this->config['self_destruct']['enabled'] ?? true);
    }

    /** Hours after a fight (as attacker or target) before a captain may self-destruct; 0 = no lockout. */
    public function lockoutHours(): int
    {
        return max(0, min(720, (int)($this->config['self_destruct']['combat_lockout_hours'] ?? self::DEFAULT_LOCKOUT_HOURS)));
    }

    /** Days before the same account may self-destruct again; 0 = no cooldown. */
    public function cooldownDays(): int
    {
        return max(0, min(365, (int)($this->config['self_destruct']['cooldown_days'] ?? self::DEFAULT_COOLDOWN_DAYS)));
    }

    /** Whether the database update add_self_destruct has been applied. */
    public function available(): bool
    {
        try {
            return $this->db->hasColumn('ships', 'last_self_destruct_at');
        } catch (\Throwable) {
            return false;
        }
    }

    /** What the captain types to confirm: the ship's name, or the captain's name when the ship has none. */
    public static function confirmName(array $ship): string
    {
        $name = trim((string)($ship['ship_name'] ?? ''));
        return $name !== '' ? $name : trim((string)($ship['character_name'] ?? ''));
    }

    /** Whether what was typed is the ship's name: trimmed and in any case, with HTML entities in a stored name read as typed. */
    public static function confirmMatches(array $ship, string $typed): bool
    {
        $typed = mb_strtolower(trim($typed));
        if ($typed === '') {
            return false;
        }
        $name = self::confirmName($ship);
        return $typed === mb_strtolower($name) || $typed === mb_strtolower(html_entity_decode($name, ENT_QUOTES | ENT_HTML5));
    }

    // ------------------------------------------------------------------ what is allowed

    /**
     * Why this ship cannot self-destruct right now, or null. $ship is a row of ships (read with a lock when it matters).
     * @return ?array{code: string, reason: string, wait: int} wait is the seconds until it may be possible (0 when time will not help)
     */
    public function refusal(array $ship): ?array
    {
        $id = (int)$ship['ship_id'];
        $no = static fn(string $code, string $reason, int $wait = 0): array => ['code' => $code, 'reason' => $reason, 'wait' => $wait];
        if (!empty($ship['is_npc']) && $ship['is_npc'] !== 'f') {
            return $no('FORBIDDEN', 'NPC ships cannot self-destruct');
        }
        if (!$this->enabled()) {
            return $no('SELF_DESTRUCT_OFF', 'Self-destruct is switched off in this game');
        }
        if ($this->modifiers->ironman() !== null) {
            return $no('IRONMAN_ROUND', 'This is a Sudden Death round: a ship cannot be restarted by scuttling it');
        }
        if (!$this->available()) {
            return $no('UPDATE_NEEDED', 'Self-destruct is not ready yet: the server admin has to apply the database update add_self_destruct in Admin -> Database.');
        }
        if (!empty($ship['ship_destroyed']) && $ship['ship_destroyed'] !== 'f') {
            return $no('SHIP_DESTROYED', 'Your ship is already destroyed');
        }
        $wait = $this->combatWait($id);
        if ($wait > 0) {
            return $no('COMBAT_LOCKOUT', 'Your ship was in a fight in the last ' . $this->lockoutHours() . ' hours. You can self-destruct in '
                . GameRules::timeLeft($wait) . '.', $wait);
        }
        $wait = $this->cooldownWait($id);
        if ($wait > 0) {
            return $no('SELF_DESTRUCT_COOLDOWN', 'This account scuttled a ship lately. You can self-destruct again in ' . GameRules::timeLeft($wait) . '.', $wait);
        }
        return null;
    }

    /** Seconds until the last fight (attacker or target, in the attack logs) is old enough; 0 when it already is. */
    private function combatWait(int $shipId): int
    {
        $hours = $this->lockoutHours();
        if ($hours <= 0 || !$this->db->hasTable('attack_logs')) {
            return 0;
        }
        $row = $this->db->fetchOne(
            'SELECT CEIL(EXTRACT(EPOCH FROM (MAX(timestamp) + make_interval(hours => :h) - now()))) AS wait
             FROM attack_logs WHERE attacker_id = :id OR defender_id = :id2',
            ['h' => $hours, 'id' => $shipId, 'id2' => $shipId]
        );
        return max(0, (int)($row['wait'] ?? 0));
    }

    /** Seconds until the account may self-destruct again; 0 when it may. */
    private function cooldownWait(int $shipId): int
    {
        $days = $this->cooldownDays();
        if ($days <= 0) {
            return 0;
        }
        $row = $this->db->fetchOne(
            'SELECT CEIL(EXTRACT(EPOCH FROM (last_self_destruct_at + make_interval(days => :d) - now()))) AS wait FROM ships WHERE ship_id = :id',
            ['d' => $days, 'id' => $shipId]
        );
        return max(0, (int)($row['wait'] ?? 0));   // NULL (never) reads as 0
    }

    /**
     * What the self-destruct page and GET /game/self-destruct show: whether it is allowed (and if not, why), the name to
     * type, the two limits, and what it would take away right now.
     * @return array{enabled: bool, allowed: bool, code: ?string, reason: ?string, retry_after: int, confirm_name: string,
     *     combat_lockout_hours: int, cooldown_days: int, planets: int, open_bounties: int, bank_balance: int, loan: int}
     */
    public function status(array $ship): array
    {
        $id = (int)$ship['ship_id'];
        $why = $this->refusal($ship);
        $bank = $this->db->fetchOne('SELECT balance, loan FROM ibank_accounts WHERE ship_id = :id', ['id' => $id]) ?? [];
        return [
            'enabled' => $this->enabled(),
            'allowed' => $why === null,
            'code' => $why['code'] ?? null,
            'reason' => $why['reason'] ?? null,
            'retry_after' => $why['wait'] ?? 0,
            'confirm_name' => self::confirmName($ship),
            'combat_lockout_hours' => $this->lockoutHours(),
            'cooldown_days' => $this->cooldownDays(),
            'planets' => (int)$this->db->fetchOne('SELECT COUNT(*) AS n FROM planets WHERE owner = :id', ['id' => $id])['n'],
            'open_bounties' => (int)$this->db->fetchOne(
                'SELECT COUNT(*) AS n FROM bounties b WHERE b.target_id = :id AND ' . BountyService::OPEN,
                ['id' => $id]
            )['n'],
            'bank_balance' => (int)($bank['balance'] ?? 0),
            'loan' => (int)($bank['loan'] ?? 0),
        ];
    }

    // ------------------------------------------------------------------ the self-destruct

    /**
     * Scuttle the ship and start over. $confirm is what the captain typed.
     * @return array{success: bool, message?: string, error?: string, code?: string, data?: array}
     */
    public function scuttle(int $shipId, string $confirm): array
    {
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            // The ship and its bank account are locked, so two requests at once cannot both pass the checks below.
            $ship = $this->db->fetchOne('SELECT * FROM ships WHERE ship_id = :id FOR UPDATE', ['id' => $shipId]);
            if (!$ship) {
                $pdo->rollBack();
                return ['success' => false, 'error' => 'Ship not found', 'code' => 'NOT_FOUND'];
            }
            $why = $this->refusal($ship);
            if ($why !== null) {
                $pdo->rollBack();
                return ['success' => false, 'error' => $why['reason'], 'code' => $why['code'], 'details' => ['retry_after' => $why['wait']]];
            }
            if (!self::confirmMatches($ship, $confirm)) {
                $pdo->rollBack();
                return ['success' => false, 'error' => 'Type the name of your ship, "' . self::confirmName($ship) . '", to confirm.', 'code' => 'CONFIRMATION_REQUIRED'];
            }
            $bank = $this->db->fetchOne('SELECT balance, loan FROM ibank_accounts WHERE ship_id = :id FOR UPDATE', ['id' => $shipId]) ?? ['balance' => 0, 'loan' => 0];

            $bounties = $this->bounties->cancelOn($shipId);
            $planets = $this->planets->breakAwayAllOf($shipId);
            $this->db->execute('DELETE FROM sector_defence WHERE ship_id = :id', ['id' => $shipId]);
            if ($this->db->hasTable('traderoutes')) {
                $this->db->execute('DELETE FROM traderoutes WHERE ship_id = :id', ['id' => $shipId]);
            }
            $this->db->execute('UPDATE ibank_accounts SET balance = 0, loan = 0 WHERE ship_id = :id', ['id' => $shipId]);
            $this->damage->clear($shipId);
            $this->resetShip($ship);
            $this->ships->calculateScore($shipId);
            $this->news($ship, $planets);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $days = $this->cooldownDays();
        return [
            'success' => true,
            'message' => 'Your ship is scuttled and a new one is waiting in sector 1. ' . ($planets > 0 ? ($planets === 1 ? 'Your planet has declared independence. ' : "Your $planets planets have declared independence. ") : '')
                . ($bounties['cancelled'] > 0 ? 'The bounties on you are cancelled. ' : '') . 'Good luck, commander.',
            'data' => [
                'sector' => 1,
                'planets_released' => $planets,
                'bounties_cancelled' => $bounties['cancelled'],
                'loan_cleared' => (int)$bank['loan'],
                'bank_balance_cleared' => (int)$bank['balance'],
                'cooldown_days' => $days,
            ],
        ];
    }

    /** The ship's own row: a new ship's start, a clean record, and the cooldown and no-free-rebuild marks. */
    private function resetShip(array $ship): void
    {
        $fields = $this->ships->startOverFields((string)($ship['ship_type'] ?? 'balanced'), $this->config['game']);
        // Back to a new player's record: neutral alignment, not Wanted, no infamy, no saved upgrade plan or refit.
        $clean = ['alignment' => 0, 'wanted_until' => null, 'infamy' => 0, 'upgrade_target_component' => null, 'upgrade_target_level' => null, 'refit_at' => null];
        foreach ($clean as $column => $value) {
            if ($this->db->hasColumn('ships', $column)) {
                $fields[$column] = $value;
            }
        }
        $sets = [];
        foreach (array_keys($fields) as $column) {
            $sets[] = "$column = :$column";
        }
        $sets[] = 'last_self_destruct_at = now()';
        if ($this->db->hasColumn('ships', 'last_free_rebuild_at')) {
            $sets[] = 'last_free_rebuild_at = now()';   // no free rebuild straight after (issue #160)
        }
        $this->db->execute('UPDATE ships SET ' . implode(', ', $sets) . ' WHERE ship_id = :id', $fields + ['id' => (int)$ship['ship_id']]);
    }

    private function news(array $ship, int $planets): void
    {
        $captain = (string)$ship['character_name'];
        $text = "$captain scuttled their ship and started over."
            . ($planets > 0 ? ($planets === 1 ? ' Their planet declared independence.' : " Their $planets planets declared independence.") : '');
        $this->db->execute(
            "INSERT INTO news (headline, newstext, user_id, news_type) VALUES (:h, :t, NULL, 'self_destruct')",
            ['h' => "$captain scuttles their ship", 't' => $text]
        );
    }
}
