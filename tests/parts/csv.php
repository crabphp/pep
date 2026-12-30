<?php

declare(strict_types=1);

// Comma-separated values, against str_getcsv of PHP, and a line as a struct.

require __DIR__ . '/../support.php';

$written = static fn(string $text): string => '"' . strtr($text, ['\\' => '\\\\', '"' => '\\"', '{' => '\\{', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t']) . '"';
$source = <<<'PEP'
    fn show(line: string) {
        let all = csv.fields(line, 7) catch {
            csv.Invalid { problem, record } -> {
                print("{record}: {problem}")
                return
            }
        }
        print(json.write(all) + (if (csv.fields(csv.line(all)) catch { _ -> [] }) == all { "" } else { " and not back" }))
    }

    PEP;
$expected = [];
// Any fields, written with more quotes than needed or as few as can be.
for ($i = 0; $i < 400; $i++) {
    $fields = [];
    for ($j = mt_rand(1, [1, 6, 30][mt_rand(0, 2)]); $j > 0; $j--) {
        $field = '';
        for ($k = [0, 3, 12][mt_rand(0, 2)]; $k > 0; $k--) {
            $field .= ['a', 'b c', 'é', ',', '"', '""', "'", ';', ' ', "\n", '\\', '1'][mt_rand(0, 11)];
        }
        $fields[] = $field;
    }
    $line = implode(',', array_map(static fn(string $field): string => mt_rand(0, 1) || strpbrk($field, "\",\n") !== false ? '"' . str_replace('"', '""', $field) . '"' : $field, $fields));
    $end = ['', "\r"][mt_rand(0, 1)];
    same("the test itself {$i}", $fields, str_getcsv($line, escape: '') === [null] ? [''] : str_getcsv($line, escape: ''));
    $source .= 'show(' . $written((mt_rand(0, 9) === 0 ? "\u{FEFF}" : '') . $line . $end) . ")\n";
    $expected[] = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
foreach ([
    '' => '[""]', ',' => '["",""]', '""' => '[""]', '"",' => '["",""]', 'a,"' => '7: field 2 has a quote that is not closed on this line', '"a' => '7: field 1 has a quote that is not closed on this line',
    '"a""' => '7: field 1 has a quote that is not closed on this line', 'a,"b"c,d' => '7: field 2 goes on after its last quote. A quote in a field is written twice', '"a" ,b' => '7: field 1 goes on after its last quote. A quote in a field is written twice',
    'a,b,1"' => '7: field 3 has a quote in it, and does not stand in quotes', ' "a"' => '7: field 1 has a quote in it, and does not stand in quotes', '"a,b",c,"d' => '7: field 3 has a quote that is not closed on this line',
] as $line => $answer) {
    $source .= 'show(' . $written((string) $line) . ")\n";
    $expected[] = $answer;
}
[$output, $errors, $status] = program($source);
$output = explode("\n", rtrim($output, "\n"));
$wrong = array_keys(array_filter($expected, static fn(string $line, int $index): bool => $line !== ($output[$index] ?? null), ARRAY_FILTER_USE_BOTH));
same('lines of CSV as PHP reads them', [[], '', 0], [array_map(static fn(int $i): array => [$expected[$i], $output[$i] ?? null], array_slice($wrong, 0, 1)), $errors, $status]);

same('what is written', ["a,b c, d ,\"e,f\",\"g\"\"\",\"h\ni\",\"j\r\",'k',\n\"\"\n\n,\n", '', 0], program('print(csv.line(["a", "b c", " d ", "e,f", "g\"", "h\ni", "j\r", "\'k\'", ""]))' . "\nprint(csv.line([\"\"]))\nprint(csv.line([]))\nprint(csv.line([\"\", \"\"]))"));

same('what is no formula', ["'=1+1,'+1,'-1,'@a,'\t=1,\"'\r=1\",\"'\n=1\",a=1, =1,'=1,,5\n", '', 0], program('print(csv.line(["=1+1", "+1", "-1", "@a", "\t=1", "\r=1", "\n=1", "a=1", " =1", "\'=1", "", "5"].map(csv.asText)))'));


$source = <<<'PEP'
    enum State { Open = "open", Done = "done" }
    struct Row { price: float, name: string, count: int = 1, state: State?, paid: bool = false, more: string? }
    fn show(line: string, header: string = "name,state,price,count,other,paid") {
        let row: Row = csv.read(line, header.split(",")) catch {
            csv.Invalid { problem } -> {
                print(problem)
                return
            }
        }
        print(json.write(row))
    }
    show("Tea,open,1.5,3,x,true")
    show("\"Tea, \"\"A\"\"\",,2,,,")
    show(",Open,x,1.5,,maybe")
    show("Tea,open,1.5")
    show("Tea", "name")
    show("Tea,1", "name,price")
    show("Tea,1,2", "name,price,price")
    show("a\"")
    show("Tea", "")
    PEP;
same('a line as a struct', [<<<'TEXT'
    {"price":1.5,"name":"Tea","count":3,"state":"open","paid":true,"more":null}
    {"price":2.0,"name":"Tea, \"A\"","count":1,"state":null,"paid":false,"more":null}
    price needs a number, and got "x"; count needs a whole number, and got "1.5"; state needs one of open, done, and got "Open"; paid needs true or false, and got "maybe"
    has 3 fields, and the header 6
    there is no column price
    {"price":1.0,"name":"Tea","count":1,"state":null,"paid":false,"more":null}
    {"price":1.0,"name":"Tea","count":1,"state":null,"paid":false,"more":null}
    field 1 has a quote in it, and does not stand in quotes
    there is no column price; there is no column name

    TEXT, '', 0], program($source));

modes('CSV and memory', <<<'PEP'
    enum State { New, Done = "done" }
    struct F { tag: string, state: State?, most: int? }
    fn any<T>(line: string, header: list<string>): T fails csv.Invalid { csv.read(line, header)? }
    let header = csv.fields("most,\"tag\",state")?
    let mut kept: list<F> = []
    let mut bad = ""
    for i in 0..60 {
        let mut line = csv.line([if i % 7 == 0 { "x" } else { "{i}" }, "a,{i}\"" + "b".repeat(i), if i % 2 == 0 { "" } else { "done" }])
        let f: F = any(line, header) catch {
            csv.Invalid { problem } -> {
                bad = problem
                continue
            }
        }
        line = ""
        kept.push(f)
    }
    let last = kept[4]
    let count = kept.len
    kept = []
    print(json.write(last) + " {count} {bad}")
    PEP, "{\"tag\":\"a,5\\\"bbbbb\",\"state\":\"done\",\"most\":5} 51 most needs a whole number, and got \"x\"\n");

// Line by line, with little memory however long the file is.
file_put_contents("{$directory}/orders.csv", "name,price\r\n" . str_repeat("\"Tea, green\",1.5\r\nCup,2\r\n\"broken,3\r\n", 100_000));
$guest = 0;
[$output, $errors, $status] = program(<<<PEP
    struct Order { name: string, price: float }
    let orders = file.open("{$directory}/orders.csv")?
    let header = csv.fields(file.line(orders) ?? "")?
    let mut record = 0
    let mut bad = 0
    let mut last = 0
    let mut total = 0.0
    while true {
        let line = file.line(orders) ?? break
        record += 1
        let order: Order = csv.read(line, header, record) catch {
            csv.Invalid { record: number } -> {
                bad += 1
                last = number
                continue
            }
        }
        total += order.price
    }
    print("{record} {bad} {last} {total}")
    print(file.read("/proc/self/status")?.lines().find(fn(line) { line.startsWith("VmHWM") }) ?? "")
    PEP, guest: $guest);
[$first, $memory] = explode("\n", $output) + ['', ''];
same('a long file', ['300000 100000 300000 350000.0', '', 0], [$first, $errors, $status]);
same('with little memory', true, ($guest ?: (int) filter_var($memory, FILTER_SANITIZE_NUMBER_INT)) < 2_000 ?: $memory);
