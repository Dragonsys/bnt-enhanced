#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Draws the game's icon and writes public/favicon.ico (16, 32, 48, 64, 128 and 256 px) and
 * public/apple-touch-icon.png (180 px): a ringed blue planet on the game's dark navy, with an amber orbit ring.
 *
 *   php scripts/make_favicon.php
 *
 * Needs the GD extension. The output is committed, so this only needs running after changing the design.
 */

if (!extension_loaded('gd')) {
    fwrite(STDERR, "The GD extension is needed.\n");
    exit(1);
}

const S = 1024;   // drawn at 1024 px, then scaled down for each size

function rgba(\GdImage $im, int $hex, int $alpha = 0): int
{
    return imagecolorallocatealpha($im, ($hex >> 16) & 255, ($hex >> 8) & 255, $hex & 255, $alpha);
}

function mix(int $a, int $b, float $t): int
{
    $c = 0;
    foreach ([16, 8, 0] as $shift) {
        $c |= (int)round((($a >> $shift) & 255) * (1 - $t) + (($b >> $shift) & 255) * $t) << $shift;
    }
    return $c;
}

/** Points on the orbit ring (an ellipse around the planet, tilted), from angle $from to $to. */
function ring(float $cx, float $cy, float $from, float $to): array
{
    [$rx, $ry, $tilt] = [430, 125, deg2rad(-22)];
    $pts = [];
    for ($a = $from; $a <= $to + 1e-9; $a += M_PI / 180) {
        [$x, $y] = [$rx * cos($a), $ry * sin($a)];
        $pts[] = [$cx + $x * cos($tilt) - $y * sin($tilt), $cy + $x * sin($tilt) + $y * cos($tilt)];
    }
    return $pts;
}

function strokeRing(\GdImage $im, array $pts, int $color, int $width): void
{
    imagesetthickness($im, $width);
    for ($i = 1, $n = count($pts); $i < $n; $i++) {
        imageline($im, (int)$pts[$i - 1][0], (int)$pts[$i - 1][1], (int)$pts[$i][0], (int)$pts[$i][1], $color);
    }
    foreach ($pts as [$x, $y]) {   // round the joins
        imagefilledellipse($im, (int)$x, (int)$y, $width, $width, $color);
    }
    imagesetthickness($im, 1);
}

function draw(): \GdImage
{
    $im = imagecreatetruecolor(S, S);
    imagealphablending($im, false);
    imagesavealpha($im, true);
    imagefill($im, 0, 0, rgba($im, 0, 127));
    imagealphablending($im, true);

    // Rounded tile with the site's navy gradient.
    $radius = 200;
    for ($y = 0; $y < S; $y++) {
        $dy = max(0, $radius - $y, $y - (S - 1 - $radius));
        $inset = $dy ? (int)ceil($radius - sqrt($radius * $radius - $dy * $dy)) : 0;
        imageline($im, $inset, $y, S - 1 - $inset, $y, rgba($im, mix(0x22305a, 0x0d1222, $y / S)));
    }

    // A few stars.
    foreach ([[170, 190, 22], [820, 150, 16], [880, 420, 12], [150, 780, 14], [700, 880, 18], [300, 120, 10]] as [$x, $y, $d]) {
        imagefilledellipse($im, $x, $y, $d, $d, rgba($im, 0xdfe9ff));
    }

    [$cx, $cy, $r] = [500, 540, 290];
    $back = ring($cx, $cy, M_PI, 2 * M_PI);    // the far half, behind the planet
    $front = ring($cx, $cy, 0, M_PI);          // the near half, in front
    strokeRing($im, $back, rgba($im, 0xb9772a), 46);

    // The planet: shaded from a light point upper left to a dark limb.
    for ($i = $r; $i > 0; $i -= 2) {
        $t = $i / $r;
        $ox = (1 - $t) * -110;
        $oy = (1 - $t) * -110;
        $color = mix(0x8fd3ff, 0x0f3f73, $t ** 1.4);
        imagefilledellipse($im, (int)($cx + $ox), (int)($cy + $oy), $i * 2, $i * 2, rgba($im, $color));
    }

    strokeRing($im, $front, rgba($im, 0xf5b041), 46);
    return $im;
}

function scaled(\GdImage $src, int $size): string
{
    $im = imagecreatetruecolor($size, $size);
    imagealphablending($im, false);
    imagesavealpha($im, true);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    imagecopyresampled($im, $src, 0, 0, 0, 0, $size, $size, S, S);
    ob_start();
    imagepng($im, null, 9);
    return (string)ob_get_clean();
}

$art = draw();
$sizes = [16, 32, 48, 64, 128, 256];
$pngs = array_map(fn($s) => scaled($art, $s), $sizes);

// ICO: a 6-byte header, a 16-byte entry per image, then the images (PNG data, which every current browser reads).
$ico = pack('vvv', 0, 1, count($sizes));
$offset = 6 + 16 * count($sizes);
foreach ($sizes as $i => $size) {
    $ico .= pack('CCCCvvVV', $size % 256, $size % 256, 0, 0, 1, 32, strlen($pngs[$i]), $offset);
    $offset += strlen($pngs[$i]);
}
$ico .= implode('', $pngs);

$public = dirname(__DIR__) . '/public';
file_put_contents($public . '/favicon.ico', $ico);
file_put_contents($public . '/apple-touch-icon.png', scaled($art, 180));
echo "Wrote public/favicon.ico (" . strlen($ico) . " bytes) and public/apple-touch-icon.png\n";
