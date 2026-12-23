<?php

namespace Tests\Feature;

use Tests\Support\RunsShellScripts;
use Tests\TestCase;

/**
 * deploy.sh only starts from the checkout it deploys (APP_DIR). Every run here
 * is of a script whose APP_DIR is rewritten to a throwaway directory, with
 * php, composer, yarn, chown, curl and systemctl as stubs: the real
 * /var/www/novarr is never named, wherever the tests run.
 */
class DeployScriptTest extends TestCase
{
    use RunsShellScripts;

    private string $install;

    private string $script;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSandbox();
        $this->install = "{$this->sandbox}/app";
        mkdir($this->install);

        $source = (string) file_get_contents(base_path('deploy.sh'));
        $this->script = str_replace("\nAPP_DIR=/var/www/novarr\n", "\nAPP_DIR={$this->install}\n", $source, $count);
        $this->assertSame(1, $count, 'APP_DIR is set in one place');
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

    public function test_a_deploy_from_the_install_runs_to_the_end(): void
    {
        $origin = "{$this->sandbox}/origin";
        mkdir($origin);
        $this->git($origin, 'init', '--quiet', '--initial-branch=master');
        $this->commit($origin, ['deploy.sh' => $this->script, '.gitignore' => "/storage/backups\n"], 'First');
        unlink("{$this->install}/deploy.sh");
        $this->git($this->sandbox, 'clone', '--quiet', $origin, $this->install);
        $new = $this->commit($origin, ['artisan' => 'two'], 'Second');
        mkdir("{$this->install}/storage/backups", 0755, true);

        // load_db_env asks PHP for seven NUL-ended values.
        $this->stub('php', 'case "$2" in *Dotenv*) printf "sqlite\0\0\0\0\0\0http://localhost\0" ;; esac');
        $this->stub('curl', 'printf 200');

        $process = $this->runInSandbox(['bash', "{$this->install}/deploy.sh"]);

        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame($new, $this->git($this->install, 'rev-parse', 'HEAD'));
        $this->assertStringContainsString('(Second)', $process->getOutput());
        $this->assertContains('php artisan migrate --force', $this->calls());
        $this->assertContains('php artisan up', $this->calls());
        $this->assertNoTempFilesLeft();
    }
}
