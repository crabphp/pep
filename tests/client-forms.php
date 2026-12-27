<?php

declare(strict_types=1);

// A part of client.php: random forms with files, as PHP and as Pep read them.

$hidden = "{$directory}/form.php";
file_put_contents($hidden, <<<'PHP'
    <?php
    $files = [];
    foreach ($_FILES as $name => $file) {
        $files[] = [bin2hex($name), bin2hex($file['full_path']), $file['type'], $file['error'], $file['error'] === 0 ? sha1_file($file['tmp_name']) : sha1('')];
    }
    echo json_encode([array_map(null, array_map(bin2hex(...), array_map(strval(...), array_keys($_POST))), array_map(bin2hex(...), array_values($_POST))), $files]);
    PHP);
$phpPort = free_port();
$php = proc_open([PHP_BINARY, '-n', '-d', 'max_file_uploads=100', '-d', "upload_tmp_dir={$directory}", '-d', 'upload_max_filesize=50M', '-d', 'post_max_size=60M', '-S', "127.0.0.1:{$phpPort}", $hidden], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
for ($try = 0; $try < 100 && !($socket = @fsockopen('127.0.0.1', $phpPort)); $try++) {
    usleep(20_000);
}
fclose($socket);

$source = <<<'PEP'
    fn text(hex: string): string { hex.fromHex() ?? "" }

    // Whether a handler in a test gets all of it back.
    fn isWhole(call: http.Call): bool {
        let request = http.makeRequest(call)
        // What came in has its size, which nobody has to give for one that is sent.
        let given = call.uploads.filter(fn(upload) { upload.file != "" }).map(fn(upload) {
            let body = if upload.path == "" { upload.body } else { file.read(upload.path) catch { _ -> "nothing" } }
            http.Upload { ...upload, body, path: "", size: body.len }
        })
        request.path == "/form" && http.fields(request) == call.form && http.uploads(request) == given
    }

    fn check(call: http.Call) {
        let answer = http.send(call) catch { http.Failed { problem } -> http.Response { body: problem } }
        print("{isWhole(call)} {answer.body}")
    }

    PEP;
$expected = [];
$random = static function (int $most): string {
    $text = '';
    for ($i = mt_rand(0, $most); $i > 0; $i--) {
        $text .= ["\r\n", '--', "\0", "\xFF", 'Pep', '"', "\\", "\r\n--Pep", 'x', "\n", 'é', "--\r\n", ';'][mt_rand(0, 12)];
    }

    return $text;
};
// PHP changes some signs in the name of a field, so those are not in one. And it misses the end of one that ends with a `\`,
// however that is written.
$name = static fn(): string => implode('', array_map(static fn(): string => ['a', '"', "\\", 'é', ';', '=', ':', '-'][mt_rand(0, 7)], range(1, mt_rand(1, 6)))) . 'n';
for ($i = 0; $i < 60; $i++) {
    [$form, $fields, $uploads, $files] = [[], [], [], []];
    for ($j = mt_rand(0, 4); $j > 0; $j--) {
        $form["{$j}x{$name()}"] = $random(12);
    }
    foreach ($form as $key => $value) {
        $fields[] = 'text("' . bin2hex($key) . '"): text("' . bin2hex($value) . '")';
    }
    for ($j = mt_rand(1, 4); $j > 0; $j--) {
        $key = "{$j}f{$name()}";
        // Pep gives no folders, and what ends with `/` or `\` has no name without them.
        $file = mt_rand(0, 5) === 0 ? '' : str_replace("\\", '', $name()) . '.bin';
        $body = $file === '' ? '' : $random(40);
        $many = $i % 20 === 19 ? 20_000 : 1;
        $type = ['image/png', 'text/plain; charset=x', 'application/octet-stream'][mt_rand(0, 2)];
        // Of a type with more to it Pep keeps the first part.
        $type = strtok($type, ';');
        // Some are in memory and some in a file, also in the same form.
        $isInFile = mt_rand(0, 1) === 1;
        $isInFile && file_put_contents("{$directory}/form-{$i}-{$j}", str_repeat($body, $many));
        $uploads[] = 'http.Upload { name: text("' . bin2hex($key) . '"), file: text("' . bin2hex($file) . '"), type: "' . $type . '", ' . ($isInFile ? "path: \"{$directory}/form-{$i}-{$j}\" }" : 'body: text("' . bin2hex($body) . "\").repeat({$many}) }");
        $files[] = [bin2hex($key), bin2hex($file), $file === '' ? '' : $type, $file === '' ? 4 : 0, sha1(str_repeat($body, $many))];
    }
    $source .= "check(http.Call { url: \"http://127.0.0.1:{$phpPort}/form\", method: \"POST\", " . ($fields === [] ? '' : 'form: [' . implode(', ', $fields) . '], ') . 'uploads: [' . implode(', ', $uploads) . "] })\n";
    $expected[] = 'true ' . json_encode([array_map(null, array_map(bin2hex(...), array_map(strval(...), array_keys($form))), array_map(bin2hex(...), array_values($form))), $files]);
}
$output = explode("\n", rtrim((string) shell_exec(build($source, 'forms.pep') . ' 2>&1'), "\n"));
foreach ($expected as $i => $line) {
    same("a random form {$i}", $line, $output[$i] ?? null);
}

// A large one, which neither side ever has in memory. A server beside a program takes more than 100 MB with a folder too. The file that is
// sent has no blocks, but for its end.
$large = fopen("{$directory}/large-upload", 'w');
ftruncate($large, 105_000_000);
fseek($large, 104_999_990);
fwrite($large, '0123456789');
fclose($large);
mkdir("{$directory}/incoming");
$output = (string) shell_exec(build(<<<PEP
    fn most(id: string): int {
        let status = file.read("/proc/{id}/status") catch { _ -> "" }
        (status.split("VmHWM:").get(1) ?? "").split("kB")[0].trim().toInt() ?? 0
    }
    fn handle(request: http.Request): http.Response {
        let upload = http.uploads(request).first() ?? return http.text("nothing")
        http.text("{upload.size} {http.part(upload, upload.size - 12, 12) catch { _ -> "" }} {http.fields(request)["name"] ?? ""}")
    }
    let server = http.start(handle, http.Settings { bodyLimit: 200000000, folder: http.Folder { path: "{$directory}/incoming" } })
    let call = http.Call { url: server.address, method: "POST", form: ["name": "crab"], uploads: [http.Upload { name: "film", file: "film", path: "{$directory}/large-upload" }] }
    print(http.send(call)?.body)
    let opened = http.open(call)?
    print((http.read(opened)? ?? "").slice(0, 9))
    print("{most("self") < 8000} {most("{server.processes[0]}") < 8000}")
    // Only a file that can be read, and one of two.
    for wrong in [http.Upload { name: "a", file: "a", path: "{$directory}/nothing" }, http.Upload { name: "a", file: "a", path: "{$directory}" }, http.Upload { name: "a", file: "a", path: "{$directory}/large-upload", body: "b" }] {
        http.send(http.Call { ...call, uploads: [wrong] }) catch { http.Failed { reason, problem } -> {
            print("{reason} {problem}")
            continue
        } }
        print("sent")
    }
    // A server that takes no more has answered.
    let small = http.start(handle, http.Settings { bodyLimit: 1000 })
    print(http.send(http.Call { ...call, url: small.address })?.status)
    PEP, 'large.pep') . ' 2>&1');
same('a large file in a form, and what cannot be sent', "105000000 \0\0" . "0123456789 crab\n105000000\ntrue true\nCall The file `{$directory}/nothing` of an upload cannot be read: there is no such file.\nCall The file `{$directory}` of an upload is no file, but a folder, a device or a pipe.\nCall An upload of a call has a `path` or a `body`, and not both.\n413\n", $output);
proc_terminate($php);
proc_close($php);
