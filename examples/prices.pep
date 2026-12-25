// Prices in another currency, with the rates of another service, which is asked over HTTPS in each request.
//
//     SERVICE=https://api.example.com TOKEN=secret pep run examples/prices.pep
//
// GET /prices?currency=EUR    our prices in this currency
// GET /rates?base=USD         what the service says, passed on as it is

struct Rates { base: string, rates: map<string, float> }

struct Product { name: string, price: float }

error Refused { status: int, problem: string }

fn service(): string { program.env("SERVICE") ?? "https://api.example.com" }

// One place that knows how the service is asked: who we are, and how long we wait for it.
fn ask(path: string, query: map<string, string>): http.Response fails http.Failed {
    http.send(http.Call {
        url: service() + path,
        query: query,
        token: program.env("TOKEN") ?? "",
        seconds: 5,
        retries: 1,
        trust: program.env("TRUST") ?? "",
    })?
}

fn prices(currency: string): list<Product> fails Refused {
    let answer = ask("/rates", ["base": "USD"]) catch {
        http.Failed { problem } -> {
            // That is for us. The client only hears that it is not its fault.
            print(problem)
            fail Refused { status: 502, problem: "the rates are not there, try again later" }
        }
    }
    if !http.isOk(answer) { fail Refused { status: 502, problem: "the service said {answer.status}" } }
    let rates: Rates = json.read(answer.body) catch {
        json.Invalid { field, problem } -> fail Refused { status: 502, problem: "the rates cannot be read: {field} {problem}" }
    }
    let rate = rates.rates[currency] ?? fail Refused { status: 404, problem: "there is no rate for {currency}" }
    [Product { name: "crab", price: (20 * rate * 100).round() / 100 }, Product { name: "squid", price: (7.5 * rate * 100).round() / 100 }]
}

fn handle(request: http.Request): http.Response {
    let query = http.values(request.query)
    match request.path {
        "/prices" -> {
            let all = prices(query["currency"] ?? "USD") catch {
                Refused { status, problem } -> return http.Response { status: status, body: problem }
            }
            http.json(json.write(all))
        }
        "/rates" -> ask("/rates", query) catch {
            http.Failed { problem } -> http.Response { status: 502, body: problem }
        }
        _ -> http.Response { status: 404, body: "There is no {request.path}" }
    }
}

http.serve(program.env("ADDRESS") ?? "127.0.0.1:8080", handle)?
