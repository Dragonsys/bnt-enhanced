<?php

declare(strict_types=1);

namespace BNT\Core;

/**
 * The game's pictures and the admin's own replacements (issue #166, part 2).
 *
 * Every picture the game shows is a slot. Each slot maps to a shipped file in public/assets/art/ that is never
 * overwritten. Admin -> Images lets the admin upload a replacement per slot: it is checked by its content (not its name),
 * re-encoded to WebP so nothing else can hide in the file, and kept as storage/art/<slot>.webp (ART_DIR / art.dir to move
 * it), which survives updates like config/local.php. The game serves it as /art/<slot>.webp with a ?v= version; a missing or
 * broken upload falls back to the shipped picture, and Restore original deletes the upload.
 */
final class ArtImages
{
    /** Largest upload accepted, in bytes (the server's own PHP limit may be lower). */
    public const MAX_BYTES = 8 * 1024 * 1024;
    /** Largest picture that is decoded: this many pixels on a side and this many in all (GD needs 4 bytes a pixel). */
    public const MAX_SIDE = 4096;
    public const MAX_PIXELS = 12_000_000;

    /** What each kind of slot accepts. ratio: width divided by height, from min to max. */
    public const SHAPES = [
        'square' => [
            'ratio' => [1 / 1.4, 1.4], 'min_side' => 256, 'max_side' => 1280, 'target' => [1280, 1280], 'quality' => 90,
            'summary' => 'Nearly square, with a transparent background (PNG or WebP keep it)',
        ],
        'wide' => [
            'ratio' => [1.3, 2.4], 'min_side' => 1024, 'max_side' => 2560, 'target' => [1920, 1080], 'quality' => 85,
            'summary' => 'Wide landscape, no transparency needed',
        ],
        'banner' => [
            'ratio' => [2.0, 5.0], 'min_side' => 600, 'max_side' => 2000, 'target' => [1200, 400], 'quality' => 90,
            'summary' => 'Wide and short (about three times wider than tall), with a transparent background (PNG or WebP keep it)',
        ],
    ];

    /**
     * The slots: key (also the shipped file name in public/assets/art/ and the name in /art/<key>.webp) => [label,
     * group, shape, target size when it differs from the shape's, where the game shows it].
     *
     * @var array<string, array{label: string, group: string, shape: string, used: string, target?: array{int, int}}>
     */
    public const SLOTS = [
        'logo' => ['label' => 'Game logo', 'group' => 'Logo', 'shape' => 'banner', 'used' => 'Top of the front page and the admin sign-in page'],
        'ship-balanced' => ['label' => 'Balanced ship', 'group' => 'Ships', 'shape' => 'square', 'used' => 'Status page and sector scene'],
        'ship-merchant' => ['label' => 'Merchant ship', 'group' => 'Ships', 'shape' => 'square', 'used' => 'Status page and sector scene'],
        'ship-phantom' => ['label' => 'Phantom ship', 'group' => 'Ships', 'shape' => 'square', 'used' => 'Status page and sector scene'],
        'ship-scout' => ['label' => 'Scout ship', 'group' => 'Ships', 'shape' => 'square', 'used' => 'Status page and sector scene'],
        'ship-seeker' => ['label' => 'Seeker ship', 'group' => 'Ships', 'shape' => 'square', 'used' => 'Status page and sector scene'],
        'ship-warship' => ['label' => 'Warship', 'group' => 'Ships', 'shape' => 'square', 'used' => 'Status page and sector scene'],
        'station-orbital' => ['label' => 'Orbital station', 'group' => 'Stations', 'shape' => 'square', 'used' => 'Trading ports and the contested sector'],
        'station-base' => ['label' => 'Starbase', 'group' => 'Stations', 'shape' => 'square', 'used' => 'Starbase sectors and their port'],
        'planet-terran' => ['label' => 'Terran planet', 'group' => 'Planets', 'shape' => 'square', 'used' => 'Unowned planets, and any planet whose own picture is missing'],
        'planet-pirate' => ['label' => 'Pirate planet', 'group' => 'Planets', 'shape' => 'square', 'used' => 'Planets held by pirates'],
        'planet-federation' => ['label' => 'Federation planet', 'group' => 'Planets', 'shape' => 'square', 'used' => 'Planets held by the Federation'],
        'planet-npc' => ['label' => 'NPC planet', 'group' => 'Planets', 'shape' => 'square', 'used' => 'Planets held by guild and free NPC captains'],
        'planet-player' => ['label' => 'Player planet', 'group' => 'Planets', 'shape' => 'square', 'used' => 'Planets held by players'],
        'sector-nebula' => ['label' => 'Sector nebula', 'group' => 'Backdrops', 'shape' => 'wide', 'target' => [1536, 1024],
            'used' => 'Behind the sector scene and the galaxy chart, and behind the Deep Space page while there is no background'],
        'background' => ['label' => 'Deep Space background', 'group' => 'Backdrops', 'shape' => 'wide', 'target' => [1920, 1080],
            'used' => 'Behind every page in the Deep Space style (Admin -> Settings -> Look)'],
    ];

    /** The folder holding the uploads; null for storage/art next to config/ (set from config art.dir on each request). */
    public static ?string $dir = null;

    /** For tests: 'none' pretends the server cannot write WebP, 'gd' or 'imagick' picks one; null detects. */
    public static ?string $engineOverride = null;

    /** @var array<string, array{0: int, 1: bool}> validity of upload files already looked at this request, by path, time and size */
    private static array $seen = [];

    public function __construct(private string $root) {}

    /** The manager for the configured folder. */
    public static function default(): self
    {
        return new self(self::folder());
    }

    public static function folder(): string
    {
        return rtrim(self::$dir ?? dirname(__DIR__, 2) . '/storage/art', '/\\');
    }

    public static function isSlot(string $slot): bool
    {
        return isset(self::SLOTS[$slot]);
    }

    /** The shipped picture's path below public/ (the slot's key is the file name). */
    public static function shippedPath(string $slot): string
    {
        return '/assets/art/' . $slot . '.webp';
    }

    /** What the slot accepts: its shape's rules. @return array<string, mixed> */
    public static function rules(string $slot): array
    {
        return self::SHAPES[self::SLOTS[$slot]['shape']];
    }

    /** Whether the slot's size limits count its width (the wide and banner shapes) rather than its short side (square). */
    public static function byWidth(string $slot): bool
    {
        return self::SLOTS[$slot]['shape'] !== 'square';
    }

    /** The picture size to aim for: the slot's own, else its shape's. @return array{int, int} */
    public static function target(string $slot): array
    {
        return self::SLOTS[$slot]['target'] ?? self::rules($slot)['target'];
    }

    // ------------------------------------------------------------------ what the game shows

    /** The path of a valid upload for the slot, or null: none, empty or not a WebP picture (it then falls back to the shipped one). */
    public static function customFile(string $slot, ?string $dir = null): ?string
    {
        if (!self::isSlot($slot)) {
            return null;
        }
        $path = ($dir !== null ? rtrim($dir, '/\\') : self::folder()) . '/' . $slot . '.webp';
        clearstatcache(true, $path);
        $time = @filemtime($path);
        $size = @filesize($path);
        if ($time === false || !$size) {
            return null;
        }
        $key = $path . '|' . $time . '|' . $size;
        if (!isset(self::$seen[$key])) {
            $info = @getimagesize($path);
            self::$seen[$key] = [$time, is_array($info) && $info[2] === IMAGETYPE_WEBP && $info[0] > 0 && $info[1] > 0];
        }
        return self::$seen[$key][1] ? $path : null;
    }

    /** The link to the slot's upload with its version, or null while there is none. */
    public static function customUrl(string $slot, ?string $dir = null): ?string
    {
        $path = self::customFile($slot, $dir);
        return $path === null ? null : '/art/' . $slot . '.webp?v=' . (int)filemtime($path);
    }

    // ------------------------------------------------------------------ the admin's side

    /** 'gd' or 'imagick' when this server can write WebP (GD built with WebP, else Imagick with it); null switches uploads off. */
    public static function engine(): ?string
    {
        if (self::$engineOverride !== null) {
            return self::$engineOverride === 'none' ? null : self::$engineOverride;
        }
        if (function_exists('imagewebp') && function_exists('imagecreatetruecolor') && function_exists('gd_info') && !empty(gd_info()['WebP Support'])) {
            return 'gd';
        }
        if (extension_loaded('imagick') && class_exists('\Imagick') && in_array('WEBP', \Imagick::queryFormats('WEBP'), true)) {
            return 'imagick';
        }
        return null;
    }

    /** Whether the engine can open this kind of upload ('png', 'jpeg' or 'webp'). */
    private static function canRead(string $engine, string $type): bool
    {
        if ($engine === 'imagick') {
            return in_array(strtoupper($type), \Imagick::queryFormats(strtoupper($type)), true);
        }
        $info = gd_info();
        return !empty($info[['png' => 'PNG Support', 'jpeg' => 'JPEG Support', 'webp' => 'WebP Support'][$type]]);
    }

    /** Make the folder if needed. Null when it is ready, else why not. */
    public function prepareDir(): ?string
    {
        if (!is_dir($this->root) && !@mkdir($this->root, 0770, true) && !is_dir($this->root)) {
            return "Cannot create the pictures folder {$this->root}";
        }
        if (!is_writable($this->root)) {
            return "The web server cannot write to the pictures folder {$this->root}";
        }
        // The pictures are served through the game; in case the folder ends up under the web root, refuse direct access (Apache).
        if (!is_file($this->root . '/.htaccess')) {
            @file_put_contents($this->root . '/.htaccess', "Require all denied\nDeny from all\n");
        }
        return null;
    }

    /** The folder holding this manager's uploads. */
    public function dir(): string
    {
        return $this->root;
    }

    /** The upload's file for the slot, whether it is valid or not. */
    public function path(string $slot): string
    {
        return $this->root . '/' . $slot . '.webp';
    }

    public function hasCustom(string $slot): bool
    {
        return self::customFile($slot, $this->root) !== null;
    }

    /**
     * Look at an uploaded file for the slot without storing it: its real type from the content, its size and shape.
     *
     * @return array{ok: bool, error: ?string, type?: string, width?: int, height?: int}
     */
    public function inspect(string $file, string $slot): array
    {
        $fail = static fn(string $why): array => ['ok' => false, 'error' => $why];
        if (!self::isSlot($slot)) {
            return $fail('There is no such picture slot.');
        }
        $bytes = is_file($file) ? (int)filesize($file) : 0;
        if ($bytes <= 0) {
            return $fail('The file is empty.');
        }
        if ($bytes > self::MAX_BYTES) {
            return $fail(sprintf('The file is %.1f MB; the limit is %d MB.', $bytes / 1048576, self::MAX_BYTES / 1048576));
        }
        // The type comes from the file's own bytes (magic numbers), never from its name or the browser's claim.
        $info = @getimagesize($file);
        $types = [IMAGETYPE_PNG => ['png', 'image/png'], IMAGETYPE_JPEG => ['jpeg', 'image/jpeg'], IMAGETYPE_WEBP => ['webp', 'image/webp']];
        if (!is_array($info) || !isset($types[$info[2]])) {
            return $fail('This is not a PNG, JPEG or WebP picture. The file\'s content was checked, not its name.');
        }
        if (class_exists('\finfo') && (new \finfo(FILEINFO_MIME_TYPE))->file($file) !== $types[$info[2]][1]) {
            return $fail('This is not a PNG, JPEG or WebP picture. The file\'s content was checked, not its name.');
        }
        [$type] = $types[$info[2]];
        [$w, $h] = [(int)$info[0], (int)$info[1]];
        if ($w <= 0 || $h <= 0) {
            return $fail('The picture has no size.');
        }
        if ($w > self::MAX_SIDE || $h > self::MAX_SIDE || $w * $h > self::MAX_PIXELS) {
            return $fail(sprintf('The picture is %d x %d pixels; the largest allowed is %d pixels on a side and %d megapixels in all.',
                $w, $h, self::MAX_SIDE, self::MAX_PIXELS / 1_000_000));
        }
        $rules = self::rules($slot);
        $short = $rules['min_side'];
        if (self::byWidth($slot) ? $w < $short : min($w, $h) < $short) {
            return $fail(sprintf('The picture is %d x %d pixels; this slot needs at least %d pixels %s.', $w, $h, $short,
                self::byWidth($slot) ? 'wide' : 'on its short side'));
        }
        [$min, $max] = $rules['ratio'];
        $ratio = $w / $h;
        if ($ratio < $min - 1e-9 || $ratio > $max + 1e-9) {
            return $fail(self::byWidth($slot)
                ? sprintf('This slot needs a wide picture (%.1f to %.1f times wider than tall); this one is %d x %d.', $min, $max, $w, $h)
                : sprintf('This slot needs a nearly square picture (no more than %.1f times wider than tall, or taller than wide); this one is %d x %d.', $max, $w, $h));
        }
        return ['ok' => true, 'error' => null, 'type' => $type, 'width' => $w, 'height' => $h];
    }

    /**
     * Check an uploaded file, re-encode it to WebP (resized down to the slot's largest size, transparency kept) and keep it as the
     * slot's picture. The stored file is made here from the pixels alone; nothing of the upload is copied.
     *
     * @return array{ok: bool, error: ?string, width?: int, height?: int, bytes?: int, type?: string}
     */
    public function store(string $slot, string $uploaded): array
    {
        $engine = self::engine();
        if ($engine === null) {
            return ['ok' => false, 'error' => 'This server cannot write WebP pictures (it needs PHP\'s GD extension with WebP support, or Imagick), so uploads are switched off.'];
        }
        $check = $this->inspect($uploaded, $slot);
        if (!$check['ok']) {
            return $check;
        }
        if (!self::canRead($engine, $check['type'])) {
            return ['ok' => false, 'error' => 'This server cannot read ' . strtoupper($check['type']) . ' pictures. Upload a PNG or WebP instead.'];
        }
        if (($problem = $this->prepareDir()) !== null) {
            return ['ok' => false, 'error' => $problem];
        }
        $rules = self::rules($slot);
        [$w, $h] = [$check['width'], $check['height']];
        // Scale down so the long side (the width for wide slots) fits the slot's largest size; never scale up.
        $limit = $rules['max_side'];
        $scale = min(1.0, $limit / (self::byWidth($slot) ? $w : max($w, $h)));
        [$tw, $th] = [max(1, (int)round($w * $scale)), max(1, (int)round($h * $scale))];

        $bytes = $engine === 'imagick'
            ? $this->encodeImagick($uploaded, $tw, $th, $rules['quality'])
            : $this->encodeGd($uploaded, $check['type'], $tw, $th, $rules['quality']);
        if ($bytes === null || $bytes === '') {
            return ['ok' => false, 'error' => 'The picture could not be read (it may be damaged or animated). Try saving it again as a plain PNG, JPEG or WebP.'];
        }
        // The result must really be a WebP picture of the planned size before it replaces anything.
        $tmp = $this->root . '/.upload-' . bin2hex(random_bytes(6));
        if (@file_put_contents($tmp, $bytes) === false) {
            @unlink($tmp);
            return ['ok' => false, 'error' => 'The picture could not be saved in the pictures folder.'];
        }
        $out = @getimagesize($tmp);
        if (!is_array($out) || $out[2] !== IMAGETYPE_WEBP || $out[0] !== $tw || $out[1] !== $th) {
            @unlink($tmp);
            return ['ok' => false, 'error' => 'The picture could not be converted to WebP.'];
        }
        $final = $this->path($slot);
        // A new file gets a time later than the one it replaces, so its ?v= link changes even within the same second.
        clearstatcache(true, $final);
        $old = @filemtime($final);
        $time = max(time(), $old === false ? 0 : $old + 1);
        @touch($tmp, $time);
        @chmod($tmp, 0660);
        if (!@rename($tmp, $final)) {
            @unlink($tmp);
            return ['ok' => false, 'error' => 'The picture could not be saved in the pictures folder.'];
        }
        return ['ok' => true, 'error' => null, 'width' => $tw, 'height' => $th, 'bytes' => strlen($bytes), 'type' => $check['type']];
    }

    /** Delete the slot's upload so the shipped picture shows again. True when there was one. */
    public function restore(string $slot): bool
    {
        if (!self::isSlot($slot)) {
            return false;
        }
        $path = $this->path($slot);
        clearstatcache(true, $path);
        return is_file($path) && @unlink($path);
    }

    /** WebP bytes of the upload at the new size, transparency kept, or null when GD cannot read it. */
    private function encodeGd(string $file, string $type, int $tw, int $th, int $quality): ?string
    {
        $src = match ($type) {
            'png' => @imagecreatefrompng($file),
            'jpeg' => @imagecreatefromjpeg($file),
            default => @imagecreatefromwebp($file),
        };
        if (!$src instanceof \GdImage) {
            return null;
        }
        if (!imageistruecolor($src)) {
            imagepalettetotruecolor($src);
        }
        $dst = imagecreatetruecolor($tw, $th);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, (int)imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $tw, $th, imagesx($src), imagesy($src));
        ob_start();
        $ok = imagewebp($dst, null, $quality);
        $bytes = (string)ob_get_clean();
        return $ok ? $bytes : null;
    }

    /** The same with Imagick, for a server whose GD cannot write WebP. Metadata (EXIF and the like) is dropped. */
    private function encodeImagick(string $file, int $tw, int $th, int $quality): ?string
    {
        try {
            $im = new \Imagick();
            $im->readImage($file . '[0]');   // the first frame only
            if ($im->getImageWidth() !== $tw || $im->getImageHeight() !== $th) {
                $im->resizeImage($tw, $th, \Imagick::FILTER_LANCZOS, 1);
            }
            $im->stripImage();
            $im->setImageFormat('webp');
            $im->setImageCompressionQuality($quality);
            $bytes = $im->getImageBlob();
            $im->clear();
            return $bytes;
        } catch (\Throwable) {
            return null;
        }
    }

    // ------------------------------------------------------------------ for the admin page

    /**
     * Every slot with what the page shows: its picture now, whether that is an upload, and the sizes.
     *
     * @return list<array<string, mixed>>
     */
    public function describe(?string $publicDir = null): array
    {
        $public = $publicDir ?? dirname(__DIR__, 2) . '/public';
        $rows = [];
        foreach (self::SLOTS as $slot => $def) {
            $shipped = @getimagesize($public . self::shippedPath($slot));
            $shippedTime = @filemtime($public . self::shippedPath($slot));
            $custom = self::customFile($slot, $this->root);
            $customInfo = $custom !== null ? @getimagesize($custom) : false;
            $rows[] = $def + [
                'slot' => $slot,
                'rules' => self::rules($slot),
                'target' => self::target($slot),
                'custom' => $custom !== null,
                'broken' => $custom === null && is_file($this->path($slot)),   // a file is there but it is not a usable picture
                'url' => $custom !== null ? '/art/' . $slot . '.webp?v=' . (int)filemtime($custom)
                    : (self::shippedPath($slot) . ($shippedTime ? '?v=' . $shippedTime : '')),
                'shipped_size' => is_array($shipped) ? [(int)$shipped[0], (int)$shipped[1]] : null,
                'custom_size' => is_array($customInfo) ? [(int)$customInfo[0], (int)$customInfo[1]] : null,
                'custom_bytes' => $custom !== null ? (int)filesize($custom) : 0,
                'custom_time' => $custom !== null ? (int)filemtime($custom) : 0,
            ];
        }
        return $rows;
    }

    // ------------------------------------------------------------------ serving /art/<slot>.webp

    /**
     * Answer GET or HEAD /art/<slot>.webp: the slot's upload, or the shipped picture while there is none (or it is broken), with
     * cache headers (the game's links carry ?v=, the file's time, so a link never needs revalidating). Returns false for any other
     * path so the request carries on; for a path of this kind it sends the answer and ends the request.
     */
    public static function serve(string $uri, string $method = 'GET', ?string $publicDir = null): bool
    {
        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path) || !preg_match('#^/art/([a-z0-9-]+)\.webp$#', $path, $m)) {
            return false;
        }
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            return false;
        }
        $file = self::customFile($m[1]) ?? (self::isSlot($m[1]) ? ($publicDir ?? dirname(__DIR__, 2) . '/public') . self::shippedPath($m[1]) : null);
        if ($file === null || !is_file($file)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'No such picture';
            return true;
        }
        $time = (int)filemtime($file);
        $size = (int)filesize($file);
        $etag = '"' . dechex($time) . '-' . dechex($size) . '"';
        header('Content-Type: image/webp');
        header('X-Content-Type-Options: nosniff');
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $time) . ' GMT');
        header('ETag: ' . $etag);
        // A link with ?v= names one exact file, so it can be kept for good; a bare link must be checked again.
        header('Cache-Control: ' . (isset($_GET['v']) ? 'public, max-age=31536000, immutable' : 'public, max-age=300, must-revalidate'));
        $since = $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? null;
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag || (!isset($_SERVER['HTTP_IF_NONE_MATCH']) && $since !== null && strtotime($since) >= $time)) {
            http_response_code(304);
            return true;
        }
        header('Content-Length: ' . $size);
        if ($method === 'GET') {
            readfile($file);
        }
        return true;
    }
}
