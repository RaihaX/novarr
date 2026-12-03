<?php

namespace Tests\Unit;

use App\Services\NovelHealth;
use PHPUnit\Framework\TestCase;

/** The series page's reading percent (NovelHealth::readPercent()). */
class ReadPercentTest extends TestCase
{
    public function test_rounds_to_nearest(): void
    {
        $this->assertSame(67, NovelHealth::readPercent(2, 3));
        $this->assertSame(33, NovelHealth::readPercent(1, 3));
        $this->assertSame(50, NovelHealth::readPercent(1, 2));
        $this->assertSame(20, NovelHealth::readPercent(2, 10));
    }

    public function test_never_100_until_all_read_nor_0_once_one_is(): void
    {
        $this->assertSame(99, NovelHealth::readPercent(999, 1000));
        $this->assertSame(1, NovelHealth::readPercent(1, 1000));
        $this->assertSame(100, NovelHealth::readPercent(3, 3));
        $this->assertSame(0, NovelHealth::readPercent(0, 3));
        $this->assertSame(0, NovelHealth::readPercent(0, 0));
        // More read than known (the source shrank): all of it.
        $this->assertSame(100, NovelHealth::readPercent(4, 3));
    }
}
