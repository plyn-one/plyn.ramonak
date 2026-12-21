<?php
declare(strict_types=1);

namespace Ramonak\Operation;

/** Who asks for an operation, as the frame's Klučnik vouches for them: a member, their level, the agent acting. */
final class Actor
{
    public const LEVELS = ['staff' => 1, 'trusted' => 2, 'administrator' => 3];
    /** The names a Klučnik sent before; read until every Klučnik sends the names above. */
    private const BEFORE = ['supracoŭnik' => 'staff', 'davierany' => 'trusted', 'administratar' => 'administrator'];

    public readonly string $level;

    public function __construct(public readonly string $member, string $level, public readonly ?string $agent = null)
    {
        $this->level = self::BEFORE[$level] ?? $level;
    }

    /** Whether a level is one of the levels, by its name or by the name a Klučnik sent before. */
    public static function known(string $level): bool
    {
        return isset(self::LEVELS[self::BEFORE[$level] ?? $level]);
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
