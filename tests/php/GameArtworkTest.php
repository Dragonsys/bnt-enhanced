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
            $this->assertSame('/assets/art/ship-' . $type . '.webp', $url);
            $file = dirname(__DIR__, 2) . '/public' . $url;
            $this->assertTrue(is_file($file), "missing $file");
            $size = getimagesize($file);
            $this->assertSame([1254, 1254, 'image/webp'], [$size[0], $size[1], $size['mime']], "$type picture size");
        }
        $this->assertSame('/assets/art/ship-balanced.webp', GameArtwork::ship('freighter'));
        $this->assertSame('/assets/art/ship-balanced.webp', GameArtwork::ship('../x'));
    }
}
