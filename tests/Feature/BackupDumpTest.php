<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Backup\Tasks\Backup\DbDumperFactory;
use Tests\TestCase;

/**
 * The nightly backup:run must not lock the tables while it dumps them
 * (config/database.php's 'dump'): the command is built as the backup
 * package builds it, not run.
 */
class BackupDumpTest extends TestCase
{
    #[TestWith(['mysql'])]
    #[TestWith(['mariadb'])]
    public function test_the_dump_runs_in_one_transaction(string $connection): void
    {
        config(["database.connections.{$connection}.database" => 'novarr']);

        $command = DbDumperFactory::createFromConnection($connection)->getDumpCommand('/tmp/dump.sql', '/tmp/credentials');

        $this->assertStringContainsString('--single-transaction', $command);
        $this->assertStringContainsString('novarr', $command);
    }
}
