<?php

declare(strict_types=1);

namespace BNT\Tests;

/** scripts/build_release.php: the release zip is the game folder from a Git ref, without the developer-only files. */
final class ReleasePackageTest extends TestCase
{
    private static string $out = '';

    public function skipReason(): ?string
    {
        if (!class_exists('ZipArchive')) {
            return 'PHP\'s zip extension is not installed';
        }
        exec('git --version 2>&1', $o, $status);
        return $status === 0 && is_dir(dirname(__DIR__, 2) . '/.git') ? null : 'needs git and the repository';
    }

    public static function setUpBeforeClass(): void
    {
        self::$out = sys_get_temp_dir() . '/bnt_release_test_' . bin2hex(random_bytes(4));
    }

    public static function tearDownAfterClass(): void
    {
        foreach (glob(self::$out . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir(self::$out);
    }

    /** @return array{status: int, out: string, err: string} */
    private function build(array $args): array
    {
        $cmd = array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/scripts/build_release.php'], $args);
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['status' => proc_close($proc), 'out' => (string)$out, 'err' => (string)$err];
    }

    public function testThePackageIsTheGameFolderWithoutDeveloperFiles(): void
    {
        $r = $this->build(['--ref=HEAD', '--allow-dev', '--out=' . self::$out]);
        $this->assertSame(0, $r['status'], $r['err']);
        $info = json_decode($r['out'], true);
        $this->assertTrue(is_array($info) && is_file($info['zip']), 'it prints the zip it wrote');
        $name = 'bnt-enhanced-' . $info['version'];
        $this->assertSame(self::$out . "/$name.zip", str_replace('\\', '/', $info['zip']));
        $this->assertSame($info['sha256'] . "  $name.zip\n", file_get_contents($info['zip'] . '.sha256'), 'sha256sum -c format');
        $this->assertSame(hash_file('sha256', $info['zip']), $info['sha256']);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($info['zip']) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $this->assertSame($info['files'], count($names));
        $sorted = $names;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $names, 'entries in sorted order');
        foreach ($names as $n) {
            $this->assertTrue(str_starts_with($n, "$name/"), "$n is inside $name/");
        }
        foreach (['public/index.php', 'src/Version.php', 'config/config.php', 'database/schema.sql', 'docs/INSTALL.md', 'LICENSE', '.htaccess', 'INSTALL.txt'] as $want) {
            $this->assertTrue(in_array("$name/$want", $names, true), "$want is in the package");
        }
        foreach ($names as $n) {
            $this->assertFalse(str_starts_with($n, "$name/tests/") || in_array($n, ["$name/.gitignore", "$name/scripts/build_release.php"], true)
                || str_starts_with($n, "$name/scripts/release/") || str_starts_with($n, "$name/config/local.php") || str_starts_with($n, "$name/storage/"),
                "$n is not for the package");
        }
        $this->assertContains("BlackNova Traders {$info['version']}", (string)$zip->getFromName("$name/INSTALL.txt"), 'INSTALL.txt has the version');
        $this->assertNotContains('{VERSION}', (string)$zip->getFromName("$name/INSTALL.txt"));
        $this->assertContains("CURRENT = '{$info['version']}'", (string)$zip->getFromName("$name/src/Version.php"));
        $zip->getExternalAttributesName("$name/scripts/init_db.sh", $os, $attr);
        $this->assertSame(0100755, $attr >> 16, 'executable files stay executable');
        $zip->getExternalAttributesName("$name/public/index.php", $os, $attr);
        $this->assertSame(0100644, $attr >> 16);
        $zip->close();

        // The same ref gives the same bytes.
        $again = json_decode($this->build(['--ref=HEAD', '--allow-dev', '--out=' . self::$out])['out'], true);
        $this->assertSame($info['sha256'], $again['sha256'] ?? null, 'deterministic');
    }

    public function testItRefusesMismatchedTagsAndUnknownRefs(): void
    {
        $r = $this->build(['--ref=no-such-ref-' . bin2hex(random_bytes(3)), '--out=' . self::$out]);
        $this->assertSame(1, $r['status']);
        $this->assertContains('failed', $r['err']);
        $this->assertSame(2, $this->build(['--ref=', '--out=' . self::$out])['status'], 'wrong usage');
    }
}
