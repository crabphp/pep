#!/bin/sh
# Run in this worktree. Get the original compiler from our own git objects.
set -eu
cd "$(dirname "$0")/../.."
base=7ffbda40c92386875a2a754793f8378dcb70131f
work=$(mktemp -d experiments/sqlite/compare.XXXXXXXX)
trap 'rm -rf -- "$work"' EXIT
git archive "$base" src bin | tar -x -C "$work"
for f in examples/*.pep bench/*.pep; do
    "$work/bin/pep" build "$f" -o "$work/before"
    bin/pep build "$f" -o "$work/after"
    cmp "$work/before" "$work/after"
    echo "identical $f"
done
