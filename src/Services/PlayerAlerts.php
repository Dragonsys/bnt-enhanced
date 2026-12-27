<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Messages that tell a player what others did to them (issue #276): their ship was attacked, a planet of theirs was
 * attacked, captured or scanned, a bounty was placed on them, or a ship bought goods at the market of one of their
 * planets (issue #158). They go out as inbox messages from the Courier, the
 * same way as the other system notices (PressService::notify), and each kind can be switched off in Admin -> Settings.
 *
 * Every message names who did it, as the Attack Logs do. The one exception is an anonymous bounty, which gives the
 * amount and never the placer.
 *
 * Repeats are bundled. When the same kind of event happens again to the same player (for planets, to the same planet)
 * while the earlier message is still unread and no more than alerts.bundle_minutes old, that message is rewritten with
 * the new count and names instead of a new one being sent. A message that was read, or is older, is left alone and the
 * event gets a message of its own. A window of 0 turns bundling off. The first event's time stays on the message, so
 * "in the last hour" is always true.
 *
 * Nothing new is stored for this: the message is found by its sender, subject and unread flag, and what it counts so far
 * is read back from its own text (a single event is one sentence, a bundle is a summary, a blank line and one tally line
 * per name). The lookup and the rewrite run under an advisory lock on the player and the subject, so two events at once
 * cannot send two messages or lose a count, and the update only touches a row that is still unread.
 *
 * A captain who is away and asked for alert emails (AlertEmail, issue #317) also gets the alert marked for the next email.
 * Nothing else about the message changes.
 *
 * Nobody is told about an NPC's own trouble: NPCs never get these messages. A failure here never stops the action that
 * caused it.
 */
final class PlayerAlerts
{
    public const SHIP_ATTACKED = 'ship_attacked';
    public const PLANET_ATTACKED = 'planet_attacked';
    public const PLANET_CAPTURED = 'planet_captured';
    public const BOUNTY_PLACED = 'bounty_placed';
    public const PLANET_SCANNED = 'planet_scanned';
    public const MARKET_SALE = 'market_sale';

    /** The kinds, each with its setting under config 'alerts'. */
    public const KINDS = [self::SHIP_ATTACKED, self::PLANET_ATTACKED, self::PLANET_CAPTURED, self::BOUNTY_PLACED, self::PLANET_SCANNED, self::MARKET_SALE];

    public const DEFAULT_BUNDLE_MINUTES = 60;
    public const MAX_BUNDLE_MINUTES = 1440;

    /** Who an anonymous bounty's placer is called in the message. */
    public const ANONYMOUS = 'an anonymous captain';

    private ?AlertEmail $email = null;

    public function __construct(private Database $db, private array $config, private ?PressService $press = null) {}

    /** With this set, an alert for a captain who is away and wants alert emails is marked for the next one (issue #317). */
    public function setEmail(AlertEmail $email): void
    {
        $this->email = $email;
    }

    // ------------------------------------------------------------------ the events

    /** A ship attacked $toId's ship (also when it escaped, or was destroyed: a destroyed ship gets a message of its own). */
    public function shipAttacked(int $toId, array $attacker, int $sector, bool $destroyed = false): void
    {
        $this->deliver(self::SHIP_ATTACKED, $toId, $attacker, $sector, ['destroyed' => $destroyed]);
    }

    /** A ship attacked or bombed a planet that belongs to $toId. */
    public function planetAttacked(int $toId, array $attacker, string $planetName, int $sector): void
    {
        $this->deliver(self::PLANET_ATTACKED, $toId, $attacker, $sector, ['planet' => $planetName]);
    }

    /** A ship captured a planet that belonged to $toId. */
    public function planetCaptured(int $toId, array $attacker, string $planetName, int $sector): void
    {
        $this->deliver(self::PLANET_CAPTURED, $toId, $attacker, $sector, ['planet' => $planetName]);
    }

    /** A ship scanned a planet that belongs to $toId (a scan that ran, whatever it found). */
    public function planetScanned(int $toId, array $scanner, string $planetName, int $sector): void
    {
        $this->deliver(self::PLANET_SCANNED, $toId, $scanner, $sector, ['planet' => $planetName]);
    }

    /** A player bounty was placed on $targetId. An anonymous bounty never names its placer. */
    public function bountyPlaced(int $targetId, array $placer, int $amount, bool $anonymous): void
    {
        $this->deliver(self::BOUNTY_PLACED, $targetId, $anonymous ? ['ship_id' => (int)$placer['ship_id'], 'character_name' => self::ANONYMOUS] : $placer,
            0, ['amount' => $amount]);
    }

    /** A ship bought $units of $commodity for $credits at the market of a planet that belongs to $toId (issue #158). */
    public function marketSale(int $toId, array $buyer, string $planetName, int $sector, string $commodity, int $units, int $credits): void
    {
        $this->deliver(self::MARKET_SALE, $toId, $buyer, $sector, ['planet' => $planetName, 'commodity' => $commodity, 'units' => $units, 'amount' => $credits]);
    }

    // ------------------------------------------------------------------ settings

    public function enabled(string $kind): bool
    {
        return (bool)($this->config['alerts'][$kind] ?? true);
    }

    /** Minutes a message stays open to new events of its kind (0 = never bundle). */
    public function bundleMinutes(): int
    {
        return max(0, min(self::MAX_BUNDLE_MINUTES, (int)($this->config['alerts']['bundle_minutes'] ?? self::DEFAULT_BUNDLE_MINUTES)));
    }

    // ------------------------------------------------------------------ delivery

    /** @param array{ship_id?: int, character_name?: string} $actor @param array{planet?: string, amount?: int, destroyed?: bool} $d */
    private function deliver(string $kind, int $toId, array $actor, int $sector, array $d): void
    {
        if (!$this->enabled($kind) || $this->press === null || $toId <= 0 || (int)($actor['ship_id'] ?? 0) === $toId) {
            return;
        }
        $pdo = $this->db->getConnection();
        $own = !$pdo->inTransaction();
        try {
            $to = $this->db->fetchOne('SELECT is_npc FROM ships WHERE ship_id = :id', ['id' => $toId]);
            if (!$to || $to['is_npc']) {
                return;
            }
            $from = $this->press->reporterId();
            if ($from === null) {
                return;
            }
            $who = self::clean((string)($actor['character_name'] ?? ''));
            if ($who === '') {
                return;
            }
            $d['planet'] = self::clean((string)($d['planet'] ?? ''));
            $d['sector'] = $sector;
            $subject = $this->subject($kind, $d);

            if ($own) {
                $pdo->beginTransaction();
            }
            // One event at a time per player and subject: the check for an open message and the write that follows it.
            $this->db->fetchOne('SELECT pg_advisory_xact_lock(:a, hashtext(:b)) AS l', ['a' => $toId, 'b' => $subject]);
            $away = $this->email?->wantsAlert($toId) ?? false;
            if (!$this->bundle($kind, $toId, $from, $subject, $who, $d, $away)) {
                $this->press->notify($toId, $subject, $this->single($kind, $who, $d));
                if ($away) {
                    $new = $this->db->fetchOne(
                        'SELECT message_id FROM messages WHERE to_id = :to AND from_id = :from AND subject = :subject ORDER BY message_id DESC LIMIT 1',
                        ['to' => $toId, 'from' => $from, 'subject' => $subject]
                    );
                    if ($new) {
                        $this->email->mark((int)$new['message_id']);
                    }
                }
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('PlayerAlerts: ' . $e->getMessage());
        }
    }

    /**
     * Add the event to the unread message of this kind that is still inside the window. False when there is none.
     * $away: the captain is away and wants alert emails, so the rewritten message is marked for the next email again.
     */
    private function bundle(string $kind, int $toId, int $from, string $subject, string $who, array $d, bool $away = false): bool
    {
        $window = $this->bundleMinutes();
        if ($window <= 0 || !empty($d['destroyed'])) {
            return false;
        }
        $row = $this->db->fetchOne(
            "SELECT message_id, message FROM messages
             WHERE to_id = :to AND from_id = :from AND subject = :subject AND read = FALSE AND deleted_by_recipient = FALSE
               AND sent_at > now() - make_interval(mins => CAST(:window AS INTEGER))
             ORDER BY sent_at DESC, message_id DESC LIMIT 1 FOR UPDATE",
            ['to' => $toId, 'from' => $from, 'subject' => $subject, 'window' => $window]
        );
        if (!$row) {
            return false;
        }
        $tally = $this->tallyOf($kind, (string)$row['message'], $d);
        if ($tally === []) {
            return false;   // the old text is not one of ours (an admin edited it, a planet was renamed): start a new message
        }
        $tally[$who] = [($tally[$who][0] ?? 0) + 1, ($tally[$who][1] ?? 0) + (int)($d['amount'] ?? 0)];
        $done = $this->db->execute(
            'UPDATE messages SET message = :body WHERE message_id = :id AND read = FALSE',
            ['body' => $this->bundled($kind, $tally, $window, $d), 'id' => (int)$row['message_id']]
        );
        if ($done && $away) {
            $this->email->mark((int)$row['message_id']);
        }
        return (bool)$done;
    }

    // ------------------------------------------------------------------ the texts

    private function subject(string $kind, array $d): string
    {
        $planet = mb_substr($d['planet'], 0, 40);
        return match ($kind) {
            self::SHIP_ATTACKED => !empty($d['destroyed']) ? 'Your ship was destroyed' : 'Your ship was attacked',
            self::PLANET_ATTACKED => "Your planet $planet was attacked",
            self::PLANET_CAPTURED => "Your planet $planet was captured",
            self::PLANET_SCANNED => "Your planet $planet was scanned",
            self::MARKET_SALE => "Sales at your planet $planet",
            default => 'A bounty was placed on you',
        };
    }

    /** The message for one event. */
    private function single(string $kind, string $who, array $d): string
    {
        $who = self::shown($who);
        $sector = (int)$d['sector'];
        return match ($kind) {
            self::SHIP_ATTACKED => !empty($d['destroyed'])
                ? "$who attacked your ship in sector $sector and destroyed it."
                : "$who attacked your ship in sector $sector.",
            self::PLANET_ATTACKED => "$who attacked your planet {$d['planet']} in sector $sector.",
            self::PLANET_CAPTURED => "$who captured your planet {$d['planet']} in sector $sector.",
            self::PLANET_SCANNED => "$who scanned your planet {$d['planet']} in sector $sector.",
            self::MARKET_SALE => "$who bought " . number_format((int)$d['units']) . " {$d['commodity']} at your planet {$d['planet']} for "
                . number_format((int)$d['amount']) . ' credits.',
            default => "$who placed a bounty of " . number_format((int)$d['amount']) . ' credits on you.',
        };
    }

    /** The message for two or more events: a summary, a blank line, and one line per name. */
    private function bundled(string $kind, array $tally, int $window, array $d): string
    {
        $count = array_sum(array_column($tally, 0));
        $by = self::list(array_keys($tally));
        $span = self::span($window);
        $planet = $d['planet'] ?? '';
        $lines = [];
        foreach ($tally as $who => [$n, $amount]) {
            $lines[] = self::shown((string)$who) . ': ' . match ($kind) {
                self::BOUNTY_PLACED => "$n " . ($n === 1 ? 'bounty' : 'bounties') . ', ' . number_format($amount) . ' credits',
                self::PLANET_CAPTURED => "$n " . ($n === 1 ? 'capture' : 'captures'),
                self::PLANET_SCANNED => "$n " . ($n === 1 ? 'scan' : 'scans'),
                self::MARKET_SALE => "$n " . ($n === 1 ? 'purchase' : 'purchases') . ', ' . number_format($amount) . ' credits',
                default => "$n " . ($n === 1 ? 'attack' : 'attacks'),
            };
        }
        $summary = match ($kind) {
            self::SHIP_ATTACKED => "Your ship was attacked $count times in $span, by $by.",
            self::PLANET_ATTACKED => "Your planet $planet was attacked $count times in $span, by $by.",
            self::PLANET_CAPTURED => "Your planet $planet was captured $count times in $span, by $by.",
            self::PLANET_SCANNED => "Your planet $planet was scanned $count times in $span, by $by.",
            self::MARKET_SALE => "Your planet $planet sold goods $count times in $span, to $by, for "
                . number_format((int)array_sum(array_column($tally, 1))) . ' credits in all.',
            default => "$count bounties totalling " . number_format((int)array_sum(array_column($tally, 1)))
                . " credits were placed on you in $span, by $by.",
        };
        return $summary . "\n\n" . implode("\n", $lines);
    }

    /**
     * What an earlier message of this kind says so far: name => [events, credits]. Empty when the text is not ours.
     * @return array<string, array{0: int, 1: int}>
     */
    private function tallyOf(string $kind, string $body, array $d): array
    {
        $out = [];
        $parts = explode("\n\n", $body, 2);
        if (count($parts) === 2) {
            $noun = match ($kind) {
                self::PLANET_CAPTURED => 'captures?',
                self::PLANET_SCANNED => 'scans?',
                self::MARKET_SALE => 'purchases?, ([\d,]+) credits',
                self::BOUNTY_PLACED => 'bount(?:y|ies), ([\d,]+) credits',
                default => 'attacks?',
            };
            foreach (explode("\n", $parts[1]) as $line) {
                if (preg_match('/^(.+): (\d+) ' . $noun . '$/s', $line, $m)) {
                    $who = self::plain($m[1]);
                    $out[$who] = [($out[$who][0] ?? 0) + (int)$m[2], ($out[$who][1] ?? 0) + (int)str_replace(',', '', $m[3] ?? '0')];
                } else {
                    return [];
                }
            }
            return $out;
        }
        $planet = preg_quote((string)($d['planet'] ?? ''), '/');
        $re = match ($kind) {
            self::SHIP_ATTACKED => '/^(.+) attacked your ship in sector \d+\.$/s',
            self::PLANET_ATTACKED => '/^(.+) attacked your planet ' . $planet . ' in sector \d+\.$/s',
            self::PLANET_CAPTURED => '/^(.+) captured your planet ' . $planet . ' in sector \d+\.$/s',
            self::PLANET_SCANNED => '/^(.+) scanned your planet ' . $planet . ' in sector \d+\.$/s',
            self::MARKET_SALE => '/^(.+) bought [\d,]+ \w+ at your planet ' . $planet . ' for ([\d,]+) credits\.$/s',
            default => '/^(.+) placed a bounty of ([\d,]+) credits on you\.$/s',
        };
        if (preg_match($re, $body, $m)) {
            return [self::plain($m[1]) => [1, (int)str_replace(',', '', $m[2] ?? '0')]];
        }
        return [];
    }

    // ------------------------------------------------------------------ small helpers

    /** A name or planet name on one line. */
    private static function clean(string $text): string
    {
        return trim((string)preg_replace('/\s+/', ' ', $text));
    }

    /** How a name starts a sentence or a line: only the anonymous placer gets a capital. */
    private static function shown(string $who): string
    {
        return $who === self::ANONYMOUS ? ucfirst($who) : $who;
    }

    /** The name as it is kept in the tally (the reverse of shown()). */
    private static function plain(string $who): string
    {
        return strcasecmp($who, self::ANONYMOUS) === 0 ? self::ANONYMOUS : $who;
    }

    /** "A", "A and B", "A, B and C". */
    private static function list(array $names): string
    {
        $names = array_values($names);
        if (count($names) < 2) {
            return (string)($names[0] ?? '');
        }
        $last = array_pop($names);
        return implode(', ', $names) . ' and ' . $last;
    }

    /** "the last hour", "the last 3 hours", "the last 90 minutes". */
    private static function span(int $minutes): string
    {
        if ($minutes === 60) {
            return 'the last hour';
        }
        if ($minutes % 60 === 0) {
            return 'the last ' . intdiv($minutes, 60) . ' hours';
        }
        return $minutes === 1 ? 'the last minute' : "the last $minutes minutes";
    }
}
