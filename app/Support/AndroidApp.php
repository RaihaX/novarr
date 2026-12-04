<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * The Android app readers can install from this server, in two channels:
 *
 * - main (GET /app/android): the APK at config novarr.android_apk_path, the
 *   current app;
 * - legacy (GET /app/android/legacy): the APK at
 *   novarr.android_legacy_apk_path, the last build of the old package
 *   (LEGACY_PACKAGE, "the bridge"), for apps of that package still
 *   installed: Android installs an update only from the same package.
 *
 * Each APK is put there out of band, with an optional sidecar "<apk>.json"
 * holding {"package": "…", "version": "1.0", "build": 1, "notes": ["…"]}
 * (written by `make release-android` from android/CHANGELOG.md; `package` is
 * the APK's applicationId and may be missing in older sidecars). GET
 * /api/v1/meta gives the legacy channel under `android` (metaAndroid(), the
 * key old apps read) and the main channel under `android_app`
 * (metaAndroidApp()). Read from disk on every call (no static state):
 * Octane-safe, and a new APK shows up without a restart.
 */
final class AndroidApp
{
    public const FILENAME = 'novarr.apk';

    public const LEGACY_FILENAME = 'novarr-legacy.apk';

    /** The old package (builds up to 38); the current app has another applicationId. */
    public const LEGACY_PACKAGE = 'studio.visns.novarr';

    public const MIME = 'application/vnd.android.package-archive';

    public static function path(): string
    {
        return (string) config('novarr.android_apk_path');
    }

    /** The legacy channel's APK (the old package's last build). */
    public static function legacyPath(): string
    {
        return (string) config('novarr.android_legacy_apk_path');
    }

    /** Whether an APK is there to download. */
    public static function available(): bool
    {
        return static::fileAvailable(static::path());
    }

    /** Whether the legacy channel's APK is there to download. */
    public static function legacyAvailable(): bool
    {
        return static::fileAvailable(static::legacyPath());
    }

    /**
     * The download link: on the public address when one is configured
     * (like invite links), else on the origin $request came in on, else the
     * app URL.
     */
    public static function url(?Request $request = null): string
    {
        return static::routeUrl('app.android', $request);
    }

    /** The legacy channel's download link (/app/android/legacy), by url()'s rules. */
    public static function legacyUrl(?Request $request = null): string
    {
        return static::routeUrl('app.android.legacy', $request);
    }

    /**
     * The app's page with "What's new" and the download button
     * (/app/android/whats-new), on the public address when one is
     * configured: the new version email's link (made in the console).
     */
    public static function pageUrl(): string
    {
        $relative = route('app.android.whats_new', [], false);
        $public = PublicAddress::url();

        return ($public ?? rtrim(url('/'), '/')) . $relative;
    }

    /** "Get the Android app (version 1.0, build 3)": the link text in the views. */
    public static function linkText(): string
    {
        $version = static::version();

        return 'Get the Android app' . ($version !== null ? " (version {$version})" : '');
    }

    /** "1.0" (or "1.0, build 3") from the sidecar, null when unknown. */
    public static function version(): ?string
    {
        $meta = static::meta(static::path());
        $version = static::versionOf($meta);
        if ($version === null) {
            return null;
        }
        $build = isset($meta['build']) && is_scalar($meta['build']) ? trim((string) $meta['build']) : '';

        return $build !== '' ? "{$version}, build {$build}" : $version;
    }

    /** The main APK's applicationId (sidecar `package`), null when the sidecar has none. */
    public static function package(): ?string
    {
        $meta = static::meta(static::path());
        $package = isset($meta['package']) && is_scalar($meta['package']) ? trim((string) $meta['package']) : '';

        return $package !== '' ? $package : null;
    }

    /**
     * The main channel's release: {package, version, build, url, size,
     * sha256, notes}, or null when no APK is published. `package` is the
     * sidecar's applicationId (null when not given). `build` is the integer
     * the app compares with its own version code; null when the sidecar does
     * not give one. `size` (bytes) and `sha256` (hex) let the app check the
     * file it downloads; sha256 is null when the file can't be hashed.
     * `notes` is the release notes of that version (a list of strings, []
     * when the sidecar has none).
     */
    public static function release(?Request $request = null): ?array
    {
        $release = static::releaseOf(static::path(), static::url($request));

        return $release === null ? null : ['package' => static::package()] + $release;
    }

    /**
     * The legacy channel's release: {version, build, url, size, sha256,
     * notes} of the legacy APK (url: /app/android/legacy), null when there
     * is none.
     */
    public static function legacyRelease(?Request $request = null): ?array
    {
        return static::releaseOf(static::legacyPath(), static::legacyUrl($request));
    }

    /**
     * GET /api/v1/meta's `android`, the key apps of the old package read:
     * the legacy release when its APK is there; else the main release in
     * the shape it always had (no `package`) as long as the main APK is
     * not of another package (no `package`, or LEGACY_PACKAGE), so a server
     * that has not published the new app behaves as before; else null (an
     * old app can't install the new package's APK).
     */
    public static function metaAndroid(?Request $request = null): ?array
    {
        if (static::legacyAvailable()) {
            return static::legacyRelease($request);
        }
        $package = static::package();
        if ($package === null || $package === self::LEGACY_PACKAGE) {
            return static::releaseOf(static::path(), static::url($request));
        }

        return null;
    }

    /**
     * GET /api/v1/meta's `android_app`, read by the current app and by the
     * bridge build (to find its successor): the main release, with
     * `package`, when the main APK is there and its sidecar names a package
     * other than LEGACY_PACKAGE; else null.
     */
    public static function metaAndroidApp(?Request $request = null): ?array
    {
        $package = static::package();
        if ($package === null || $package === self::LEGACY_PACKAGE) {
            return null;
        }

        return static::release($request);
    }

    /** The published version's number ("1.17") from the sidecar, null when unknown. */
    public static function versionName(): ?string
    {
        return static::versionOf(static::meta(static::path()));
    }

    /** The published build (version code) from the sidecar, null when unknown. */
    public static function build(): ?int
    {
        return static::buildOf(static::meta(static::path()));
    }

    /**
     * The release notes of the published version (sidecar `notes`), cleaned
     * (App\Support\AndroidChangelog::clean): [] when there are none, as for
     * an APK published before release notes existed.
     *
     * @return list<string>
     */
    public static function notes(): array
    {
        return static::notesOf(static::meta(static::path()));
    }

    /** The main APK's SHA-256 (hex), null when it can't be read (see hashOf()). */
    public static function sha256(): ?string
    {
        return static::hashOf(static::path());
    }

    private static function fileAvailable(string $path): bool
    {
        return $path !== '' && is_file($path) && is_readable($path) && filesize($path) > 0;
    }

    private static function routeUrl(string $name, ?Request $request): string
    {
        $relative = route($name, [], false);
        $public = PublicAddress::url();
        if ($public !== null) {
            return $public . $relative;
        }

        return $request !== null
            ? rtrim($request->getSchemeAndHttpHost(), '/') . $relative
            : route($name);
    }

    /** {version, build, url, size, sha256, notes} of the APK at $path, null when it isn't there. */
    private static function releaseOf(string $path, string $url): ?array
    {
        if (!static::fileAvailable($path)) {
            return null;
        }
        $meta = static::meta($path);

        return [
            'version' => static::versionOf($meta),
            'build' => static::buildOf($meta),
            'url' => $url,
            'size' => (int) filesize($path),
            'sha256' => static::hashOf($path),
            'notes' => static::notesOf($meta),
        ];
    }

    private static function versionOf(array $meta): ?string
    {
        $version = isset($meta['version']) && is_scalar($meta['version']) ? trim((string) $meta['version']) : '';

        return $version !== '' ? $version : null;
    }

    private static function buildOf(array $meta): ?int
    {
        return isset($meta['build']) && is_numeric($meta['build']) ? (int) $meta['build'] : null;
    }

    /** @return list<string> */
    private static function notesOf(array $meta): array
    {
        return AndroidChangelog::clean($meta['notes'] ?? null);
    }

    /**
     * The SHA-256 (hex) of the file at $path, null when it can't be read.
     * Hashing a multi-megabyte file on every meta call is too slow, so the
     * hash is kept in the cache under the file's path, mtime and size:
     * replacing the APK changes the key, and nothing lives in static state
     * (Octane).
     */
    private static function hashOf(string $path): ?string
    {
        clearstatcache(true, $path);
        $mtime = @filemtime($path);
        $size = @filesize($path);
        if ($mtime === false || $size === false) {
            return null;
        }
        $key = 'android-apk-sha256:' . sha1($path . '|' . $mtime . '|' . $size);
        $cached = Cache::get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $hash = @hash_file('sha256', $path);
        if (!is_string($hash) || $hash === '') {
            return null;
        }
        Cache::put($key, $hash, now()->addDays(30));

        return $hash;
    }

    /** The sidecar "<apk>.json" of the APK at $path as an array, [] when missing or unreadable. */
    private static function meta(string $path): array
    {
        if ($path === '') {
            return [];
        }
        $file = $path . '.json';
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($file), true);

        return is_array($data) ? $data : [];
    }
}
