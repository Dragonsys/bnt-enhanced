<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Services;
use BNT\Services\SearchService;
use BNT\Services\UniverseModifiers;

/**
 * The one search box (GitHub issue #263): players, planets, sectors and the captain's own messages, each limited to
 * what the captain may see. Universe: a line 1..12 (sector names "Sector N"); players stand in sector 5.
 */
final class SearchTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
        $this->blind(false);
    }

    public function tearDown(): void
    {
        self::$svc = Services::create(self::$config, self::$db);
    }

    private function blind(bool $on): void
    {
        $this->db()->execute('INSERT INTO npc_settings (key, value) VALUES (:k, :v) ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value',
            ['k' => UniverseModifiers::KEY, 'v' => json_encode($on ? ['blind_navigation' => []] : [], JSON_FORCE_OBJECT)]);
        self::$svc = Services::create(self::$config, self::$db);
    }

    private function search(int $shipId, string $q): array
    {
        return $this->svc('searchService')->search($this->ship($shipId), $q);
    }

    /** @return string[] the titles of one kind */
    private function titles(array $result, string $kind): array
    {
        return array_map(static fn(array $r): string => $r['title'], $result[$kind]);
    }

    private function team(string $name, int ...$members): int
    {
        $id = (int)$this->db()->fetchOne('INSERT INTO teams (team_name, creator) VALUES (:n, :c) RETURNING id', ['n' => $name, 'c' => $members[0]])['id'];
        $this->db()->execute('UPDATE ships SET team = :t WHERE ship_id = ANY(CAST(:ids AS INT[]))', ['t' => $id, 'ids' => '{' . implode(',', $members) . '}']);
        return $id;
    }

    private function planet(string $name, int $sector, ?int $owner, int $corp = 0): int
    {
        $this->db()->execute('INSERT INTO planets (planet_name, sector_id, owner, corp) VALUES (:n, :s, :o, :c)',
            ['n' => $name, 's' => $sector, 'o' => $owner, 'c' => $corp]);
        return (int)$this->db()->fetchOne('SELECT MAX(planet_id) AS id FROM planets')['id'];
    }

    private function message(int $from, int $to, string $subject, array $over = []): int
    {
        $this->db()->execute('INSERT INTO messages (from_id, to_id, subject, message, deleted_by_sender, deleted_by_recipient) VALUES (:f, :t, :s, :b, :ds, :dr)',
            ['f' => $from, 't' => $to, 's' => $subject, 'b' => 'Body text', 'ds' => $over['deleted_by_sender'] ?? false, 'dr' => $over['deleted_by_recipient'] ?? false]);
        return (int)$this->db()->fetchOne('SELECT MAX(message_id) AS id FROM messages')['id'];
    }

    private function nameSector(int $id, string $name): void
    {
        $this->db()->execute('UPDATE universe SET sector_name = :n WHERE sector_id = :i', ['n' => $name, 'i' => $id]);
    }

    // ------------------------------------------------------------ the query

    public function testTheQueryNeedsTwoCharactersAndIsCleaned(): void
    {
        $me = $this->makePlayer('Searcher');
        $this->assertFalse($this->search($me, 'a')['searched'], 'one letter is too short');
        $this->assertFalse($this->search($me, '   ')['searched'], 'blanks are no query');
        $this->assertTrue($this->search($me, 'ab')['searched']);
        $this->assertTrue($this->search($me, '7')['searched'], 'one digit names a sector');
        $this->assertSame("ab cd", SearchService::clean("  ab\x00\ncd "), 'control characters and blanks are cleaned');
        $this->assertSame(SearchService::MAX_LENGTH, mb_strlen(SearchService::clean(str_repeat('x', 500))), 'a long query is cut');
        $this->assertSame('%50\\%\\_a\\\\b%', SearchService::likePattern('50%_a\\b'), 'wildcards are escaped');
    }

    public function testAResultKindIsLimitedAndSaysWhenThereIsMore(): void
    {
        $me = $this->makePlayer('Searcher');
        for ($i = 1; $i <= SearchService::PER_KIND + 3; $i++) {
            $this->makePlayer("Crowd Member $i");
        }
        $r = $this->search($me, 'crowd member');
        $this->assertCount(SearchService::PER_KIND, $r['players']);
        $this->assertTrue($r['more']['players'], 'it says there are more');
        $this->assertFalse($r['more']['messages']);
        $this->assertSame(SearchService::PER_KIND, $r['total']);
    }

    // ------------------------------------------------------------ players

    public function testPlayersAreFoundByNameAndWildcardsMatchThemselves(): void
    {
        $me = $this->makePlayer('Searcher');
        $zorg = $this->makePlayer('Zorg Prime');
        $this->makePlayer('Zork');
        $gone = $this->makePlayer('Zorbo Gone');
        $this->db()->execute('UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :i', ['i' => $gone]);

        $r = $this->search($me, 'zor');
        $this->assertSame(['Zorg Prime', 'Zork'], $this->sortedTitles($r, 'players'), 'case-insensitive, destroyed ships left out');
        $this->assertSame("/player/$zorg", array_values(array_filter($r['players'], fn($p) => $p['title'] === 'Zorg Prime'))[0]['url']);
        $this->assertSame([], $this->titles($this->search($me, 'z%'), 'players'), '% is not a wildcard');
        $this->assertSame([], $this->titles($this->search($me, 'Z_rk'), 'players'), '_ is not a wildcard');
        $this->assertSame(['Zork'], $this->titles($this->search($me, 'zork'), 'players'));
    }

    private function sortedTitles(array $result, string $kind): array
    {
        $t = $this->titles($result, $kind);
        sort($t);
        return $t;
    }

    // ------------------------------------------------------------ planets

    public function testOnlyPlanetsTheCaptainMaySeeAreFound(): void
    {
        $me = $this->makePlayer('Searcher', ['sector' => 5]);
        $mate = $this->makePlayer('Mate', ['sector' => 8]);
        $other = $this->makePlayer('Stranger', ['sector' => 9]);
        $foe = $this->makePlayer('Rival', ['sector' => 10]);
        $team = $this->team('Allies', $me, $mate);
        $this->team('Enemies', $foe);

        $own = $this->planet('Alpha Home', 3, $me);
        $this->planet('Alpha Shared', 8, $mate, $team);
        $this->planet('Alpha Unshared', 8, $mate, 0);                                // a teammate's, not shared with the team
        $this->planet('Alpha Hidden', 9, $other);                                    // another player's, elsewhere
        $this->planet('Alpha Enemy Team', 10, $foe, (int)$this->ship($foe)['team']); // shared with a team that is not mine
        $here = $this->planet('Alpha Here', 5, $other);                              // another player's, in my sector: the Scan page lists it
        $scanned = $this->planet('Alpha Scanned', 11, $other);
        $this->planet('Alpha Unscanned', 11, $other);
        $this->db()->execute("INSERT INTO planet_scans (ship_id, planet_id, found, chance) VALUES (:s, :p, '{}'::jsonb, 50)", ['s' => $me, 'p' => $scanned]);
        // Another captain's scan must not make the planet known to me.
        $this->db()->execute("INSERT INTO planet_scans (ship_id, planet_id, found, chance) VALUES (:s, :p, '{}'::jsonb, 50)",
            ['s' => $other, 'p' => $this->planet('Alpha Scanned By Another', 12, $foe)]);

        $r = $this->search($me, 'alpha');
        $this->assertSame(['Alpha Here', 'Alpha Home', 'Alpha Scanned', 'Alpha Shared'], $this->sortedTitles($r, 'planets'),
            'own, shared by the team, in my sector and scanned by me: nothing else');
        $byTitle = array_column($r['planets'], null, 'title');
        $this->assertSame("/planet/manage/$own", $byTitle['Alpha Home']['url'], 'own planets open the Manage page');
        $this->assertSame("/planet/$here", $byTitle['Alpha Here']['url'], 'a planet in my sector opens its page');
        $this->assertSame('/galaxy?sector=11', $byTitle['Alpha Scanned']['url'], 'a planet elsewhere opens its sector on the map');
        $this->assertSame('/galaxy?sector=8', $byTitle['Alpha Shared']['url']);
        $this->assertContains('Mate', $byTitle['Alpha Shared']['detail']);
        $this->assertContains('yours', $byTitle['Alpha Home']['detail']);
        $this->assertContains('Sector 8', $byTitle['Alpha Shared']['detail']);

        $stranger = $this->search($other, 'alpha hidden');
        $this->assertSame(['Alpha Hidden'], $this->titles($stranger, 'planets'), 'its owner finds it');
        $this->assertSame([], $this->titles($this->search($me, 'hidden'), 'planets'), 'nobody else does');
        $this->assertSame([], $this->titles($this->search($me, 'enemy'), 'planets'));
    }

    public function testAPlanetScanOfAnAbsentTableIsSkippedNotFatal(): void
    {
        $me = $this->makePlayer('Searcher', ['sector' => 5]);
        $this->planet('Beta Home', 3, $me);
        $this->db()->execute('DROP TABLE planet_scans');
        \BNT\Core\Database::forgetColumns();
        try {
            $this->assertSame(['Beta Home'], $this->titles($this->search($me, 'beta'), 'planets'));
        } finally {
            $this->db()->execute("CREATE TABLE planet_scans (
                ship_id INTEGER NOT NULL REFERENCES ships(ship_id) ON DELETE CASCADE,
                planet_id INTEGER NOT NULL REFERENCES planets(planet_id) ON DELETE CASCADE,
                found JSONB NOT NULL DEFAULT '{}'::jsonb, chance INTEGER NOT NULL, scanned_at TIMESTAMPTZ NOT NULL DEFAULT now(),
                PRIMARY KEY (ship_id, planet_id))");
            $this->db()->execute('CREATE INDEX IF NOT EXISTS idx_planet_scans_planet ON planet_scans(planet_id)');
            \BNT\Core\Database::forgetColumns();
        }
    }

    // ------------------------------------------------------------ sectors

    public function testSectorsAreFoundByNumberOrName(): void
    {
        $me = $this->makePlayer('Searcher');
        $this->nameSector(3, 'Aldebaran Gate');
        $r = $this->search($me, '7');
        $this->assertSame(['Sector 7'], $this->titles($r, 'sectors'), 'one digit finds that sector only');
        $this->assertSame('/galaxy?sector=7', $r['sectors'][0]['url']);
        $this->assertSame(['Sector 7'], $this->titles($this->search($me, 'sector 7'), 'sectors'), '"sector 7" is a number too');
        $this->assertSame(['Sector 7'], $this->titles($this->search($me, '#7'), 'sectors'));
        $this->assertSame([], $this->titles($this->search($me, '99'), 'sectors'), 'no such sector');
        $this->assertSame(['Aldebaran Gate'], $this->titles($this->search($me, 'aldeb'), 'sectors'));
        $this->assertSame('/galaxy?sector=3', $this->search($me, 'aldeb')['sectors'][0]['url']);
        $this->assertSame([], $this->titles($this->search($me, 'a%b'), 'sectors'), '% is not a wildcard');
        $this->assertSame([], $this->titles($this->search($me, 'Al_ebaran'), 'sectors'), '_ is not a wildcard');
        $this->assertSame(['Sector 12'], $this->titles($this->search($me, '12'), 'sectors'), 'a number never matches the other sector names by accident');
    }

    public function testBlindNavigationKeepsUnchartedSectorNamesOutOfTheSearch(): void
    {
        $this->nameSector(5, 'Home Harbour');
        $this->nameSector(9, 'Hidden Vault');
        $this->nameSector(7, 'Surveyed Reach');
        $me = $this->makePlayer('Searcher', ['sector' => 5]);

        $this->assertSame(['Hidden Vault'], $this->titles($this->search($me, 'vault'), 'sectors'), 'the open map shows every name');

        $this->blind(true);
        $this->assertSame([], $this->titles($this->search($me, 'vault'), 'sectors'), 'an uncharted name is not searchable');
        $this->assertSame(['Home Harbour'], $this->titles($this->search($me, 'harbour'), 'sectors'), 'the ship\'s own sector is charted');
        $byNumber = $this->search($me, '9')['sectors'];
        $this->assertSame('Sector 9', $byNumber[0]['title'], 'by number it is only "Sector 9", as the map draws it');
        $this->assertSame('Sector 9 (not charted)', $byNumber[0]['detail']);
        $this->assertNotContains('Vault', json_encode($byNumber), 'nothing of its name, port or starbase leaks');

        $this->svc('exploredSectors')->recordVisit($me, 7);
        $this->assertSame(['Surveyed Reach'], $this->titles($this->search($me, 'surveyed'), 'sectors'), 'a visited sector is charted');
        $this->assertSame([], $this->titles($this->search($me, 'vault'), 'sectors'));
    }

    // ------------------------------------------------------------ messages

    public function testOnlyTheCaptainsOwnMessagesAreFound(): void
    {
        $me = $this->makePlayer('Searcher');
        $friend = $this->makePlayer('Friendly Pilot');
        $stranger = $this->makePlayer('Zed Stranger');

        $in = $this->message($friend, $me, 'Cargo offer');
        $out = $this->message($me, $friend, 'Re: Cargo offer');
        $this->message($stranger, $friend, 'Cargo secrets');                                           // not mine
        $this->message($friend, $me, 'Cargo deleted', ['deleted_by_recipient' => true]);                // I deleted it
        $this->message($me, $friend, 'Cargo withdrawn', ['deleted_by_sender' => true]);                 // I deleted it from Sent
        $this->message($friend, $me, 'Cargo friend deleted', ['deleted_by_sender' => true]);            // the sender's delete does not hide it from me
        $hello = $this->message($stranger, $me, 'Hello');

        $r = $this->search($me, 'cargo');
        $this->assertSame(['Cargo friend deleted', 'Cargo offer', 'Re: Cargo offer'], $this->sortedTitles($r, 'messages'));
        $byTitle = array_column($r['messages'], null, 'title');
        $this->assertSame("/messages/view/$in", $byTitle['Cargo offer']['url']);
        $this->assertSame("/messages/view/$out", $byTitle['Re: Cargo offer']['url']);
        $this->assertContains('From Friendly Pilot', $byTitle['Cargo offer']['detail']);
        $this->assertContains('To Friendly Pilot', $byTitle['Re: Cargo offer']['detail']);
        $this->assertNotContains('secrets', json_encode($r), 'someone else\'s messages never appear');

        $bySender = $this->search($me, 'zed');
        $this->assertSame(['Hello'], $this->titles($bySender, 'messages'), 'found by the sender\'s name');
        $this->assertSame("/messages/view/$hello", $bySender['messages'][0]['url']);
        $this->assertSame(['Zed Stranger'], $this->titles($bySender, 'players'));

        $this->assertSame([], $this->titles($this->search($me, 'searcher'), 'messages'), 'my own name is not "the other party" of any message');
        $this->assertCount(1, $this->search($friend, 'secrets')['messages'], 'the friend it was sent to finds it');
        $this->assertSame(['Cargo secrets'], $this->titles($this->search($stranger, 'secrets'), 'messages'), 'its own sender does');
        $this->assertSame([], $this->titles($this->search($me, 'cargo%'), 'messages'), '% is not a wildcard');
    }

    public function testSeveralKindsComeBackTogether(): void
    {
        $me = $this->makePlayer('Searcher', ['sector' => 5]);
        $rex = $this->makePlayer('Rex Orion');
        $this->planet('Orion Colony', 5, $me);
        $this->nameSector(8, 'Orion Belt');
        $this->message($rex, $me, 'About Orion');

        $r = $this->search($me, 'orion');
        $this->assertSame(['Rex Orion'], $this->titles($r, 'players'));
        $this->assertSame(['Orion Colony'], $this->titles($r, 'planets'));
        $this->assertSame(['Orion Belt'], $this->titles($r, 'sectors'));
        $this->assertSame(['About Orion'], $this->titles($r, 'messages'));
        $this->assertSame(4, $r['total']);
    }
}
