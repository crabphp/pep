#!/bin/bash
# Run tests that also start ELF files directly, without system-wide binfmt_misc.
# From the project root: PEP_EMULATOR=/path/to/qemu-aarch64-static tests/emulate.sh tests/run.php
set -euo pipefail
: "${PEP_EMULATOR:?Set PEP_EMULATOR to an absolute path to qemu-aarch64-static}"
export PEP_TARGET=arm64
work=$(mktemp -d "$PWD/.emulation.XXXXXXXX")
trap 'rm -rf "$work"' EXIT
cp -r bin src examples bench docs tests tools README.md "$work/"
cd "$work"
# Allow for translation overhead in the hang watchdog. Keep all timing assertions.
sed -i "s/\['timeout', '10',/['timeout', '60',/g" tests/support.php
# qemu-user does not intercept an execve of the new server. Pass its path
# as the first argument of the emulator if Linux reports ENOEXEC.
php <<'PHP'
<?php
$watch = 'src/std/watch.pep';
$call = 'let problem = @call(59, path, @get(9) + 8, around)';
$replacement = <<<'PEP'
let mut problem = @call(59, path, @get(9) + 8, around)
    if problem == -8 {
        let emulator = @word(EMULATOR)
        let name = @scratch(@load(emulator + 8) + 1)
        @copy(name, emulator + 16, @load(emulator + 8))
        @store_byte(name + @load(emulator + 8), 0)
        let args = @scratch(@load(@get(9)) * 8 + 16)
        @store(args, name)
        @store(args + 8, path)
        @copy(args + 16, @get(9) + 16, @load(@get(9)) * 8)
        problem = @call(59, name, args, around)
    }
PEP;
$replacement = str_replace('EMULATOR', "'" . getenv('PEP_EMULATOR') . "'", $replacement);
file_put_contents($watch, str_replace($call, $replacement, file_get_contents($watch)));
PHP
# Limit instrumentation to the test drivers. Pep's own run and test use Launcher.
sed -i 's/\bproc_open(/emulated_process(/g' tests/*.php tests/parts/*.php bench/run.php
sed -i 's/exec("{$directory}\/wrong /exec(escapeshellarg(getenv("PEP_EMULATOR")) . " {$directory}\/wrong /' tests/{folders,uploads}.php
sed -i 's/shell_exec("{$file} 2/shell_exec(escapeshellarg(getenv("PEP_EMULATOR")) . " {$file} 2/' tests/client-more.php
python3 - <<'PY2'
p='tests/client-forms.php'
s=open(p).read().replace('shell_exec(build(', 'shell_exec(escapeshellarg(getenv("PEP_EMULATOR")) . " " . build(')
open(p,'w').write(s)
PY2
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
    } elseif (str_contains($command, ' && ./out && ')) {
        $command = str_replace(' && ./out && ', ' && ' . escapeshellarg(getenv('PEP_EMULATOR')) . ' ./out && ', $command);
    } elseif ($arm(explode(' ', $command)[0])) {
        $command = escapeshellarg(getenv('PEP_EMULATOR')) . ' ' . $command;
    }
    return proc_open($command, $streams, $pipes, ...$rest);
}
PHP
sed -i 's/emulated_process(/proc_open(/g' tests/run.php
sed -i "4a require_once __DIR__ . '/../src/autoload.php';" bench/run.php
php "$@"
