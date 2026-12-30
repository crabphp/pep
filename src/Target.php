<?php

declare(strict_types=1);

namespace Pep;

enum Target: string
{
    case X86 = 'x86-64';

    public static function chosen(): self
    {
        return self::X86;
    }

    /** @param list<Ir\Routine> $routines */
    public function image(array $routines, string $file, ?string $place = null, bool $checking = false): string
    {
        return match ($this) {
            self::X86 => X86\Elf::build((new X86\Generator($file, $place, $checking))->generate($routines)),
        };
    }
}
