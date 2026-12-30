#!/bin/bash
# From the project root, compare each image at the IR boundary in an isolated copy.
set -euo pipefail
ref=$(git rev-parse --verify "${1:-68ae047}^{commit}")
work=$(mktemp -d "$PWD/.x86.XXXXXXXX")
trap 'rm -rf "$work"' EXIT
cp -r bin src examples bench docs tests tools README.md "$work/"
mkdir "$work/src/Before"
git archive "$ref" src/X86 | tar -x --strip-components=2 -C "$work/src/Before"
cd "$work"
sed -i 's/namespace Pep\\X86;/namespace Pep\\Before;/' src/Before/*.php
# Run both generators on the very same routines, including random names,
# temporary paths and embedded scripts. Do not compare explicit ARM builds.
sed -i 's/self::X86 => X86.*/self::X86 => CompareImages::check($routines, $file, $place, $checking),/' src/Target.php
cat >src/CompareImages.php <<'PHP'
<?php
namespace Pep;

final class CompareImages
{
    public static function check(array $routines, string $file, ?string $place, bool $checking): string
    {
        $before = Before\Elf::build((new Before\Generator($file, $place, $checking))->generate($routines));
        $after = X86\Elf::build((new X86\Generator($file, $place, $checking))->generate($routines));
        if ($before !== $after) {
            file_put_contents(__DIR__ . '/../different', "$file\n", FILE_APPEND);
            throw new \LogicException("Different x86 bytes for $file");
        }
        file_put_contents(__DIR__ . '/../count', '.', FILE_APPEND);
        return $after;
    }
}
PHP
export PEP_TARGET=x86-64
shopt -s globstar
for file in examples/**/*.pep bench/**/*.pep tests/**/*.pep; do
    php -n bin/pep build "$file" -o output
done
test -s count
status=0
case ${2:-all} in
    files) ;;
    all) php tests/run.php "${@:3}" || status=$? ;;
    *) php "${@:2}" || status=$? ;;
esac
test ! -e different
echo "$(wc -c <count) identical x86-64 images"
exit "$status"
