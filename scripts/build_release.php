<?php

declare(strict_types=1);

/**
 * Build a release package: the zip players' server admins download from a release page instead of cloning the
 * repository (docs/VERSIONING.md, "Making a release").
 *
 *     php scripts/build_release.php [--ref=v2.1.0] [--out=dist] [--allow-dev]
 *
 * The game files come from a Git ref (a tag such as v2.1.0, a branch or a commit; HEAD by default), exactly as
 * committed there, never from the working tree: whatever is changed, unsaved or ignored locally (config/local.php,
 * storage/, .env) cannot get in. Left out, as they are only for developing the game: tests/, .gitignore, this script and
 * scripts/release/. Added at the top: INSTALL.txt, from scripts/release/INSTALL.txt with the version filled in.
 *
 * The zip holds one folder, bnt-enhanced-<version>/, which is the game folder to put on the server. <version> is the
 * ref's src/Version.php. A -dev version is refused unless --allow-dev, and a ref named like a version tag
 * (vX.Y.Z...) must match it. Each file keeps its Git mode (0755 or 0644) and is dated with the ref's commit time; the
 * entries are sorted, so the same ref gives the same zip on the same machine.
 *
 * It writes <name>.zip and <name>.zip.sha256 ("<hash>  <name>.zip", for sha256sum -c) into --out (default dist/,
 * which Git ignores), then prints one line of JSON: the zip's path, its file count, size and SHA-256. It never tags,
 * uploads or publishes anything. Exit status: 0 built, 1 refused or failed, 2 wrong usage.
 */

const PACKAGE = 'bnt-enhanced';
/** Paths left out of the package: a path equal to one of these, or under one ending in "/". */
const LEAVE_OUT = ['tests/', '.gitignore', '.github/', 'phpstan.neon.dist', 'phpstan-baseline.neon', 'sonar-project.properties',
    'scripts/build_release.php', 'scripts/release/'];

$root = dirname(__DIR__);

function fail(string $message, int $status = 1): never
{
    fwrite(STDERR, $message . "\n");
    exit($status);
}

/** Run git in the repository, with $input on its standard input; returns its output, or fails. */
function git(string $root, array $args, string $input = ''): string
{
    $cmd = array_merge(['git', '-c', 'safe.directory=*', '-C', $root], $args);
    // stdin and stderr go through temporary files, so a large output can't deadlock against them.
    $in = tmpfile();
    fwrite($in, $input);
    rewind($in);
    $errFile = tmpfile();
    $proc = proc_open($cmd, [0 => $in, 1 => ['pipe', 'w'], 2 => $errFile], $pipes);
    if (!is_resource($proc)) {
        fail('Cannot run git.');
    }
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    rewind($errFile);
    $err = stream_get_contents($errFile);
    if (proc_close($proc) !== 0) {
        fail('git ' . implode(' ', $args) . ' failed: ' . trim((string)$err));
    }
    return (string)$out;
}

foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/\A(--(ref|out)=.+|--allow-dev|--help)\z/s', $arg) !== 1) {
        fail("Unknown or empty option: $arg\nUsage: php scripts/build_release.php [--ref=v2.1.0] [--out=dist] [--allow-dev]", 2);
    }
}
$opts = getopt('', ['ref:', 'out:', 'allow-dev', 'help']);
if (isset($opts['help'])) {
    echo "Usage: php scripts/build_release.php [--ref=v2.1.0] [--out=dist] [--allow-dev]\n";
    exit(0);
}
if (!class_exists('ZipArchive')) {
    fail('PHP\'s zip extension is needed.');
}
$ref = (string)($opts['ref'] ?? 'HEAD');
if ($ref === '' || str_starts_with($ref, '-')) {
    fail('--ref must name a tag, branch or commit.', 2);
}
$out = (string)($opts['out'] ?? $root . '/dist');

// The ref's commit and its version.
$commit = trim(git($root, ['rev-parse', '--verify', $ref . '^{commit}']));
$time = (int)trim(git($root, ['show', '-s', '--format=%ct', $commit]));
$versionFile = git($root, ['show', $commit . ':src/Version.php']);
if (preg_match("/const CURRENT = '([^']+)';/", $versionFile, $m) !== 1) {
    fail("$ref has no version in src/Version.php.");
}
$version = $m[1];
if (preg_match('/\A(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(-(dev|rc\.[1-9]\d*))?\z/', $version) !== 1) {
    fail("$ref's version \"$version\" is not MAJOR.MINOR.PATCH[-dev|-rc.N].");
}
if (str_ends_with($version, '-dev') && !isset($opts['allow-dev'])) {
    fail("$ref is a -dev version ($version): build a release from its tag, or pass --allow-dev for a test package.");
}
if (preg_match('/\Av\d+\.\d+\.\d+/', $ref) === 1 && $ref !== 'v' . $version) {
    fail("The tag $ref does not match the version in its src/Version.php ($version).");
}

// The ref's files: mode, object and path of every blob, sorted by path.
$files = [];
foreach (explode("\0", rtrim(git($root, ['ls-tree', '-r', '-z', '--full-tree', $commit]), "\0")) as $line) {
    if (preg_match('/\A(\d{6}) (\w+) ([0-9a-f]{40,64})\t(.+)\z/s', $line, $e) !== 1) {
        fail("Unexpected git ls-tree line: $line");
    }
    [, $mode, $type, $object, $path] = $e;
    foreach (LEAVE_OUT as $skip) {
        if ($path === $skip || (str_ends_with($skip, '/') && str_starts_with($path, $skip))) {
            continue 2;
        }
    }
    if ($type !== 'blob' || !in_array($mode, ['100644', '100755'], true)) {
        fail("$path is not a regular file in $ref (mode $mode, $type): the package holds files only.");
    }
    $files[$path] = [$mode, $object];
}
$template = $root . '/scripts/release/INSTALL.txt';
if (!is_file($template)) {
    fail('scripts/release/INSTALL.txt is missing.');
}
$files['INSTALL.txt'] = ['100644', null];
ksort($files, SORT_STRING);

$name = PACKAGE . '-' . $version;
if (!is_dir($out) && !mkdir($out, 0775, true)) {
    fail("Cannot create $out.");
}
$zipPath = rtrim($out, '/\\') . '/' . $name . '.zip';
@unlink($zipPath);

// Zip times are local times: build in UTC so the same ref gives the same bytes in any time zone.
putenv('TZ=UTC');
date_default_timezone_set('UTC');
$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
    fail("Cannot write $zipPath.");
}
// Every file's content from one `git cat-file --batch`, rather than a git process per file.
$blobs = [];
$objects = array_values(array_filter(array_column($files, 1)));
if ($objects !== []) {
    $batch = git($root, ['cat-file', '--batch'], implode("\n", $objects) . "\n");
    $at = 0;
    foreach ($objects as $object) {
        $eol = strpos($batch, "\n", $at);
        if ($eol === false || preg_match('/\A([0-9a-f]+) blob (\d+)\z/', substr($batch, $at, $eol - $at), $h) !== 1 || $h[1] !== $object) {
            fail("git cat-file did not return $object.");
        }
        $blobs[$object] = substr($batch, $eol + 1, (int)$h[2]);
        $at = $eol + 1 + (int)$h[2] + 1;   // the content, then a newline
    }
}
foreach ($files as $path => [$mode, $object]) {
    $content = $object === null
        ? str_replace('{VERSION}', $version, (string)file_get_contents($template))
        : $blobs[$object];
    $entry = "$name/$path";
    $zip->addFromString($entry, $content);
    $zip->setCompressionName($entry, ZipArchive::CM_DEFLATE, 9);
    $zip->setMtimeName($entry, $time);
    $zip->setExternalAttributesName($entry, ZipArchive::OPSYS_UNIX, (octdec($mode) & 0xFFFF) << 16);
}
if (!$zip->close()) {
    fail("Cannot finish $zipPath.");
}

$hash = hash_file('sha256', $zipPath);
file_put_contents($zipPath . '.sha256', "$hash  $name.zip\n");
echo json_encode(['zip' => realpath($zipPath), 'version' => $version, 'ref' => $ref, 'commit' => $commit,
    'files' => count($files), 'bytes' => filesize($zipPath), 'sha256' => $hash], JSON_UNESCAPED_SLASHES) . "\n";
