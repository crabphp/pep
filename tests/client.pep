// Asks for whatever stands in the lines of its input, and says what came of it: see client.php.

struct Result {
    reason: string = ""
    problem: string = ""
    status: int = 0
    type: string = ""
    headers: list<http.Header> = []
    body: string = ""
    milliseconds: int = 0
    tries: int = 0
}

for line in program.input().lines() {
    let call: http.Call = json.read(line)?
    let start = time.milliseconds()
    let mut result = Result {}
    let answer = http.send(call) catch {
        http.Failed { reason, problem, tries } -> {
            result.reason = "{reason}"
            result.problem = problem
            http.Response { status: 0, tries }
        }
    }
    result.status = answer.status
    result.type = answer.type
    result.tries = answer.tries
    result.headers = answer.headers
    result.body = answer.body.base64()
    result.milliseconds = time.milliseconds() - start
    print(json.write(result))
}
