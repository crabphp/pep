<?php

declare(strict_types=1);

// How long a call waits before it asks again, with Retry-After.

require __DIR__ . '/../support.php';

$pep = (string) realpath(__DIR__ . '/../../bin/pep');
/** @return array{string, string, int} */
$test = static function (string $source) use ($pep, $directory): array {
    file_put_contents("{$directory}/retries.pep", $source);

    return execute(['timeout', '30', $pep, 'test', "{$directory}/retries.pep"]);
};

same('asking again', ["ok      as the server says\nok      not longer than wanted\nok      other answers\n3 of 3 tests passed\n", '', 0], $test(<<<'PEP'
    // The first answer has the status and the header that the call asks for, and the second is right.
    fn handle(request: http.Request): http.Response {
        if shared.add(request.path, 1, 3600) > 1 { return http.text("done") }
        let asked = http.values(request.query)
        let status = (asked["status"] ?? "").toInt() ?? 429
        http.Response { status, headers: if let after = asked["after"] { [http.Header { name: "retry-after", value: after }] } else { [] } }
    }

    struct Told { tries: int, status: int, seconds: int }

    fn told(server: http.Server, query: map<string, string>, method: string = "GET", pause: int = 0, pauseLimit: int = 60): Told fails http.Failed {
        let start = time.milliseconds()
        let answer = http.send(http.Call { url: server.address + "/" + crypto.token(), method, query, retries: 1, pause, pauseLimit })?
        Told { tries: answer.tries, status: answer.status, seconds: (time.milliseconds() - start) / 1000 }
    }

    test "as the server says" {
        let server = http.start(handle)
        assert told(server, ["after": "1"])? == Told { tries: 2, status: 200, seconds: 1 }
        assert told(server, ["after": "1", "status": "503"], "POST")? == Told { tries: 2, status: 200, seconds: 1 }
        assert told(server, ["after": "0"], "GET", 5)? == Told { tries: 2, status: 200, seconds: 0 }
        test.setTime(1798175165)      // 2026-12-25 05:06:05
        let date = told(server, ["after": "Fri, 25 Dec 2026 05:06:07 GMT"])?
        assert date.tries == 2
        assert date.seconds == 1 || date.seconds == 2
        assert told(server, ["after": "Fri, 25 Dec 2026 05:06:01 GMT"], "GET", 5)? == Told { tries: 2, status: 200, seconds: 0 }
    }

    test "not longer than wanted" {
        let server = http.start(handle)
        for after in ["61", "99999999999999999999999", "Fri, 25 Dec 9998 05:06:07 GMT"] {
            assert told(server, ["after": after])? == Told { tries: 1, status: 429, seconds: 0 }
        }
        assert told(server, ["after": "2"], "GET", 0, 1)? == Told { tries: 1, status: 429, seconds: 0 }
        assert told(server, [], "GET", 1, 0)? == Told { tries: 2, status: 200, seconds: 1 }
    }

    test "other answers" {
        let server = http.start(handle)
        for after in ["soon", "", "-5", "1.5", "Fri, 25 Foo 2026 05:06:07 GMT", "Fri, 25 Dec 2026 05:06:07 CET"] {
            assert told(server, ["after": after])? == Told { tries: 2, status: 200, seconds: 0 }
        }
        assert told(server, ["after": "30", "status": "500"])? == Told { tries: 2, status: 200, seconds: 0 }
        assert told(server, ["after": "30", "status": "404"])? == Told { tries: 1, status: 404, seconds: 0 }
    }
    PEP));
foreach (['seconds: 0', 'seconds: 86401', 'connectSeconds: 0', 'connectSeconds: 86401', 'connectSeconds: 9223372036854775807'] as $wrong) {
    // Times a thousand, the last one was a time long ago, and the call ended at once with a word about the server.
    same("a wrong time: {$wrong}", ['', "test.pep:1:1  The `seconds` and the `connectSeconds` of a call can be 1 to 86400.\n", 1], program("http.send(http.Call { url: \"http://127.0.0.1:1\", {$wrong} })?"));
}
same('a wrong limit', ['', "test.pep:1:1  The `pauseLimit` of a call can be 0 to 86400 seconds. This one is -1.\n", 1], program('http.send(http.Call { url: "http://127.0.0.1:1", pauseLimit: -1 })?'));
