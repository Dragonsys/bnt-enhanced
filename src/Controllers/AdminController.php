<?php

declare(strict_types=1);

namespace BNT\Controllers;

use BNT\Core\Session;
use BNT\Core\AdminAuth;
use BNT\Core\TableSort;
use BNT\Models\Ship;
use BNT\Models\Universe;
use BNT\Models\Planet;
use BNT\Models\Team;
use BNT\Core\ApiAuth;
use BNT\Services\ForcedPasswordReset;
use BNT\Services\PlanetEditor;
use BNT\Services\ShipEditor;
use BNT\Services\ShipAccount;
use BNT\Services\BanService;

class AdminController
{
    public function __construct(
        private Ship $shipModel,
        private Universe $universeModel,
        private Planet $planetModel,
        private Team $teamModel,
        private Session $session,
        private AdminAuth $adminAuth,
        private array $config,
        private ?\BNT\Services\PlanetIndependenceService $independence = null
    ) {}

    /** Wrong admin passwords are counted per address (issue #336); without it the login is not limited. */
    private ?\BNT\Services\LoginThrottle $throttle = null;

    public function setLoginThrottle(\BNT\Services\LoginThrottle $throttle): void
    {
        $this->throttle = $throttle;
    }

    /**
     * Show admin login form
     */
    public function showLogin(): void
    {
        if ($this->adminAuth->isAuthenticated()) {
            header('Location: /admin');
            exit;
        }

        $session = $this->session;
        $adminConfigured = $this->adminAuth->isConfigured();
        $title = 'Admin Login - BlackNova Traders';
        $showHeader = false;

        ob_start();
        include __DIR__ . '/../Views/admin_login.php';
        echo ob_get_clean();
    }

    /**
     * Process admin login
     */
    public function login(): void
    {
        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /admin/login');
            exit;
        }

        $password = $_POST['password'] ?? '';

        // Used-up limit: refuse before the password is looked at (issue #336).
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $retry = $this->throttle ? $this->throttle->adminRetryAfter($ip) : 0;
        if ($retry > 0) {
            $this->session->set('error', \BNT\Services\LoginThrottle::message($retry));
            header('Location: /admin/login');
            exit;
        }

        if ($this->adminAuth->authenticate($password)) {
            $this->throttle?->adminSucceeded($ip);
            header('Location: /admin');
            exit;
        }

        $this->throttle?->adminFailed($ip);
        $this->session->set('error', 'Invalid admin password');
        header('Location: /admin/login');
        exit;
    }

    /**
     * Admin logout
     */
    public function logout(): void
    {
        $this->adminAuth->logout();
        $this->session->set('message', 'You are logged out.');
        header('Location: /admin/login');
        exit;
    }

    /**
     * Admin dashboard
     */
    public function dashboard(): void
    {
        $this->adminAuth->requireAuth();

        // Get statistics
        // Players only: NPC ships are counted and listed under Admin -> NPCs.
        $stats = [
            'total_players' => $this->shipModel->getDb()->fetchOne('SELECT COUNT(*) as count FROM ships WHERE is_npc = FALSE')['count'],
            'active_players' => $this->shipModel->getDb()->fetchOne(
                "SELECT COUNT(*) as count FROM ships WHERE is_npc = FALSE AND last_login > NOW() - INTERVAL '7 days'"
            )['count'],
            'total_teams' => $this->teamModel->getDb()->fetchOne('SELECT COUNT(*) as count FROM teams')['count'],
            'total_planets' => $this->planetModel->getDb()->fetchOne('SELECT COUNT(*) as count FROM planets')['count'],
            'claimed_planets' => $this->planetModel->getDb()->fetchOne('SELECT COUNT(*) as count FROM planets WHERE owner != 0')['count'],
            'total_sectors' => $this->universeModel->getDb()->fetchOne('SELECT COUNT(*) as count FROM universe')['count'],
        ];

        // Recent players
        $recentPlayers = $this->shipModel->getDb()->fetchAll(
            'SELECT ship_id, character_name, email, last_login, score, credits
             FROM ships
             WHERE is_npc = FALSE
             ORDER BY last_login DESC
             LIMIT 10'
        );

        // Pending migrations after an upgrade: shown as a reminder with a link to Admin -> Database.
        try {
            $pendingMigrations = count((new \BNT\Services\Migrator($this->shipModel->getDb()))->pending());
        } catch (\Throwable) {
            $pendingMigrations = 0;
        }

        // Contact requests from players the admin has not opened yet: a reminder with a link to Admin -> Contact.
        try {
            $unreadContact = (int)($this->shipModel->getDb()->fetchOne("SELECT COUNT(*) AS c FROM contact_requests WHERE status = 'open' AND admin_read_at IS NULL")['c'] ?? 0);
        } catch (\Throwable) {
            $unreadContact = 0;   // the update is not applied yet
        }

        // The update check's last answer (UpdateCheck): a notice when GitHub has a newer release.
        $update = (new \BNT\Services\UpdateCheck($this->shipModel->getDb(), $this->config))->status();

        $session = $this->session;
        $config = $this->config;
        $title = 'Admin Dashboard - BlackNova Traders';
        $showHeader = false;

        ob_start();
        include __DIR__ . '/../Views/admin_dashboard.php';
        echo ob_get_clean();
    }

    /**
     * "Check now" on the dashboard: ask GitHub for the latest release straight away.
     */
    public function checkForUpdate(): void
    {
        $this->adminAuth->requireAuth();
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '')) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
        } else {
            $r = (new \BNT\Services\UpdateCheck($this->shipModel->getDb(), $this->config))->check();
            if (!$r['ok']) {
                $this->session->set('error', 'Update check failed: ' . $r['error']);
            } else {
                $this->session->set('message', $r['latest'] === null ? 'No release has been published on GitHub yet.'
                    : 'Latest release on GitHub: ' . $r['latest'] . '.');
            }
        }
        header('Location: /admin');
        exit;
    }

    /**
     * Manage players
     */
    public function players(): void
    {
        $this->adminAuth->requireAuth();

        $search = $_GET['search'] ?? '';
        $sql = "SELECT ship_id, character_name, email, last_login, score, credits, turns, team, ship_destroyed,
                       EXISTS (SELECT 1 FROM bans b WHERE b.ship_id = ships.ship_id AND b.lifted_at IS NULL
                               AND (b.expires_at IS NULL OR b.expires_at > now())) AS banned
                FROM ships
                WHERE is_npc = FALSE";

        // NPC ships have their own page (Admin -> NPCs), so they are left out here.
        $params = [];
        if (!empty($search)) {
            $sql .= ' AND (character_name ILIKE :search OR email ILIKE :search)';
            $params['search'] = "%$search%";
        }

        // Sorted by a clicked column header (issue #283); the sort covers every player, then the first 100 are shown.
        $sort = TableSort::fromQuery($_GET, [
            'id' => 'ship_id', 'name' => 'lower(character_name)', 'email' => 'lower(email)', 'score' => 'score', 'credits' => 'credits',
            'turns' => 'turns', 'team' => 'team', 'login' => 'last_login',
        ], 'login', 'desc', 'ship_id');
        $sql .= ' ' . $sort->orderBy() . ' LIMIT 100';

        $db = $this->shipModel->getDb();
        $players = $db->fetchAll($sql, $params);

        // A ban belongs to the account, so a retired ship (its captain started over, issue #328) shows who it moved to, and
        // the live row counts as banned when a ban sits on any row of the account.
        if (ShipAccount::available($db)) {
            $bannedIds = array_flip((new BanService($db))->bannedShipIds());
            foreach ($players as &$p) {
                $moved = ShipAccount::replacement($db, (int)$p['ship_id']);
                $p['moved_to'] = $moved;
                if (empty($p['banned']) && $bannedIds && array_intersect_key($bannedIds, array_flip(ShipAccount::chainIds($db, (int)$p['ship_id'])))) {
                    $p['banned'] = true;
                }
            }
            unset($p);
        }

        $session = $this->session;
        $config = $this->config;
        $title = 'Manage Players - Admin - BlackNova Traders';
        $showHeader = false;

        ob_start();
        include __DIR__ . '/../Views/admin_players.php';
        echo ob_get_clean();
    }

    /**
     * Edit player
     */
    public function editPlayer(int $shipId): void
    {
        $this->adminAuth->requireAuth();

        $player = $this->shipModel->find($shipId);

        if (!$player) {
            $this->session->set('error', 'Player not found');
            header('Location: /admin/players');
            exit;
        }

        $shipHints = (new ShipEditor($this->shipModel->getDb(), $this->config))->hints($player);
        $movedTo = ShipAccount::replacement($this->shipModel->getDb(), $shipId);   // set when this captain started over on a new ship (issue #328)
        $damageTool = new \BNT\Services\ComponentDamage($this->shipModel->getDb());   // damaged components (issue #140)
        $damageAvailable = $damageTool->available();
        $damageRows = array_filter($damageTool->summary($player), static fn(array $d): bool => $d['damage'] > 0);
        // The "must change password" switch (issue #269) needs its database update; without it the editor says so.
        $forcedAvailable = ForcedPasswordReset::available($this->shipModel->getDb());

        // What the admin typed in a save that was refused, shown again instead of the saved values (issue #215).
        $oldPlayer = [];
        $oldShip = [];
        $kept = $this->session->get('admin_edit_input');
        $this->session->remove('admin_edit_input');
        if (is_array($kept) && (int)($kept['ship_id'] ?? 0) === $shipId) {
            if (($kept['form'] ?? '') === 'player') {
                $oldPlayer = (array)$kept['values'];
            } else {
                $oldShip = (array)$kept['values'];
            }
        }

        $session = $this->session;
        $config = $this->config;
        $title = 'Edit Player - Admin - BlackNova Traders';
        $showHeader = false;

        ob_start();
        include __DIR__ . '/../Views/admin_player_edit.php';
        echo ob_get_clean();
    }

    /**
     * Stop an edit that arrives without a signed-in admin (the session ended while the form was open) and say so on the
     * sign-in page, keeping what was typed for when the admin opens the player again.
     */
    private function requireAuthForEdit(int $shipId, string $form, string $what): void
    {
        if (!$this->adminAuth->isAuthenticated()) {
            $this->keepInput($shipId, $form);
            $this->session->set('error', "$what not saved. Your admin session has ended. Sign in again and open the player; what you typed will still be in the form.");
        }
        $this->adminAuth->requireAuth();
    }

    /** Keep the posted text fields in the session so the edit page can fill the form with them again. */
    private function keepInput(int $shipId, string $form): void
    {
        $values = [];
        foreach ($_POST as $key => $value) {
            if ($key !== 'csrf_token' && is_string($value)) {
                $values[(string)$key] = mb_substr($value, 0, 200);
            }
        }
        $this->session->set('admin_edit_input', ['ship_id' => $shipId, 'form' => $form, 'values' => $values]);
    }

    /** Refuse an edit: say what was not saved and why, keep what was typed, and go back to the edit page. */
    private function refuseEdit(int $shipId, string $form, string $what, array $reasons): never
    {
        $this->keepInput($shipId, $form);
        $this->session->set('error', "$what not saved. " . implode('. ', $reasons) . '. Nothing was changed, and what you typed is still in the form.');
        header("Location: /admin/players/$shipId/edit");
        exit;
    }

    /** The edit page of a player that no longer exists is a dead end, so the message goes on the players list. */
    private function editTargetGone(int $shipId, string $what): never
    {
        $this->session->set('error', "$what not saved. Player $shipId no longer exists (it may have been deleted).");
        header('Location: /admin/players');
        exit;
    }

    /**
     * Update player
     */
    public function updatePlayer(int $shipId): void
    {
        $this->requireAuthForEdit($shipId, 'player', 'Player');

        $token = $_POST['csrf_token'] ?? '';
        if (!is_string($token) || !$this->session->validateCsrfToken($token)) {
            $this->refuseEdit($shipId, 'player', 'Player', ['The form could not be verified: it had expired, was opened in another tab after a sign-in, or was too large. Reload the page and save again']);
        }

        try {
            $this->savePlayer($shipId);
        } catch (\PDOException $e) {
            error_log('BNT admin edit: player ' . $shipId . ' not saved: ' . $e->getMessage());
            $this->refuseEdit($shipId, 'player', 'Player', [$e->getCode() === '23505'
                ? 'Another player already has that character name or email address'
                : 'The database refused the change (error ' . $e->getCode() . '; see the PHP error log)']);
        }
    }

    private function forcedPasswords(): ForcedPasswordReset
    {
        $db = $this->shipModel->getDb();
        return new ForcedPasswordReset($db, new ApiAuth($db, $this->shipModel), $this->config);
    }

    /** Check and save the player form; ends with a redirect. A database error is left to updatePlayer(). */
    private function savePlayer(int $shipId): never
    {
        $db = $this->shipModel->getDb();
        $before = $db->fetchOne('SELECT character_name, email, credits, turns, score, is_npc FROM ships WHERE ship_id = :id', ['id' => $shipId]);
        if (!$before) {
            $this->editTargetGone($shipId, 'Player');
        }

        // Checked before saving (security review, issue #125; every refusal says why, issue #215).
        $errors = [];
        foreach (array_keys($_POST) as $key) {
            if (!in_array((string)$key, ['csrf_token', 'character_name', 'email', 'score', 'credits', 'turns', 'must_change_password'], true)) {
                $errors[] = 'The field "' . mb_substr((string)$key, 0, 40) . '" is not one the player form saves';
            }
        }
        $text = static fn(string $k): string => is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
        // The turns limit is the one the form shows; a value already above it (a changed game mode) may stay as it is.
        $turnsMax = (int)($this->config['game']['max_turns'] ?? 2147483647);
        if (is_string($_POST['turns'] ?? null) && $_POST['turns'] === (string)$before['turns']) {
            $turnsMax = max($turnsMax, (int)$before['turns']);
        }
        $updates = [
            'character_name' => $text('character_name'),
            'email' => $text('email'),
            'credits' => ShipEditor::whole($_POST['credits'] ?? null, 'Credits', 0, PHP_INT_MAX, $errors),
            'turns' => ShipEditor::whole($_POST['turns'] ?? null, 'Turns', 0, min(2147483647, $turnsMax), $errors),
            'score' => ShipEditor::whole($_POST['score'] ?? null, 'Score', -2147483648, 2147483647, $errors),
        ];
        if ($updates['character_name'] === '' || mb_strlen($updates['character_name']) > 50) {
            $errors[] = 'Character name: must be 1 to 50 characters';
        }
        if (!filter_var($updates['email'], FILTER_VALIDATE_EMAIL) || strlen($updates['email']) > 100) {
            $errors[] = 'Email: not a valid address (at most 100 characters)';
        }
        if (!$errors && $db->fetchOne('SELECT 1 FROM ships WHERE ship_id <> :id AND (LOWER(character_name) = LOWER(:n) OR LOWER(email) = LOWER(:e))',
            ['id' => $shipId, 'n' => $updates['character_name'], 'e' => $updates['email']])) {
            $errors[] = 'Another player already has that character name or email address';
        }
        // "Must change password" (issue #269): a form without the field leaves it as it is.
        $forced = $this->forcedPasswords();
        $forceAsked = is_string($_POST['must_change_password'] ?? null) ? $_POST['must_change_password'] === '1' : null;
        $forceWas = ForcedPasswordReset::required($db, $shipId);
        $forceChange = $forceAsked !== null && $forceAsked !== $forceWas;
        if ($forceChange && !empty($before['is_npc'])) {
            $errors[] = 'Must change password: NPC ships have no password to change';
        } elseif ($forceChange && !ForcedPasswordReset::available($db)) {
            $errors[] = 'Must change password: the database update add_forced_password_reset has not been applied yet (Admin -> Database)';
        }
        if ($errors) {
            $this->refuseEdit($shipId, 'player', 'Player', $errors);
        }

        $changed = [];
        foreach ($updates as $k => $v) {
            if ((string)($before[$k] ?? '') !== (string)$v) {
                $changed[$k] = [$before[$k] ?? null, $v];
            }
        }
        if (!$changed && !$forceChange) {
            $this->session->remove('admin_edit_input');
            $this->session->set('message', 'Player unchanged: the values are the same as the ones already saved.');
            header("Location: /admin/players/$shipId/edit");
            exit;
        }
        if ($changed && !$this->shipModel->update($shipId, array_map(static fn(array $c) => $c[1], $changed))) {
            $this->editTargetGone($shipId, 'Player');
        }
        $note = '';
        if ($forceChange) {
            $result = $forced->setRequired($shipId, $forceAsked);
            if (!$result['ok']) {
                $this->refuseEdit($shipId, 'player', 'Must change password', [rtrim((string)$result['error'], '.')]);
            }
            $changed['must_change_password'] = [$forceWas, $forceAsked];
            if ($forceAsked) {
                $changed['api_tokens'] = [$result['tokens_revoked'], 0];
                $note = ' ' . ($updates['character_name']) . ' has to choose a new password before anything else in the game opens; '
                    . ($result['tokens_revoked'] === 0 ? 'there were no API tokens to revoke.'
                        : $result['tokens_revoked'] . ' API token' . ($result['tokens_revoked'] === 1 ? ' was' : 's were') . ' revoked.');
            }
        }
        self::auditLog($shipId, 'player', $changed);
        $this->session->remove('admin_edit_input');
        $this->session->set('message', 'Player saved' . ($note !== '' ? '.' . $note : ''));

        header('Location: /admin/players');
        exit;
    }

    /**
     * Write an admin's change to a player, ship or planet to the PHP error log, old and new values, so it can be traced
     * later. For $what 'planet' the id is a planet id.
     */
    private static function auditLog(int $shipId, string $what, array $changed): void
    {
        if (!$changed) {
            return;
        }
        $parts = [];
        foreach ($changed as $field => [$old, $new]) {
            // The email address itself stays out of the log.
            $parts[] = $field === 'email' ? 'email changed' : $field . ': ' . var_export($old, true) . ' -> ' . var_export($new, true);
        }
        $target = $what === 'planet' ? 'planet' : "$what of ship";
        // Control characters (newlines included) become spaces, so a typed value cannot forge extra log lines.
        $line = sprintf('BNT admin edit: %s %d by admin from %s: %s', $target, $shipId,
            $_SERVER['REMOTE_ADDR'] ?? 'unknown', implode('; ', $parts));
        error_log((string) preg_replace('/[\x00-\x1F\x7F]/', ' ', $line));
    }

    /**
     * Save the ship part of the player editor: name, type, sector, component levels, cargo, weapons and devices.
     * Nothing is saved unless every field is valid and the loads fit the ship at its new levels.
     */
    public function updateShip(int $shipId): void
    {
        $this->requireAuthForEdit($shipId, 'ship', 'Ship');

        $token = $_POST['csrf_token'] ?? '';
        if (!is_string($token) || !$this->session->validateCsrfToken($token)) {
            $this->refuseEdit($shipId, 'ship', 'Ship', ['The form could not be verified: it had expired, was opened in another tab after a sign-in, or was too large. Reload the page and save again']);
        }
        if (!$this->shipModel->find($shipId)) {
            $this->editTargetGone($shipId, 'Ship');
        }

        try {
            $result = (new ShipEditor($this->shipModel->getDb(), $this->config))->apply($shipId, $_POST);
        } catch (\PDOException $e) {
            error_log('BNT admin edit: ship ' . $shipId . ' not saved: ' . $e->getMessage());
            $result = ['success' => false, 'changed' => [], 'errors' => ['The database refused the change (error ' . $e->getCode() . '; see the PHP error log)']];
        }
        if (!$result['success']) {
            $this->refuseEdit($shipId, 'ship', 'Ship', $result['errors']);
        }
        $this->session->remove('admin_edit_input');
        $count = count($result['changed']);
        if ($count === 0) {
            $this->session->set('message', 'Ship unchanged: the values are the same as the ones already saved.');
        } else {
            self::auditLog($shipId, 'ship', $result['changed']);
            $this->session->set('message', sprintf('Ship saved (%d field%s changed)', $count, $count === 1 ? '' : 's'));
        }
        // No #ship anchor: the message is at the top of the page, and the anchor would scroll it out of sight.
        header("Location: /admin/players/$shipId/edit");
        exit;
    }

    /**
     * Clear a ship's component damage (issue #140): one component when `component` is given, otherwise all of it. The
     * levels come back at once, free; the change goes to the admin log.
     */
    public function clearDamage(int $shipId): void
    {
        $this->requireAuthForEdit($shipId, 'ship', 'Ship');

        $token = $_POST['csrf_token'] ?? '';
        if (!is_string($token) || !$this->session->validateCsrfToken($token)) {
            $this->refuseEdit($shipId, 'ship', 'Ship', ['The form could not be verified: it had expired, was opened in another tab after a sign-in, or was too large. Reload the page and clear the damage again']);
        }
        if (!$this->shipModel->find($shipId)) {
            $this->editTargetGone($shipId, 'Ship');
        }
        $damage = new \BNT\Services\ComponentDamage($this->shipModel->getDb());
        $component = is_string($_POST['component'] ?? null) ? trim($_POST['component']) : '';
        $before = $damage->forShip($shipId);
        if ($component !== '' && !in_array($component, \BNT\Models\Ship::COMPONENTS, true)) {
            $this->refuseEdit($shipId, 'ship', 'Ship', ['Component damage: unknown component']);
        }
        $changed = [];
        if ($component === '') {
            $damage->clear($shipId);
            foreach ($before as $name => $levels) {
                $changed["damage $name"] = [$levels, 0];
            }
        } elseif (isset($before[$component])) {
            $damage->repair($shipId, $component);
            $changed["damage $component"] = [$before[$component], 0];
        }
        if ($changed) {
            self::auditLog($shipId, 'ship', $changed);
            $this->session->set('message', sprintf('Cleared the damage on %d component%s', count($changed), count($changed) === 1 ? '' : 's'));
        } else {
            $this->session->set('message', 'No damage to clear.');
        }
        header("Location: /admin/players/$shipId/edit");
        exit;
    }

    /**
     * Delete player
     */
    public function deletePlayer(int $shipId): void
    {
        $this->adminAuth->requireAuth();

        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /admin/players');
            exit;
        }

        // Get player info
        $player = $this->shipModel->find($shipId);

        // Remove from team
        if ($player && $player['team'] != 0) {
            $this->teamModel->removeMember($shipId);
        }

        // Delete player
        $this->shipModel->delete($shipId);

        $this->session->set('message', "Player '{$player['character_name']}' deleted");
        header('Location: /admin/players');
        exit;
    }

    /** Planets shown per page on Admin -> Planets. */
    private const PLANETS_PER_PAGE = 50;

    /**
     * Admin -> Planets (issue #216): every planet, searchable by name, owner or sector number, a page at a time.
     */
    public function planets(): void
    {
        $this->adminAuth->requireAuth();

        $search = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
        $where = '';
        $params = [];
        if ($search !== '') {
            $where = ' WHERE (p.planet_name ILIKE :q OR s.character_name ILIKE :q';
            $params['q'] = '%' . addcslashes($search, '%_\\') . '%';
            if (preg_match('/^\d{1,9}$/', $search)) {
                $where .= ' OR p.sector_id = :sec';
                $params['sec'] = (int)$search;
            }
            $where .= ')';
        }
        // Sorted by a clicked column header (issue #283), across every page.
        $sort = TableSort::fromQuery($_GET, [
            'id' => 'p.planet_id', 'name' => 'lower(p.planet_name)', 'sector' => 'p.sector_id', 'owner' => 'lower(s.character_name)',
            'colonists' => 'p.colonists', 'base' => 'p.base',
        ], 'id', 'asc', 'p.planet_id');
        $db = $this->planetModel->getDb();
        $from = ' FROM planets p LEFT JOIN ships s ON s.ship_id = p.owner' . $where;
        $total = (int)($db->fetchOne('SELECT COUNT(*) AS c' . $from, $params)['c'] ?? 0);
        $pages = max(1, (int)ceil($total / self::PLANETS_PER_PAGE));
        $page = min($pages, max(1, (int)($_GET['page'] ?? 1)));
        $planets = $db->fetchAll(
            'SELECT p.planet_id, p.planet_name, p.sector_id, p.owner, p.colonists, p.base, s.character_name AS owner_name, s.is_npc AS owner_is_npc'
            . $from . ' ' . $sort->orderBy() . ' LIMIT ' . self::PLANETS_PER_PAGE . ' OFFSET ' . (($page - 1) * self::PLANETS_PER_PAGE),
            $params
        );

        $session = $this->session;
        $config = $this->config;
        $title = 'Manage Planets - Admin - BlackNova Traders';
        $showHeader = false;

        ob_start();
        include __DIR__ . '/../Views/admin_planets.php';
        echo ob_get_clean();
    }

    /** Edit planet: the form, filled with what was typed if the last save was refused. */
    public function editPlanet(int $planetId): void
    {
        $this->adminAuth->requireAuth();

        $editor = new PlanetEditor($this->planetModel->getDb(), $this->config, $this->independence);
        $planet = $editor->find($planetId);
        if (!$planet) {
            $this->session->set('error', 'Planet not found');
            header('Location: /admin/planets');
            exit;
        }

        $old = [];
        $kept = $this->session->get('admin_planet_input');
        $this->session->remove('admin_planet_input');
        if (is_array($kept) && (int)($kept['planet_id'] ?? 0) === $planetId) {
            $old = (array)$kept['values'];
        }
        $owners = $editor->owners(isset($planet['owner']) ? (int)$planet['owner'] : null);
        $readOnly = $editor->readOnly($planet);
        $restless = $editor->restless($planet);
        $market = $editor->marketForm($planet);   // the Market box (issue #158)

        $session = $this->session;
        $config = $this->config;
        $title = 'Edit Planet - Admin - BlackNova Traders';
        $showHeader = false;

        ob_start();
        include __DIR__ . '/../Views/admin_planet_edit.php';
        echo ob_get_clean();
    }

    /** Keep the posted text fields in the session so the edit page can fill the form with them again. */
    private function keepPlanetInput(int $planetId): void
    {
        $values = [];
        foreach ($_POST as $key => $value) {
            if ($key !== 'csrf_token' && is_string($value)) {
                $values[(string)$key] = mb_substr($value, 0, 200);
            }
        }
        $this->session->set('admin_planet_input', ['planet_id' => $planetId, 'values' => $values]);
    }

    /** Refuse a planet save: say what was not saved and why, keep what was typed, and go back to the edit page. */
    private function refusePlanet(int $planetId, array $reasons): never
    {
        $this->keepPlanetInput($planetId);
        $this->session->set('error', 'Planet not saved. ' . implode('. ', $reasons) . '. Nothing was changed, and what you typed is still in the form.');
        header("Location: /admin/planets/$planetId/edit");
        exit;
    }

    /** Save the planet form (issue #216); every refusal says why and keeps what was typed. */
    public function updatePlanet(int $planetId): void
    {
        if (!$this->adminAuth->isAuthenticated()) {
            $this->keepPlanetInput($planetId);
            $this->session->set('error', 'Planet not saved. Your admin session has ended. Sign in again and open the planet; what you typed will still be in the form.');
        }
        $this->adminAuth->requireAuth();

        $token = $_POST['csrf_token'] ?? '';
        if (!is_string($token) || !$this->session->validateCsrfToken($token)) {
            $this->refusePlanet($planetId, ['The form could not be verified: it had expired, was opened in another tab after a sign-in, or was too large. Reload the page and save again']);
        }

        try {
            $result = (new PlanetEditor($this->planetModel->getDb(), $this->config, $this->independence))->apply($planetId, $_POST);
        } catch (\PDOException $e) {
            error_log('BNT admin edit: planet ' . $planetId . ' not saved: ' . $e->getMessage());
            $result = ['success' => false, 'changed' => [], 'errors' => ['The database refused the change (error ' . $e->getCode() . '; see the PHP error log)']];
        }
        if (!$result['success']) {
            if ($result['errors'] === ['Planet not found']) {
                $this->session->set('error', "Planet not saved. Planet $planetId no longer exists (it may have been deleted).");
                header('Location: /admin/planets');
                exit;
            }
            $this->refusePlanet($planetId, $result['errors']);
        }
        $this->session->remove('admin_planet_input');
        $count = count($result['changed']);
        if ($count === 0) {
            $this->session->set('message', 'Planet unchanged: the values are the same as the ones already saved.');
        } else {
            self::auditLog($planetId, 'planet', $result['changed']);
            $this->session->set('message', sprintf('Planet saved (%d field%s changed)', $count, $count === 1 ? '' : 's'));
        }
        header("Location: /admin/planets/$planetId/edit");
        exit;
    }

    /**
     * Manage teams
     */
    public function teams(): void
    {
        $this->adminAuth->requireAuth();

        $teams = $this->teamModel->getAll();

        $session = $this->session;
        $config = $this->config;
        $title = 'Manage Teams - Admin - BlackNova Traders';
        $showHeader = false;

        ob_start();
        include __DIR__ . '/../Views/admin_teams.php';
        echo ob_get_clean();
    }

    /**
     * Delete team
     */
    public function deleteTeam(int $teamId): void
    {
        $this->adminAuth->requireAuth();

        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /admin/teams');
            exit;
        }

        $team = $this->teamModel->find($teamId);
        $this->teamModel->delete($teamId);

        $this->session->set('message', "Team '{$team['team_name']}' deleted");
        header('Location: /admin/teams');
        exit;
    }

    /**
     * Universe management - List all sectors
     */
    public function universe(): void
    {
        $this->adminAuth->requireAuth();

        $search = trim($_GET['search'] ?? '');
        
        // Handle search
        if (!empty($search)) {
            $sectors = $this->universeModel->getDb()->fetchAll(
                'SELECT u.*,
                        (SELECT COUNT(*) FROM planets WHERE sector_id = u.sector_id) as planet_count
                 FROM universe u
                 WHERE u.sector_id::text LIKE :search OR u.sector_name ILIKE :search
                 ORDER BY u.sector_id
                 LIMIT 100',
                ['search' => "%$search%"]
            );
            $sectorCount = count($sectors);
            $totalPages = 1;
            $page = 1;
        } else {
            // Get sector count
            $sectorCount = $this->universeModel->getDb()->fetchOne('SELECT COUNT(*) as count FROM universe')['count'];

            // Pagination
            $page = max(1, (int)($_GET['page'] ?? 1));
            $perPage = 50;
            $offset = ($page - 1) * $perPage;
            $totalPages = (int)ceil($sectorCount / $perPage);

            // Get sectors with planet counts
            $sectors = $this->universeModel->getDb()->fetchAll(
                'SELECT u.*,
                        (SELECT COUNT(*) FROM planets WHERE sector_id = u.sector_id) as planet_count
                 FROM universe u
                 ORDER BY u.sector_id
                 LIMIT :limit OFFSET :offset',
                ['limit' => $perPage, 'offset' => $offset]
            );
        }

        $universeStatus = $this->universeGenerator()->status();
        $session = $this->session;
        $config = $this->config;
        $title = 'Universe Management - Admin - BlackNova Traders';
        $showHeader = false;

        ob_start();
        include __DIR__ . '/../Views/admin_universe.php';
        echo ob_get_clean();
    }

    /**
     * View/edit individual sector
     */
    public function viewSector(int $sectorId): void
    {
        $this->adminAuth->requireAuth();

        $sector = $this->universeModel->getSector($sectorId);
        if (!$sector) {
            $this->session->set('error', 'Sector not found');
            header('Location: /admin/universe');
            exit;
        }

        // Get planets in this sector
        $planets = $this->planetModel->getPlanetsInSector($sectorId);
        $planetCount = count($planets);

        // Get linked sectors
        $linkedSectors = $this->universeModel->getLinkedSectors($sectorId);

        $session = $this->session;
        $config = $this->config;
        $smugglingEnabled = (bool)$this->universeGenerator()->status()['smuggling_enabled'];
        $title = 'Edit Sector - Admin - BlackNova Traders';
        $showHeader = false;

        ob_start();
        include __DIR__ . '/../Views/admin_sector_edit.php';
        echo ob_get_clean();
    }

    /**
     * Update sector
     */
    public function updateSector(int $sectorId): void
    {
        $this->adminAuth->requireAuth();

        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /admin/universe');
            exit;
        }

        $sector = $this->universeModel->getSector($sectorId);
        if (!$sector) {
            $this->session->set('error', 'Sector not found');
            header('Location: /admin/universe');
            exit;
        }

        // Validate port type
        $portType = $_POST['port_type'] ?? 'none';
        $validPortTypes = ['none', 'ore', 'organics', 'goods', 'energy', 'special'];
        if (!in_array($portType, $validPortTypes)) {
            $portType = 'none';
        }

        // Handle boolean properly for PostgreSQL
        $isStarbase = false;
        if (isset($_POST['is_starbase'])) {
            $isStarbase = ($_POST['is_starbase'] === '1' || $_POST['is_starbase'] === true || $_POST['is_starbase'] === 'true');
        }

        $updates = [
            'sector_name' => trim($_POST['sector_name'] ?? ''),
            'port_type' => $portType,
            'beacon' => trim($_POST['beacon'] ?? ''),
            'is_starbase' => $isStarbase,
            'zone_id' => max(1, (int)($_POST['zone_id'] ?? 1)),
        ];

        // Only update port inventory if there's a port
        if ($portType !== 'none') {
            $updates['port_ore'] = max(0, (int)($_POST['port_ore'] ?? 0));
            $updates['port_organics'] = max(0, (int)($_POST['port_organics'] ?? 0));
            $updates['port_goods'] = max(0, (int)($_POST['port_goods'] ?? 0));
            $updates['port_energy'] = max(0, (int)($_POST['port_energy'] ?? 0));
            $updates['port_colonists'] = max(0, (int)($_POST['port_colonists'] ?? 0));
        } else {
            // Clear port inventory when port type is 'none'
            $updates['port_ore'] = 0;
            $updates['port_organics'] = 0;
            $updates['port_goods'] = 0;
            $updates['port_energy'] = 0;
            $updates['port_colonists'] = 0;
        }

        // Contraband black market (only when the contraband migration has been applied)
        if (array_key_exists('is_blackmarket', $sector)) {
            $blackMarket = ($_POST['is_blackmarket'] ?? '') === '1';
            if ($blackMarket) {
                $zone = $this->universeModel->getDb()->fetchOne(
                    'SELECT COALESCE(is_federation, FALSE) AS fed FROM zones WHERE zone_id = :z',
                    ['z' => $updates['zone_id']]
                );
                if ($isStarbase || ($zone && $zone['fed'])) {
                    $this->session->set('error', 'A black market cannot be a starbase or in a Federation zone');
                    header("Location: /admin/universe/sector/$sectorId");
                    exit;
                }
                if ($portType === 'none') {
                    $updates['port_type'] = 'special';   // lets the port page open; ordinary trade stays closed
                }
            }
            $updates['is_blackmarket'] = $blackMarket;
            $updates['port_contraband'] = $blackMarket
                ? min((int)($this->config['contraband']['stock_limit'] ?? 200), max(0, (int)($_POST['port_contraband'] ?? 0)))
                : 0;
        }

        try {
            $this->universeModel->update($sectorId, $updates);
            $this->session->set('message', "Sector $sectorId saved");
        } catch (\Exception $e) {
            $this->session->set('error', 'Failed to update sector: ' . $e->getMessage());
            error_log('Sector update error: ' . $e->getMessage());
        }

        header('Location: /admin/universe/sector/' . $sectorId);
        exit;
    }

    /**
     * What creating or removing a sector link starts with: an admin, a valid CSRF token, an existing source sector and
     * a target sector other than the source. Each failed check sends the admin back with a message.
     *
     * @param string $sameSectorError Shown when the target is the source sector itself
     * @return int The target sector number
     */
    private function linkTarget(int $sectorId, string $sameSectorError): int
    {
        $this->adminAuth->requireAuth();

        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /admin/universe/sector/' . $sectorId);
            exit;
        }

        $sector = $this->universeModel->getSector($sectorId);
        if (!$sector) {
            $this->session->set('error', 'Source sector not found');
            header('Location: /admin/universe');
            exit;
        }

        $targetSectorId = max(1, (int)($_POST['target_sector'] ?? 0));

        if ($targetSectorId === $sectorId) {
            $this->session->set('error', $sameSectorError);
            header('Location: /admin/universe/sector/' . $sectorId);
            exit;
        }

        return $targetSectorId;
    }

    /**
     * Create navigation link between sectors
     */
    public function createLink(int $sectorId): void
    {
        $targetSectorId = $this->linkTarget($sectorId, 'Cannot link a sector to itself');

        $targetSector = $this->universeModel->getSector($targetSectorId);
        if (!$targetSector) {
            $this->session->set('error', "Target sector $targetSectorId not found");
            header('Location: /admin/universe/sector/' . $sectorId);
            exit;
        }

        // Check if link already exists
        if ($this->universeModel->isLinked($sectorId, $targetSectorId)) {
            $this->session->set('error', "Link already exists between Sector $sectorId and Sector $targetSectorId");
            header('Location: /admin/universe/sector/' . $sectorId);
            exit;
        }

        // Create bidirectional link
        $this->universeModel->createLink($sectorId, $targetSectorId);
        $this->session->set('message', "Link created between Sector $sectorId and Sector $targetSectorId");

        header('Location: /admin/universe/sector/' . $sectorId);
        exit;
    }

    /**
     * Delete navigation link between sectors
     */
    public function deleteLink(int $sectorId): void
    {
        $targetSectorId = $this->linkTarget($sectorId, 'Invalid target sector');

        // Check if link exists
        if (!$this->universeModel->isLinked($sectorId, $targetSectorId)) {
            $this->session->set('error', "Link does not exist between Sector $sectorId and Sector $targetSectorId");
            header('Location: /admin/universe/sector/' . $sectorId);
            exit;
        }

        // Delete bidirectional link
        $this->universeModel->deleteLink($sectorId, $targetSectorId);
        $this->session->set('message', "Link removed between Sector $sectorId and Sector $targetSectorId");

        header('Location: /admin/universe/sector/' . $sectorId);
        exit;
    }

    /**
     * Create planet in sector
     */
    public function createPlanet(int $sectorId): void
    {
        $this->adminAuth->requireAuth();

        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /admin/universe/sector/' . $sectorId);
            exit;
        }

        $sector = $this->universeModel->getSector($sectorId);
        if (!$sector) {
            $this->session->set('error', 'Sector not found');
            header('Location: /admin/universe');
            exit;
        }

        if ($sectorId === 1) {
            $this->session->set('error', 'Planets cannot be placed in Sector 1');
            header('Location: /admin/universe/sector/' . $sectorId);
            exit;
        }

        $planetName = trim($_POST['planet_name'] ?? '');
        if (empty($planetName)) {
            $this->session->set('error', 'Planet name is required');
            header('Location: /admin/universe/sector/' . $sectorId);
            exit;
        }

        // Create planet
        $planetId = $this->planetModel->createPlanet($planetName, $sectorId, 0);
        $this->session->set('message', "Planet '$planetName' created in Sector $sectorId");

        header('Location: /admin/universe/sector/' . $sectorId);
        exit;
    }

    /**
     * Delete planet (only if not owned by a player)
     */
    public function deletePlanet(int $sectorId, int $planetId): void
    {
        $this->adminAuth->requireAuth();

        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /admin/universe/sector/' . $sectorId);
            exit;
        }

        $planet = $this->planetModel->find($planetId);
        if (!$planet) {
            $this->session->set('error', 'Planet not found');
            header('Location: /admin/universe/sector/' . $sectorId);
            exit;
        }

        if ($planet['sector_id'] != $sectorId) {
            $this->session->set('error', 'Planet does not belong to this sector');
            header('Location: /admin/universe/sector/' . $sectorId);
            exit;
        }

        // Check if planet is owned by a player
        if ($planet['owner'] != 0) {
            $owner = $this->shipModel->find($planet['owner']);
            $ownerName = $owner ? $owner['character_name'] : 'Unknown';
            $this->session->set('error', "Cannot delete planet owned by player: $ownerName");
            header('Location: /admin/universe/sector/' . $sectorId);
            exit;
        }

        // Delete planet
        $this->planetModel->delete($planetId);
        $this->session->set('message', "Planet '{$planet['planet_name']}' deleted");

        header('Location: /admin/universe/sector/' . $sectorId);
        exit;
    }

    /**
     * Regenerate universe
     */
    public function regenerateUniverse(): void
    {
        $this->adminAuth->requireAuth();

        $token = $_POST['csrf_token'] ?? '';
        if (!$this->session->validateCsrfToken($token)) {
            $this->session->set('error', 'That page had expired. Reload it and try again.');
            header('Location: /admin/universe');
            exit;
        }

        if (!$this->adminAuth->verifyPassword((string)($_POST['admin_password'] ?? ''))) {
            $this->universeResult(['success' => false, 'error' => 'Wrong admin password: the universe was not reset']);
        }
        if (trim((string)($_POST['confirm'] ?? '')) !== 'RESET') {
            $this->universeResult(['success' => false, 'error' => 'Type RESET to confirm: the universe was not reset']);
        }
        @set_time_limit(300);
        $this->universeResult($this->universeGenerator()->reset(
            (string)($_POST['mode'] ?? ''), (int)($_POST['sectors'] ?? 0), (int)($_POST['planets'] ?? 0), (string)($_POST['layout'] ?? 'random_web'),
            (array)($_POST['modifiers'] ?? []), $this->roundChoice()
        ));
    }

    /** Create the universe in an empty database (fresh install, no terminal needed). */
    public function createUniverse(): void
    {
        $this->adminAuth->requireAuth();
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '')) {
            $this->universeResult(['success' => false, 'error' => 'That page had expired. Reload it and try again.']);
        }
        @set_time_limit(300);
        $this->universeResult($this->universeGenerator()->create((int)($_POST['sectors'] ?? 0), (int)($_POST['planets'] ?? 0),
            (string)($_POST['layout'] ?? 'random_web'), (array)($_POST['modifiers'] ?? []), $this->roundChoice()));
    }

    /** POST /admin/universe/end-round: close the round now; the highest team score wins. */
    public function endRound(): void
    {
        $this->adminAuth->requireAuth();
        if (!$this->session->validateCsrfToken($_POST['csrf_token'] ?? '')) {
            $this->universeResult(['success' => false, 'error' => 'That page had expired. Reload it and try again.']);
        }
        if (!$this->adminAuth->verifyPassword((string)($_POST['admin_password'] ?? ''))) {
            $this->universeResult(['success' => false, 'error' => 'Wrong admin password: the round was not ended']);
        }
        $this->universeResult(\BNT\Core\Services::create($this->config, $this->universeModel->getDb())['winConditions']->endNow());
    }

    /** The game mode (or its chosen variant) and its settings from the Create / Reset form (only that one's fields count). */
    private function roundChoice(): array
    {
        $mode = (string)($_POST['game_mode'] ?? \BNT\Services\GameRules::DEFAULT_MODE);
        $mode = \BNT\Services\GameRules::resolve($mode, isset($_POST['game_variant'][$mode]) ? (string)$_POST['game_variant'][$mode] : null);
        return ['mode' => $mode, 'settings' => (array)($_POST['round'][$mode] ?? [])];
    }

    private ?\BNT\Services\UniverseGenerator $generator = null;

    public function setUniverseGenerator(\BNT\Services\UniverseGenerator $generator): void
    {
        $this->generator = $generator;
    }

    private function universeGenerator(): \BNT\Services\UniverseGenerator
    {
        return $this->generator ??= \BNT\Core\Services::create($this->config, $this->universeModel->getDb())['universeGenerator'];
    }

    private function universeResult(array $result): never
    {
        $this->session->set($result['success'] ? 'message' : 'error', $result['success'] ? $result['message'] : $result['error']);
        header('Location: /admin/universe');
        exit;
    }

    /**
     * System logs
     */
    public function logs(): void
    {
        $this->adminAuth->requireAuth();

        // Get recent combat logs
        $combatLogs = $this->shipModel->getDb()->fetchAll(
            'SELECT l.*, s.character_name
             FROM logs l
             JOIN ships s ON l.ship_id = s.ship_id
             WHERE l.log_type IN (3, 7, 13)
             ORDER BY l.log_id DESC
             LIMIT 50'
        );

        $session = $this->session;
        $config = $this->config;
        $title = 'Logs - Admin - BlackNova Traders';
        $showHeader = false;

        ob_start();
        include __DIR__ . '/../Views/admin_logs.php';
        echo ob_get_clean();
    }

    /**
     * Database statistics
     */
    public function statistics(): void
    {
        $this->adminAuth->requireAuth();

        // Gather comprehensive statistics
        $stats = [
            'players' => [
                'total' => $this->shipModel->getDb()->fetchOne('SELECT COUNT(*) as count FROM ships')['count'],
                'active_today' => $this->shipModel->getDb()->fetchOne(
                    "SELECT COUNT(*) as count FROM ships WHERE last_login > NOW() - INTERVAL '1 day'"
                )['count'],
                'active_week' => $this->shipModel->getDb()->fetchOne(
                    "SELECT COUNT(*) as count FROM ships WHERE last_login > NOW() - INTERVAL '7 days'"
                )['count'],
                'destroyed' => $this->shipModel->getDb()->fetchOne('SELECT COUNT(*) as count FROM ships WHERE ship_destroyed = true')['count'],
            ],
            'economy' => [
                'total_credits' => (int)($this->shipModel->getDb()->fetchOne('SELECT SUM(credits) as total FROM ships')['total'] ?? 0),
                'avg_credits' => round((float)($this->shipModel->getDb()->fetchOne('SELECT AVG(credits) as avg FROM ships')['avg'] ?? 0)),
                'richest' => (int)($this->shipModel->getDb()->fetchOne('SELECT MAX(credits) as max FROM ships')['max'] ?? 0),
            ],
            'military' => [
                'total_fighters' => (int)($this->shipModel->getDb()->fetchOne('SELECT SUM(ship_fighters) as total FROM ships')['total'] ?? 0),
                'total_defenses' => (int)($this->shipModel->getDb()->fetchOne('SELECT SUM(quantity) as total FROM sector_defence')['total'] ?? 0),
            ],
            'planets' => [
                'total' => $this->planetModel->getDb()->fetchOne('SELECT COUNT(*) as count FROM planets')['count'],
                'claimed' => $this->planetModel->getDb()->fetchOne('SELECT COUNT(*) as count FROM planets WHERE owner != 0')['count'],
                'with_bases' => $this->planetModel->getDb()->fetchOne('SELECT COUNT(*) as count FROM planets WHERE base = true')['count'],
            ],
            'teams' => [
                'total' => $this->teamModel->getDb()->fetchOne('SELECT COUNT(*) as count FROM teams')['count'],
                'avg_members' => round((float)($this->teamModel->getDb()->fetchOne(
                    'SELECT AVG(member_count) as avg FROM (SELECT COUNT(*) as member_count FROM ships WHERE team != 0 GROUP BY team) as t'
                )['avg'] ?? 0), 1),
            ],
        ];

        // Top players
        $topPlayers = $this->shipModel->getDb()->fetchAll(
            'SELECT character_name, score, credits, ship_fighters
             FROM ships
             WHERE ship_destroyed = false
             ORDER BY score DESC
             LIMIT 10'
        );

        $session = $this->session;
        $config = $this->config;
        $title = 'Statistics - Admin - BlackNova Traders';
        $showHeader = false;

        ob_start();
        include __DIR__ . '/../Views/admin_statistics.php';
        echo ob_get_clean();
    }
}
