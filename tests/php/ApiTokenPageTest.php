<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\ApiAuth;

/** The API token page's rules (issue #270): named tokens shown once, the cap, revoking, last-use throttling. */
class ApiTokenPageTest extends DbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->makeUniverse(10);
    }

    private function auth(): ApiAuth
    {
        return $this->svc('apiAuth');
    }

    private function rows(int $shipId): array
    {
        return $this->db()->fetchAll('SELECT * FROM api_tokens WHERE ship_id = :i ORDER BY token_id', ['i' => $shipId]);
    }

    public function testCreateReturnsTheTokenOnceAndStoresOnlyItsHash(): void
    {
        $id = $this->makePlayer('Tokener');
        $r = $this->auth()->createNamedToken($id, '  My   script ', 10);
        $this->assertTrue($r['ok']);
        $this->assertSame('My script', $r['token_name'], 'the name is tidied');
        $rows = $this->rows($id);
        $this->assertSame(1, count($rows));
        $this->assertSame(hash('sha256', $r['token']), $rows[0]['token_hash']);
        $this->assertNotContains($r['token'], json_encode($rows), 'the token itself is not stored');
        $this->assertNotContains($r['token'], json_encode($this->auth()->getShipTokens($id)), 'the list never carries it');
        $this->assertSame($id, (int)$this->auth()->validateToken($r['token'])['ship_id'], 'the token authenticates');
    }

    public function testNamesAreRequiredAndCleaned(): void
    {
        $id = $this->makePlayer('Namer');
        foreach (['', '   ', "\n\t"] as $bad) {
            $this->assertFalse($this->auth()->createNamedToken($id, $bad, 10)['ok'], 'empty name refused');
        }
        $this->assertSame([], $this->rows($id));
        $long = $this->auth()->createNamedToken($id, str_repeat('x', 200), 10);
        $this->assertSame(ApiAuth::NAME_MAX, mb_strlen($long['token_name']));
        $this->assertSame('a b', ApiAuth::cleanName("a\x00\x01 b"));
    }

    public function testListShowsNameCreatedAndLastUsed(): void
    {
        $id = $this->makePlayer('Lister');
        $r = $this->auth()->createNamedToken($id, 'Phone', 10);
        $list = $this->auth()->getShipTokens($id);
        $this->assertSame(1, count($list));
        $this->assertSame('Phone', $list[0]['token_name']);
        $this->assertTrue($list[0]['created_at'] !== null);
        $this->assertNull($list[0]['last_used_at'], 'never used yet');
        $this->auth()->validateToken($r['token']);
        $this->assertTrue($this->auth()->getShipTokens($id)[0]['last_used_at'] !== null, 'last use is recorded');
    }

    public function testLastUsedIsWrittenAtMostOncePerMinute(): void
    {
        $id = $this->makePlayer('Throttle');
        $r = $this->auth()->createNamedToken($id, 'Bot', 10);
        $this->auth()->validateToken($r['token']);
        $first = $this->rows($id)[0]['last_used_at'];
        $old = $this->db()->fetchOne("SELECT (NOW() - INTERVAL '30 seconds')::timestamp::text AS t")['t'];
        $this->db()->execute('UPDATE api_tokens SET last_used_at = :t WHERE ship_id = :i', ['t' => $old, 'i' => $id]);
        $this->auth()->validateToken($r['token']);
        $this->assertSame($old, $this->rows($id)[0]['last_used_at'], 'a use within the minute leaves it alone');
        $older = $this->db()->fetchOne("SELECT (NOW() - INTERVAL '5 minutes')::timestamp::text AS t")['t'];
        $this->db()->execute('UPDATE api_tokens SET last_used_at = :t WHERE ship_id = :i', ['t' => $older, 'i' => $id]);
        $this->auth()->validateToken($r['token']);
        $this->assertTrue($this->rows($id)[0]['last_used_at'] > $older, 'a use after the minute refreshes it');
        $this->assertTrue($first !== null);
    }

    public function testRevokeOneMakesThatTokenFail(): void
    {
        $id = $this->makePlayer('Revoker');
        $a = $this->auth()->createNamedToken($id, 'A', 10);
        $b = $this->auth()->createNamedToken($id, 'B', 10);
        $idA = (int)$this->rows($id)[0]['token_id'];
        $this->assertTrue($this->auth()->revokeTokenById($id, $idA));
        $this->assertNull($this->auth()->validateToken($a['token']), 'the revoked token fails');
        $this->assertSame($id, (int)$this->auth()->validateToken($b['token'])['ship_id'], 'the other still works');
        $this->assertFalse($this->auth()->revokeTokenById($id, $idA), 'revoking it again finds nothing');
    }

    public function testRevokeAllMakesEveryTokenFail(): void
    {
        $id = $this->makePlayer('Sweeper');
        $tokens = [$this->auth()->createNamedToken($id, 'A', 10)['token'], $this->auth()->createNamedToken($id, 'B', 10)['token']];
        $this->auth()->revokeAllTokens($id);
        foreach ($tokens as $t) {
            $this->assertNull($this->auth()->validateToken($t));
        }
        $this->assertSame([], $this->auth()->getShipTokens($id));
    }

    public function testOtherPlayersTokensCannotBeRevoked(): void
    {
        $mine = $this->makePlayer('Mine');
        $theirs = $this->makePlayer('Theirs');
        $t = $this->auth()->createNamedToken($theirs, 'Theirs', 10);
        $theirId = (int)$this->rows($theirs)[0]['token_id'];
        $this->assertFalse($this->auth()->revokeTokenById($mine, $theirId));
        $this->assertSame($theirs, (int)$this->auth()->validateToken($t['token'])['ship_id'], 'it still works');
        $this->auth()->revokeAllTokens($mine);
        $this->assertSame(1, count($this->auth()->getShipTokens($theirs)), 'revoke all only touches your own');
    }

    public function testTheCapStopsNewTokensAndCountsLoginTokens(): void
    {
        $id = $this->makePlayer('Capped');
        $this->auth()->generateToken($id, 'iPhone App');   // a token the login API made counts too
        $this->assertTrue($this->auth()->createNamedToken($id, 'One', 3)['ok']);
        $this->assertTrue($this->auth()->createNamedToken($id, 'Two', 3)['ok']);
        $r = $this->auth()->createNamedToken($id, 'Three', 3);
        $this->assertFalse($r['ok']);
        $this->assertContains('most allowed', $r['error']);
        $this->assertSame(3, $this->auth()->activeTokenCount($id));
        $this->auth()->revokeTokenById($id, (int)$this->rows($id)[0]['token_id']);
        $this->assertTrue($this->auth()->createNamedToken($id, 'Three', 3)['ok'], 'room again after a revoke');
        $this->db()->execute("UPDATE api_tokens SET expires_at = NOW() - INTERVAL '1 day' WHERE ship_id = :i", ['i' => $id]);
        $this->assertSame(0, $this->auth()->activeTokenCount($id), 'expired tokens do not count');
    }

    public function testTheCapIsASettingWithADefault(): void
    {
        $spec = \BNT\Services\GameSettings::specs()['api.max_tokens_per_player'] ?? null;
        $this->assertTrue($spec !== null, 'on Admin -> Settings');
        $this->assertSame(10, \BNT\Services\GameSettings::get(self::$config, 'api.max_tokens_per_player'));
    }
}
