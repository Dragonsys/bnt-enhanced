<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\ApiAuth;
use BNT\Core\Database;

/**
 * Admin-forced password reset (issue #269) and the player's own change-password page.
 *
 * An admin switches "must change password" on in the player editor: the player's API tokens are revoked at once, and from
 * then on the web game shows only the change-password page (and logout) until the password is changed. Changing it, on that
 * page or with a reset link from the email, clears the switch. Every method works before the database update
 * `add_forced_password_reset` is applied (the switch is then simply unavailable).
 */
class ForcedPasswordReset
{
    public const COLUMN = 'must_change_password';

    public function __construct(private Database $db, private ApiAuth $apiAuth, private array $config = []) {}

    /** Whether the database update that adds ships.must_change_password has been applied. */
    public static function available(Database $db): bool
    {
        return $db->fetchOne(
            "SELECT 1 AS present FROM information_schema.columns
             WHERE table_schema = 'public' AND table_name = 'ships' AND column_name = :c",
            ['c' => self::COLUMN]
        ) !== null;
    }

    /**
     * Does this player have to change the password before doing anything else? Asked on every web request of a signed-in
     * player, so it is one primary-key read that also works (answering no) when the column does not exist yet.
     */
    public static function required(Database $db, int $shipId): bool
    {
        $row = $db->fetchOne(
            "SELECT (to_jsonb(s) ->> 'must_change_password') = 'true' AS forced FROM ships s WHERE s.ship_id = :id",
            ['id' => $shipId]
        );
        return $row !== null && $row['forced'] === true;
    }

    /** Clear the switch (a reset by email, or the change-password page). A no-op before the database update. */
    public static function clear(Database $db, int $shipId): void
    {
        if (self::available($db)) {
            $db->execute('UPDATE ships SET must_change_password = FALSE WHERE ship_id = :id AND must_change_password', ['id' => $shipId]);
        }
    }

    /**
     * Turn the switch on or off for a player. Turning it on revokes every API token the player has, so apps signed in
     * with the old password stop working; turning it off only clears the switch (the revoked tokens stay revoked).
     *
     * @return array{ok: bool, error?: string, changed: bool, tokens_revoked: int}
     */
    public function setRequired(int $shipId, bool $on): array
    {
        $none = ['ok' => false, 'changed' => false, 'tokens_revoked' => 0];
        if (!self::available($this->db)) {
            return $none + ['error' => 'The database update add_forced_password_reset has not been applied yet (Admin -> Database).'];
        }
        $ship = $this->db->fetchOne('SELECT is_npc, must_change_password FROM ships WHERE ship_id = :id', ['id' => $shipId]);
        if (!$ship) {
            return $none + ['error' => 'Player not found.'];
        }
        if (!empty($ship['is_npc'])) {
            return $none + ['error' => 'NPC ships have no password to change.'];
        }
        if ((bool)$ship['must_change_password'] === $on) {
            return ['ok' => true, 'changed' => false, 'tokens_revoked' => 0];
        }
        $this->db->execute('UPDATE ships SET must_change_password = :on WHERE ship_id = :id', ['on' => $on, 'id' => $shipId]);
        $revoked = 0;
        if ($on) {
            $revoked = $this->apiAuth->activeTokenCount($shipId);
            $this->apiAuth->revokeAllTokens($shipId);
        }
        return ['ok' => true, 'changed' => true, 'tokens_revoked' => $revoked];
    }

    /** @return string|null why a new password is not acceptable */
    public function passwordProblem(string $password): ?string
    {
        $min = (int)($this->config['security']['password_min_length'] ?? 8);
        $max = (int)($this->config['security']['password_max_length'] ?? 72);
        if (strlen($password) < $min) {
            return "The new password must be at least $min characters.";
        }
        if (strlen($password) > $max) {
            return "The new password must be at most $max characters.";
        }
        return null;
    }

    /**
     * The change-password page's action: check the current password, set the new one, clear the switch and revoke the
     * player's API tokens (apps have to sign in again with the new password).
     *
     * @return array{ok: bool, error?: string}
     */
    public function change(int $shipId, string $current, string $new, string $confirm): array
    {
        $ship = $this->db->fetchOne('SELECT password_hash, is_npc FROM ships WHERE ship_id = :id', ['id' => $shipId]);
        if (!$ship || !empty($ship['is_npc'])) {
            return ['ok' => false, 'error' => 'Player not found.'];
        }
        if (!password_verify($current, (string)$ship['password_hash'])) {
            return ['ok' => false, 'error' => 'The current password is not right.'];
        }
        if ($new !== $confirm) {
            return ['ok' => false, 'error' => 'The new password and its repetition are not the same.'];
        }
        if ($problem = $this->passwordProblem($new)) {
            return ['ok' => false, 'error' => $problem];
        }
        if ($new === $current) {
            return ['ok' => false, 'error' => 'Choose a password different from the current one.'];
        }
        $this->db->execute('UPDATE ships SET password_hash = :p WHERE ship_id = :id', ['p' => password_hash($new, PASSWORD_DEFAULT), 'id' => $shipId]);
        self::clear($this->db, $shipId);
        $this->apiAuth->revokeAllTokens($shipId);
        return ['ok' => true];
    }
}
