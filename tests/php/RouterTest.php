<?php

declare(strict_types=1);

namespace BNT\Tests;

/** public/router.php is only for PHP's built-in server; anywhere else it must do nothing. */
final class RouterTest extends TestCase
{
    public function testOutsideTheBuiltInServerTheRouterRunsNothing(): void
    {
        $router = dirname(__DIR__, 2) . '/public/router.php';
        $proc = proc_open([PHP_BINARY, $router], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
            ['REQUEST_URI' => '/setup/'] + getenv());
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($proc));
        $this->assertSame('', $out, 'no page and no error: neither the installer nor the game ran');
    }

    public function testOnlyTheInstallerFolderHasItsOwnScript(): void
    {
        $src = (string)file_get_contents(dirname(__DIR__, 2) . '/public/router.php');
        $this->assertContains("const OWN_INDEX = ['/setup' => __DIR__ . '/setup/index.php'];", $src);
        $this->assertFalse(str_contains($src, 'require __DIR__ . rtrim('), 'the request path never names the included file');
    }
}
