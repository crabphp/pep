#!/bin/bash
# Run tests that also start ELF files directly, without system-wide binfmt_misc.
# From the project root: PEP_EMULATOR=/path/to/qemu-aarch64-static tests/emulate.sh tests/run.php
set -euo pipefail
: "${PEP_EMULATOR:?Set PEP_EMULATOR to an absolute path to qemu-aarch64-static}"
export PEP_TARGET=arm64
work=$(mktemp -d "$PWD/.emulation.XXXXXXXX")
trap 'rm -rf "$work"' EXIT
cp -r bin src examples bench docs tests "$work/"
cd "$work"
# Limit instrumentation to the test drivers. Pep's own run and test use Launcher.
sed -i 's/\bproc_open(/emulated_process(/g' tests/*.php tests/parts/*.php bench/run.php
sed -i 's/exec("{$directory}\/wrong /exec(escapeshellarg(getenv("PEP_EMULATOR")) . " {$directory}\/wrong /' tests/{folders,uploads}.php
sed -i 's/shell_exec("{$file} 2/shell_exec(escapeshellarg(getenv("PEP_EMULATOR")) . " {$file} 2/' tests/client-more.php
cat >> src/autoload.php <<'PHP'

function emulated_process(array|string $command, array $streams, &$pipes, ...$rest)
{
    $arm = static fn($file) => is_string($file) && str_starts_with($file, '/')
        && is_file($file) && is_executable($file)
        && file_get_contents($file, false, null, 18, 2) === "\xb7\0";
    if (is_array($command)) {
        $shell = ($command[0] ?? '') === 'sh' && ($command[1] ?? '') === '-c';
        $prefix = escapeshellarg(getenv('PEP_EMULATOR')) . ' ';
        if ($shell) {
            $command[2] = preg_replace_callback('~/(?:dev/shm|tmp)/[a-zA-Z0-9./_-]+~',
                static fn($m) => ($arm($m[0]) ? $prefix : '') . $m[0], $command[2]);
        }
        foreach ($command as $index => $arg) {
            if ($arm($arg)) {
                $var = '"$' . ($index - 3) . '"';
                if ($shell && str_contains($command[2], $var)) {
                    $command[2] = str_replace($var, $prefix . $var, $command[2]);
                } else {
                    array_splice($command, $index, 0, [getenv('PEP_EMULATOR')]);
                }
                break;
            }
        }
    } elseif ($arm(explode(' ', $command)[0])) {
        $command = escapeshellarg(getenv('PEP_EMULATOR')) . ' ' . $command;
    }
    return proc_open($command, $streams, $pipes, ...$rest);
}
PHP
sed -i 's/emulated_process(/proc_open(/g' tests/run.php
sed -i "4a require_once __DIR__ . '/../src/autoload.php';" bench/run.php
php "$@"
