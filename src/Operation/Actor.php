<?php
declare(strict_types=1);

namespace Ramonak\Operation;

/** Who asks for an operation, as the frame's Klučnik vouches for them: a member, their level, the agent acting. */
final class Actor
{
    public const LEVELS = ['staff' => 1, 'trusted' => 2, 'administrator' => 3];
    public function __construct(public readonly string $member, public readonly string $level, public readonly ?string $agent = null)
    {
    }

    /** Whether a level is one of the levels. */
    public static function known(string $level): bool
    {
        return isset(self::LEVELS[$level]);
    }

    public function rank(): int
    {
        return self::LEVELS[$this->level] ?? 0;
    }

    public function label(): string
    {
        return $this->member . ($this->agent ? '/' . $this->agent : '');
    }
}
