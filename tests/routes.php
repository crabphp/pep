<?php

declare(strict_types=1);

// A part of http.php: a handler that remembers a table of routes, which remember things themselves, asked by many at
// once while others wait. Once as users get it, and once with freed memory filled with junk and used again.

$source = <<<'PEP'
    struct Route { path: string, handle: fn(http.Request): http.Response }
    struct Seen { count: int, names: list<string>, words: map<string, string>, mine: string }

    // Lets others go first, without working for long.
    fn turned(): string { if crypto.checkPassword("", "$2y$06$abcdefghijklmnopqrstuu5s2v8.iXieOjg/.AySBTTZIIVFJeBui") { "" } else { "turned" } }

    fn auth(next: fn(http.Request): http.Response, token: string): fn(http.Request): http.Response {
        let expected = "Bearer " + token
        fn(request) {
            if http.header(request, "Authorization") == expected { next(request) } else { http.Response { status: 401, body: "not {expected.len}" } }
        }
    }

    fn slowly(next: fn(http.Request): http.Response): fn(http.Request): http.Response {
        fn(request) {
            let before = request.query + turned()
            let response = next(request)
            http.Response { status: response.status, body: "{before} {response.body} {turned()}" }
        }
    }

    fn answer(routes: list<Route>, request: http.Request): http.Response {
        for route in routes { if route.path == request.path { return route.handle(request) } }
        http.Response { status: 404, body: "no {request.path} of {routes.len}" }
    }

    let mut routes: list<Route> = []
    for i in 0..50 {
        let name = "route {i}"
        routes.push(Route { path: "/{i}", handle: fn(request) { http.text("{name} {request.query}") } })
    }
    let mut count = 7
    let mut names = ["a" + "b", "c"]
    let mut words = ["k" + "ey": "va" + "lue"]
    let seen = fn(request: http.Request): http.Response {
        // Its own copies, which it can change.
        let mut all = names
        let mut mine = words
        let mut n = count
        for i in 0..5 {
            all.push(request.query)
            mine[request.query] = turned()
            all[0] += "{i}"
            n += 1
        }
        if request.body == "mistake" { all[99] = "" }
        // Another function for each request, called after it has waited.
        let after = fn(): string { request.query + all[0] + "{n}" }
        turned()
        http.json(json.write(Seen { count: count, names: names, words: words, mine: after() }))
    }
    routes.push(Route { path: "/seen", handle: seen })
    routes.push(Route { path: "/slow", handle: slowly(slowly(routes[3].handle)) })
    routes.push(Route { path: "/secret", handle: auth(slowly(seen), "tok" + "en") })
    let handle = fn(request: http.Request): http.Response { answer(routes, request) }
    // What the handler has is its own by now.
    count = 0
    names = []
    words = []
    routes = []
    http.serve("ADDRESS", handle)?
    print("stopped {handle(http.Request { path: "/3", query: "after" }).body}")
    PEP;

foreach (['as it is' => 0, 'with junk in freed memory' => 2] as $kind => $checking) {
    $port = free_port();
    $program = (new Pep\Compiler(str_replace('ADDRESS', "127.0.0.1:{$port}", $source), 'routes.pep', $checking))->compile();
    if (is_array($program)) {
        same("routes: compiles, {$kind}", '', "{$program[0]->position->line}: {$program[0]->getMessage()}");
        break;
    }
    file_put_contents("{$directory}/routes", $program);
    chmod("{$directory}/routes", 0o700);
    $routes = proc_open(["{$directory}/routes"], [1 => ['file', "{$directory}/routes.log", 'w'], 2 => ['file', "{$directory}/routes.log", 'a']], $pipes);
    for ($try = 0; $try < 100 && !@fsockopen('127.0.0.1', $port); $try++) {
        usleep(20_000);
    }
    $seen = static fn(string $query): string => json_encode(['count' => 7, 'names' => ['ab', 'c'], 'words' => ['key' => 'value'], 'mine' => "{$query}ab0123412"]);
    $expected = static fn(int $i): array => match ($i % 6) {
        0 => ["GET /{$i}?q{$i} HTTP/1.1\r\nHost: x\r\n\r\n", $i < 50 ? [200, "route {$i} q{$i}"] : [404, "no /{$i} of 53"]],
        1 => ["GET /slow?s{$i} HTTP/1.1\r\nHost: x\r\n\r\n", [200, "s{$i}turned s{$i}turned route 3 s{$i} turned turned"]],
        2 => ["GET /seen?t{$i} HTTP/1.1\r\nHost: x\r\n\r\n", [200, $seen("t{$i}")]],
        3 => ["GET /secret?u{$i} HTTP/1.1\r\nHost: x\r\nAuthorization: Bearer token\r\n\r\n", [200, "u{$i}turned {$seen("u{$i}")} turned"]],
        4 => ["GET /secret?u{$i} HTTP/1.1\r\nHost: x\r\nAuthorization: Bearer other\r\n\r\n", [401, 'not 12']],
        5 => ["POST /seen?v{$i} HTTP/1.1\r\nHost: x\r\nContent-Length: 7\r\n\r\nmistake", [500, "Something went wrong here.\n"]],
    };
    $wrong = [];
    for ($round = 0; $round < 2; $round++) {
        $sockets = [];
        for ($i = 0; $i < 240; $i++) {
            $sockets[$i] = connect($port);
            fwrite($sockets[$i], $expected($i)[0]);
        }
        foreach ($sockets as $i => $socket) {
            $response = response($socket);
            if ([$response[0] ?? null, $response[2] ?? null] !== $expected($i)[1]) {
                $wrong[] = [$i, $expected($i)[1], $response];
            }
        }
    }
    same("a handler that remembers its routes, {$kind}", [], array_slice($wrong, 0, 2));
    proc_terminate($routes);
    for ($try = 0; $try < 250 && ($now = proc_get_status($routes))['running']; $try++) {
        usleep(20_000);
    }
    $log = (string) file_get_contents("{$directory}/routes.log");
    same("and the program has it after that, {$kind}", [0, 1], [$now['exitcode'], preg_match('/^stopped route 3 after$/m', $log)]);
    // In that mode the program says how many owned blocks nobody freed, and a task whether it left some.
    same("nothing is left behind, {$kind}", [false, 1], [str_contains($log, 'left owned memory'), $checking === 0 ? 1 : preg_match('/^0 \d+$/m', $log)]);
}
