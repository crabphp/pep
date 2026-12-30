// A server beside the script or a test, for as long as that runs, and who asks in a test.
//
// Its workers are processes that this one starts, without one that watches over them. Linux ends each with the process
// that started it, however that ends. The socket listens before the first worker is there, so a call that comes at once waits.
//
// In a test, word 29 of the runtime is where a page is that all processes of the test share: see test.pep.

// Where it answers, as `http://127.0.0.1:40123`, and the numbers of its processes.
struct http.Server { address: string, processes: list<int> }

// Serves with one worker on a free port of this machine, until http.stop or the end of the program or the test.
fn http.start(handle: fn(http.Request): http.Response, settings: http.Settings = http.Settings {}, workers: int = 1): http.Server { // ASYNC: @async_finish()
    if @get(46) != @get(45) { @stop(@place(@word("")), @word("A request cannot start a server. Start it in the script or in the test.")) }
    if workers < 1 || workers > 64 { @stop(@place(@word("")), @word("A server beside a program can have 1 to 64 workers. This one has {workers}.")) }
    @http_check(settings)
    @room(65536)
    // Its workers have the shared memory as it is now, so from here on it cannot become another one.
    if @get(13) != 0 { @store(@get(13) + 136, 1) }
    // 127.0.0.1 and the port 0, for which Linux takes a free one.
    let listener = @http_listen(2130706433 * 65536)
    if listener < 0 { @stop(@place(@word("")), @word("Linux gives no port for a server, with error {-listener}.")) }
    let memory = @scratch(32)
    @store(memory + 16, 16)
    // getsockname
    @call(51, listener, memory, memory + 16)
    let address = "http://127.0.0.1:{@load_byte(memory + 2) * 256 + @load_byte(memory + 3)}"
    let counts = @syscall(9, 0, workers * 64, 3, 33, -1, 0)
    if counts < 0 { @no_memory() }
    let page = @get(29)
    if page != 0 && @load(page + 64) == 0 {
        // memfd_create, without a name: a file in memory for what the servers of this test print.
        @store(memory, 0)
        @store(page + 64, @call(319, memory, 1, 0) + 1)
    }
    // Or each worker would print again what waits here.
    @flush()
    let parent = @call(39, 0, 0, 0)
    let mut processes: list<int> = []
    for i in 0..workers {
        let id = @http_beside(listener, @word(handle), settings, counts, i, workers, parent)
        if id < 0 { @stop(@place(@word("")), @word("Linux gives no more processes for a server, with error {-id}.")) }
        processes.push(id)
        if page != 0 && @load(page + 72) < 500 {
            @store(page + 80 + @load(page + 72) * 8, id)
            @store(page + 72, @load(page + 72) + 1)
        }
    }
    @call(3, listener, 0, 0)
    // munmap: the workers have the counts, and this process never looks at them.
    @call(11, counts, workers * 64, 0)
    http.Server { address, processes }
}

// What has started still gets its answer, for up to a second. After it nothing listens on the port any more.
fn http.stop(server: http.Server) { for id in server.processes { @end_process(id) } }

// Who http.client gives for the rest of the test, also in its servers.
fn http.setClient(client: http.Client) {
    let page = @get(29)
    if page == 0 { @stop(@place(@word("")), @word("`http.setClient` works only in a test. Elsewhere `http.client` says who really asks.")) }
    if client.address == "localhost" || @http_address(@word("{client.address}:{client.port}")) < 0 {
        @stop(@place(@word("")), @word("`{client.address}` with the port {client.port} is nobody who could ask. Write it like http.Client \{ address: \"203.0.113.9\" \}."))
    }
    @store_shared(page + 8, client.port)
    @store_shared(page + 16, client.address.len)
    @copy(page + 24, @word(client.address) + 16, client.address.len)
    @store_shared(page, 1)
}

fn @http_beside(listener: int, handle: int, settings: http.Settings, counts: int, number: int, workers: int, parent: int): int {
    let id = @call(57, 0, 0, 0)
    if id != 0 { return id }
    // The new process. Linux kills it when the one that started it ends, which may have happened already.
    @call(157, 1, 9, 0)
    if @call(110, 0, 0, 0) != parent { @call(231, 1, 0, 0) }
    // A mistake is no longer one of the test.
    @set(62, 0)
    @set(59, @call(39, 0, 0, 0))
    let page = @get(29)
    if page != 0 && @load(page + 64) > 0 {
        @call(33, @load(page + 64) - 1, 1, 0)
        @call(33, @load(page + 64) - 1, 2, 0)
    }
    // rt_sigaction: when nobody reads its log any more, it answers on, as that of `http.serve`.
    let ignored = @scratch(32)
    @fill(ignored, 0, 32)
    @store(ignored, 1)
    @syscall(13, 13, ignored, 0, 8, 0, 0)
    let memory = @scratch(8)
    // TERM comes through a file.
    @store(memory, 16384)
    @syscall(14, 0, memory, 0, 8, 0, 0)
    let signals = @syscall(289, -1, memory, 8, 526336, 0, 0)
    @http_work(listener, handle, settings, signals, counts, number, workers, 0)
    @flush()
    @call(231, 0, 0, 0)
    0
}
