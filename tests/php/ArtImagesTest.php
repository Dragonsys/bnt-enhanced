<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\ArtImages;
use BNT\Core\GameArtwork;
use BNT\Services\PageStyle;

/** Issue #166, part 2: the admin's own pictures (ArtImages), and the game using them in place of the shipped ones. */
final class ArtImagesTest extends TestCase
{
    private string $dir = '';
    /** @var list<string> */
    private array $scratch = [];

    public function skipReason(): ?string
    {
        return function_exists('imagecreatetruecolor') && function_exists('imagewebp') ? null : 'PHP GD with WebP support is needed to make test pictures';
    }

    public function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/bnt_art_up_' . bin2hex(random_bytes(5));
        ArtImages::$dir = $this->dir;
        ArtImages::$engineOverride = null;
    }

    public function tearDown(): void
    {
        ArtImages::$dir = null;
        ArtImages::$engineOverride = null;
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            is_file($f) && unlink($f);
        }
        @rmdir($this->dir);
        foreach ($this->scratch as $f) {
            @unlink($f);
        }
        $this->scratch = [];
    }

    /** A test picture file under a name that says nothing about its content. The picture has a transparent corner. */
    private function picture(string $format, int $w, int $h, string $name = 'upload.bin'): string
    {
        $img = imagecreatetruecolor($w, $h);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, (int)imagecolorallocatealpha($img, 0, 0, 0, 127));
        imagefilledrectangle($img, (int)($w / 4), (int)($h / 4), (int)($w * 3 / 4), (int)($h * 3 / 4), (int)imagecolorallocatealpha($img, 200, 60, 40, 0));
        $file = sys_get_temp_dir() . '/bnt_art_src_' . bin2hex(random_bytes(5)) . '_' . $name;
        match ($format) {
            'png' => imagepng($img, $file),
            'jpeg' => imagejpeg($img, $file, 90),
            'webp' => imagewebp($img, $file, 90),
        };
        $this->scratch[] = $file;
        return $file;
    }

    private function text(string $content, string $name): string
    {
        $file = sys_get_temp_dir() . '/bnt_art_txt_' . bin2hex(random_bytes(5)) . '_' . $name;
        file_put_contents($file, $content);
        $this->scratch[] = $file;
        return $file;
    }

    public function testTheSlotsAreTheGamesPicturesAndEveryOneHasAShippedOriginal(): void
    {
        $expected = ['logo', 'ship-balanced', 'ship-merchant', 'ship-phantom', 'ship-scout', 'ship-seeker', 'ship-warship',
            'station-orbital', 'station-base', 'planet-terran', 'planet-pirate', 'planet-federation', 'planet-npc', 'planet-player',
            'sector-nebula', 'background'];
        $this->assertSame($expected, array_keys(ArtImages::SLOTS));
        $shipped = array_map('basename', glob(dirname(__DIR__, 2) . '/public/assets/art/*.webp'));
        sort($shipped);
        $names = array_map(fn($s) => $s . '.webp', $expected);
        sort($names);
        $this->assertSame($names, $shipped, 'the slots are exactly the shipped pictures');
        foreach (ArtImages::SLOTS as $slot => $def) {
            $this->assertTrue(isset(ArtImages::SHAPES[$def['shape']]), "$slot has a known shape");
            $this->assertTrue(is_file(dirname(__DIR__, 2) . '/public' . ArtImages::shippedPath($slot)), "$slot has its shipped original");
            [$tw, $th] = ArtImages::target($slot);
            $this->assertTrue($tw > 0 && $th > 0, "$slot has a target size");
        }
        foreach (['ship-scout', 'station-base', 'planet-player'] as $square) {
            $this->assertSame('square', ArtImages::SLOTS[$square]['shape']);
        }
        $this->assertSame('wide', ArtImages::SLOTS['sector-nebula']['shape']);
        $this->assertSame('wide', ArtImages::SLOTS['background']['shape']);
        $this->assertSame('banner', ArtImages::SLOTS['logo']['shape'], 'the logo is wide and short, kept with its transparency');
        $this->assertSame([1200, 400], ArtImages::target('logo'));
        $this->assertFalse(ArtImages::isSlot('../config/config'));
        $this->assertFalse(ArtImages::isSlot('nope'));
        // The shipped pictures are valid in their own slots.
        $art = new ArtImages($this->dir);
        foreach (ArtImages::SLOTS as $slot => $def) {
            $info = getimagesize(dirname(__DIR__, 2) . '/public' . ArtImages::shippedPath($slot));
            $ratio = $info[0] / $info[1];
            [$min, $max] = ArtImages::rules($slot)['ratio'];
            $this->assertTrue($ratio >= $min && $ratio <= $max, "the shipped $slot fits its own slot's shape ($ratio)");
        }
        $this->assertSame(16, count($art->describe()));
    }

    public function testTheTypeComesFromTheContentNotTheNameOrTheBrowser(): void
    {
        $art = new ArtImages($this->dir);
        // A PNG called .jpg is a PNG; a JPEG called .png is a JPEG; a WebP called .gif is a WebP.
        $r = $art->inspect($this->picture('png', 600, 500, 'ship.jpg'), 'ship-scout');
        $this->assertSame([true, 'png', 600, 500], [$r['ok'], $r['type'], $r['width'], $r['height']]);
        $r = $art->inspect($this->picture('jpeg', 600, 500, 'ship.png'), 'ship-scout');
        $this->assertSame([true, 'jpeg'], [$r['ok'], $r['type']]);
        $r = $art->inspect($this->picture('webp', 600, 500, 'ship.gif'), 'ship-scout');
        $this->assertSame([true, 'webp'], [$r['ok'], $r['type']]);

        // Text, PHP code, an HTML page and a GIF are refused whatever they are called.
        foreach ([['hello, not a picture', 'a.png'], ['<?php echo 1;', 'b.png'], ['<html><script>1</script></html>', 'c.webp'],
                  ["GIF89a\x01\x00\x01\x00\x00\x00\x00;<?php system('id');", 'd.png'], ['<svg xmlns="http://www.w3.org/2000/svg"/>', 'e.png']] as [$content, $name]) {
            $r = $art->inspect($this->text($content, $name), 'ship-scout');
            $this->assertFalse($r['ok'], "$name is refused");
            $this->assertContains('not a PNG, JPEG or WebP', (string)$r['error'], "$name: the reason says why");
        }
        $this->assertFalse($art->inspect($this->text('', 'empty.png'), 'ship-scout')['ok'], 'an empty file');
        $this->assertFalse($art->inspect($this->picture('png', 600, 500), 'no-such-slot')['ok'], 'an unknown slot');
    }

    public function testTheShapeAndSizeLimitsAreEnforcedWithAClearMessage(): void
    {
        $art = new ArtImages($this->dir);
        $wideForSquare = $art->inspect($this->picture('png', 1600, 900), 'ship-scout');
        $this->assertFalse($wideForSquare['ok']);
        $this->assertContains('nearly square', (string)$wideForSquare['error']);
        $this->assertContains('1600 x 900', (string)$wideForSquare['error']);
        $tallForSquare = $art->inspect($this->picture('png', 400, 900), 'planet-terran');
        $this->assertFalse($tallForSquare['ok'], 'a tall picture is not square either');
        $this->assertTrue($art->inspect($this->picture('png', 700, 520), 'planet-terran')['ok'], 'a little off square is fine');

        $squareForWide = $art->inspect($this->picture('png', 1200, 1200), 'background');
        $this->assertFalse($squareForWide['ok']);
        $this->assertContains('wide picture', (string)$squareForWide['error']);
        $this->assertTrue($art->inspect($this->picture('png', 1600, 900), 'background')['ok']);
        $this->assertTrue($art->inspect($this->picture('png', 1536, 1024), 'sector-nebula')['ok']);

        $small = $art->inspect($this->picture('png', 100, 100), 'ship-scout');
        $this->assertFalse($small['ok']);
        $this->assertContains('at least 256', (string)$small['error']);
        $this->assertFalse($art->inspect($this->picture('png', 800, 450), 'background')['ok'], 'a background narrower than 1024 is refused');

        // Too many pixels is refused from the header, before anything is decoded: a PNG header that claims 9000 x 9000.
        $huge = $this->text("\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR" . pack('N2', 9000, 9000) . "\x08\x06\x00\x00\x00\x00\x00\x00\x00", 'huge.png');
        $r = $art->inspect($huge, 'ship-scout');
        $this->assertFalse($r['ok']);
        $big = $art->inspect($this->picture('png', 4000, 4000), 'ship-scout');   // 16 megapixels
        $this->assertFalse($big['ok']);
        $this->assertContains('largest allowed', (string)$big['error']);

        // The file size limit.
        $heavy = $this->text(str_repeat("\0", ArtImages::MAX_BYTES + 1), 'heavy.png');
        $r = $art->inspect($heavy, 'ship-scout');
        $this->assertFalse($r['ok']);
        $this->assertContains('limit is 8 MB', (string)$r['error']);
    }

    public function testStoringReencodesToWebpAndKeepsTransparency(): void
    {
        $art = new ArtImages($this->dir);
        $source = $this->picture('png', 600, 500);
        $r = $art->store('ship-scout', $source);
        $this->assertTrue($r['ok'], (string)$r['error']);
        $this->assertSame([600, 500], [$r['width'], $r['height']]);

        $stored = $this->dir . '/ship-scout.webp';
        $head = (string)file_get_contents($stored, false, null, 0, 12);
        $this->assertSame(['RIFF', 'WEBP'], [substr($head, 0, 4), substr($head, 8, 4)], 'a WebP file made by the server');
        $this->assertSame(IMAGETYPE_WEBP, getimagesize($stored)[2]);
        $img = imagecreatefromwebp($stored);
        $this->assertTrue((imagecolorat($img, 2, 2) >> 24 & 0x7F) >= 120, 'the transparent corner is still transparent');
        $this->assertTrue((imagecolorat($img, 300, 250) >> 24 & 0x7F) <= 5, 'the middle is solid');
        $this->assertSame(['ship-scout.webp'], array_values(array_diff(scandir($this->dir), ['.', '..', '.htaccess'])), 'only the slot file is left, named by the game');
        $this->assertTrue(is_file($this->dir . '/.htaccess'), 'the folder refuses direct web access under Apache');

        // Nothing but pixels is copied: a PNG with code after its end comes out clean.
        $tricky = $this->picture('png', 600, 500, 'tricky.png');
        file_put_contents($tricky, '<?php system($_GET["c"]); ?>', FILE_APPEND);
        $this->assertTrue($art->store('ship-seeker', $tricky)['ok']);
        $this->assertNotContains('<?php', (string)file_get_contents($this->dir . '/ship-seeker.webp'), 'nothing else rides along in the stored file');

        // A JPEG upload is stored as WebP too.
        $this->assertTrue($art->store('station-base', $this->picture('jpeg', 640, 640, 'x.png'))['ok']);
        $this->assertSame(IMAGETYPE_WEBP, getimagesize($this->dir . '/station-base.webp')[2]);
    }

    /** Issue #309: the logo slot takes a wide, short picture (about three times wider than tall) and keeps its transparency. */
    public function testTheLogoSlotTakesAWideShortPicture(): void
    {
        $art = new ArtImages($this->dir);
        $this->assertTrue($art->inspect($this->picture('png', 1200, 403), 'logo')['ok'], 'the shipped shape is fine');
        $this->assertTrue($art->inspect($this->picture('png', 900, 300), 'logo')['ok']);

        $square = $art->inspect($this->picture('png', 1200, 1200), 'logo');
        $this->assertFalse($square['ok'], 'a square picture is not a logo shape');
        $this->assertContains('wide picture', (string)$square['error']);
        $this->assertFalse($art->inspect($this->picture('png', 1600, 900), 'logo')['ok'], 'a landscape picture is too tall for the logo slot');
        $this->assertFalse($art->inspect($this->picture('png', 2000, 300), 'logo')['ok'], 'and a thin strip is too flat');
        $small = $art->inspect($this->picture('png', 400, 133), 'logo');
        $this->assertFalse($small['ok']);
        $this->assertContains('at least 600 pixels wide', (string)$small['error']);

        $r = $art->store('logo', $this->picture('png', 3000, 1000));
        $this->assertSame([2000, 667], [$r['width'], $r['height']], 'wider than 2000 px is scaled down');
        $r = $art->store('logo', $this->picture('png', 1200, 400));
        $this->assertSame([1200, 400], [$r['width'], $r['height']], 'a picture within the limits keeps its size');
        $this->assertSame([1200, 400], array_slice(getimagesize($this->dir . '/logo.webp'), 0, 2));
        $this->assertSame(1, preg_match('#^/art/logo\.webp\?v=\d+$#', (string)ArtImages::customUrl('logo')), 'the upload is linked with its version');
        $corner = imagecreatefromwebp($this->dir . '/logo.webp');
        $this->assertSame(127, (imagecolorat($corner, 0, 0) >> 24) & 0x7F, 'the transparent corner stays transparent');
        $this->assertTrue($art->restore('logo'));
        $this->assertNull(ArtImages::customUrl('logo'), 'the shipped logo shows again after a restore');
    }

    public function testLargePicturesAreScaledDownToTheSlotsLargestSize(): void
    {
        $art = new ArtImages($this->dir);
        $r = $art->store('planet-npc', $this->picture('png', 2000, 1800));
        $this->assertTrue($r['ok'], (string)$r['error']);
        $this->assertSame([1280, 1152], [$r['width'], $r['height']], 'the long side is 1280');
        $this->assertSame([1280, 1152], array_slice(getimagesize($this->dir . '/planet-npc.webp'), 0, 2));
        $r = $art->store('background', $this->picture('png', 3200, 1800));
        $this->assertSame([2560, 1440], [$r['width'], $r['height']], 'a wide picture is 2560 wide at most');
        $r = $art->store('sector-nebula', $this->picture('png', 1536, 1024));
        $this->assertSame([1536, 1024], [$r['width'], $r['height']], 'a picture within the limits keeps its size');
    }

    public function testARefusedUploadLeavesTheCurrentPictureAlone(): void
    {
        $art = new ArtImages($this->dir);
        $this->assertTrue($art->store('ship-scout', $this->picture('png', 600, 500))['ok']);
        $before = file_get_contents($this->dir . '/ship-scout.webp');
        $r = $art->store('ship-scout', $this->text('<?php nope', 'x.png'));
        $this->assertFalse($r['ok']);
        $this->assertSame($before, file_get_contents($this->dir . '/ship-scout.webp'));
        $this->assertSame(['.htaccess', 'ship-scout.webp'], array_values(array_diff(scandir($this->dir), ['.', '..'])), 'no temporary files are left');
    }

    public function testTheGameUsesAnUploadAndFallsBackWhenItIsMissingOrBroken(): void
    {
        $public = dirname(__DIR__, 2) . '/public';
        $art = new ArtImages($this->dir);
        $this->assertSame(1, preg_match('#^/assets/art/ship-scout\.webp\?v=\d+$#', GameArtwork::ship('scout')), 'the shipped picture to start with');
        $this->assertNull(GameArtwork::nebula());

        $uploads = ['ship-scout' => 'png', 'ship-balanced' => 'png', 'station-orbital' => 'png', 'station-base' => 'png', 'planet-terran' => 'png',
            'planet-pirate' => 'png', 'planet-federation' => 'png', 'planet-npc' => 'png', 'planet-player' => 'png'];
        foreach ($uploads as $slot => $format) {
            $this->assertTrue($art->store($slot, $this->picture($format, 500, 500))['ok'], $slot);
        }
        $this->assertTrue($art->store('sector-nebula', $this->picture('png', 1536, 1024))['ok']);
        $this->assertTrue($art->store('background', $this->picture('png', 1600, 900))['ok']);

        $link = fn(string $slot): string => '/art/' . $slot . '.webp?v=' . filemtime($this->dir . '/' . $slot . '.webp');
        $this->assertSame($link('ship-scout'), GameArtwork::ship('scout'));
        $this->assertSame($link('ship-balanced'), GameArtwork::ship('balanced'));
        $this->assertSame($link('ship-balanced'), GameArtwork::ship('freighter'), 'an unknown ship type shows the balanced ship, upload included');
        $this->assertSame($link('station-orbital'), GameArtwork::station());
        $this->assertSame($link('station-base'), GameArtwork::starbase());
        $this->assertSame($link('planet-terran'), GameArtwork::planet());
        $this->assertSame($link('planet-pirate'), GameArtwork::planet(null, 'xenobe'));
        $this->assertSame($link('planet-federation'), GameArtwork::planetPicture('police')['src']);
        $this->assertSame($link('planet-npc'), GameArtwork::planetPicture('guild')['src']);
        $this->assertSame($link('planet-npc'), GameArtwork::planetPicture('free')['src']);
        $this->assertSame($link('planet-player'), GameArtwork::planetPicture(GameArtwork::PLAYER)['src']);
        $this->assertSame('A pirate-held planet', GameArtwork::planetPicture('xenobe')['alt'], 'the description follows the owner, not the file');
        $this->assertSame($link('planet-pirate'), GameArtwork::sectorPlanetPicture([['owner_faction' => 'player'], ['owner_faction' => 'xenobe']])['src']);
        $this->assertSame($link('sector-nebula'), GameArtwork::nebula());
        $this->assertSame($link('background'), PageStyle::backgroundUrl());
        // An upload that is not replaced keeps the other slots on their shipped pictures.
        $this->assertSame(1, preg_match('#^/assets/art/ship-merchant\.webp\?v=\d+$#', GameArtwork::ship('merchant')));

        // A missing file: the shipped picture again.
        $this->assertTrue($art->restore('ship-scout'));
        $this->assertSame(1, preg_match('#^/assets/art/ship-scout\.webp\?v=\d+$#', GameArtwork::ship('scout')));

        // A broken file (not a picture, empty, or a picture of another kind) is ignored.
        foreach (['not a picture at all', '', file_get_contents($this->picture('png', 400, 400))] as $junk) {
            file_put_contents($this->dir . '/ship-scout.webp', $junk);
            $this->assertSame(1, preg_match('#^/assets/art/ship-scout\.webp\?v=\d+$#', GameArtwork::ship('scout')), 'a broken upload falls back');
            $this->assertFalse($art->hasCustom('ship-scout'));
        }
        unlink($this->dir . '/background.webp');
        $this->assertSame(1, preg_match('#^/assets/art/background\.webp\?v=\d+$#', (string)PageStyle::backgroundUrl()), 'the shipped background returns');
        $this->assertTrue(is_file($public . '/assets/art/ship-scout.webp'), 'shipped originals are untouched');
    }

    public function testRestoreDeletesTheUploadOnly(): void
    {
        $art = new ArtImages($this->dir);
        $this->assertFalse($art->restore('ship-scout'), 'nothing to restore yet');
        $this->assertTrue($art->store('ship-scout', $this->picture('png', 500, 500))['ok']);
        $this->assertTrue($art->store('ship-merchant', $this->picture('png', 500, 500))['ok']);
        $original = md5_file(dirname(__DIR__, 2) . '/public/assets/art/ship-scout.webp');
        $this->assertTrue($art->hasCustom('ship-scout'));
        $this->assertTrue($art->restore('ship-scout'));
        $this->assertFalse($art->hasCustom('ship-scout'));
        $this->assertFalse(is_file($this->dir . '/ship-scout.webp'));
        $this->assertTrue($art->hasCustom('ship-merchant'), 'another slot is not touched');
        $this->assertSame($original, md5_file(dirname(__DIR__, 2) . '/public/assets/art/ship-scout.webp'), 'the shipped original is the same file');
        $this->assertFalse($art->restore('../config/config'), 'only slots can be restored');
        $this->assertTrue(is_file(dirname(__DIR__, 2) . '/config/config.php'));
    }

    public function testAReplacedPictureGetsANewVersionEvenWithinOneSecond(): void
    {
        $art = new ArtImages($this->dir);
        $this->assertTrue($art->store('ship-scout', $this->picture('png', 500, 500))['ok']);
        $first = ArtImages::customUrl('ship-scout');
        $this->assertTrue($art->store('ship-scout', $this->picture('png', 520, 500))['ok']);
        $second = ArtImages::customUrl('ship-scout');
        $this->assertTrue($first !== $second, "the link changes: $first / $second");
    }

    public function testWithoutWebpSupportUploadsAreRefusedPlainly(): void
    {
        ArtImages::$engineOverride = 'none';
        $this->assertNull(ArtImages::engine());
        $art = new ArtImages($this->dir);
        $r = $art->store('ship-scout', $this->picture('png', 500, 500));
        $this->assertFalse($r['ok']);
        $this->assertContains('cannot write WebP', (string)$r['error']);
        $this->assertFalse(is_dir($this->dir), 'nothing was created');
        // The game still shows the shipped pictures.
        $this->assertSame(1, preg_match('#^/assets/art/ship-scout\.webp\?v=\d+$#', GameArtwork::ship('scout')));
    }
}
