<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\Database;
use BNT\Core\Services;
use BNT\Core\SchedulerTasks;
use BNT\Models\Ranking;

/**
 * Issue #329: a destroyed ship stays in the rankings with the score it had when it was destroyed, tagged Destroyed on
 * the page and flagged `is_destroyed` in the API. Its score does not change while it is destroyed; destroyed NPCs stay
 * out of the list.
 */
final class RankingDestroyedTest extends DbTestCase
{
    private static int $port = 0;
    private static string $jar = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        if (self::$skip) {
            return;
        }
        $root = dirname(__DIR__, 2);
        try {
            self::$port = HttpServers::start($root . '/public', $root . '/public/router.php', [
                'DB_HOST' => self::$config['database']['host'], 'DB_PORT' => (string)self::$config['database']['port'],
                'DB_NAME' => self::$dbName, 'DB_USER' => self::$config['database']['username'], 'DB_PASS' => self::$config['database']['password'],
                'NPC_GRAPH_CACHE' => sys_get_temp_dir() . '/bnt_rank_destroyed_graph_' . self::$dbName . '.json',
                'display_errors' => '1', 'UPDATE_CHECK' => 'false',
            ], $root);
        } catch (\Throwable $e) {
            self::$skip = $e->getMessage();
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$port) {
            HttpServers::stop(self::$port);
        }
        foreach (glob(sys_get_temp_dir() . '/bnt_rank_destroyed_graph_*_' . self::$dbName . '.json') ?: [] as $f) {
            @unlink($f);
        }
        parent::tearDownAfterClass();
    }

    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(12);
        Database::forgetColumns();
        self::$config['npc']['show_in_rankings'] = false;
        self::$svc = Services::create(self::$config, self::$db);
        self::$jar = tempnam(sys_get_temp_dir(), 'bntjar');
    }

    public function tearDown(): void
    {
        @unlink(self::$jar);
    }

    private function destroy(int $id): void
    {
        $this->db()->execute('UPDATE ships SET ship_destroyed = TRUE WHERE ship_id = :id', ['id' => $id]);
    }

    private function team(string $name, int ...$members): int
    {
        $id = (int)$this->db()->fetchOne('INSERT INTO teams (team_name, creator) VALUES (:n, :c) RETURNING id', ['n' => $name, 'c' => $members[0]])['id'];
        $this->db()->execute('UPDATE ships SET team = :t WHERE ship_id = ANY(CAST(:ids AS INT[]))', ['t' => $id, 'ids' => '{' . implode(',', $members) . '}']);
        return $id;
    }

    private function web(string $path): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => self::$jar, CURLOPT_COOKIEFILE => self::$jar,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30]);
        $body = (string)curl_exec($ch);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'body' => $body];
    }

    private function api(string $path, string $token): array
    {
        $ch = curl_init('http://127.0.0.1:' . self::$port . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $token]]);
        $raw = (string)curl_exec($ch);
        return ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'json' => json_decode($raw, true)];
    }

    // ------------------------------------------------------------ the list and the count

    public function testADestroyedShipStaysInTheRankingWithItsScoreAndTheFlag(): void
    {
        $this->makePlayer('Alive', ['score' => 500]);
        $lost = $this->makePlayer('Lost', ['score' => 900]);
        $this->destroy($lost);
        $model = new Ranking($this->db());

        $rows = $model->getRankings('score', 100, false);
        $this->assertSame(['Lost', 'Alive'], array_column($rows, 'character_name'), 'ranked by its frozen score');
        $this->assertSame(900, (int)$rows[0]['score']);
        $this->assertTrue((bool)$rows[0]['ship_destroyed'], 'the destroyed ship carries the flag');
        $this->assertFalse((bool)$rows[1]['ship_destroyed']);
        foreach (['turns', 'login', 'alignment', 'alliance', 'efficiency'] as $sort) {
            $this->assertSame(2, count($model->getRankings($sort, 100, false)), "the $sort sort lists both");
        }
    }

    public function testThePlayerCountAndRankIncludeDestroyedShips(): void
    {
        $this->makePlayer('Alive', ['score' => 500]);
        $lost = $this->makePlayer('Lost', ['score' => 900]);
        $low = $this->makePlayer('Low', ['score' => 100]);
        $this->destroy($lost);
        $this->destroy($low);
        $model = new Ranking($this->db());

        $this->assertSame(3, $model->getPlayerCount(false));
        $this->assertSame(1, $model->getPlayerRank($lost, false), 'a destroyed captain still has a rank');
        $this->assertSame(3, $model->getPlayerRank($low, false));
    }

    public function testDestroyedNpcsStayOutEvenWhereNpcsAreShown(): void
    {
        $this->makePlayer('Human');
        $bot = $this->makePlayer('Bot', ['is_npc' => true]);
        $gone = $this->makePlayer('Gone', ['is_npc' => true]);
        $this->destroy($gone);
        $model = new Ranking($this->db());

        $this->assertSame(['Bot', 'Human'], $this->sorted(array_column($model->getRankings('score', 100, true), 'character_name')));
        $this->assertSame(2, $model->getPlayerCount(true));
        $this->assertSame(1, $model->getPlayerCount(false), 'NPCs stay out when the game hides them');
        $this->assertSame(null, $model->getPlayerRank($gone, true), 'a stood-down NPC has no rank');
    }

    /** @param list<string> $names */
    private function sorted(array $names): array
    {
        sort($names);
        return $names;
    }

    // ------------------------------------------------------------ the frozen score

    public function testAScoreUpdateLeavesADestroyedShipAlone(): void
    {
        $id = $this->makePlayer('Lost', ['score' => 4242, 'credits' => 1000000]);
        $this->destroy($id);
        $tasks = new SchedulerTasks(self::$db, self::$config);

        $tasks->updateRankings();
        $this->assertSame(4242, (int)$this->ship($id)['score'], 'the ranking task skips it');
        $this->assertSame(4242, self::$svc['shipModel']->calculateScore($id), 'so does the score calculation behind the Status page');
        $this->assertSame(4242, (int)$this->ship($id)['score']);
    }

    public function testDestroyingAShipFreezesTheScoreItHadAtThatMoment(): void
    {
        $id = $this->makePlayer('Doomed', ['score' => 1]);
        $worth = self::$svc['shipModel']->calculateScore($id);
        $this->assertGreaterThan(1, $worth);
        $this->db()->execute('UPDATE ships SET score = 1 WHERE ship_id = :id', ['id' => $id]);   // stale, as before a refresh

        $this->assertTrue(self::$svc['combatModel']->destroyShip($id));
        $this->assertSame($worth, (int)$this->ship($id)['score'], 'the score is brought up to date as the ship is destroyed');
        $this->db()->execute('UPDATE ships SET credits = credits + 5000000 WHERE ship_id = :id', ['id' => $id]);
        $this->assertSame($worth, self::$svc['shipModel']->calculateScore($id), 'and stays that way');
    }

    public function testStartingOverScoresTheShipAgain(): void
    {
        $id = $this->makePlayer('Phoenix', ['score' => 7]);
        $this->destroy($id);
        $this->assertSame(7, self::$svc['shipModel']->calculateScore($id));
        $this->db()->execute('UPDATE ships SET ship_destroyed = FALSE WHERE ship_id = :id', ['id' => $id]);
        $this->assertGreaterThan(7, self::$svc['shipModel']->calculateScore($id), 'a living ship is scored as usual');
    }

    // ------------------------------------------------------------ teams

    public function testTeamTotalsIncludeDestroyedMembersWithTheirFrozenScore(): void
    {
        $a = $this->makePlayer('Ana', ['score' => 300]);
        $b = $this->makePlayer('Bo', ['score' => 700]);
        $c = $this->makePlayer('Cy', ['score' => 50]);
        $this->team('Crew', $a, $b);
        $this->team('Solo', $c);
        $this->destroy($b);

        $teams = (new Ranking($this->db()))->getTeamRankings(20);
        $this->assertSame(['Crew', 'Solo'], array_column($teams, 'team_name'));
        $this->assertSame(2, (int)$teams[0]['member_count']);
        $this->assertSame(1000, (int)$teams[0]['total_score']);
        $this->assertSame(500, (int)$teams[0]['avg_score']);
        $this->assertSame(700, (int)$teams[0]['top_player_score']);

        $this->destroy($c);
        $this->assertSame(2, count((new Ranking($this->db()))->getTeamRankings(20)), 'a team of destroyed ships is still listed');
    }

    // ------------------------------------------------------------ the page and the API

    public function testThePageTagsDestroyedShipsAndNoLongerExcludesThem(): void
    {
        $this->makePlayer('Alive', ['score' => 500]);
        $lost = $this->makePlayer('Lostcaptain', ['score' => 900]);
        $this->destroy($lost);

        $page = $this->web('/ranking');
        $this->assertSame(200, $page['status']);
        $this->assertContains('Lostcaptain', $page['body']);
        $this->assertSame(1, substr_count($page['body'], '<span class="rank-destroyed"'), 'one tag, for the one destroyed ship');
        $this->assertContains('>Destroyed</span>', $page['body'], 'the tag is real text');
        $this->assertNotContains('Excludes destroyed ships', $page['body']);
        $this->assertContains('>900<', str_replace(["\r", "\n", ' '], '', $page['body']));
        $this->assertContains('Total Players', $page['body']);

        $teams = $this->web('/ranking/teams');
        $this->assertSame(200, $teams['status']);
    }

    public function testTheApiListsDestroyedShipsWithIsDestroyed(): void
    {
        $alive = $this->makePlayer('Alive', ['score' => 500]);
        $lost = $this->makePlayer('Lost', ['score' => 900]);
        $this->destroy($lost);
        $token = self::$svc['apiAuth']->generateToken($alive, 'test')['token'];

        $r = $this->api('/api/v1/game/rankings', $token);
        $this->assertSame(200, $r['status']);
        $data = $r['json']['data'];
        $this->assertSame(['Lost', 'Alive'], array_column($data['players'], 'character_name'));
        $this->assertSame([true, false], array_column($data['players'], 'is_destroyed'));
        $this->assertSame(900, $data['players'][0]['score']);
        $this->assertSame(2, $data['total_players']);
        $p = $this->api('/api/v1/game/player/' . $lost, $token)['json']['data']['player'];
        $this->assertTrue($p['is_destroyed']);
    }
}
