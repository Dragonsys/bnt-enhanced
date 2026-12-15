<?php

declare(strict_types=1);

namespace BNT\Tests;

/** Issue #189: on Admin -> Backups the Download link and the Delete button come out the same size. */
final class BackupButtonsTest extends TestCase
{
    private function read(string $path): string
    {
        return str_replace("\r\n", "\n", (string)file_get_contents(dirname(__DIR__, 2) . '/' . $path));
    }

    public function testDownloadAndDeleteShareOneClassInsideOneActionRow(): void
    {
        $view = $this->read('src/Views/admin_backups.php');
        $this->assertTrue(preg_match('~<div class="backup-actions">(.*?)</div>~s', $view, $m) === 1, 'the buttons sit in the backup-actions row');
        $row = $m[1];
        $this->assertTrue(preg_match('~<a class="btn" href="[^"]*/download">Download</a>~', $row) === 1, 'Download is a .btn link');
        $this->assertTrue(preg_match('~<button class="btn" type="submit".*>Delete</button>~', $row) === 1, 'Delete is a .btn button');
        $this->assertTrue(preg_match('~<form [^\n]*/delete"[^\n]*>~', $row, $f) === 1, 'Delete has its own form');
        $this->assertNotContains('style=', $f[0], 'the form around Delete adds no inline size of its own');
    }

    public function testStylesheetGivesLinksAndButtonsTheSameBox(): void
    {
        $css = $this->read('public/assets/css/space.css');
        $this->assertTrue(preg_match('~a\.btn, button\.btn \{([^}]*)\}~', $css, $m) === 1, 'one rule for link and button .btn');
        foreach (['box-sizing: border-box', 'font-family: inherit', 'line-height: inherit'] as $decl) {
            $this->assertContains($decl, $m[1], 'shared .btn rule sets ' . $decl);
        }
        $this->assertTrue(preg_match('~\.backup-actions form \{[^}]*display: contents~', $css) === 1, 'the form adds no box of its own');
        $this->assertTrue(preg_match('~\.backup-actions \.btn \{[^}]*width: auto[^}]*margin: 0~', $css) === 1, 'no stretched or offset phone button');
    }
}
