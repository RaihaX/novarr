<?php

namespace Tests\Support;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/**
 * Runs the repository's server scripts in a throwaway directory: real git and
 * bash, with php, composer, yarn, chown, curl and systemctl replaced by stubs
 * that only write down how they were called ($this->calls()).
 */
trait RunsShellScripts
{
    /** The throwaway directory (resolved: macOS's temp folder is behind a symlink). */
    private string $sandbox;

    protected function setUpSandbox(): void
    {
        $dir = sys_get_temp_dir() . '/novarr-scripts-' . bin2hex(random_bytes(6));
        mkdir("{$dir}/bin", 0755, true);
        mkdir("{$dir}/tmp");
        $this->sandbox = (string) realpath($dir);
        $this->beforeApplicationDestroyed(fn() => File::deleteDirectory($this->sandbox));

        foreach (['composer', 'yarn', 'chown', 'systemctl'] as $command) {
            $this->stub($command);
        }
        $this->stub('php');
        $this->stub('curl');
    }

    /** A command that logs its call, then runs $body. */
    protected function stub(string $command, string $body = ''): void
    {
        $file = "{$this->sandbox}/bin/{$command}";
        file_put_contents($file, "#!/bin/bash\nprintf '%s\\n' \"{$command} \$*\" >> '{$this->sandbox}/calls.log'\n{$body}\n");
        chmod($file, 0755);
    }

    /** @return string[] the stubbed commands run so far, in order */
    protected function calls(): array
    {
        $log = "{$this->sandbox}/calls.log";

        return is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) : [];
    }

    /**
     * @param string[] $command
     * @param array<string, string> $env
     */
    protected function runInSandbox(array $command, ?string $cwd = null, array $env = []): Process
    {
        $process = new Process($command, $cwd ?? $this->sandbox, $env + [
            'PATH' => "{$this->sandbox}/bin:" . getenv('PATH'),
            'TMPDIR' => "{$this->sandbox}/tmp",
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_AUTHOR_NAME' => 'Test', 'GIT_AUTHOR_EMAIL' => 'test@example.com',
            'GIT_COMMITTER_NAME' => 'Test', 'GIT_COMMITTER_EMAIL' => 'test@example.com',
            // Never inherited from the shell that runs the tests.
            'GIT_DIR' => false, 'GIT_WORK_TREE' => false, 'GIT_INDEX_FILE' => false, 'CDPATH' => false,
            'NOVARR_DEPLOY_COPY' => false, 'NOVARR_DEPLOY_BACKUP' => false, 'NOVARR_HEALTH_URL' => false,
            'NOVARR_REVIEW_COPY_DIR' => false, 'NOVARR_REVIEW_COPY_SCRIPT' => false, 'NOVARR_SKIP_REVIEW_COPY' => false,
        ], null, 60);
        $process->run();

        return $process;
    }

    protected function git(string $dir, string ...$args): string
    {
        $process = $this->runInSandbox(['git', '-C', $dir, ...$args]);
        $this->assertTrue($process->isSuccessful(), 'git ' . implode(' ', $args) . ': ' . $process->getErrorOutput());

        return trim($process->getOutput());
    }

    /** Writes $files ([path => contents]) in $dir and commits them; returns the commit. */
    protected function commit(string $dir, array $files, string $message): string
    {
        foreach ($files as $path => $contents) {
            File::ensureDirectoryExists(dirname("{$dir}/{$path}"));
            file_put_contents("{$dir}/{$path}", $contents);
            $this->git($dir, 'add', '--', $path);
        }
        $this->git($dir, 'commit', '--quiet', '-m', $message);

        return $this->git($dir, 'rev-parse', 'HEAD');
    }

    /** No script leaves its private copy (or another temp file) behind. */
    protected function assertNoTempFilesLeft(): void
    {
        $this->assertSame([], array_values(array_diff((array) scandir("{$this->sandbox}/tmp"), ['.', '..'])));
    }
}
