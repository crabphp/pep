// Not a wrong answer, but good to know: what many requests at the same time needed is never given back.
//
// Each request that runs next to others has a place in memory of its own, and a place keeps up to 4 MB of owned
// and 4 MB of scratch memory for the next request. Nothing gives that back when the peak is over. Measured
// with one worker (`taskset -c 0`) and requests that build 1.9 MB of text and then wait for the database: after
// 10 at once the idle worker kept 10 MB, after 50 40 MB, after 100 101 MB, after 200 193 MB. It is no leak:
// every place is used again, and the soak test ends flat. That test met it too, as its workers grew in steps of
// 3840 KB, more and more seldom, each when an answer of 1 MB came to a place that had not had one yet. But a
// server with little memory and one busy minute has it taken until it is started again. What could happen
// instead: a place that was not used for a while gives its pages back to Linux.
//
// Run it, with PEP_TEST_MYSQL set: pep run tests/found/04-memory-after-a-peak.pep 127.0.0.1:<port> $PEP_TEST_MYSQL
// then ask for `/?30000` many times at once, and look at VmRSS in /proc/<worker>/status.
fn handle(request: http.Request): http.Response {
    var body = ""
    for i in 0..request.query.toInt() ?? 0 { body += "0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ-\n" }
    let slept: int = mysql.one("select sleep(0.05)") catch { mysql.NoRow -> 9 }
    http.text("{body.len}")
}

mysql.use(program.args()[1])
http.serve(program.args()[0], handle)?
