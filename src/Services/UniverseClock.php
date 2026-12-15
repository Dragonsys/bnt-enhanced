<?php

declare(strict_types=1);

namespace BNT\Services;

use BNT\Core\Database;

/**
 * Universe Time (issue #226): the game's made-up calendar. The Galactic Standard Date (GSD) is "D.FF": D is the number of whole days
 * since the universe began, counting from 1 (the first 24 hours are day 1), and FF the hundredths of the current day,
 * two digits (17:33 into a day is .73). The hundredths are cut, never rounded, so .100 cannot appear and a day only
 * reaches the next number on the stroke of its start.
 *
 * The epoch is the moment the universe was created. Each creation and each reset starts a round (GameRules::startRound),
 * so the newest round's started_at is that moment and needs no migration. A universe built before rounds existed falls
 * back to its oldest planet or ship row; with nothing at all (no universe yet) the epoch is the start of the day being
 * shown, so the page still works and reads "GSD 1.xx". A moment before the epoch (an old news item from before a
 * reset) is shown as day 1, "1.00", never as day 0 or a negative number.
 *
 * The maths are pure (gsd()); the lookup of the epoch happens once per request.
 */
class UniverseClock
{
    /** The clock of this request; set by public/index.php so the layout and the views can show the Galactic Standard Date (GSD). */
    public static ?self $current = null;

    private bool $loaded = false;
    private ?int $epoch = null;
    private ?string $now = null;

    /** @param ?int $fixedEpoch A Unix time to use as the epoch instead of looking it up (tests). */
    public function __construct(private ?Database $db = null, ?int $fixedEpoch = null)
    {
        if ($fixedEpoch !== null) {
            $this->epoch = $fixedEpoch;
            $this->loaded = true;
        }
    }

    /**
     * The GSD of a moment as "D.FF" (e.g. "37.73"), both as Unix times. A null epoch means "no universe known":
     * the start of the moment's own day is used, so the day is 1. A moment before the epoch gives "1.00".
     */
    public static function gsd(?int $epoch, int $moment): string
    {
        if ($epoch === null) {
            $epoch = (int)strtotime('today', $moment);
        }
        if ($moment <= $epoch) {
            return '1.00';
        }
        $seconds = $moment - $epoch;
        $day = intdiv($seconds, 86400) + 1;
        $hundredths = intdiv(($seconds % 86400) * 100, 86400);
        return $day . '.' . str_pad((string)$hundredths, 2, '0', STR_PAD_LEFT);
    }

    /** A database timestamp ("2026-12-14 10:00:00", with or without fractional seconds) as a Unix time, or null. */
    public static function parse(?string $timestamp): ?int
    {
        if ($timestamp === null || $timestamp === '') {
            return null;
        }
        $time = strtotime((string)preg_replace('/\.\d+$/', '', $timestamp));
        return $time === false ? null : $time;
    }

    /** The epoch (Unix time) of this universe, or null when none can be found. Looked up once. */
    public function epoch(): ?int
    {
        if ($this->loaded) {
            return $this->epoch;
        }
        $this->loaded = true;
        if ($this->db === null) {
            return null;
        }
        try {
            $row = $this->db->fetchOne('SELECT started_at AS at FROM rounds ORDER BY round_id DESC LIMIT 1');
            if (!$row) {
                // No round: a universe built before rounds existed. Its oldest rows are the best guess.
                $row = $this->db->fetchOne('SELECT LEAST((SELECT MIN(created_at) FROM planets), (SELECT MIN(created_at) FROM ships)) AS at');
            }
            $this->epoch = self::parse(isset($row['at']) ? (string)$row['at'] : null);
        } catch (\Throwable) {
            $this->epoch = null;
        }
        return $this->epoch;
    }

    /**
     * Now as a database timestamp, read from the database once per request. The stories and the epoch are database
     * timestamps, which PHP reads in its own time zone; the database and PHP can be set to different zones (the test
     * site's database runs on UTC, its PHP six hours behind), so now must come from the same clock as they do.
     */
    public function now(): string
    {
        if ($this->now === null) {
            try {
                $row = $this->db?->fetchOne("SELECT to_char(LOCALTIMESTAMP, 'YYYY-MM-DD HH24:MI:SS') AS t");
            } catch (\Throwable) {
                $row = null;
            }
            $this->now = isset($row['t']) ? (string)$row['t'] : date('Y-m-d H:i:s');
        }
        return $this->now;
    }

    /** The GSD of a database timestamp ("2026-12-14 10:00:00"), or of now when null: "D.FF". */
    public function at(?string $timestamp = null): string
    {
        return self::gsd($this->epoch(), self::parse($timestamp ?? $this->now()) ?? time());
    }

    /** "GSD D.FF" for a database timestamp, using this request's clock (no clock: the plain fallback epoch). */
    public static function label(?string $timestamp = null): string
    {
        $clock = self::$current;
        return 'GSD ' . ($clock !== null ? $clock->at($timestamp) : self::gsd(null, self::parse($timestamp) ?? time()));
    }

    /** The real server date and time of a database timestamp ("2026-12-14 10:00:00"), for a title attribute. */
    public static function real(?string $timestamp = null): string
    {
        $time = self::parse($timestamp ?? self::$current?->now()) ?? time();
        return date('Y-m-d H:i:s', $time);
    }
}
