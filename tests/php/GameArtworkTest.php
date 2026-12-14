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
