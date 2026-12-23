<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Support\RunsShellScripts;
use Tests\TestCase;

/**
 * scripts/update-review-copy.sh: brings the reviewers' copy to the main
 * install's commit with its built assets, or refuses and changes nothing.
 * Real git repositories in a throwaway directory; php, composer and chown are
 * stubs.
 */
class UpdateReviewCopyScriptTest extends TestCase
{
    use RunsShellScripts;

    private string $origin;
    private string $main;
    private string $copy;

    /** The commit the copy starts on. */
    private string $first;

    /** The main install's commit. */
    private string $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSandbox();
        [$this->origin, $this->main, $this->copy] = array_map(fn($d) => "{$this->sandbox}/{$d}", ['origin', 'main', 'copy']);

        mkdir($this->origin);
        $this->git($this->origin, 'init', '--quiet', '--initial-branch=master');
        $script = (string) file_get_contents(base_path('scripts/update-review-copy.sh'));
        $this->first = $this->commit($this->origin, [
            'artisan' => 'one', 'deploy.sh' => '# deploy', '.gitignore' => "/public/build\n", 'public/index.php' => 'index',
            'scripts/update-review-copy.sh' => $script,
        ], 'First');
        chmod("{$this->origin}/scripts/update-review-copy.sh", 0755);
        $this->git($this->sandbox, 'clone', '--quiet', $this->origin, $this->copy);

        // The new commit rewrites the script itself: bash must not notice.
        $this->second = $this->commit($this->origin, [
            'artisan' => 'two', 'scripts/update-review-copy.sh' => "#!/bin/bash\necho 'REWRITTEN SCRIPT RAN'\nexit 9\n",
        ], 'Second');
        $this->git($this->sandbox, 'clone', '--quiet', $this->origin, $this->main);

        $this->assets($this->main, 'new');
        $this->assets($this->copy, 'old');
    }

    private function assets(string $dir, string $which): void
    {
        File::ensureDirectoryExists("{$dir}/public/build/assets");
        file_put_contents("{$dir}/public/build/manifest.json", $which);
        file_put_contents("{$dir}/public/build/assets/{$which}.js", $which);
    }

    private function update(string ...$args): Process
    {
        return $this->runInSandbox(['bash', "{$this->copy}/scripts/update-review-copy.sh", ...$args]);
    }

    private function assertRefused(Process $process, string $because, ?string $head = null): void
    {
        $this->assertSame(2, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertStringContainsString($because, $process->getErrorOutput());
        $this->assertStringContainsString('Nothing was changed.', $process->getErrorOutput());
        $this->assertSame([], $this->calls());
        $this->assertSame($head ?? $this->first, $this->git($this->copy, 'rev-parse', 'HEAD'));
        $this->assertSame('old', file_get_contents("{$this->copy}/public/build/manifest.json"));
        $this->assertSame(['build', 'index.php'], $this->publicFiles());
        $this->assertNoTempFilesLeft();
    }

    /** @return string[] */
    private function publicFiles(): array
    {
        return array_values(array_diff((array) scandir("{$this->copy}/public"), ['.', '..']));
    }

    public function test_it_moves_the_copy_to_the_main_installs_commit_with_its_assets(): void
    {
        // origin is ahead of the main install: the copy follows the main install, not master.
        $this->commit($this->origin, ['artisan' => 'three'], 'Third');

        $process = $this->update('--assets-from', $this->main);

        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame($this->second, $this->git($this->copy, 'rev-parse', 'HEAD'));
        $this->assertSame('master', $this->git($this->copy, 'rev-parse', '--abbrev-ref', 'HEAD'));
        $this->assertSame('two', file_get_contents("{$this->copy}/artisan"));
        $this->assertSame('new', file_get_contents("{$this->copy}/public/build/manifest.json"));
        $this->assertFileExists("{$this->copy}/public/build/assets/new.js");
        $this->assertFileDoesNotExist("{$this->copy}/public/build/assets/old.js", 'replaced, not merged');
        $this->assertSame(['build', 'index.php'], $this->publicFiles());
        $this->assertSame([
            'composer install --no-dev --no-interaction',
            'php artisan config:clear',
            'php artisan migrate --force',
            'php artisan config:clear',
            'php artisan route:clear',
            'php artisan view:clear',
            'php artisan event:clear',
            'php artisan config:cache',
            'php artisan route:cache',
            'php artisan view:cache',
            'chown -R www-data:www-data storage bootstrap/cache',
        ], $this->calls());
        $this->assertStringNotContainsString('REWRITTEN SCRIPT RAN', $process->getOutput());
        $short = $this->git($this->copy, 'rev-parse', '--short', 'HEAD');
        $this->assertStringEndsWith("{$this->copy} is now on {$short} (Second), the same commit as the main install\n", $process->getOutput());
        $this->assertNoTempFilesLeft();

        // The main install was only read.
        $this->assertSame('', $this->git($this->main, 'status', '--porcelain'));
        $this->assertSame('new', file_get_contents("{$this->main}/public/build/manifest.json"));
    }

    public function test_it_refuses_a_missing_or_wrong_main_install(): void
    {
        $this->assertRefused($this->update(), '--assets-from is missing');
        $this->assertRefused($this->update('--assets-from'), '--assets-from needs');
        $this->assertRefused($this->update('--assets-from', "{$this->sandbox}/nowhere"), 'is not a directory');
        $this->assertRefused($this->update('--assets-from', "{$this->sandbox}/bin"), 'is not a Novarr checkout');
        $this->assertRefused($this->update('--assets-from', "{$this->main}/public"), 'is not a Novarr checkout');
        $this->assertRefused($this->update('--assets-from', $this->copy), 'is this copy itself');
        symlink($this->copy, "{$this->sandbox}/alias");
        $this->assertRefused($this->update('--assets-from', "{$this->sandbox}/alias"), 'is this copy itself');
        $this->assertRefused($this->update('--assets-form', $this->main), 'Unknown option');

        unlink("{$this->main}/public/build/manifest.json");
        $this->assertRefused($this->update('--assets-from', $this->main), 'has no built assets');
    }

    public function test_it_refuses_to_run_in_the_install_that_deploy_sh_deploys(): void
    {
        // deploy.sh names this very directory as the main install: it is never updated from another copy.
        file_put_contents("{$this->copy}/deploy.sh", 'APP_DIR=' . realpath($this->copy) . "\n");
        $this->assertRefused($this->update('--assets-from', $this->main), 'is the main install');

        // Naming another directory, or one that is not there, is the usual case.
        file_put_contents("{$this->copy}/deploy.sh", "APP_DIR={$this->sandbox}/nowhere\n");
        $this->assertRefused($this->update('--assets-from', $this->main), 'has uncommitted changes');
    }

    public function test_it_refuses_uncommitted_changes_to_tracked_files_only(): void
    {
        file_put_contents("{$this->copy}/artisan", 'edited');
        $this->assertRefused($this->update('--assets-from', $this->main), 'has uncommitted changes');
        $this->assertSame('edited', file_get_contents("{$this->copy}/artisan"));

        $this->git($this->copy, 'checkout', '--quiet', '--', 'artisan');
        file_put_contents("{$this->copy}/notes.txt", 'untracked');
        $this->assertSame(0, $this->update('--assets-from', $this->main)->getExitCode());
        $this->assertFileExists("{$this->copy}/notes.txt");
    }

    public function test_it_refuses_what_is_not_a_fast_forward(): void
    {
        // Ahead of the main install.
        $this->git($this->main, 'reset', '--quiet', '--hard', $this->first);
        $ahead = $this->commit($this->copy, ['extra' => 'x'], 'Only here');
        $this->assertRefused($this->update('--assets-from', $this->main), 'cannot be fast-forwarded', $ahead);

        // On another line.
        $this->git($this->main, 'reset', '--quiet', '--hard', $this->second);
        $this->assertRefused($this->update('--assets-from', $this->main), 'cannot be fast-forwarded', $ahead);

        // A commit of the main install that was never pushed.
        $this->git($this->copy, 'reset', '--quiet', '--hard', $this->first);
        $this->commit($this->main, ['extra' => 'y'], 'Not pushed');
        $this->assertRefused($this->update('--assets-from', $this->main), 'cannot fetch');
    }

    public function test_a_step_that_fails_stops_the_run_and_it_can_be_run_again(): void
    {
        $this->stub('composer', 'exit 1');
        $process = $this->update('--assets-from', $this->main);
        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('stopped part-way', $process->getErrorOutput());
        $this->assertStringNotContainsString('is now on', $process->getOutput());
        $this->assertSame(['composer install --no-dev --no-interaction'], $this->calls());
        $this->assertSame(['build', 'index.php'], $this->publicFiles());
        $this->assertNoTempFilesLeft();

        // The second run has the new script; the one under test is put aside for it.
        $this->stub('composer');
        $script = "{$this->copy}/scripts/update-review-copy.sh";
        $this->git($this->copy, 'update-index', '--assume-unchanged', 'scripts/update-review-copy.sh');
        copy(base_path('scripts/update-review-copy.sh'), $script);
        $this->assertSame(0, $this->update('--assets-from', $this->main)->getExitCode());
        $this->assertSame('new', file_get_contents("{$this->copy}/public/build/manifest.json"));
    }

    public function test_it_updates_the_copy_named_in_the_environment_and_keeps_the_script_it_was_started_from(): void
    {
        // As deploy.sh runs it: the main install's script, on another directory.
        $script = "{$this->main}/scripts/update-review-copy.sh";
        copy(base_path('scripts/update-review-copy.sh'), $script);

        $process = $this->runInSandbox([$script, '--assets-from', $this->main], null, ['NOVARR_REVIEW_COPY_DIR' => "{$this->copy}/"]);

        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame($this->second, $this->git($this->copy, 'rev-parse', 'HEAD'));
        $this->assertFileEquals(base_path('scripts/update-review-copy.sh'), $script);
        $this->assertNoTempFilesLeft();

        $process = $this->runInSandbox([$script, '--assets-from', $this->main], null, ['NOVARR_REVIEW_COPY_DIR' => "{$this->sandbox}/nowhere"]);
        $this->assertSame(2, $process->getExitCode());
        $this->assertStringContainsString("{$this->sandbox}/nowhere is not a directory that can be opened. Nothing was changed.", $process->getErrorOutput());
        $this->assertFileExists($script);
        $this->assertNoTempFilesLeft();
    }

    public function test_help_prints_the_usage(): void
    {
        $process = $this->update('--help');
        $this->assertSame(0, $process->getExitCode());
        $this->assertStringContainsString('Usage: update-review-copy.sh --assets-from <dir>', $process->getOutput());
        $this->assertSame([], $this->calls());
        $this->assertNoTempFilesLeft();
    }
}
