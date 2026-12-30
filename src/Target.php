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

    /** What stands for PAGE_SIZE in a file of the library: a number, or on ARM, where the kernel says which it is, the function that asks. */
    public function pageSize(): string
    {
        return $this === self::Arm64 ? '@process_page()' : '4096';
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

    /** Values used by the runtime for its fixed arenas. */
    public function runtimeConstants(): array
    {
        return $this === self::Arm64
            ? ['PROGRAM' => 34359738368, 'PROGRAM_END' => 68719476736, 'SCRATCH' => 68719476736, 'SCRATCH_END' => 103079215104, 'ARENA_SIZE' => 34359738368]
            : ['PROGRAM' => 17592186044416, 'PROGRAM_END' => 17660905521152, 'SCRATCH' => 35184372088832, 'SCRATCH_END' => 35253091565568, 'ARENA_SIZE' => 68719476736];
    }

    /** The image of the SQLite package for this target, in its folder. Refused here already when this compiler does not know it. */
    public function sqlite(string $folder): string
    {
        [$path, $elf] = $this === self::Arm64 ? ["{$folder}/sqlite-arm64.bin", Arm64\Elf::class] : ["{$folder}/sqlite.bin", X86\Elf::class];
        $elf::image($path);

        return $path;
    }

    /** @param list<Ir\Routine> $routines */
    public function image(array $routines, string $file, ?string $place = null, bool $checking = false, ?string $sqlite = null): string
    {
        return match ($this) {
            self::Arm64 => Arm64\Elf::build((new Arm64\Generator($file, $place, $checking))->generate($routines), $sqlite),
            self::X86 => X86\Elf::build((new X86\Generator($file, $place, $checking))->generate($routines), $sqlite),
        };
    }
}
