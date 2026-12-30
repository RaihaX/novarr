<?php

namespace Tests\Feature;

use App\Support\ArchiveTool;
use App\Support\ShellArchiveTool;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * The order App\Support\ShellArchiveTool asks its tools in (unrar first for a
 * RAR: the others cannot open many RAR5 files) and how it runs unrar. The
 * tools are stand-in files; what they answer is faked.
 */
class ShellArchiveToolTest extends TestCase
{
    private string $dir;

    /** @var list<array{tool: string, command: list<string>}> */
    private array $ran = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/novarr-archive-tool-' . bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** Only these tools are on the server; $fails of them exit with an error. */
    private function tools(array $present, array $fails = []): ShellArchiveTool
    {
        foreach (['unrar' => 'unrar', 'unar' => 'unar', '7z' => 'sevenzip'] as $tool => $key) {
            $path = $this->dir . '/' . $tool;
            if (in_array($tool, $present, true)) {
                file_put_contents($path, "#!/bin/sh\nexit 0\n");
                chmod($path, 0755);
            }
            config(["novarr.comics.{$key}" => $path]);
        }
        Process::fake(function ($process) use ($fails) {
            $tool = basename($process->command[0]);
            $this->ran[] = ['tool' => $tool, 'command' => $process->command];

            return in_array($tool, $fails, true) ? Process::result('', "{$tool} cannot", 3) : Process::result();
        });

        return new ShellArchiveTool();
    }

    public function test_a_rar_is_opened_with_unrar_first(): void
    {
        $result = $this->tools(['unrar', 'unar', '7z'])->unpack('/in/Saga 037.cbr', ArchiveTool::RAR, '/out/work', 60);

        $this->assertTrue($result['ok']);
        $this->assertSame('unrar', $result['tool']);
        $this->assertCount(1, $this->ran);
        $this->assertSame([$this->dir . '/unrar', 'x', '-y', '-o+', '-p-', '-idq', '--', '/in/Saga 037.cbr', '/out/work/'], $this->ran[0]['command']);
    }

    public function test_when_unrar_fails_the_other_tools_are_asked_in_turn(): void
    {
        $result = $this->tools(['unrar', 'unar', '7z'], ['unrar', 'unar'])->unpack('/in/a.cbr', ArchiveTool::RAR, '/out', 60);

        $this->assertSame(['unrar', 'unar', '7z'], array_column($this->ran, 'tool'));
        $this->assertSame('7z', $result['tool']);
        $this->assertSame(['unrar cannot', 'unar cannot'], array_column($result['failures'], 'output'));
    }

    public function test_without_unrar_a_rar_goes_to_unar_as_before(): void
    {
        $result = $this->tools(['unar', '7z'])->unpack('/in/a.cbr', ArchiveTool::RAR, '/out', 60);

        $this->assertSame('unar', $result['tool']);
        $this->assertSame([], $result['failures']);
    }

    public function test_unrar_opens_rars_only(): void
    {
        $tools = $this->tools(['unrar']);

        $this->assertTrue($tools->available(ArchiveTool::RAR));
        $this->assertFalse($tools->available(ArchiveTool::SEVENZIP));
        $this->assertFalse($tools->unpack('/in/a.cb7', ArchiveTool::SEVENZIP, '/out', 60)['tried']);
        $this->assertSame([], $this->ran);
    }
}
