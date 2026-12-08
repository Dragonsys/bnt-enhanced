<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Services\UpdateCheck;
use BNT\Version;

/** The version (src/Version.php) and the daily update check against GitHub's latest release, with a fake GitHub. */
final class UpdateCheckTest extends DbTestCase
{
    /** @var list<string> URLs the fake GitHub was asked for */
    private array $asked = [];

    public function setUp(): void
    {
        parent::setUp();
        self::$db->execute('DELETE FROM npc_settings WHERE key = :k', ['k' => UpdateCheck::RESULT_KEY]);
        $this->asked = [];
    }

    private function checker(?array $response, array $updateConfig = [], string $source = 'https://github.com/Dragonsys/bnt-enhanced'): UpdateCheck
    {
        $config = ['update_check' => $updateConfig + ['enabled' => true, 'repository' => ''],
            'game' => ['source_url' => $source] + self::$config['game']] + self::$config;
        return new UpdateCheck(self::$db, $config, function (string $url) use ($response): array {
            $this->asked[] = $url;
            if ($response === null) {
                throw new \RuntimeException('network down');
            }
            return $response;
        });
    }

    private static function release(string $tag, string $repo = 'Dragonsys/bnt-enhanced'): array
    {
        return ['status' => 200, 'body' => json_encode(['tag_name' => $tag, 'html_url' => "https://github.com/$repo/releases/tag/$tag", 'name' => 'ignored'])];
    }

    /** The version that is newer than this one in its PATCH, whatever this one is. */
    private static function nextPatch(): string
    {
        [$major, $minor, $patch] = array_map('intval', explode('.', explode('-', Version::CURRENT)[0]));
        return "$major.$minor." . ($patch + 1);
    }

    public function testTheVersionIsOneValidSettingShownEverywhere(): void
    {
        $this->assertNotNull(Version::normalise(Version::CURRENT), 'src/Version.php holds MAJOR.MINOR.PATCH[-dev|-rc.N]');
        $this->assertSame(Version::CURRENT, (require dirname(__DIR__, 2) . '/config/config.php')['game']['version'], 'config reads it');
        $this->assertSame('BlackNova Traders ' . Version::CURRENT, Version::display());
        $this->assertSame('2.1.0', Version::normalise('v2.1.0'));
        $this->assertNull(Version::normalise('v2.1'));
        $this->assertNull(Version::normalise('2.1.0-beta'));
        $this->assertTrue(Version::isNewer('2.1.0', '2.1.0-rc.1'));
        $this->assertTrue(Version::isNewer('2.1.0-rc.1', '2.1.0-dev'));
        $this->assertTrue(Version::isNewer('2.10.0', '2.9.0'));
        $this->assertFalse(Version::isNewer('2.0.0', '2.0.0'));
        $this->assertFalse(Version::isNewer('nonsense', '2.0.0'));
    }

    public function testTheRepositoryComesFromTheSourceUrlOrTheSetting(): void
    {
        $this->assertSame('Dragonsys/bnt-enhanced', $this->checker(null)->repository());
        $this->assertSame('Dragonsys/bnt-enhanced', $this->checker(null, [], 'https://github.com/Dragonsys/bnt-enhanced.git')->repository());
        $this->assertSame('someone/fork', $this->checker(null, ['repository' => 'someone/fork'])->repository(), 'the setting wins');
        $this->assertNull($this->checker(null, [], 'https://git.example.com/me/bnt')->repository(), 'not on GitHub');
        $this->assertNull($this->checker(null, ['repository' => 'bad/../name?x'])->repository());
    }

    public function testANewerReleaseIsFoundAndStored(): void
    {
        $next = self::nextPatch();
        $check = $this->checker(self::release("v$next"));
        $this->assertContains("Latest release $next", $check->run());
        $this->assertSame(['https://api.github.com/repos/Dragonsys/bnt-enhanced/releases/latest'], $this->asked);
        $status = $check->status();
        $this->assertTrue($status['newer']);
        $this->assertSame($next, $status['last']['latest']);
        $this->assertSame("https://github.com/Dragonsys/bnt-enhanced/releases/tag/v$next", $status['last']['url']);
    }

    public function testTheSameOrAnOlderReleaseIsNoNotice(): void
    {
        $this->assertContains('up to date', $this->checker(self::release('v' . Version::CURRENT))->run());
        $this->assertFalse($this->checker(null)->status()['newer']);
        $this->checker(self::release('v1.0.0'))->run();
        $this->assertFalse($this->checker(null)->status()['newer']);
    }

    public function testNoReleaseYetFailuresAndBadAnswers(): void
    {
        $this->assertContains('No release published yet', $this->checker(['status' => 404, 'body' => '{}'])->run());
        $next = self::nextPatch();
        $this->checker(self::release("v$next"))->run();

        // A failed check keeps the release found before and says why.
        $this->assertContains('could not reach GitHub', $this->checker(null)->run());
        $last = $this->checker(null)->status();
        $this->assertSame($next, $last['last']['latest']);
        $this->assertFalse($last['last']['ok']);
        $this->assertTrue($last['newer']);
        $this->assertContains('HTTP 403', $this->checker(['status' => 403, 'body' => 'rate limited'])->run());

        // Untrusted answers: a tag that is not a version, a page in another repository, broken JSON.
        foreach ([self::release('latest'), self::release('v9.9.9', 'evil/repo'), ['status' => 200, 'body' => 'not json']] as $bad) {
            $this->assertContains('was not a release', $this->checker($bad)->run());
        }
        $this->assertSame($next, $this->checker(null)->status()['last']['latest'], 'still the last good answer');
    }

    public function testSwitchedOffItAsksNothing(): void
    {
        $this->assertSame('Update check is off', $this->checker(self::release('v99.0.0'), ['enabled' => false])->run());
        $this->assertSame([], $this->asked);
        $this->assertNull($this->checker(null)->status()['last']);
    }
}
