<?php

namespace Tests\Feature;

use App\Support\AndroidApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Android app's two channels (App\Support\AndroidApp): the legacy APK
 * (the old package's last build) under meta's `android` and at
 * /app/android/legacy, the main APK under `android_app` (when its sidecar
 * names the new package) and at /app/android.
 */
class AndroidAppChannelsTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_PACKAGE = 'au.com.atomicinsights.novarr';

    private string $apk;

    private string $legacy;

    protected function setUp(): void
    {
        parent::setUp();
        $base = sys_get_temp_dir() . '/novarr-channels-' . uniqid();
        $this->apk = $base . '.apk';
        $this->legacy = $base . '-legacy.apk';
        config(['novarr.android_apk_path' => $this->apk, 'novarr.android_legacy_apk_path' => $this->legacy]);
    }

    protected function tearDown(): void
    {
        foreach ([$this->apk, $this->legacy] as $file) {
            @unlink($file);
            @unlink($file . '.json');
        }
        parent::tearDown();
    }

    private function publishApk(string $path, string $bytes, array $meta): void
    {
        file_put_contents($path, $bytes);
        file_put_contents($path . '.json', json_encode($meta));
    }

    private function meta(): array
    {
        return $this->getJson('/api/v1/meta')->assertOk()->json();
    }

    public function test_no_apk_at_all_gives_neither_channel(): void
    {
        $json = $this->meta();

        $this->assertArrayHasKey('android', $json);
        $this->assertArrayHasKey('android_app', $json);
        $this->assertNull($json['android']);
        $this->assertNull($json['android_app']);
        $this->assertNull(AndroidApp::package());
        $this->assertNull(AndroidApp::legacyRelease());
        $this->assertFalse(AndroidApp::legacyAvailable());
    }

    public function test_a_main_apk_without_a_package_is_served_to_old_apps_as_before(): void
    {
        $this->publishApk($this->apk, 'apk', ['version' => '1.36', 'build' => 37, 'notes' => ['A note.']]);
        $json = $this->meta();

        $this->assertSame(['version', 'build', 'url', 'size', 'sha256', 'notes'], array_keys($json['android']));
        $this->assertSame('1.36', $json['android']['version']);
        $this->assertSame(37, $json['android']['build']);
        $this->assertStringEndsWith('/app/android', $json['android']['url']);
        $this->assertSame(3, $json['android']['size']);
        $this->assertSame(hash('sha256', 'apk'), $json['android']['sha256']);
        $this->assertSame(['A note.'], $json['android']['notes']);
        $this->assertNull($json['android_app']);
    }

    public function test_a_main_apk_of_the_legacy_package_is_served_to_old_apps_as_before(): void
    {
        $this->publishApk($this->apk, 'apk', ['package' => ' ' . AndroidApp::LEGACY_PACKAGE . ' ', 'version' => '1.37', 'build' => 38]);
        $json = $this->meta();

        $this->assertSame(AndroidApp::LEGACY_PACKAGE, AndroidApp::package());
        $this->assertSame(['version', 'build', 'url', 'size', 'sha256', 'notes'], array_keys($json['android']));
        $this->assertSame(38, $json['android']['build']);
        $this->assertStringEndsWith('/app/android', $json['android']['url']);
        $this->assertNull($json['android_app']);
    }

    public function test_a_main_apk_of_the_new_package_without_a_legacy_apk(): void
    {
        $this->publishApk($this->apk, 'new-apk', ['package' => self::NEW_PACKAGE, 'version' => '2.0', 'build' => 39, 'notes' => ['New name.']]);
        $json = $this->meta();

        // Old apps can't install another package's APK: nothing for them.
        $this->assertNull($json['android']);

        $app = $json['android_app'];
        $this->assertSame(['package', 'version', 'build', 'url', 'size', 'sha256', 'notes'], array_keys($app));
        $this->assertSame(self::NEW_PACKAGE, $app['package']);
        $this->assertSame('2.0', $app['version']);
        $this->assertSame(39, $app['build']);
        $this->assertStringEndsWith('/app/android', $app['url']);
        $this->assertSame(7, $app['size']);
        $this->assertSame(hash('sha256', 'new-apk'), $app['sha256']);
        $this->assertSame(['New name.'], $app['notes']);
    }

    public function test_both_apks_give_old_apps_the_legacy_file_and_the_new_app_the_main_one(): void
    {
        $this->publishApk($this->apk, 'new-apk', ['package' => self::NEW_PACKAGE, 'version' => '2.0', 'build' => 39]);
        $this->publishApk($this->legacy, 'bridge', ['package' => AndroidApp::LEGACY_PACKAGE, 'version' => '1.37', 'build' => 38, 'notes' => ['Moves you to the new app.']]);
        $json = $this->meta();

        $android = $json['android'];
        $this->assertSame('1.37', $android['version']);
        $this->assertSame(38, $android['build']);
        $this->assertSame(6, $android['size']);
        $this->assertSame(hash('sha256', 'bridge'), $android['sha256']);
        $this->assertStringEndsWith('/app/android/legacy', $android['url']);
        $this->assertSame(['Moves you to the new app.'], $android['notes']);

        $app = $json['android_app'];
        $this->assertSame(self::NEW_PACKAGE, $app['package']);
        $this->assertSame(39, $app['build']);
        $this->assertSame(7, $app['size']);
        $this->assertSame(hash('sha256', 'new-apk'), $app['sha256']);
        $this->assertStringEndsWith('/app/android', $app['url']);

        // The main channel's helpers (pages, emails, announce) still describe the main APK.
        $this->assertSame('2.0', AndroidApp::versionName());
        $this->assertSame(39, AndroidApp::build());
    }

    public function test_a_legacy_apk_alone_is_served_to_old_apps(): void
    {
        $this->publishApk($this->legacy, 'bridge', ['version' => '1.37', 'build' => 38]);
        $json = $this->meta();

        $this->assertSame(38, $json['android']['build']);
        $this->assertStringEndsWith('/app/android/legacy', $json['android']['url']);
        $this->assertNull($json['android_app']);
    }

    public function test_the_legacy_url_follows_the_public_address(): void
    {
        config(['novarr.public_hosts' => ['read.example.com'], 'novarr.public_url' => null]);
        $this->publishApk($this->legacy, 'bridge', ['version' => '1.37', 'build' => 38]);

        $this->assertSame('https://read.example.com/app/android/legacy', AndroidApp::legacyRelease()['url']);
    }

    public function test_the_legacy_download_serves_the_legacy_file_or_404s(): void
    {
        $this->get('/app/android/legacy')->assertNotFound()->assertSee('The Android app is not available');

        $this->publishApk($this->legacy, 'bridge', ['version' => '1.37', 'build' => 38]);
        $response = $this->get('/app/android/legacy')->assertOk();
        $this->assertSame(AndroidApp::MIME, $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename=novarr-legacy.apk', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('bridge', $response->streamedContent());

        // The main download is unchanged: the main file (or 404 without it).
        $this->get('/app/android')->assertNotFound();
        $this->publishApk($this->apk, 'new-apk', ['package' => self::NEW_PACKAGE, 'version' => '2.0', 'build' => 39]);
        $main = $this->get('/app/android')->assertOk();
        $this->assertStringContainsString('attachment; filename=novarr.apk', (string) $main->headers->get('Content-Disposition'));
        $this->assertSame('new-apk', $main->streamedContent());
    }
}
