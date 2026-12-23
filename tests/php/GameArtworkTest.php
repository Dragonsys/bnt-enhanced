<?php

declare(strict_types=1);

namespace BNT\Tests;

use BNT\Core\GameArtwork;
use BNT\Models\ShipType;

final class GameArtworkTest extends TestCase
{
    public function testEveryShipClassHasItsOwnPicture(): void
    {
        foreach (ShipType::TYPES as $type) {
            $url = GameArtwork::ship($type);
            $this->assertSame(1, preg_match('#^/assets/art/ship-' . $type . '\.webp\?v=\d+$#', $url), "versioned $type picture: $url");
            $file = dirname(__DIR__, 2) . '/public' . strtok($url, '?');
            $this->assertTrue(is_file($file), "missing $file");
            $this->assertTrimmedWebp($file, "$type picture");
        }
        $this->assertSame(GameArtwork::ship('balanced'), GameArtwork::ship('freighter'));
        $this->assertSame(GameArtwork::ship('balanced'), GameArtwork::ship('../x'));
    }

    public function testTheStationAndPlanetPicturesAreTrimmedAndVersioned(): void
    {
        // Versioned links, so a replaced picture shows at once behind a cache (issues #192, #194).
        $this->assertSame(1, preg_match('#^/assets/art/station-orbital\.webp\?v=\d+$#', GameArtwork::station()), 'versioned station');
        $this->assertSame(1, preg_match('#^/assets/art/planet-terran\.webp\?v=\d+$#', GameArtwork::planet()), 'versioned planet');
        $this->assertSame('/assets/art/planet-terran.webp', GameArtwork::planet(sys_get_temp_dir() . '/no-such-art-dir'), 'the plain link while the file is missing');
        foreach (['station-orbital', 'planet-terran'] as $name) {
            $this->assertTrimmedWebp(dirname(__DIR__, 2) . '/public/assets/art/' . $name . '.webp', "$name picture");
        }
    }

    /** Issue #309: the logo link carries the file's version and size; an upload wins, and nothing shows while both are missing. */
    public function testTheLogoIsVersionedAndAnUploadWins(): void
    {
        $logo = GameArtwork::logo();
        $this->assertNotNull($logo, 'the shipped logo exists');
        $this->assertSame(1, preg_match('#^/assets/art/logo\.webp\?v=\d+$#', $logo['src']), 'versioned logo: ' . $logo['src']);
        $file = dirname(__DIR__, 2) . '/public/assets/art/logo.webp';
        $size = getimagesize($file);
        $this->assertSame('image/webp', $size['mime']);
        $this->assertSame([$size[0], $size[1]], [$logo['width'], $logo['height']], 'the attributes are the file size');
        $this->assertTrue($size[0] >= 1000 && $size[0] / $size[1] > 2 && $size[0] / $size[1] < 5, "logo size {$size[0]}x{$size[1]}");
        $this->assertNull(GameArtwork::logo(sys_get_temp_dir() . '/no-such-art-dir'), 'no logo while the file is missing');

        $dir = sys_get_temp_dir() . '/bnt_logo_' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        copy($file, $dir . '/logo.webp');
        \BNT\Core\ArtImages::$dir = $dir;
        try {
            $custom = GameArtwork::logo();
            $this->assertSame(1, preg_match('#^/art/logo\.webp\?v=\d+$#', (string)$custom['src']), 'the upload is used: ' . $custom['src']);
            $this->assertSame([$size[0], $size[1]], [$custom['width'], $custom['height']]);
            file_put_contents($dir . '/logo.webp', 'not a picture');
            $this->assertSame($logo['src'], GameArtwork::logo()['src'], 'a damaged upload falls back to the shipped logo');
        } finally {
            \BNT\Core\ArtImages::$dir = null;
            @unlink($dir . '/logo.webp');
            @rmdir($dir);
        }
    }

    /** An art folder holding the named pictures (empty files: only their presence and time matter), for the faction planets. */
    private function artDir(array $files): string
    {
        $dir = sys_get_temp_dir() . '/bnt_art_' . bin2hex(random_bytes(4));
        mkdir($dir . '/assets/art', 0777, true);
        foreach ($files as $name) {
            touch($dir . '/assets/art/' . $name . '.webp');
        }
        return $dir;
    }

    /** Issue #188: NPC factions and players (outlaws too) own the planet pictures; unowned planets keep the terran one. */
    public function testEachPlanetOwnerKindHasItsOwnPictureOnceTheFileExists(): void
    {
        $dir = $this->artDir(['planet-terran', 'planet-pirate', 'planet-federation', 'planet-npc', 'planet-player']);
        $cases = [
            ['xenobe', 'planet-pirate', 'A pirate-held planet'],
            ['police', 'planet-federation', 'A Federation planet'],
            ['guild', 'planet-npc', 'An NPC-held planet'],
            ['free', 'planet-npc', 'An NPC-held planet'],
            ['player', 'planet-player', 'A player colony'],
            [null, 'planet-terran', 'A planet'],
            ['something-else', 'planet-terran', 'A planet'],
        ];
        foreach ($cases as [$faction, $file, $alt]) {
            $picture = GameArtwork::planetPicture($faction, $dir, 'A planet');
            $this->assertSame(1, preg_match('#^/assets/art/' . $file . '\.webp\?v=\d+$#', $picture['src']), "$faction: {$picture['src']}");
            $this->assertSame($alt, $picture['alt'], "$faction alt");
            $this->assertSame($picture['src'], GameArtwork::planet($dir, $faction), "$faction planet()");
        }
    }

    public function testAFactionPlanetShowsTheTerranPictureWhileItsOwnFileIsMissing(): void
    {
        $dir = $this->artDir(['planet-terran']);
        foreach (['xenobe', 'police', 'guild', 'free', 'player'] as $faction) {
            $picture = GameArtwork::planetPicture($faction, $dir, 'Planet seen from orbit');
            $this->assertSame(1, preg_match('#^/assets/art/planet-terran\.webp\?v=\d+$#', $picture['src']), "$faction falls back: {$picture['src']}");
            $this->assertSame('Planet seen from orbit', $picture['alt'], "$faction keeps the plain alt text while the terran picture shows");
        }
        // One file added later is used at once, with its version; the others still fall back.
        touch($dir . '/assets/art/planet-pirate.webp', 1700000000);
        $this->assertSame('/assets/art/planet-pirate.webp?v=1700000000', GameArtwork::planet($dir, 'xenobe'));
        $this->assertSame(1, preg_match('#^/assets/art/planet-terran\.webp\?v=\d+$#', GameArtwork::planet($dir, 'police')));
        $this->assertSame(1, preg_match('#^/assets/art/planet-terran\.webp\?v=\d+$#', GameArtwork::planet($dir, 'player')), 'a player colony falls back too');
        touch($dir . '/assets/art/planet-player.webp', 1700000001);
        $this->assertSame('/assets/art/planet-player.webp?v=1700000001', GameArtwork::planet($dir, 'player'), 'the player picture is used once its file is added');
        // No file at all: the plain terran link, as before.
        $this->assertSame('/assets/art/planet-terran.webp', GameArtwork::planet(sys_get_temp_dir() . '/no-such-art-dir', 'xenobe'));
    }

    public function testTheSectorSceneShowsTheMostNotableOwnerPicture(): void
    {
        $dir = $this->artDir(['planet-terran', 'planet-pirate', 'planet-federation', 'planet-npc', 'planet-player']);
        $pick = fn (array $factions): string => GameArtwork::sectorPlanetPicture(array_map(fn ($f) => ['owner_faction' => $f], $factions), $dir)['alt'];
        $this->assertSame('A pirate-held planet', $pick([null, 'guild', 'police', 'xenobe']), 'pirate beats everything');
        $this->assertSame('A Federation planet', $pick(['free', 'police', null]), 'Federation beats NPC and players');
        $this->assertSame('An NPC-held planet', $pick([null, 'player', 'free', 'player']), 'NPC beats players and unowned');
        $this->assertSame('An NPC-held planet', $pick(['guild']));
        $this->assertSame('A player colony', $pick([null, 'player', null]), 'a player beats unowned planets');
        $this->assertSame('A planet in this sector', $pick([null, null]), 'unowned planets keep the terran picture');
        $this->assertSame('A planet in this sector', $pick([]));
        // A planet row without the owner kind at all keeps the terran picture.
        $this->assertSame('A planet in this sector', GameArtwork::sectorPlanetPicture([['planet_id' => 1]], $dir)['alt']);
        // The most notable owner without a file falls back to the terran picture, not to the next owner's picture.
        $none = $this->artDir(['planet-terran', 'planet-npc']);
        $picture = GameArtwork::sectorPlanetPicture([['owner_faction' => 'xenobe'], ['owner_faction' => 'guild']], $none);
        $this->assertSame(1, preg_match('#^/assets/art/planet-terran\.webp\?v=\d+$#', $picture['src']), 'the pirate picture is missing: terran, not the NPC one');
        $this->assertSame('A planet in this sector', $picture['alt']);
        // A player colony without its file falls back to terran, whoever else is in the sector.
        $noPlayer = $this->artDir(['planet-terran', 'planet-npc']);
        $picture = GameArtwork::sectorPlanetPicture([['owner_faction' => 'player'], ['owner_faction' => null]], $noPlayer);
        $this->assertSame(1, preg_match('#^/assets/art/planet-terran\.webp\?v=\d+$#', $picture['src']));
    }

    /**
     * The scene pictures are WebP files cut to the artwork with a thin border (issues #192, #194), so the scene can put
     * them a few pixels from its edge: no longer the 1254-pixel squares with wide empty margins they were generated as.
     */
    private function assertTrimmedWebp(string $file, string $label): void
    {
        $this->assertTrue(is_file($file), "missing $file");
        $size = getimagesize($file);
        $this->assertSame('image/webp', $size['mime'], "$label type");
        $this->assertTrue($size[0] >= 900 && $size[0] <= 1254 && $size[1] >= 900 && $size[1] <= 1254, "$label size {$size[0]}x{$size[1]}");
        $this->assertTrue($size[0] !== $size[1] || $size[0] < 1254, "$label is trimmed, not the full generated square");
    }

    public function testStarbasesHaveTheirOwnPictureWithTheStationAsFallback(): void
    {
        $this->assertSame(1, preg_match('#^/assets/art/station-base\.webp\?v=\d+$#', GameArtwork::starbase()), 'versioned starbase picture');
        $this->assertTrimmedWebp(dirname(__DIR__, 2) . '/public' . GameArtwork::STARBASE, 'starbase picture');
        $this->assertSame('/assets/art/station-orbital.webp', GameArtwork::starbase(sys_get_temp_dir() . '/no-such-art-dir'), 'station while the file is missing');
    }

    /**
     * The port and planet banners clip whatever sticks out, so their picture must fit inside: no taller than the banner,
     * not starting above it, not pushed past its right edge, on any screen width (issue #179).
     */
    public function testTheBannerPictureFitsInsideTheBanner(): void
    {
        $css = (string)file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/space.css');
        preg_match_all('/\.world-art\s*\{([^}]*)\}/', $css, $rules);
        $this->assertTrue(count($rules[1]) >= 2, 'the banner picture rules (base and phone)');
        foreach ($rules[1] as $rule) {
            if (preg_match('/(?<![-\w])height:\s*([\d.]+)%/', $rule, $m)) {
                $this->assertTrue((float)$m[1] <= 100, "the picture is no taller than the banner: $rule");
            }
            $this->assertSame(0, preg_match('/(?<![-\w])(top|bottom|right):\s*-/', $rule), "the picture is not pushed out of the banner: $rule");
        }
    }
}
