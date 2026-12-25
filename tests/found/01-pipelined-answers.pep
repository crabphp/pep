// Answers of pipelined requests end up inside each other, or a part of one is lost.
//
// A client sends several requests in one go and reads slowly. The answers up to the last request do not all fit
// in what Linux keeps for the connection, so the rest is put aside, and the last request waits (here for its
// turn while it hashes a password; a query to MySQL does the same). What happens: when that one is done, its
// answer is sent at once, in the middle of the one that was put aside. What should happen: the answers come
// whole and in order.
//
// Why, as it seems: @http_process sends what there is after a task began to wait, and @http_send puts the rest in
// word 24 of the connection. While word 64 says that a task works, @http_ready does not send that rest, and
// @http_resume calls @http_send for the new answer, without looking whether word 24 still has something. If that
// does not fit either, word 24 is overwritten, and the first rest is lost and its memory never given back.
//
// It takes a client that pipelines, which browsers and Caddy do not do. A client over a slow network needs
// far smaller answers for it than here, where Linux keeps some MB for each connection.
//
// Run it: php tests/found/01-pipelined-answers.php
fn handle(request: http.Request): http.Response {
    if request.path == "/hash" { return http.text(crypto.hashPassword("x")) }
    var body = ""
    for i in 0..3000 { body += "0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ-\n" }
    http.text(body)
}

http.serve(program.args()[0], handle)?
