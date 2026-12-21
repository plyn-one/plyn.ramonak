<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\Operation\Actor;

/** The levels a Klučnik vouches for, by their names, and by the names it sent before. */
final class ActorTest extends TestCase
{
    public function testLevelsRankInOrder(): void
    {
        $this->assertSame([1, 2, 3, 0], array_map(fn ($l) => (new Actor('m', $l))->rank(), ['staff', 'trusted', 'administrator', 'owner']));
    }

    public function testNamesBeforeAreReadAsTheirLevels(): void
    {
        foreach (['supracoŭnik' => 'staff', 'davierany' => 'trusted', 'administratar' => 'administrator'] as $before => $now) {
            $this->assertSame($now, (new Actor('m', $before))->level);
        }
    }
}
