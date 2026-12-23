<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\Support\RunsShellScripts;
use Tests\TestCase;

/**
 * deploy.sh only starts from the checkout it deploys (APP_DIR). Every run here
 * is of a script whose APP_DIR is rewritten to a throwaway directory, with
 * php, composer, yarn, chown, curl and systemctl as stubs: the real
 * /var/www/novarr is never named, wherever the tests run. The same goes for
 * the reviewers' copy, by default at /var/www/novarr-demo.
 */
class DeployScriptTest extends TestCase
{
    use RunsShellScripts;

    private string $install;

    private string $script;

    /** Where deploy.sh looks for the reviewers' copy by default. */
    private string $demo;

    /** The commits on origin: the one installed at first and the one to deploy. */
    private string $first;
    private string $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSandbox();
        $this->install = "{$this->sandbox}/app";
        mkdir($this->install);

        $source = (string) file_get_contents(base_path('deploy.sh'));
        $this->script = str_replace("\nAPP_DIR=/var/www/novarr\n", "\nAPP_DIR={$this->install}\n", $source, $count);
        $this->assertSame(1, $count, 'APP_DIR is set in one place');
        $this->demo = "{$this->sandbox}/demo";
        $this->script = str_replace('{NOVARR_REVIEW_COPY_DIR:-/var/www/novarr-demo}', "{NOVARR_REVIEW_COPY_DIR:-{$this->demo}}", $this->script, $count);
        $this->assertSame(1, $count, "The reviewers' copy is set in one place");
        file_put_contents("{$this->install}/deploy.sh", $this->script);
    }

    public function test_it_refuses_to_run_from_another_copy(): void
    {
        $other = "{$this->sandbox}/other";
        mkdir($other);
        file_put_contents("{$other}/deploy.sh", $this->script);

        // The working directory does not matter, only where the script is.
        foreach ([[], ['--rollback', '--yes'], ['--help']] as $options) {
            $process = $this->runInSandbox(['bash', "{$other}/deploy.sh", ...$options], $this->install);

            $this->assertSame(2, $process->getExitCode());
            $this->assertSame('', $process->getOutput());
            $this->assertStringContainsString("This copy of Novarr is at {$other}, but deploy.sh deploys {$this->install}. Nothing was changed.", $process->getErrorOutput());
            $this->assertStringContainsString('scripts/update-review-copy.sh', $process->getErrorOutput());
        }
        $this->assertSame([], $this->calls());
        $this->assertSame(['deploy.sh'], array_values(array_diff((array) scandir($this->install), ['.', '..'])));
        $this->assertNoTempFilesLeft();
    }

    public function test_it_refuses_when_the_install_it_deploys_does_not_exist(): void
    {
        rename($this->install, "{$this->sandbox}/moved");
        $process = $this->runInSandbox(['bash', "{$this->sandbox}/moved/deploy.sh", '--help']);
        $this->assertSame(2, $process->getExitCode());
        $this->assertStringContainsString("deploys {$this->install}", $process->getErrorOutput());
    }

    public function test_it_starts_from_the_install_it_deploys_however_it_is_called(): void
    {
        symlink($this->install, "{$this->sandbox}/linked-dir");
        symlink("{$this->install}/deploy.sh", "{$this->sandbox}/linked-script");

        foreach ([
            ["{$this->install}/deploy.sh", $this->sandbox],
            ['deploy.sh', $this->install],
            ['./app/deploy.sh', $this->sandbox],
            ["{$this->sandbox}/linked-dir/deploy.sh", $this->sandbox],
            ["{$this->sandbox}/linked-script", $this->sandbox],
        ] as [$path, $cwd]) {
            $process = $this->runInSandbox(['bash', $path, '--help'], $cwd);
            $this->assertSame(0, $process->getExitCode(), $path . ': ' . $process->getErrorOutput());
            $this->assertStringContainsString('Usage: deploy.sh', $process->getOutput());
        }
        $this->assertNoTempFilesLeft();
    }

    /** Makes the install a clone that is one commit behind origin, ready to deploy. */
    private function prepareDeploy(): void
    {
        $origin = "{$this->sandbox}/origin";
        mkdir($origin);
        mkdir("{$origin}/scripts");
        copy(base_path('scripts/update-review-copy.sh'), "{$origin}/scripts/update-review-copy.sh");
        chmod("{$origin}/scripts/update-review-copy.sh", 0755);
        $this->git($origin, 'init', '--quiet', '--initial-branch=master');
        $this->first = $this->commit($origin, [
            'deploy.sh' => $this->script, 'artisan' => 'one', 'public/index.php' => 'index',
            '.gitignore' => "/storage/backups\n/public/build\n",
            'scripts/update-review-copy.sh' => (string) file_get_contents(base_path('scripts/update-review-copy.sh')),
        ], 'First');
        unlink("{$this->install}/deploy.sh");
        $this->git($this->sandbox, 'clone', '--quiet', $origin, $this->install);
        $this->second = $this->commit($origin, ['artisan' => 'two'], 'Second');
        mkdir("{$this->install}/storage/backups", 0755, true);
        // yarn is a stub, so its build is made here.
        mkdir("{$this->install}/public/build");
        file_put_contents("{$this->install}/public/build/manifest.json", 'built');

        $this->stubPhp();
        $this->stub('curl', 'printf 200');
        // Between the attempts of the health probe.
        $this->stub('sleep');
    }

    private function stubPhp(string $body = ''): void
    {
        // load_db_env asks PHP for seven NUL-ended values.
        $this->stub('php', 'case "$2" in *Dotenv*) printf "sqlite\0\0\0\0\0\0http://localhost\0" ;; esac' . "\n{$body}");
    }

    /** A reviewers' copy on the first commit. */
    private function makeCopy(string $dir): void
    {
        $this->git($this->sandbox, 'clone', '--quiet', "{$this->sandbox}/origin", $dir);
        $this->git($dir, 'reset', '--quiet', '--hard', $this->first);
    }

    /**
     * @param string[] $options
     * @param array<string, string> $env
     */
    private function deploy(array $options = [], array $env = []): Process
    {
        return $this->runInSandbox(['bash', "{$this->install}/deploy.sh", ...$options], null, $env);
    }

    /** The deploy went through, whatever became of the reviewers' copy. */
    private function assertDeployed(Process $process): void
    {
        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame($this->second, $this->git($this->install, 'rev-parse', 'HEAD'));
        $this->assertSame('', $this->git($this->install, 'status', '--porcelain'));
        $this->assertStringContainsString('(Second)', $process->getOutput());
        $this->assertStringNotContainsString('roll back', $process->getErrorOutput());
        $this->assertCount(1, array_keys($this->calls(), 'php artisan up'));
        $this->assertNoTempFilesLeft();
    }

    private function assertCopyUntouched(string $dir): void
    {
        $this->assertSame($this->first, $this->git($dir, 'rev-parse', 'HEAD'));
        $this->assertDirectoryDoesNotExist("{$dir}/public/build");
    }

    public function test_a_deploy_from_the_install_runs_to_the_end_without_a_reviewers_copy(): void
    {
        $this->prepareDeploy();
        // A directory that is no checkout is no copy either.
        mkdir($this->demo);

        $process = $this->deploy();

        $this->assertDeployed($process);
        $this->assertContains('php artisan migrate --force', $this->calls());
        $this->assertSame('', $process->getErrorOutput());
        $this->assertStringEndsWith("==> Reviewers' copy: none at {$this->demo}\n", $process->getOutput());
    }

    public function test_a_deploy_brings_the_reviewers_copy_to_the_same_commit(): void
    {
        $this->prepareDeploy();
        $this->makeCopy($this->demo);

        $process = $this->deploy();

        $this->assertDeployed($process);
        $this->assertSame($this->second, $this->git($this->demo, 'rev-parse', 'HEAD'));
        $this->assertSame('built', file_get_contents("{$this->demo}/public/build/manifest.json"));
        $this->assertStringEndsWith("==> Reviewers' copy: updated ({$this->demo})\n", $process->getOutput());
        // Only once the main install is up and healthy.
        $calls = $this->calls();
        $probe = array_values(array_filter(array_keys($calls), fn($i) => str_starts_with($calls[$i], 'curl ')))[0];
        $composer = array_keys($calls, 'composer install --no-dev --no-interaction');
        $this->assertCount(2, $composer);
        $this->assertLessThan($probe, $composer[0]);
        $this->assertGreaterThan($probe, $composer[1]);
    }

    public function test_the_reviewers_copy_can_be_elsewhere_or_skipped(): void
    {
        $this->prepareDeploy();
        $elsewhere = "{$this->sandbox}/else where";
        $this->makeCopy($this->demo);
        $this->makeCopy($elsewhere);

        $process = $this->deploy([], ['NOVARR_REVIEW_COPY_DIR' => $elsewhere, 'NOVARR_SKIP_REVIEW_COPY' => '1']);
        $this->assertDeployed($process);
        $this->assertStringEndsWith("==> Reviewers' copy: skipped (NOVARR_SKIP_REVIEW_COPY=1)\n", $process->getOutput());
        $this->assertCopyUntouched($elsewhere);

        $process = $this->deploy([], ['NOVARR_REVIEW_COPY_DIR' => $elsewhere]);
        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame($this->second, $this->git($elsewhere, 'rev-parse', 'HEAD'));
        $this->assertCopyUntouched($this->demo);
    }

    public function test_a_reviewers_copy_that_cannot_be_updated_does_not_fail_the_deploy(): void
    {
        $this->prepareDeploy();
        $this->makeCopy($this->demo);
        file_put_contents("{$this->demo}/artisan", 'edited');

        $process = $this->deploy();

        $this->assertDeployed($process);
        $this->assertStringContainsString('has uncommitted changes', $process->getErrorOutput());
        $this->assertStringContainsString("!! Reviewers' copy: NOT updated ({$this->demo}). The deploy itself succeeded.", $process->getErrorOutput());
        $this->assertStringNotContainsString("Reviewers' copy: updated", $process->getOutput());
        $this->assertCopyUntouched($this->demo);

        // The command it prints works as it stands, once the cause is gone.
        $this->git($this->demo, 'checkout', '--quiet', '--', 'artisan');
        $lines = explode("\n", trim($process->getErrorOutput()));
        $byHand = $this->runInSandbox(['bash', '-c', trim((string) end($lines))]);
        $this->assertSame(0, $byHand->getExitCode(), $byHand->getErrorOutput());
        $this->assertSame($this->second, $this->git($this->demo, 'rev-parse', 'HEAD'));
        $this->assertSame('', $this->git($this->install, 'status', '--porcelain'), 'the script it ran is still there');
    }

    public function test_a_reviewers_copy_update_that_stops_part_way_does_not_fail_the_deploy(): void
    {
        $this->prepareDeploy();
        $this->makeCopy($this->demo);
        $this->stub('composer', "[ \"\$PWD\" != '{$this->demo}' ]");

        $process = $this->deploy();

        $this->assertDeployed($process);
        $this->assertStringContainsString('stopped part-way', $process->getErrorOutput());
        $this->assertStringContainsString("!! Reviewers' copy: NOT updated", $process->getErrorOutput());
    }

    public function test_a_rollback_leaves_the_reviewers_copy_alone(): void
    {
        $this->prepareDeploy();
        $this->assertSame(0, $this->deploy()->getExitCode());
        $this->makeCopy($this->demo);
        $this->git($this->demo, 'reset', '--quiet', '--hard', $this->second);

        $process = $this->deploy(['--rollback', '--yes']);

        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame($this->first, $this->git($this->install, 'rev-parse', 'HEAD'));
        $this->assertStringNotContainsString("eviewers' copy", $process->getOutput() . $process->getErrorOutput());
        $this->assertSame($this->second, $this->git($this->demo, 'rev-parse', 'HEAD'));
        $this->assertDirectoryDoesNotExist("{$this->demo}/public/build");
    }

    public function test_a_deploy_that_fails_leaves_the_reviewers_copy_alone(): void
    {
        $this->prepareDeploy();
        $this->makeCopy($this->demo);

        // In maintenance mode, then only at the health probe.
        $this->stubPhp('[ "$2" != migrate ]');
        $migration = $this->deploy();
        $this->stubPhp();
        $this->stub('curl', 'printf 503');
        $probe = $this->deploy();

        $this->assertStringContainsString('failed while the app is in maintenance mode', $migration->getErrorOutput());
        $this->assertStringContainsString('answered HTTP 503', $probe->getErrorOutput());
        foreach ([$migration, $probe] as $process) {
            $this->assertSame(1, $process->getExitCode());
            $this->assertStringNotContainsString("eviewers' copy", $process->getOutput() . $process->getErrorOutput());
        }
        $this->assertCopyUntouched($this->demo);
        $this->assertNoTempFilesLeft();
    }
}
