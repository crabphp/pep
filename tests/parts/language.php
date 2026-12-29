<?php

declare(strict_types=1);

// The language without memory: numbers, control flow, functions, and every mistake the checker finds.

use Pep\Compiler;

require __DIR__ . '/../support.php';

// Programs that work.
foreach ([
    'print(1 + 2 * 3)' => "7\n",
    'print((1 + 2) * 3)' => "9\n",
    'print(10 - 3 - 2)' => "5\n",
    'print(100 / 10 / 2)' => "5\n",
    'print(7 / 2)' => "3\n",
    'print(-7 / 2)' => "-3\n",
    'print(-7 % 3)' => "-1\n",
    'print(7 % -3)' => "1\n",
    'print(--5)' => "5\n",
    'print(-(2 + 3))' => "-5\n",
    'print(-0)' => "0\n",
    // The end of a type and the `=` behind it are one sign: `>=`, `>>=` or `>>`.
    "struct A { a: map<string, list<int>>=[], b: list<int>=[1], c: list<list<list<int>>>=[], d: list<list<int>>?=none }\nlet a = A {}\nprint(a.a.len + a.b[0] + a.c.len)\nprint(a.d == none)" => "1\ntrue\n",
    "fn f(a: map<string, list<int>>=[\"a\": [1, 2]], b: list<string>=[\"b\"], c: int=5): int { a.len + b.len + c }\nlet m: map<string, list<int>>=[\"b\": [3]]\nlet mut l: list<int>=[7, 8]\nl[0] >>=1\nprint(f() + m.len * 10 + l[0] * 100)\nprint(l[1] >= 8 && 9>=l[1])" => "317\ntrue\n",
    "type Work<T, E>=fn(T): T fails E\nlet w: Work<int>=fn(x) { x + 1 }\nprint(w(1))" => "2\n",
    // A line that starts with `catch` goes on with the one before it.
    "error E\nfn f(n: int): int fails E {\n if n == 0 { fail E }\n n\n}\nlet a = f(0)\n\n  // why\n  catch { E -> 5 }\nprint(a)\nf(0)\ncatch { E -> print(6) }\nfn g(): int {\n f(0)\n  catch { _ -> 7 }\n}\nprint(g() + f(0)\n catch { _ -> 1 })\nprint(match 1 {\n 1 -> f(0)\n   catch { _ -> 8 }\n _ -> 0\n})" => "5\n6\n8\n8\n",
    'print(9223372036854775807)' => "9223372036854775807\n",
    'print(-9223372036854775808)' => "-9223372036854775808\n",
    'print(-9223372036854775808 % -1)' => "0\n",
    "print(1 +\n  2)" => "3\n",
    "print(\n  1\n  + 2\n)\n" => "3\n",
    "// note\n\nprint(1) // one\r\nprint(2)" => "1\n2\n",
    '' => '',
    "let a = 2\nlet mut b: int = a\nb += 3\nb -= 1\nb *= 5\nb /= 3\nb %= 4\nprint(b)" => "2\n",
    "print(true)\nprint(!true)\nprint(1 < 2 && 2 <= 2)\nprint(1 > 2 || 2 >= 3)\nprint(true == false)\nprint(true != false)" => "true\nfalse\ntrue\nfalse\nfalse\ntrue\n",
    "fn t(n: int): bool {\n print(n)\n true }\nprint(false && t(1))\nprint(true || t(2))\nprint(t(3) && !t(4))" => "false\ntrue\n3\n4\nfalse\n",
    "let mut x = 1\nprint(x + if true { x = 10\n x } else { 0 })\nprint(x)" => "11\n10\n",
    "fn add(a: int, b: int): int { a * 100 + b }\nlet mut x = 1\nprint(add(x, if x == 1 { x = 7\n x } else { 0 }))" => "107\n",
    "let mut x = 1\nx += if true { x = 50\n 2 } else { 0 }\nprint(x)" => "3\n",
    "let mut x = 5\nx = if x == 5 { x + 1 } else { x }\nprint(x)" => "6\n",
    "for i in 0..3 { for j in i..3 { if j == 1 { continue }\n print(i * 10 + j) } }" => "0\n2\n12\n22\n",
    "let a = 1 == 2\nif a { print(1) }\nprint(a)" => "false\n",
    "for i in 5..2 { print(i) }\nfor i in 9223372036854775806..9223372036854775807 { print(i) }" => "9223372036854775806\n",
    "let mut n = 3\nfor i in 0..n { n = 10\n print(i) }" => "0\n1\n2\n",
    // `mut` is a word only between `let` and a name. Anywhere else it is a name like any other.
    "let mut a = 1\na += 1\nlet mut b: list<int> = [a]\nb.push(3)\nprint(a + b.len)" => "4\n",
    "let mut = 1\nprint(mut)" => "1\n",
    "let mut: int = 1\nprint(mut)" => "1\n",
    "let mut mut = 1\nmut += 1\nprint(mut)" => "2\n",
    "let mut _ = 1\nlet mut other: int =\n 2\nother = 3\nprint(other)" => "3\n",
    "struct S { mut: int }\nfn mut(mut: int): S { S { mut } }\nlet mut s = mut(2)\ns.mut += 1\nprint(s.mut)\nfor mut in 0..1 { print(mut) }\nif let mut = [7].first() { print(mut) }" => "3\n0\n7\n",
    // A range as a value is a list.
    "let n = 3\nfn count(all: list<int>): int { all.len }\nprint(json.write(0..n) + json.write((1..n + 1).map(fn(i) { i * i })) + json.write(-2..1))\nprint(count(5..2) + count(3..3) + count(-2..2))\nprint((0..2) == [0, 1])" => "[0,1,2][1,4,9][-2,-1,0]\n4\ntrue\n",
    "let mut a = 0..2\nlet b = a\na.push(9)\na += 5..7\nlet c: list<list<int>> = [a, 0..1, b, 7..7]\nprint(json.write(c))\nfor i in (0..2) { print(i) }" => "[[0,1,9,5,6],[0],[0,1],[]]\n0\n1\n",
    // The range is the last to be worked out, so without parentheses `??` is about its start.
    "let a: int? = none\nlet b: list<int>? = none\nfor i in a ?? 1..3 { print(i) }\nprint((b ?? (4..6)).sum())\nprint((9223372036854775806..9223372036854775807)[0])" => "1\n2\n9\n9223372036854775806\n",
    "print(json.write(async.map(0..5, fn(i) { i * 10 })))\nprint((0..\n 1000000).sum())" => "[0,10,20,30,40]\n499999500000\n",
    "fn f(): int { while true { return 4 } }\nprint(f())" => "4\n",
    "fn even(n: int): bool { if n == 0 { true } else { odd(n - 1) } }\nfn odd(n: int): bool { if n == 0 { false } else { even(n - 1) } }\nprint(even(10001))" => "false\n",
    "fn f(a: int, b: int, c: int, d: int, e: int, f: int, g: int, h: int): int { a - b * c + d - e * f + g - h }\nprint(f(1, 2, 3, 4, 5, 6, 7, 8))" => "-32\n",
    "fn f(\n  a: int,\n  b: int,\n): int {\n  a -\n    b\n}\nprint(f(\n 5,\n 3,\n))" => "2\n",
    "fn f(n: int) { if n == 0 { return }\n print(n)\n f(n - 1) }\nf(2)" => "2\n1\n",
    "fn f(n: int): int { print(n)\n n }\nf(3)" => "3\n",
    "for i in 0..2 { let a = i\n print(a) }\nfor i in 0..1 { let a = true\n print(a) }" => "0\n1\ntrue\n",
    "for i in 0..2000 { print(true)\n print(12345678) }" => str_repeat("true\n12345678\n", 2000),
    'print(' . str_repeat('1 + ', 5000) . '1)' => "5001\n",
] as $source => $expected) {
    same(substr($source, 0, 60), [$expected, '', 0], program((string) $source));
}

// Mistakes only a running program can make. What came before is still printed.
foreach ([
    "print(1)\nprint(4 / 0)" => ["1\n", "test.pep:2:9  Division by zero.\n", 1],
    'print(4 % (1 - 1))' => ['', "test.pep:1:9  Division by zero.\n", 1],
    'print(9223372036854775807 + 1)' => ['', "test.pep:1:27  This result does not fit in an int.\n", 1],
    'print(-9223372036854775808 - 1)' => ['', "test.pep:1:28  This result does not fit in an int.\n", 1],
    'print(-9223372036854775808 / -1)' => ['', "test.pep:1:28  This result does not fit in an int.\n", 1],
    'print(-(-9223372036854775808))' => ['', "test.pep:1:7  This result does not fit in an int.\n", 1],
    "fn f(n: int): int { f(n + 1) + 1 }\nprint(1)\nprint(f(0))" => ["1\n", "test.pep:1:4  Too many calls inside each other.\n", 1],
    "let mut x = 9223372036854775807\nx += 1" => ['', "test.pep:2:1  This result does not fit in an int.\n", 1],
    'print(4294967296 * 4294967296)' => ['', "test.pep:1:18  This result does not fit in an int.\n", 1],
] as $source => $expected) {
    same($source, $expected, program($source));
}

// Programs that are refused: line, column, message, what to write.
foreach ([
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nf()" => [[4, 1, '`f` can fail with `A` and `B`. Pass that on with `?`, or handle it with `catch`.', 'f()?']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet x = f() catch { A -> 1 }" => [[4, 13, '`f` can also fail with `B`. Handle it, or pass it on with `?` after the `}`.', 'B -> ...']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nfn g(): int { f()? }" => [[4, 18, 'This function has to say that it can fail with `A` and `B`.', 'fails A, B']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nfn g() fails A { fail B { n: 1 } }" => [[4, 18, 'This function has to say that it can fail with `B`.', 'fails A, B']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nfn g() { }\ng()?" => [[5, 4, '`g` cannot fail. Remove the `?`.', null]],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nfn g() { }\ng() catch { A -> 1 }" => [[5, 5, '`g` cannot fail. Remove the `catch`.', null]],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet x = f() catch { _ -> 1, A -> 2 }" => [[4, 29, 'This is never reached: every failure is handled already.', null]],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet x = f() catch { A -> 1, A -> 2, B -> 3 }" => [[4, 29, '`A` is handled twice.', null]],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet x = f() catch { _ -> 1 }?" => [[4, 29, 'Every failure is handled, so there is nothing for `?` to pass on. Remove it.', null]],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet x = f() catch { A -> true, B -> 1 }" => [[4, 26, '`f` gives an `int`, and this is a `bool`.', null]],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet x = f() catch { A -> print(1), B -> 1 }" => [[4, 26, 'This must give an `int` in place of the result, or leave with `fail` or `program.exit(1)`.', null]],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet n = 1\nlet x = f() catch { A -> 1, B { n } -> n }" => [[5, 33, 'There is already a variable `n` here. Give the field another name.', 'n: other']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet x = f() catch { _ { n } -> 1 }" => [[4, 25, '`_` is for any failure, so it has no fields.', null]],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nfail B" => [[4, 6, '`B` needs its field `n`.', 'n: ...']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nfail C" => [[4, 6, 'There is no error `C`.', 'error C']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nstruct S { }\nfn g() fails S { }" => [[5, 14, '`S` is a struct, not an error.', 'error S']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet x = 1?" => [[4, 10, '`?` goes right after a call, and passes its failure on. For what may be missing there are `??` and `if let`.', 'find(1)?']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nlet x = f()? catch { A -> 1 }" => [[4, 14, '`catch` goes right after a call, without a `?` before it.', 'f() catch {']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nthrow 1" => [[4, 1, 'Pep has no exceptions.', 'fail NotFound']],
    "error A\nerror B { n: int }\nfn f(): int fails A, B { fail A }\nfail A\nprint(1)" => [[5, 1, 'This is never reached.', null]],
    'let x = true ? 1 : 2' => [[1, 14, 'Pep has no `? :`. An `if` has a value.', 'let x = if a { 1 } else { 2 }']],
    'print($x)' => [[1, 7, 'Pep has no `$` on variables.', 'x']],
    'print(1);' => [[1, 9, 'Pep has no semicolons. A statement ends with its line.', null]],
    '<?php' => [[1, 1, 'A Pep file has no opening tag. Remove it.', null]],
    'echo 1' => [[1, 1, 'Pep has no `echo`.', 'print(1 + 2)']],
    '# hi' => [[1, 1, 'A comment starts with `//`.', '// a comment']],
    'print("hi)' => [[1, 11, 'This text is never closed.', '"']],
    'print("a\q")' => [[1, 9, 'After a `\\` in a text comes n, t, r, `\\`, `"`, `{` or `}`. For the `\\` itself write two.', '\\\\q']],
    'print("a{ }")' => [[1, 9, 'There are only spaces between these braces, and no value. Without them `{}` is the two braces. For a plain brace write `\{`, or put the text in `\'`, which takes no values.', "'a{ }'"]],
    'print("a" . "b")' => [[1, 11, 'Pep joins text with `+`, or puts values in it.', '"Hello {name}"']],
    "let n = 5\nprint(\"a\" + n)" => [[2, 13, '`+` joins two texts, and this is an `int`.', '"{n}"']],
    'let a = []' => [[1, 9, 'An empty list or map does not tell what goes in it. Write the type.', 'let a: list<...> = []']],
    'let a = [1, true]' => [[1, 13, 'This list has an `int` in it, and this is a `bool`.', null]],
    "let a = [1]\na.push(2)" => [[2, 1, '`a` cannot change. Only a `let mut` can.', 'let mut a = ...']],
    "let a = [1]\na[0] = 2" => [[2, 1, '`a` cannot change. Only a `let mut` can.', 'let mut a = ...']],
    'print([1])' => [[1, 7, '`print` can show `string`, `int`, `float`, `bool` and an enum without data, and this is a `list<int>`.', null]],
    'print("a".length)' => [[1, 11, 'A `string` has no `length`.', 'len']],
    "error E1\ntype Errs = E1\ntype Id<T> = T\nconst x: Id<fn(): int fails Errs> = 5" => [[4, 10, 'A constant is an `int`, a `float`, a `bool` or a `string`. Let a function give any other value.', null]],
    "type MyInt = int\ntype MaybeMyInt = MyInt?\nconst x: MaybeMyInt = 5" => [[3, 10, 'A constant is an `int`, a `float`, a `bool` or a `string`. Let a function give any other value.', null]],
    "type MyInt = int\ntype Id<T> = T\nconst x: Id<fn(): MyInt> = 5" => [[3, 10, 'A constant is an `int`, a `float`, a `bool` or a `string`. Let a function give any other value.', null]],
    "fn id<T>(v: T): T { v }\nlet x: int? = 5\nlet y: int = id(x)\nprint(y)" => [[3, 17, '`id` needs an `int`, and this is an `int?`.', 'x ?? ...']],
    "struct B<X, Y> { next: B<X, X>, x: X, y: Y }\nprint(1)" => [[1, 8, '`B` contains itself, without end. Put it in a list, or let it be missing with `?`.', 'list<B<X, Y>>']],
    "let mut b: bool? = none\nb += true" => [[2, 1, '`+=` works on `int` and `float`, and `b` is a `bool?`.', null]],
    "let mut s: string? = none\ns -= \"a\"" => [[2, 1, '`-=` works on `int` and `float`, and `s` is a `string?`.', null]],
    "let mut n: int? = none\nn += 1" => [[2, 1, '`n` may be missing. Say what it starts from.', '(n ?? 0) += ...']],
    "let xs = [1, 2]\nprint(xs.toString())" => [[2, 10, 'A `list<int>` has no `toString(...)`.', null]],
    "let m = [\"a\": \"b\"]\nprint(m.sum())" => [[2, 9, 'A `map<string, string>` has no `sum(...)`.', null]],
    "struct S { n: int }\nlet xs = [S { n: 1 }]\nprint(xs.distinct().len)" => [[3, 10, 'A `list<S>` has no `distinct(...)`.', null]],
    "struct A<T> { x: A<int>, v: T }\nprint(1)" => [[1, 8, '`A` contains itself, without end. Put it in a list, or let it be missing with `?`.', 'list<A<T>>']],
    "struct A { x: B }\nstruct B { y: C }\nstruct C { y: B }" => [[2, 8, '`B` contains itself, without end. Put it in a list, or let it be missing with `?`.', 'list<B>'], [3, 8, '`C` contains itself, without end. Put it in a list, or let it be missing with `?`.', 'list<C>']],
    "const x = nope\nlet t = async.start(fn() { 1 })\nprint(async.wait(t))" => [[1, 11, 'There is nothing called `nope`.', null]],
    // A name with a `T` that leads to other names: what the checker does not know of those yet is not a mistake in them.
    "error E1\ntype Errs = E1\ntype Pair<T> = fn(T): int fails Errs\nconst x: Pair<string> = 5" => [[4, 10, 'A constant is an `int`, a `float`, a `bool` or a `string`. Let a function give any other value.', null]],
    "type MyInt = int\ntype Pair<T> = fn(T): MyInt\nconst x: Pair<string> = 5" => [[3, 10, 'A constant is an `int`, a `float`, a `bool` or a `string`. Let a function give any other value.', null]],
    "const x: Array<int> = 5" => [[1, 10, 'There is no type `Array`.', 'list<int>']],
    // What somebody writes who comes from PHP, JavaScript or Python: what is proposed can be written as it is.
    "struct U { name: string }\nlet u = U { name: \"a\" }\nprint(u->name)" => [[3, 8, 'A field or a method comes after a `.`.', 'u.name']],
    "let m = [\"a\" => 1, \"b\" => 2]\nprint(m.len)" => [[1, 14, 'A map has a `:` between a key and its value.', '["a": 1]']],
    "let m = [\"a\": 1]\nforeach (m as k => v) {\n    print(k)\n}" => [[2, 17, 'Pep has no `foreach`.', 'for key, value in items {']],
    "fn f(m: dict<string, int>): int { m.len }\nprint(f([\"a\": 1]))" => [[1, 9, 'There is no type `dict`.', 'map<string, int>']],
    "struct B<T> { v: T }\nfn f(b: B<int, int>): int { 1 }\nprint(f(B { v: 1 }))" => [[2, 9, '`B` takes 1 type in `< >`, and got 2.', 'B<int>']],
    "let x = [1, 2]\nvar_dump(x)" => [[2, 1, 'There is no function `var_dump`. `print` takes a text, a number or a bool, and `json.write` makes a text of all else.', 'print(json.write(x))']],
    "let m = ['a' => 1, 'b' => 2]\nprint(m.len)" => [[1, 14, 'A map has a `:` between a key and its value.', '["a": 1]']],
    "struct S { a: int = 1 }\nlet s = S\nprint(s.a)" => [[2, 9, 'This is the name of a struct. A value of it has its fields in `{ }`, each with its name.', 'S { a: ... }']],
    "struct S { a: int, b: string }\nlet s = S(1, \"x\")\nprint(s.a)" => [[2, 9, 'This is the name of a struct. A value of it has its fields in `{ }`, each with its name.', 'S { a: ..., b: ... }']],
    "let x: int? = None\nprint(x ?? 1)" => [[1, 15, 'What is missing is written `none`, in small letters.', 'none']],
    "async fn foo(): int { 1 }" => [[1, 1, 'Pep has no `async` functions. Any function can be a piece of work, which `async.start` runs beside the rest.', 'let task = async.start(fn() { work() })']],
    "let t = async.start(fn() { 1 })\nawait t" => [[2, 1, 'Pep has no `await`. `async.wait` gives what a piece of work made.', 'async.wait(task)']],
    "error bad" => [[1, 7, 'The name of an error starts with a capital.', 'error Bad']],
    "http.serve(\"127.0.0.1:8099\", fn(req) { http.text(req.header(\"Host\") ?? \"\") })?" => [[1, 54, '`http.Request` has no `header(...)`. What does something with it is a function that takes it, as in `http.header(req, ...)`.', 'http.header(req, ...)']],
    // A function without a name where nothing is wanted back: a result type would not fit there.
    "fn h(r: http.Request): http.Response { http.ended(http.text(\"ok\"), fn(how, n) { n }) }\nhttp.serve(\"127.0.0.1:8099\", h)?" => [[1, 81, 'This value is not used, and who calls this function wants nothing back from it. Put it in a variable, show it with `print`, or remove it.', null]],
    "fn run(work: fn(int)) { work(1) }\nrun(fn(x) { x + 1 })" => [[2, 15, 'This value is not used, and who calls this function wants nothing back from it. Put it in a variable, show it with `print`, or remove it.', null]],
    "fn f() { 5 }\nf()" => [[1, 10, 'This value is not used. To give it back, the function needs a result type.', '): int {']],
    "mysql.use(\"mysql://a:b@127.0.0.1/c\")\nlet m: map<string, int> = mysql.query(\"select 1\")?\nprint(m.len)" => [[2, 27, '`mysql.query` gives a list, and this is to be a `map<string, int>`.', null]],
    // A piece of work comes from `async.start` only: its number from outside could be that of one with a value of another type.
    "let real = async.start(fn(): int { 5 })\nlet r: json.Read<async.Task<string>> = http.readValues(\"id={real.id}\")\nprint(async.wait(r.value))" => [[2, 40, '`http.readValues` does not work with `T` as `async.Task<string>`. This is a piece of work, which means nothing outside of this program. `async.wait` gives its result.', null]],
    "let t: async.Task<string> = csv.read(\"1\", [\"id\"])?\nprint(async.wait(t))" => [[1, 29, '`csv.read` does not work with `T` as `async.Task<string>`. This is a piece of work, which means nothing outside of this program. `async.wait` gives its result.', null]],
    "let o: program.Options<async.Task<int>> = program.readOptions([\"--id\", \"1\"], \"x\")\nprint(async.wait(o.value))" => [[1, 43, '`program.readOptions` does not work with `T` as `async.Task<int>`. This is a piece of work, which means nothing outside of this program. `async.wait` gives its result.', null]],
    "mysql.use(\"mysql://a:b@127.0.0.1/c\")\nlet m: async.Task<string>? = mysql.one(\"select 1 as id\")?" => [[2, 30, 'This is a piece of work, which means nothing outside of this program. `async.wait` gives its result.', null]],
    "mysql.use(\"mysql://a:b@127.0.0.1/c\")\nlet q: list<async.Task<string>> = mysql.query(\"select 1 as id\")?" => [[2, 35, 'This is a piece of work, which means nothing outside of this program. `async.wait` gives its result.', null]],
    "mysql.use(\"mysql://a:b@127.0.0.1/c\")\nlet x: async.Task<int> = mysql.query(\"select 1\")?" => [[2, 26, 'This is a piece of work, which means nothing outside of this program. `async.wait` gives its result.', null]],
    // No list is proposed of what no row can become.
    "enum E { A { x: int } }\nmysql.use(\"mysql://a:b@127.0.0.1/c\")\nlet e: E = mysql.query(\"select 1\")?" => [[3, 12, '`mysql.query` gives a list, and this is to be `E`.', null]],
    "struct R { id: int }\nmysql.use(\"mysql://a:b@127.0.0.1/c\")\nlet r: R = mysql.query(\"select 1\")?" => [[3, 12, '`mysql.query` gives a list, and this is to be `R`.', 'list<R>']],
    // Only when that function takes this type.
    "let res = http.text(\"hi\")\nprint(res.header(\"Host\") ?? \"\")" => [[2, 11, '`http.Response` has no `header(...)`. What does something with it is a function that takes it, as in `header(res)`.', null]],
    // In a program without any `values ?`, which has nothing of the rows in it.
    "struct R { id: int, name: string }\nmysql.run(\"insert into t (id, name) values (?)\", [R { id: 1, name: \"a\" }])?" => [[2, 50, 'For a list of rows, each with a value for every column, the `?` stands without parentheses.', 'values ?']],
    "print_r(\"a\")" => [[1, 1, 'There is no function `print_r`.', 'print("a")']],
    "let s = \"42\"\nprint(intval(s))" => [[2, 7, 'Pep has no function `intval`. It is a method of the value, and gives nothing for a text that is no number.', 's.toInt() ?? 0']],
    "let f = parseFloat(\"3.14\")\nprint(f)" => [[1, 9, 'Pep has no function `parseFloat`. It is a method of the value, and gives nothing for a text that is no number.', '"3.14".toFloat() ?? 0.0']],
    "print(intval(3.7))" => [[1, 7, 'Pep has no function `intval`. It is a method of the value.', '3.7.toInt()']],
    "struct B<T> { v: T }\nconst x: B<int> = 5" => [[2, 10, 'A constant is an `int`, a `float`, a `bool` or a `string`. Let a function give any other value.', null]],
    'struct A { b: B }
struct B { a: A }' => [[1, 8, '`A` contains itself, without end. Put it in a list, or let it be missing with `?`.', 'list<A>'], [2, 8, '`B` contains itself, without end. Put it in a list, or let it be missing with `?`.', 'list<B>']],
    "struct A { n: int }\nlet a = A { }" => [[2, 9, '`A` needs its field `n`.', 'n: ...']],
    "struct A { n: int }\nlet a = A { n: 1, m: 2 }" => [[2, 19, '`A` has no field `m`. It has `n`.', null]],
    "struct A { n: int }\nlet a = A { n: true }" => [[2, 16, '`n` needs an `int`, and this is a `bool`.', null]],
    'struct user { }' => [[1, 8, 'The name of a struct starts with a capital.', 'struct User {']],
    'let Name = 1' => [[1, 5, 'Only the names of your types start with a capital.', 'name']],
    'let a: list = [1]' => [[1, 8, 'A list needs the type of its items.', 'list<...>']],
    "let x = 1\nx = 2" => [[2, 1, '`x` cannot change. Only a `let mut` can.', 'let mut x = ...']],
    "fn f(a: int) { a = 2 }" => [[1, 16, '`a` cannot change. Only a `let mut` can.', 'let mut a = ...']],
    "x = 2" => [[1, 1, 'There is no variable `x`.', 'let mut x = ...']],
    "let mut x = 1\nx = true" => [[2, 5, '`x` is an `int`, but this is a `bool`.', null]],
    "struct User { n: int }\nlet x: int = User { n: 1 }" => [[2, 14, '`x` is an `int`, but this is `User`.', null]],
    "let x: bool = 1" => [[1, 15, '`x` is a `bool`, but this is an `int`.', null]],
    "let x: Int = 1" => [[1, 8, 'There is no type `Int`.', 'int']],
    "let x = 1\nlet x = 2" => [[2, 5, 'There is already a variable `x` here. Choose another name.', null]],
    "let x = y\nprint(x)" => [[1, 9, 'There is nothing called `y`.', null]],
    "if 1 { print(1) }" => [[1, 4, 'The condition of an `if` needs a `bool`, and this is an `int`.', null]],
    "let mut x = 1\nif x = 1 { print(1) }" => [[2, 6, 'To compare, use `==`.', '==']],
    "if true { print(1) }\nelse { print(2) }" => [[2, 1, 'An `else` goes on the line of the `}` before it.', '} else {']],
    "print(1 === 1)" => [[1, 9, 'Pep compares with `==`. It never converts types.', '==']],
    "print(1 == true)" => [[1, 9, '`==` compares two of the same type, not `int` and `bool`.', null]],
    "print(1 < 2 < 3)" => [[1, 13, 'Comparisons cannot be chained.', 'a < b && b < c']],
    "let mut i = 0\ni++" => [[2, 2, 'Pep has no `++`.', 'i += 1']],
    "let mut i = 0\nif true { i-- }" => [[2, 12, 'Pep has no `--` after a variable.', 'i -= 1']],
    "let x = if true { 1 }" => [[1, 9, 'An `if` used as a value needs an `else`.', null]],
    "let x = if true { 1 } else { false }" => [[1, 9, 'One side of this `if` is `int` and the other `bool`.', null]],
    "break" => [[1, 1, '`break` works only in a loop.', null]],
    "return 1" => [[1, 1, '`return` works only in a function. The script ends with `program.exit`.', 'program.exit(1)']],
    "while true { break\n print(1) }" => [[2, 2, 'This is never reached.', null]],
    "fn f(): int { print(1) }" => [[1, 15, '`f` must give back an `int`, but it can end here without one.', null]],
    "fn f(n: int): int { if n > 1 { 2 } }" => [[1, 21, '`f` must give back an `int`, but it can end here without one.', null]],
    "fn f(): int { true }" => [[1, 15, '`f` gives back an `int`, not a `bool`.', null]],
    "fn f() { 1 }" => [[1, 10, 'This value is not used. To give it back, the function needs a result type.', '): int {']],
    "fn f(): void { }" => [[1, 9, 'A function that gives nothing back has no result type.', null]],
    "fn f(a) { }" => [[1, 6, 'The parameter `a` needs a type.', 'a: ...']],
    "struct http.Request { a: int }\nprint(1)" => [[1, 8, 'Names that start with `http.` are those of the library. Choose another name.', 'Request']],
    "fn time.now(): int { 1 }\nprint(time.now())" => [[1, 4, 'Names that start with `time.` are those of the library. Choose another name.', 'now']],
    "error json.Invalid" => [[1, 7, 'Names that start with `json.` are those of the library. Choose another name.', 'Invalid']],
    "enum http.Request { A }" => [[1, 6, 'Names that start with `http.` are those of the library. Choose another name.', 'Request']],
    "let time.now = 1" => [[1, 5, 'Names that start with `time.` are those of the library. Choose another name.', 'now']],
    "fn f(time.now: int): int { 1 }" => [[1, 6, 'Names that start with `time.` are those of the library. Choose another name.', 'now']],
    "fn f() { }\nfn f() { }" => [[2, 4, 'There is already a function `f`.', null]],
    "fn f(a: int) { }\nf()" => [[2, 1, '`f` takes 1 value, and got 0.', null]],
    "fn f(a: int) { }\nf(true)" => [[2, 3, '`f` needs an `int`, and this is a `bool`.', null]],
    "let x = 1\nfn f(): int { x }" => [[2, 15, 'A function does not see `x`, which is outside it. Pass it as a parameter, or make it a `const`, which every function sees.', 'const x = 1']],
    "if true { fn f() { } }" => [[1, 14, 'A function cannot be inside another block. Move it to the top level.', null]],
    // In the body of a function these were taken without a word, and were not there.
    "fn f(): int {\n    struct P { a: int }\n    1\n}\nprint(f())" => [[2, 12, 'A struct cannot be inside another block. Move it to the top level.', null]],
    "fn f(): int {\n    enum E { A, B }\n    1\n}\nprint(f())" => [[2, 10, 'An enum cannot be inside another block. Move it to the top level.', null]],
    "fn f(): int {\n    type N = int\n    1\n}\nprint(f())" => [[2, 10, 'A `type` cannot be inside another block. Move it to the top level.', null]],
    "fn f(): int {\n    test \"x\" { assert true }\n    1\n}\nprint(f())" => [[2, 10, 'A test cannot be inside another block. Move it to the top level.', null]],
    "struct P { a: int }\ntest \"t\" {\n    struct P { b: int }\n    assert true\n}" => [[3, 12, 'A struct cannot be inside another block. Move it to the top level.', null]],
    "error E\ntest \"t\" {\n    error E { b: int }\n    assert true\n}" => [[3, 11, 'An error cannot be inside another block. Move it to the top level.', null]],
    "test \"t\" {\n    enum L { A }\n    assert true\n}" => [[2, 10, 'An enum cannot be inside another block. Move it to the top level.', null]],
    "test \"t\" {\n    type L = int\n    assert true\n}" => [[2, 10, 'A `type` cannot be inside another block. Move it to the top level.', null]],
    "let t = async.start(fn(): int { 42 })\nmysql.run(\"insert into tasks (id) values ?\", [t])?\nlet _ = async.wait(t)" => [[2, 46, 'This is a piece of work, which means nothing outside of this program. `async.wait` gives its result.', null]],
    "let m = [\"a\": 1]\nmatch m {\n    _ -> print(\"x\")\n}" => [[2, 7, '`match` looks at a value of an enum, a list, an `int`, a `string` or a `bool`, and this is a `map<string, int>`.', null]],
    "fn f(a: int) -> int { a }" => [[1, 14, 'The result type of a function comes after `:`.', 'fn add(a: int, b: int): int {']],
    "function f() { }\nprint(1)" => [[1, 1, 'A function starts with `fn`.', 'fn add(a: int, b: int): int {']],
    "if null == 1 { }" => [[1, 4, 'Pep has no null. What may be missing has a type like `string?`, and is `none` then.', 'none']],
    "print(1)\n}" => [[2, 1, 'This `}` closes nothing.', null]],
    "while true {\nprint(1)" => [[1, 12, 'This `{` is never closed.', null]],
    "if true {\n print(a)\n print(1 +)\n}\nprint(2 +)" => [[3, 11, 'Expected a value, found `)`.', null], [5, 10, 'Expected a value, found `)`.', null]],
    "if true { print(a) }\nprint(1)\nprint(b)" => [[1, 17, 'There is nothing called `a`.', null], [3, 7, 'There is nothing called `b`.', null]],
    "let while = 1" => [[1, 5, '`while` is a word of the language. Choose another name.', null]],
    'print(007)' => [[1, 7, 'A number does not start with 0.', '7']],
    'print(1F)' => [[1, 7, '`1F` is not a number. Use only the digits 0 to 9.', null]],
    'print(9223372036854775808)' => [[1, 7, 'This number does not fit in an int. An int goes from -9223372036854775808 to 9223372036854775807.', null]],
    '1 + 2' => [[1, 3, 'This value is not used. Put it in a variable, show it with `print`, or remove it.', null]],
    'print(x)' => [[1, 7, 'There is nothing called `x`.', null]],
    'print()' => [[1, 1, '`print` takes one value, and got 0.', null]],
    'print(1, 2)' => [[1, 1, '`print` takes one value, and got 2.', null]],
    'print(print(1))' => [[1, 7, '`print` gives no value back.', null]],
    'hello(1)' => [[1, 1, 'There is no function `hello`.', null]],
    'print(1' => [[1, 6, 'This `(` is never closed.', null]],
    'print(1 2)' => [[1, 9, 'Expected `)`, found `2`.', null]],
    'print(1) print(2)' => [[1, 10, 'Expected the end of the line, found `print`.', null]],
    'print(1 + )' => [[1, 11, 'Expected a value, found `)`.', null]],
    'print(é)' => [[1, 7, 'Pep does not know `é`.', null]],
    "print(1 + *)\nprint(2)\nprint(3 3)" => [[1, 11, 'Expected a value, found `*`.', null], [3, 9, 'Expected `)`, found `3`.', null]],
    "print(\xFF)" => [[1, 1, 'This file is not valid UTF-8 text.', null]],
    'print(' . str_repeat('(', 300) . '1' . str_repeat(')', 300) . ')' => [[1, 206, 'This is nested too deeply. Split it up.', null]],
] as $source => $expected) {
    $problems = array_map(
        static fn(Pep\Problem $p): array => [$p->position->line, $p->position->column, $p->getMessage(), $p->write],
        (new Compiler($source, 'test.pep'))->check(),
    );
    same('refuse ' . substr($source, 0, 50), $expected, $problems);
}

// Dividing by a fixed number is a multiplication, which has to be right at every edge.
$source = $expected = '';
foreach ([2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 13, 25, 60, 64, 100, 125, 625, 641, 1000, 1024, 3600, 65535, 65536, 65537, 86400, 1000003, 0x40000000, 0x40000001, 0x7FFFFFFE, 0x7FFFFFFF, 0x80000000, mt_rand(2, 0x7FFFFFFF), mt_rand(2, 0x7FFFFFFF)] as $by) {
    $near = intdiv(PHP_INT_MAX, $by) * $by;
    foreach ([0, 1, $by - 1, $by, $by + 1, 2 * $by - 1, PHP_INT_MAX, PHP_INT_MAX - 1, $near, $near - 1, mt_rand(), mt_rand() * mt_rand()] as $number) {
        foreach ([$number, -$number, ...($number === PHP_INT_MAX ? [PHP_INT_MIN] : [])] as $signed) {
            $source .= "print({$signed} / {$by})\nprint({$signed} % {$by})\n";
            $expected .= intdiv($signed, $by) . "\n" . $signed % $by . "\n";
        }
    }
}
same('division by a fixed number', [$expected, '', 0], program($source));

// Random expressions against PHP. PHP gives a float when an int overflows, which is how we know.
function random_expression(int $depth): array
{
    if ($depth === 0 || mt_rand(0, 5) === 0) {
        $value = match (mt_rand(0, 5)) {
            0 => mt_rand(-3, 3),
            1 => [PHP_INT_MAX, PHP_INT_MIN, PHP_INT_MAX - 1, PHP_INT_MIN + 1][mt_rand(0, 3)],
            2 => mt_rand(-4_000_000_000, 4_000_000_000),
            default => mt_rand(-1000, 1000),
        };
        return [(string) $value, $value];
    }
    [$leftText, $left] = random_expression($depth - 1);
    [$rightText, $right] = random_expression($depth - 1);
    $operator = '+-*/%'[mt_rand(0, 4)];
    $value = match (true) {
        !is_int($left) => $left,
        !is_int($right) => $right,
        ($operator === '/' || $operator === '%') && $right === 0 => 'Division by zero.',
        $operator === '+' => $left + $right,
        $operator === '-' => $left - $right,
        $operator === '*' => $left * $right,
        $operator === '%' => $right === -1 ? 0 : $left % $right,
        $right === -1 => -$left,
        default => intdiv($left, $right),
    };

    return ["({$leftText} {$operator} {$rightText})", is_float($value) ? 'This result does not fit in an int.' : $value];
}

$source = $expected = '';
$stopping = 0;
for ($i = 0; $i < 20_000; $i++) {
    [$text, $value] = random_expression(4);
    if (is_int($value)) {
        $source .= "print({$text})\n";
        $expected .= "{$value}\n";
    } elseif ($stopping++ < 200) {
        [$output, $errors, $status] = program("print({$text})");
        same($text, ['', $value, 1], [$output, trim(explode('  ', $errors, 2)[1] ?? $errors), $status]);
    }
}
[$output, $errors, $status] = program($source);
same('random programs', [md5($expected), '', 0], [md5($output), $errors, $status]);

// More values at once than there are registers: across calls, in loops, and as parameters in every order.
$many = range(0, 29);
$names = array_map(static fn(int $i): string => "v{$i}", $many);
$source = "fn same(n: int): int { n }\nfn twice(n: int): int { same(n) + same(n) }\n";
foreach ($many as $i) {
    $source .= ($i % 2 === 0 ? 'let' : 'let mut') . " v{$i} = twice({$i} + 1)\n";
}
$source .= 'print(' . implode(' + ', $names) . ")\n"
    . 'print(' . implode(' - (', $names) . str_repeat(')', 29) . ")\n"
    . "for i in 0..3 { for j in 0..2 {\n" . implode("\n", array_map(static fn(int $i): string => 'v' . (2 * $i + 1) . " += twice(v{$i} + i * j) - v{$i}", range(0, 14)))
    . "\n} }\nprint(" . implode(' * 3 % 1000003 + ', $names) . ")\n";
$v = array_map(static fn(int $i): int => 2 * ($i + 1), $many);
$expected = array_sum($v) . "\n" . array_reduce(array_reverse($v), static fn(?int $sum, int $n): int => $sum === null ? $n : $n - $sum) . "\n";
for ($i = 0; $i < 3; $i++) {
    for ($j = 0; $j < 2; $j++) {
        for ($k = 0; $k < 15; $k++) {
            $v[2 * $k + 1] += 2 * ($v[$k] + $i * $j) - $v[$k];
        }
    }
}
$last = array_pop($v);
$expected .= array_sum(array_map(static fn(int $n): int => $n * 3 % 1000003, $v)) + $last . "\n";
same('more values than registers', [$expected, '', 0], program($source));

for ($count = 1; $count <= 10; $count++) {
    // The parameters are passed on in another order each time, so that registers have to change places.
    $parameters = array_map(static fn(int $i): string => "p{$i}", range(1, $count));
    $show = static fn(array $p): string => array_reduce($p, static fn(string $sum, string $n): string => $sum === '' ? $n : "({$sum}) * 11 + {$n}", '');
    $source = "fn show({$parameters[0]}: int" . implode('', array_map(static fn(string $p): string => ", {$p}: int", array_slice($parameters, 1))) . "): int { {$show($parameters)} }\n";
    $expected = '';
    $calls = '';
    for ($round = 0; $round < 8; $round++) {
        $order = $parameters;
        shuffle($order);
        $source .= "fn r{$round}(" . implode(', ', array_map(static fn(string $p): string => "{$p}: int", $parameters)) . '): int { show(' . implode(', ', $order) . ") }\n";
        $calls .= "print(r{$round}(" . implode(', ', range(1, $count)) . "))\n";
        $expected .= array_reduce($order, static fn(int $sum, string $p): int => $sum * 11 + (int) substr($p, 1), 0) . "\n";
    }
    same("{$count} parameters in any order", [$expected, '', 0], program($source . $calls));
}
