#!/bin/bash
# From the project root, compare each image at the IR boundary in an isolated copy.
set -euo pipefail
ref=$(git rev-parse --verify "${1:-68ae047}^{commit}")
work=$(mktemp -d "$PWD/.x86.XXXXXXXX")
trap 'rm -rf "$work"' EXIT
cp -r bin src examples bench docs tests "$work/"
mkdir "$work/src/Before"
git archive "$ref" src/X86 | tar -x --strip-components=2 -C "$work/src/Before"
cd "$work"
sed -i 's/namespace Pep\\X86;/namespace Pep\\Before;/' src/Before/*.php
sed -i '/return match (\$this)/i\        $before = Before\\Elf::build((new Before\\Generator($file, $place, $checking))->generate($routines));' src/Target.php
sed -i 's/return match ($this)/$after = match ($this)/; /self::X86 => X86/,+1 { /^        };/a\        if ($before !== $after) { file_put_contents(__DIR__ . "/../different", "$file\\n", FILE_APPEND); throw new \\LogicException("Different x86 bytes for $file"); }\n        file_put_contents(__DIR__ . "/../count", ".", FILE_APPEND);\n        return $after;
}' src/Target.php
export PEP_TARGET=x86-64
for file in examples/*.pep bench/*.pep tests/*.pep; do
    php -n bin/pep build "$file" -o output
done
if [[ ${2:-all} == all ]]; then
    php tests/run.php
fi
test ! -e different
echo "$(wc -c <count) identical x86-64 images"
