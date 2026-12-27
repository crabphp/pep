// The text of events for a browser (`text/event-stream`), for the `send` of http.stream.

// One event. Each line of `data` goes in a line of its own, and the page gets them as one text again, with `\n` between them.
fn http.event(data: string, id: string = "", name: string = ""): string {
    for field, value in ["id": id, "name": name] {
        if @http_has_control(@word(value)) { @stop(@place(@word("")), @word("The `{field}` of an event has a new line or another control character in it.")) }
    }
    (if id == "" { "" } else { "id: {id}\n" }) + (if name == "" { "" } else { "event: {name}\n" }) + "data: " + @event_lines(data).replace("\n", "\ndata: ") + "\n\n"
}

// After how many milliseconds the browser comes back when the connection has ended. Else it chooses by itself.
fn http.eventRetry(milliseconds: int): string {
    if milliseconds < 0 { @stop(@place(@word("")), @word("http.eventRetry takes 0 milliseconds or more. This was {milliseconds}.")) }
    "retry: {milliseconds}\n\n"
}

// What the page does not see. It keeps a connection alive on which there is nothing to say, and finds out that the client has left.
fn http.eventComment(text: string = ""): string { ": " + @event_lines(text).replace("\n", "\n: ") + "\n\n" }

// For a browser each of `\r\n`, `\n` and `\r` ends a line.
fn @event_lines(text: string): string { text.replace("\r\n", "\n").replace("\r", "\n") }
