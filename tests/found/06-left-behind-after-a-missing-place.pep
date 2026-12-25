// A value that waits to be stored is never freed when the place for it turns out to be missing and the block
// after the `??` leaves.
//
// What happens: in `(m[k] ?? return).push(x)`, and the same with `fail`, `continue`, `break`, `f()?`, `= x` and a
// field, a copy of `x` is made in owned memory before anyone looks whether there is a place. When it leaves
// then, nobody frees the copy. In the script and in a long loop that is memory lost each time: with 2,000,000
// rounds of the loop below instead of 1,000, the program ends with 62 MB in place of nearly nothing. In a server it is lost only until
// the request is over, as all memory of a task goes at once. What should happen: checking mode says `0` blocks left.
//
// Run it: php tests/found/left.php tests/found/06-left-behind-after-a-missing-place.pep
// It prints how many blocks are left: 1000, and should be 0.
// Found by: php tests/parts/random-memory.php 3000 0 12, and 3001 2 12. The branch `leak` found the same, and
// has a fix (83cc3af).
var all: map<int, list<string>> = []
for i in 0..1000 {
    (all[i] ?? continue).push("text {i}")
}
print(all.len)
