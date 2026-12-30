<?php

declare(strict_types=1);

namespace Pep;

enum Target: string
{
    case X86 = 'x86-64';

    case Arm64 = 'arm64';

    public static function host(): self
    {
        return match (php_uname('m')) {
            'aarch64', 'arm64' => self::Arm64,
            'x86_64', 'amd64' => self::X86,
            default => throw new \RuntimeException('Use --target arm64 or --target x86-64 on this machine.'),
        };
    }

    public static function chosen(?string $name = null): self
    {
        $name ??= getenv('PEP_TARGET') ?: null;
        return $name === null ? self::host() : (self::tryFrom($name)
            ?? throw new \RuntimeException('Use --target arm64 or --target x86-64.'));
    }

    /** @return list<string> */
    public static function command(string $file, array $arguments): array
    {
        if (self::chosen() === self::host()) {
            return [$file, ...$arguments];
        }
        $emulator = getenv('PEP_EMULATOR');
        if (!$emulator || !is_executable($emulator)) {
            throw new \RuntimeException('Set PEP_EMULATOR to the path of the emulator for this target.');
        }
        return [$emulator, $file, ...$arguments];
    }

    /** @param list<Ir\Routine> $routines */
    public function image(array $routines, string $file, ?string $place = null, bool $checking = false): string
    {
        return match ($this) {
            self::Arm64 => Arm64\Elf::build((new Arm64\Generator($file, $place, $checking))->generate($routines)),
            self::X86 => X86\Elf::build((new X86\Generator($file, $place, $checking))->generate($routines)),
        };
    }
}
