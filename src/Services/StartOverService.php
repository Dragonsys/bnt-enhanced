<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;
use BNT\Models\Ship;
use BNT\Models\ShipType;

/**
 * Starting over after a lost ship (GitHub issue #328). A ship destroyed with no escape pod and no free rebuild due is gone
 * for good, but its captain is not: they sign in to the start-over page (web) or call POST /api/v1/auth/start-over (API),
 * choose a new name and ship type, and play on as a brand-new player.
 *
 * What happens, in one transaction:
 *  - the old ship's row is left as it was: its name, its frozen score and its Destroyed tag stay in the rankings (#329).
 *    Its leftovers are cleared the way a self-destruct clears them: bounties on it are cancelled (a player bounty is closed
 *    as an expired one, refunding its placer), its planets break away, its sector defences and trade routes are removed,
 *    its IGB account is emptied, and its API tokens are deleted;
 *  - the old row stops being the account's login: its email becomes "retired-<id>@retired.invalid" (ships.email is
 *    NOT NULL UNIQUE, so a placeholder rather than NULL) and its password hash is replaced by one that matches no password,
 *    so nobody can sign in to it or get a reset link for it. ships.replaced_by points it at the new row (database update
 *    add_ship_replaced_by; without it there is no link), which is how a ban reaches the account's live row (ShipAccount, BanService);
 *  - a brand-new ship is created through the same code as registration (Ship::registerWithHash) with the account's email
 *    and password hash, the new name and the ship type, so it starts with a new player's credits, turns, equipment,
 *    newbie protection and Asymmetric Factions side. Nothing else carries over: no team, messages, contacts, missions,
 *    explored map, damage totals, bank or alignment. Only three anti-abuse clocks are copied, so starting over is not a
 *    way round them: the free rebuild, the respawn shield and the self-destruct cooldown.
 * A banned account cannot start over (the web and API sign-in refuse it first; this checks again). An Ironman elimination
 * has its own page and is refused here. A ship with an escape pod or a free rebuild due is rebuilt on its own row
 * instead (Ship::restartAfterDestruction), keeping its planets and bank.
 */
final class StartOverService
{
    /** Longest character name (ships.character_name is VARCHAR(50)). */
    public const NAME_MAX = 50;

    public function __construct(
        private Database $db,
        private array $config,
        private Ship $ships,
        private BountyService $bounties,
        private PlanetIndependenceService $planets,
        private ?BanService $bans = null,
        private ?AsymmetricFactions $factions = null
    ) {}

    /** The placeholder email the old row keeps. It is not a real address, so nothing can be sent to it or signed in with it. */
    public static function retiredEmail(int $shipId): string
    {
        return 'retired-' . $shipId . '@retired.invalid';
    }

    /**
     * Why this character name cannot be used, or null. Same rules as registration (at least 3 characters, not taken), plus
     * the column's length; the old name counts as taken, because the old ship keeps it. $name is as registration stores it
     * (the web form escapes it first).
     * @return ?array{code: string, error: string} code: INVALID_NAME or NAME_EXISTS
     */
    public function nameProblem(string $name): ?array
    {
        if ($name === '' || strlen($name) < 3) {
            return ['code' => 'INVALID_NAME', 'error' => 'Character name must be at least 3 characters'];
        }
        if (mb_strlen($name) > self::NAME_MAX) {
            return ['code' => 'INVALID_NAME', 'error' => 'Character name can be at most ' . self::NAME_MAX . ' characters'];
        }
        if ($this->ships->findByName($name)) {
            return ['code' => 'NAME_EXISTS', 'error' => 'Character name already taken'];
        }
        return null;
    }

    /**
     * @return array{success: bool, outcome?: string, ship_id?: int, message?: string, error?: string, code?: string}
     *         outcome: 'new_ship' (a new row: sign in as ship_id), or 'pod' / 'rebuild' (the old ship was rebuilt after all)
     */
    public function startOver(int $shipId, string $characterName, string $shipType, ?string $ip = null, ?string $device = null): array
    {
        $ship = $this->ships->find($shipId);
        if (!$ship || $this->isTrue($ship['is_npc'] ?? false) || !$this->isTrue($ship['ship_destroyed'] ?? false)) {
            return ['success' => false, 'error' => 'Your ship is not destroyed', 'code' => 'NOT_DESTROYED'];
        }
        if (!empty($ship['eliminated_at'])) {
            return ['success' => false, 'error' => 'Your ship was lost in a Sudden Death round: the Fallen Commander page is your way back', 'code' => 'ELIMINATED'];
        }
        if ($this->bans && ($ban = $this->bans->activeFor($shipId, $ip))) {   // any ban on a row of this account counts, see BanService::activeFor
            return ['success' => false, 'error' => BanService::describe($ban), 'code' => 'BANNED'];
        }
        $restart = $this->ships->restartAfterDestruction($ship, $this->config);
        if ($restart['outcome'] !== 'gone') {
            return ['success' => true, 'outcome' => $restart['outcome'], 'ship_id' => $shipId, 'message' => $restart['message']];
        }
        if (($problem = $this->nameProblem($characterName)) !== null) {
            return ['success' => false] + $problem;
        }
        if (!ShipType::isValid($shipType)) {
            $shipType = ShipType::BALANCED;
        }

        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            // Locked, so two requests at once cannot both start over.
            $old = $this->db->fetchOne('SELECT * FROM ships WHERE ship_id = :id FOR UPDATE', ['id' => $shipId]);
            if (!$old || !$this->isTrue($old['ship_destroyed'] ?? false) || !empty($old['eliminated_at'])) {
                $pdo->rollBack();
                return ['success' => false, 'error' => 'Your ship is not destroyed', 'code' => 'NOT_DESTROYED'];
            }
            $email = (string)$old['email'];
            $this->retire($shipId);
            $newId = $this->ships->registerWithHash($email, (string)$old['password_hash'], $characterName, $this->config['game'], $shipType);
            $this->ships->recordSignup($newId, $ip, $device);
            $this->factions?->assign($newId);
            if (ShipAccount::available($this->db)) {
                $this->db->execute('UPDATE ships SET replaced_by = :new WHERE ship_id = :old', ['new' => $newId, 'old' => $shipId]);
            }
            $this->carryClocks($old, $newId);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return ['success' => true, 'outcome' => 'new_ship', 'ship_id' => $newId,
            'message' => 'Welcome back, ' . strip_tags(html_entity_decode($characterName, ENT_QUOTES | ENT_HTML5)) . '. Your new ' . ShipType::getInfo($shipType)['name']
                . ' is ready in sector 1, with the starting credits and turns.'];
    }

    /** Clear what hangs off the old ship and free its email, leaving the row, its name and its score alone. */
    private function retire(int $shipId): void
    {
        $this->bounties->cancelOn($shipId);
        $this->planets->breakAwayAllOf($shipId);
        $this->db->execute('DELETE FROM sector_defence WHERE ship_id = :id', ['id' => $shipId]);
        if ($this->db->hasTable('traderoutes')) {
            $this->db->execute('DELETE FROM traderoutes WHERE ship_id = :id', ['id' => $shipId]);
        }
        $this->db->execute('UPDATE ibank_accounts SET balance = 0, loan = 0 WHERE ship_id = :id', ['id' => $shipId]);
        $this->db->execute('DELETE FROM api_tokens WHERE ship_id = :id', ['id' => $shipId]);
        Docking::undock($this->db, $shipId);
        $sets = "email = :email, password_hash = '!'";
        if ($this->db->hasColumn('ships', 'alert_email')) {
            $sets .= ', alert_email = FALSE';
        }
        $this->db->execute("UPDATE ships SET $sets WHERE ship_id = :id", ['email' => self::retiredEmail($shipId), 'id' => $shipId]);
    }

    /** The clocks that stop a restart from resetting a limit: free rebuild, respawn shield and self-destruct cooldown. */
    private function carryClocks(array $old, int $newId): void
    {
        $sets = [];
        $params = [];
        foreach (['last_free_rebuild_at', 'last_respawn_shield_at', 'last_self_destruct_at'] as $column) {
            if (($old[$column] ?? null) !== null && $this->db->hasColumn('ships', $column)) {
                $sets[] = "$column = :$column";
                $params[$column] = $old[$column];
            }
        }
        if ($sets) {
            $this->db->execute('UPDATE ships SET ' . implode(', ', $sets) . ' WHERE ship_id = :id', $params + ['id' => $newId]);
        }
    }

    private function isTrue(mixed $v): bool
    {
        return $v === true || $v === 't' || $v === 1 || $v === '1';
    }
}
