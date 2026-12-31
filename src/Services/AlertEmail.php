<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Player alerts by email (issue #317). The alerts themselves are the Courier's inbox messages (PlayerAlerts) and stay
 * exactly as they were. On top of that, a captain can tick "Email me alerts while I'm away" on the Status page.
 *
 * Away means no page load for alerts.email_away_minutes (ships.last_login, which every page and API call refreshes). When an
 * alert is created for an opted-in captain who is away, PlayerAlerts marks its message (messages.alert_email_due). An alert
 * that comes in while the captain is active is never marked, so it stays in the inbox only.
 *
 * The scheduler task send() then mails each away captain the marked alerts that are still unread, in one plain-text email,
 * and clears the marks. A captain gets at most one email every alerts.email_min_gap_minutes (ships.alert_emailed_at), and
 * nothing at all without an address, on a banned account, while the mail driver is 'none', or while the admin switch
 * (alerts.email_enabled) is off. The game does not check email addresses, so there is no "verified" state to wait for.
 *
 * Every piece needs the database update add_alert_email. Until it is applied this class does nothing and says so.
 */
final class AlertEmail
{
    public const DEFAULT_AWAY_MINUTES = 15;
    public const DEFAULT_MIN_GAP_MINUTES = 60;
    /** Players mailed in one scheduler run (a stuck mail server must not hold a run for long). */
    public const BATCH = 50;
    /** Alert lines in one email; the rest are counted. */
    public const MAX_LINES = 25;

    /** @param ?\Closure(): string $baseUrl the game's public address (PasswordResetService::baseUrl) */
    public function __construct(private Database $db, private array $config, private Mailer $mailer, private ?\Closure $baseUrl = null) {}

    // ------------------------------------------------------------------ settings

    public function switchedOn(): bool
    {
        return (bool)($this->config['alerts']['email_enabled'] ?? true);
    }

    public function awayMinutes(): int
    {
        return max(1, min(1440, (int)($this->config['alerts']['email_away_minutes'] ?? self::DEFAULT_AWAY_MINUTES)));
    }

    public function minGapMinutes(): int
    {
        return max(5, min(10080, (int)($this->config['alerts']['email_min_gap_minutes'] ?? self::DEFAULT_MIN_GAP_MINUTES)));
    }

    /** Can this server send alert emails at all? The admin switch is on and the mail driver is not 'none'. */
    public function available(): bool
    {
        return $this->switchedOn() && $this->mailer->enabled();
    }

    /** Has the database update add_alert_email been applied? */
    public function ready(): bool
    {
        return $this->db->hasColumn('ships', 'alert_email')
            && $this->db->hasColumn('ships', 'alert_emailed_at')
            && $this->db->hasColumn('messages', 'alert_email_due');
    }

    // ------------------------------------------------------------------ the captain's choice

    public static function wanted(array $ship): bool
    {
        return !empty($ship['alert_email']);
    }

    /** Turn the emails on or off for a ship. False when the database update has not been applied yet. */
    public function setWanted(int $shipId, bool $on): bool
    {
        if (!$this->ready()) {
            return false;
        }
        $this->db->execute('UPDATE ships SET alert_email = :on WHERE ship_id = :id', ['on' => $on ? 'true' : 'false', 'id' => $shipId]);
        return true;
    }

    // ------------------------------------------------------------------ marking alerts

    /** Is this player an opted-in human who is away right now, on a server that can send the email? */
    public function wantsAlert(int $shipId): bool
    {
        if (!$this->available() || !$this->ready()) {
            return false;
        }
        return $this->db->fetchOne(
            'SELECT 1 AS yes FROM ships
             WHERE ship_id = :id AND alert_email = TRUE AND is_npc = FALSE AND email <> \'\'
               AND (last_login IS NULL OR last_login < now() - make_interval(mins => CAST(:away AS INTEGER)))',
            ['id' => $shipId, 'away' => $this->awayMinutes()]
        ) !== null;
    }

    /** Mark an alert message as waiting for the next email. */
    public function mark(int $messageId): void
    {
        $this->db->execute('UPDATE messages SET alert_email_due = TRUE WHERE message_id = :id', ['id' => $messageId]);
    }

    // ------------------------------------------------------------------ the scheduler task

    /** Scheduler task: send the waiting alerts. */
    public function send(): string
    {
        if (!$this->available()) {
            return 'Alert emails are off';
        }
        if (!$this->ready()) {
            return 'Alert emails need the add_alert_email database update (Admin -> Database)';
        }
        $sent = 0;
        foreach ($this->candidates() as $ship) {
            $result = $this->sendTo($ship);
            if ($result === null) {
                return "Alert emails sent: $sent (the mail server did not take the next one; trying again later)";
            }
            $sent += $result ? 1 : 0;
        }
        return "Alert emails sent: $sent";
    }

    /** @return list<array<string, mixed>> */
    private function candidates(): array
    {
        // A ban on a retired ship (its captain started over, issue #328) covers the account's live ship too.
        $account = ShipAccount::available($this->db)
            ? 'b.ship_id IN (WITH RECURSIVE a(ship_id) AS (SELECT s.ship_id UNION SELECT r.ship_id FROM ships r JOIN a ON r.replaced_by = a.ship_id) SELECT ship_id FROM a)'
            : 'b.ship_id = s.ship_id';
        $banned = $this->db->hasTable('bans')
            ? ' AND NOT EXISTS (SELECT 1 FROM bans b WHERE ' . $account . ' AND b.lifted_at IS NULL AND (b.expires_at IS NULL OR b.expires_at > now()))'
            : '';
        return $this->db->fetchAll(
            'SELECT s.ship_id FROM ships s
             WHERE s.alert_email = TRUE AND s.is_npc = FALSE AND s.email <> \'\'
               AND (s.last_login IS NULL OR s.last_login < now() - make_interval(mins => CAST(:away AS INTEGER)))
               AND (s.alert_emailed_at IS NULL OR s.alert_emailed_at <= now() - make_interval(mins => CAST(:gap AS INTEGER)))
               AND EXISTS (SELECT 1 FROM messages m WHERE m.to_id = s.ship_id AND m.alert_email_due = TRUE AND m.read = FALSE' . $this->notDeleted('m') . ')'
            . $banned . ' ORDER BY s.ship_id LIMIT ' . self::BATCH,
            ['away' => $this->awayMinutes(), 'gap' => $this->minGapMinutes()]
        );
    }

    private function notDeleted(string $alias): string
    {
        return $this->db->hasColumn('messages', 'deleted_by_recipient') ? " AND $alias.deleted_by_recipient = FALSE" : '';
    }

    /**
     * Mail one captain. True when an email went out, false when there was nothing to send after all, null when the mail
     * server refused it (the alerts stay marked for the next run).
     */
    private function sendTo(array $candidate): ?bool
    {
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        try {
            if ($own) {
                $pdo->beginTransaction();
            }
            // The ship row stays locked until the email is out and recorded, so two runs at once cannot both send.
            $ship = $this->db->fetchOne(
                'SELECT ship_id, character_name, ship_name, email FROM ships
                 WHERE ship_id = :id AND alert_email = TRUE AND email <> \'\'
                   AND (last_login IS NULL OR last_login < now() - make_interval(mins => CAST(:away AS INTEGER)))
                   AND (alert_emailed_at IS NULL OR alert_emailed_at <= now() - make_interval(mins => CAST(:gap AS INTEGER)))
                 FOR UPDATE',
                ['id' => (int)$candidate['ship_id'], 'away' => $this->awayMinutes(), 'gap' => $this->minGapMinutes()]
            );
            $alerts = $ship ? $this->db->fetchAll(
                'SELECT message_id, subject, message FROM messages
                 WHERE to_id = :id AND alert_email_due = TRUE AND read = FALSE' . $this->notDeleted('messages') . '
                 ORDER BY sent_at, message_id',
                ['id' => (int)$ship['ship_id']]
            ) : [];
            if (!$ship || $alerts === []) {
                $own && $pdo->rollBack();
                return false;
            }
            if (!$this->mailer->send((string)$ship['email'], self::subject($alerts), $this->body($ship, $alerts))) {
                $own && $pdo->rollBack();
                return null;
            }
            // Everything marked for this player is settled, including alerts that were read or deleted before the email.
            $this->db->execute('UPDATE messages SET alert_email_due = FALSE WHERE to_id = :id AND alert_email_due = TRUE', ['id' => (int)$ship['ship_id']]);
            $this->db->execute('UPDATE ships SET alert_emailed_at = now() WHERE ship_id = :id', ['id' => (int)$ship['ship_id']]);
            if ($own) {
                $pdo->commit();
            }
            return true;
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('AlertEmail: ' . $e->getMessage());
            return null;
        }
    }

    // ------------------------------------------------------------------ the email

    /** @param list<array{subject: string, message: string}> $alerts */
    public static function subject(array $alerts): string
    {
        return count($alerts) === 1
            ? trim((string)$alerts[0]['subject'])
            : count($alerts) . ' alerts while you were away';
    }

    /** @param list<array{subject: string, message: string}> $alerts */
    public function body(array $ship, array $alerts): string
    {
        $name = trim((string)($ship['ship_name'] ?? ''));
        $name = $name !== '' ? $name : trim((string)$ship['character_name']);
        $lines = ["Hello, captain of the $name.", '', 'This happened while you were away:', ''];
        foreach (array_slice($alerts, 0, self::MAX_LINES) as $a) {
            // A bundled alert is a summary, a blank line and one line per name: the summary says it all.
            $lines[] = '- ' . trim((string)explode("\n\n", (string)$a['message'], 2)[0]);
        }
        if (count($alerts) > self::MAX_LINES) {
            $lines[] = '...and ' . (count($alerts) - self::MAX_LINES) . ' more, waiting in your inbox.';
        }
        $lines[] = '';
        $url = $this->gameUrl();
        if ($url !== '') {
            $lines[] = "Back to the game: $url";
            $lines[] = '';
        }
        $lines[] = 'You get these emails because you asked for them. To stop them, untick "Email me alerts while I\'m away" under Alert emails on your Status page.';
        return implode("\n", $lines) . "\n";
    }

    /** The game's public address, or '' when it is not known (a link made from the host of whatever request ran the task is not trusted). */
    private function gameUrl(): string
    {
        if ($this->baseUrl === null || (string)($this->config['app_url'] ?? '') === '') {
            return '';
        }
        return rtrim(($this->baseUrl)(), '/') . '/';
    }
}
