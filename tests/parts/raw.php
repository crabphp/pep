<?php

declare(strict_types=1);

// The raw operations, which only the runtime and the standard library can use.

require __DIR__ . '/../support.php';

// Every length by every distance, inside one place. Up over itself is the one thing that @copy cannot do.
same('copy bytes over themselves', ["wrong: 0\n", '', 0], raw(<<<'PEP'
    fn byte(at: int): int { (at * 31 + at / 256) % 251 }
    let place = @scratch(512)
    let mut wrong = 0
    for length in 0..201 {
        for distance in -70..71 {
            if distance > 0 && distance < length { continue }
            for at in 0..400 { @store_byte(place + at, byte(at)) }
            let to = 100 + distance
            @copy(place + to, place + 100, length)
            let mut ok = true
            for at in 0..400 {
                let from = if at >= to && at < to + length { at - distance } else { at }
                if @load_byte(place + at) != byte(from) { ok = false }
            }
            if !ok {
                wrong += 1
                if wrong < 4 { print("{length} bytes by {distance}") }
            }
        }
    }
    print("wrong: {wrong}")
    PEP));

// A length below 0 is always a mistake of who asks. It finds nothing, where it once looked through all memory up to the end.
same('looking through less than nothing', ["0 0 0\n0 0 0\n3 3 3\n", '', 0], raw(<<<'PEP'
    let place = @scratch(64)
    for i in 0..64 { @store_byte(place + i, 97) }
    for length in [-1, -9223372036854775807, 3] { print("{@find_byte(place, 98, length)} {@find_control(place, length)} {@find_escape(place, length)}") }
    PEP));

// With numbers that are known while compiling, and with those that are not; with the optimizer and without. A shift right by 1 once
// kept only the sign, and a product with 1 was one with 2.
foreach (['', '1'] as $switch) {
    putenv("PEP_NO_OPTIMIZE={$switch}");
    same("shifts right and products with a power of 2, known and not (PEP_NO_OPTIMIZE={$switch})", ["5 9223372036854775807 4611686018427387904 1 0\n5 9223372036854775807 4611686018427387904 1 0\n7 14 28 7 -7 0\n", '', 0], raw(<<<'PEP'
        fn @known(): string { "{@shift_right(10, 1)} {@shift_right(-1, 1)} {@shift_right(-9223372036854775807 - 1, 1)} {@shift_right(-1, 63)} {@shift_right(1, 1)}" }
        fn @shifted(a: int, b: int): int { @shift_right(a, b) }
        fn @times(x: int): string { "{x * 1} {x * 2} {x * 4} {1 * x} {x * -1} {x * 0}" }
        print(@known())
        print("{@shifted(10, 1)} {@shifted(-1, 1)} {@shifted(-9223372036854775807 - 1, 1)} {@shifted(-1, 63)} {@shifted(1, 1)}")
        print(@times(7))
        PEP));
}
putenv('PEP_NO_OPTIMIZE');
