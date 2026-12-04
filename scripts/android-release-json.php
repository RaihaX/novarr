<?php

/**
 * Writes the "<apk>.json" sidecar for `make release-android`:
 * {"package": "…", "version": "1.17", "build": 18, "notes": ["…", …]},
 * `package` being the APK's applicationId (only when --package is given;
 * the server tells the legacy and the main channel apart by it,
 * App\Support\AndroidApp) and the notes the
 * "## <version> (<build>)" section of android/CHANGELOG.md
 * (App\Support\AndroidChangelog). Refuses (exit 1, the reason on stderr)
 * when that section is missing, names another build, is empty or still
 * says "Notes to come".
 *
 *   php scripts/android-release-json.php [--package=<id>] <changelog> <version> <build> [<out>]
 *
 * --package=<id> may stand anywhere among the arguments.
 * Without <out> the JSON goes to stdout (the Makefile's dry run). Runs
 * without Laravel (no vendor/, no .env needed).
 */

require_once __DIR__ . '/../app/Support/AndroidChangelog.php';

use App\Support\AndroidChangelog;

$usage = "Usage: php scripts/android-release-json.php [--package=<id>] <changelog> <version> <build> [<out>]\n";

// --package=<id> anywhere; everything else is positional.
$package = null;
$args = [];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--package=')) {
        $package = trim(substr($arg, strlen('--package=')));
        if ($package === '') {
            fwrite(STDERR, "--package needs an application id.\n");
            exit(2);
        }
        continue;
    }
    $args[] = $arg;
}

if (count($args) < 3 || count($args) > 4) {
    fwrite(STDERR, $usage);
    exit(2);
}

[$changelog, $version, $build] = $args;
$out = $args[3] ?? null;

if (!ctype_digit($build)) {
    fwrite(STDERR, "The build must be a whole number, got \"{$build}\".\n");
    exit(2);
}
$markdown = is_file($changelog) ? @file_get_contents($changelog) : false;
if ($markdown === false) {
    fwrite(STDERR, "Can't read the changelog at {$changelog}.\n");
    exit(1);
}

try {
    $notes = AndroidChangelog::notesFor($markdown, $version, (int) $build);
} catch (\RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

$sidecar = ['version' => $version, 'build' => (int) $build, 'notes' => $notes];
if ($package !== null) {
    $sidecar = ['package' => $package] + $sidecar;
}

$json = json_encode(
    $sidecar,
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
) . "\n";

if ($out === null) {
    echo $json;
    exit(0);
}
if (@file_put_contents($out, $json) === false) {
    fwrite(STDERR, "Can't write {$out}.\n");
    exit(1);
}
exit(0);
