<?php

declare(strict_types=1);

// What strangers send, read by the library in every mode of memory: tests/http.php sends such things over a network. A length that is
// worked out of it must never go below 0 or past the end.

require __DIR__ . '/../support.php';

// A line in a part of a form without a colon: the type was then whatever came after it in memory.
$form = <<<'PEP'
    fn shown(lines: string) {
        let body = "--B\r\n{lines}\r\n\r\nx\r\n--B--\r\n"
        let request = http.Request { method: "POST", head: http.makeHead(["Content-Type": "multipart/form-data; boundary=B"]), body }
        for one in http.uploads(request) { print("[{one.name}] [{one.file}] [{one.type}] [{one.body}]") }
        for name, value in http.fields(request) { print("{name}={value}") }
    }
    let name = "Content-Disposition: form-data; name=\"f\"; filename=\"a\"\r\n"
    for line in ["Content-Type", "content-type", "Content-Type:", "Content-Type: ", "Content-Type:;", "Content-Disposition", "A"] { shown(name + line) }
    shown("Content-Disposition")
    shown("Content-Disposition:")
    PEP;
modes('lines without a colon in a form', $form, str_repeat("[f] [a] [application/octet-stream] [x]\n", 7));

// A list of many small things becomes a text that is larger than the memory of a request. Only texts looked whether there is room, so it
// went on into the memory of the next one. The name is long so that this needs few of them.
$name = str_repeat('a', 2000);
[$output, , $status] = program(<<<PEP
    struct Row { {$name}: int }
    let other = async.start(fn() {
        time.sleep(0.5)
        "still here"
    })
    fn written(count: int): string {
        let outcome = async.attempt(fn() { json.write((0..count).map(fn(i) { Row { {$name}: i } })).len })
        match outcome {
            Done { value } -> "{value}"
            Mistake { message } -> message
        }
    }
    print(written(10))
    print(written(140000))
    print(async.wait(other))
    PEP);
same('JSON that is larger than memory', ["20071\nThere is not enough memory.\nstill here\n", 0], [$output, $status]);
