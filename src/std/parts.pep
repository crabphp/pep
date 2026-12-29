// A form of which files are sent from the disk: an http.Upload of a call with a `path`. Of each only 64 KB are in memory at a time.
//
// The head of the request is made as always, with the length of all that comes behind it. Then the form is written piece by piece, as
// @client_parts would put it together. What follows UPLOADS in a comment of client.pep or open.pep is a line of its own in a program with this file, which is
// one that calls others and names an upload with a path: see Library.php.
//
// A task has at 1048 where the sizes of the files are while it sends such a form, and else 0. They stand behind the text of the request.

fn @parts_has_file(call: http.Call): bool { call.uploads.any(fn(upload) { upload.path != "" }) }

// Why a file cannot be sent, or "".
fn @parts_problem(upload: http.Upload): string {
    if upload.path == "" { return "" }
    if upload.body != "" { return "An upload of a call has a `path` or a `body`, and not both." }
    let size = @parts_size(upload.path)
    if size == -21 { return "The file `{upload.path}` of an upload is no file, but a folder, a device or a pipe." }
    if size < 0 { "The file `{upload.path}` of an upload cannot be read: {@file_problem(size)}." } else { "" }
}

// How long it is, or what is wrong.
fn @parts_size(path: string): int {
    @room(16384)
    let opened = @file_call(2, path, 526336, 0)
    if opened < 0 { return opened }
    // fstat: what it is at 24 and its size at 48.
    let about = @scratch(144)
    @call(5, opened, about, 0)
    @call(3, opened, 0, 0)
    if @load_byte(about + 25) / 16 == 8 { @load(about + 48) } else { -21 }
}

// For a test that gives the request to a handler, where all of it is in memory.
fn @parts_read(call: http.Call): http.Call {
    http.Call { ...call, uploads: call.uploads.map(fn(upload) {
        let problem = @parts_problem(upload)
        if problem != "" { @stop(@place(@word("")), @word(problem)) }
        if upload.path == "" { upload } else { http.Upload { ...upload, path: "", body: file.read(upload.path) catch { _ -> "" } } }
    }) }
}

// The head of the request. `text` is what it has so far.
fn @parts_request(call: http.Call, text: string): int {
    let boundary = @client_boundary(call)
    let sizes = call.uploads.map(fn(upload) { if upload.path == "" { 0 } else { @parts_size(upload.path).max(0) } })
    let size = @client_parts(0, call, boundary) + sizes.sum()
    let head = "{text}Content-Length: {size}\r\nContent-Type: multipart/form-data; boundary={boundary}\r\n\r\n"
    let request = @scratch(32 + head.len + sizes.len * 8)
    @store(request, 0)
    @store(request + 8, head.len)
    @http_put(request + 16, @word(head))
    let table = request + (24 + head.len) / 8 * 8
    for i, one in sizes { @store(table + i * 8, one) }
    @store(@get(46) + 1048, table)
    request
}

// Sends the form. When the server takes no more, it may have answered already, and that counts.
fn @parts_send(c: int, isSecure: bool, call: http.Call, request: int): bool {
    let task = @get(46)
    let table = @load(task + 1048)
    @store(task + 1048, 0)
    // It ends with the boundary, which is always as long, and two new lines.
    let head: string = @value(request)
    let mark = "--" + head.slice(head.len - 39, head.len - 4)
    for name, value in call.form {
        if !@parts_give(c, isSecure, "{mark}\r\nContent-Disposition: form-data; name={@client_quoted(name)}\r\n\r\n{value}\r\n") { return @parts_is_over(c, isSecure) }
    }
    let room = @scratch(65536)
    for i, upload in call.uploads {
        if !@parts_give(c, isSecure, "{mark}\r\n{@client_file_head(upload)}\r\n\r\n") { return @parts_is_over(c, isSecure) }
        let isGiven = if upload.path == "" { @parts_give(c, isSecure, upload.body) } else { @parts_give_file(c, isSecure, upload.path, @load(table + i * 8), room) }
        if !isGiven || !@parts_give(c, isSecure, "\r\n") { return @parts_is_over(c, isSecure) }
    }
    @parts_give(c, isSecure, mark + "--\r\n") || @parts_is_over(c, isSecure)
}

fn @parts_is_over(c: int, isSecure: bool): bool {
    if isSecure || @load(c + 32) != 3 { return false }
    @store(c + 24, 0)
    true
}

fn @parts_give(c: int, isSecure: bool, text: string): bool { @parts_write(c, isSecure, @word(text) + 16, text.len) }

fn @parts_write(c: int, isSecure: bool, from: int, size: int): bool { if isSecure { @tls_send(c, from, size) } else { @link_write(c, from, size) } }

// So much of it, as the head says already how long all is.
fn @parts_give_file(c: int, isSecure: bool, path: string, size: int, room: int): bool {
    @room(16384)
    let opened = @file_call(2, path, 526336, 0)
    let mut at = 0
    let mut isRight = true
    while at < size && isRight {
        let count = if opened < 0 { 0 } else { @call(0, opened, room, 65536.min(size - at)) }
        if count == -4 { continue }
        if count <= 0 {
            @link_wrong(c, 1, @copy_plain(@word("The file `{path}` of an upload became shorter or was deleted while it was sent.")))
            isRight = false
        } else {
            isRight = @parts_write(c, isSecure, room, count)
            at += count
            // Neither the file nor the server may ever have to wait.
            if at % 1048576 == 0 { @task_turn() }
        }
    }
    if opened >= 0 { @call(3, opened, 0, 0) }
    isRight
}
