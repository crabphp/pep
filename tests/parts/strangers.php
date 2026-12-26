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
