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
}
