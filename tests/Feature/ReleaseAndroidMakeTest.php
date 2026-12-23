<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\Support\RunsShellScripts;
use Tests\TestCase;

/**
 * `make release-android` keeps the published APK before it overwrites it. The
 * real Makefile and scripts run in a throwaway project whose Gradle, ssh and
 * scp are stubs: "the server" is a directory beside it, ssh runs its command
 * here and scp copies here. No other machine is named or reached.
 */
class ReleaseAndroidMakeTest extends TestCase
{
    use RunsShellScripts;

    private const HOST = 'deploy@server.invalid';

    private string $project;

    /** The directory the APK is served from. */
    private string $apps;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSandbox();
        $this->project = "{$this->sandbox}/project";
        $this->apps = "{$this->sandbox}/server/apps";
        mkdir($this->apps, 0755, true);
        foreach (['Makefile', 'scripts/android-release-json.php', 'scripts/android-keep-previous-apk.sh', 'app/Support/AndroidChangelog.php'] as $file) {
            @mkdir(dirname("{$this->project}/{$file}"), 0755, true);
            copy(base_path($file), "{$this->project}/{$file}");
        }
        mkdir("{$this->project}/android/app", 0755, true);
        file_put_contents("{$this->project}/android/app/build.gradle.kts", "applicationId = \"com.example.app\"\nversionCode = 20\nversionName = \"2.0\"\n");
        file_put_contents("{$this->project}/android/CHANGELOG.md", "# Changelog\n\n## 2.0 (20)\n\n- New things.\n");
        file_put_contents("{$this->project}/signing.properties", '');
        $apk = 'android/app/build/outputs/apk/direct/release';
        file_put_contents("{$this->project}/android/gradlew", "#!/bin/sh\nmkdir -p {$apk}\necho 'apk 2.0' > {$apk}/app-direct-release.apk\n");
        chmod("{$this->project}/android/gradlew", 0755);

        $this->stub('ssh', 'shift; exec sh -c "$*"');
        $this->stub('scp', 'exec cp "$1" "${2#*:}"');
    }

    private function release(string ...$args): Process
    {
        return $this->runInSandbox([
            'make', '--no-print-directory', 'release-android', 'NO_ANNOUNCE=1',
            'NOVARR_DEPLOY_HOST=' . self::HOST, "NOVARR_ANDROID_APK_DEST={$this->apps}/novarr.apk",
            'NOVARR_ANDROID_SIGNING=signing.properties', 'NOVARR_PHP=' . PHP_BINARY, ...$args,
        ], $this->project);
    }

    private function publish(string $apk, ?string $json): void
    {
        file_put_contents("{$this->apps}/novarr.apk", $apk);
        touch("{$this->apps}/novarr.apk", 1_700_000_000);
        if ($json !== null) {
            file_put_contents("{$this->apps}/novarr.apk.json", $json);
        }
    }

    /** @return string[] */
    private function published(): array
    {
        return array_values(array_diff((array) scandir($this->apps), ['.', '..']));
    }

    private function assertReleased(Process $process): void
    {
        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame("apk 2.0\n", file_get_contents("{$this->apps}/novarr.apk"));
        $this->assertSame('2.0', json_decode((string) file_get_contents("{$this->apps}/novarr.apk.json"), true)['version']);
    }

    public function test_it_keeps_the_published_apk_and_its_json_under_their_version(): void
    {
        $json = "{\n    \"package\": \"com.example.app\",\n    \"version\": \"1.9\",\n    \"build\": 19,\n    \"notes\": [\"Says \\\"version\\\": \\\"0.1\\\"\"]\n}\n";
        $this->publish('apk 1.9', $json);

        $this->assertReleased($this->release());

        $this->assertSame(['novarr-1.9.apk.bak', 'novarr-1.9.apk.json.bak', 'novarr.apk', 'novarr.apk.json'], $this->published());
        $this->assertSame('apk 1.9', file_get_contents("{$this->apps}/novarr-1.9.apk.bak"));
        $this->assertSame($json, file_get_contents("{$this->apps}/novarr-1.9.apk.json.bak"));
        $this->assertSame(1_700_000_000, filemtime("{$this->apps}/novarr-1.9.apk.bak"));
        $this->assertSame(['ssh', 'scp', 'scp'], array_map(fn($call) => explode(' ', $call)[0], $this->calls()));
    }

    public function test_the_first_release_has_nothing_to_keep(): void
    {
        $process = $this->release();
        $this->assertReleased($process);
        $this->assertStringNotContainsString('Kept', $process->getOutput());
        $this->assertSame(['novarr.apk', 'novarr.apk.json'], $this->published());
    }

    public function test_publishing_a_version_again_never_overwrites_its_backup(): void
    {
        $this->publish('apk 2.0, first build', '{"version":"2.0"}');
        $this->assertReleased($this->release());
        $this->assertSame('apk 2.0, first build', file_get_contents("{$this->apps}/novarr-2.0.apk.bak"));

        $this->assertReleased($this->release());
        $this->assertSame('apk 2.0, first build', file_get_contents("{$this->apps}/novarr-2.0.apk.bak"));
        $this->assertSame('{"version":"2.0"}', file_get_contents("{$this->apps}/novarr-2.0.apk.json.bak"));
    }

    public function test_without_a_usable_version_the_backup_is_called_previous(): void
    {
        foreach ([null, 'not json', '{"version": "../../etc/x"}', '{"version": ""}'] as $i => $json) {
            array_map('unlink', glob("{$this->apps}/*") ?: []);
            $this->publish("apk {$i}", $json);
            $this->assertReleased($this->release());
            $this->assertSame("apk {$i}", file_get_contents("{$this->apps}/novarr-previous.apk.bak"));
            $this->assertSame($json !== null, is_file("{$this->apps}/novarr-previous.apk.json.bak"));
        }
    }

    public function test_a_failed_backup_stops_the_release_before_anything_is_copied(): void
    {
        $this->publish('apk 1.9', '{"version": "1.9"}');
        // The disk is full for the server's copy.
        $this->stub('cp', 'exit 1');

        $process = $this->release();

        $this->assertNotSame(0, $process->getExitCode());
        $this->assertStringContainsString('Nothing was copied.', $process->getOutput());
        $this->assertSame([], array_filter($this->calls(), fn($call) => str_starts_with($call, 'scp')));
        $this->assertSame(['novarr.apk', 'novarr.apk.json'], $this->published());
        $this->assertSame('apk 1.9', file_get_contents("{$this->apps}/novarr.apk"));

        // The same when the server cannot be reached.
        $this->stub('ssh', 'exit 255');
        $this->assertNotSame(0, $this->release()->getExitCode());
        $this->assertSame('apk 1.9', file_get_contents("{$this->apps}/novarr.apk"));
    }

    public function test_a_dry_run_prints_the_backup_before_the_copies_and_does_nothing(): void
    {
        $this->publish('apk 1.9', '{"version": "1.9"}');

        $process = $this->release('DRY_RUN=1');

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $backup = strpos($process->getOutput(), 'would run: ssh ' . self::HOST . " sh -s -- '{$this->apps}/novarr.apk' '2.0' < scripts/android-keep-previous-apk.sh");
        $this->assertIsInt($backup, $process->getOutput());
        $this->assertLessThan(strpos($process->getOutput(), 'would run: scp'), $backup);
        $this->assertSame([], $this->calls());
        $this->assertSame(['novarr.apk', 'novarr.apk.json'], $this->published());
    }
}
