-- What a browser sends, and the body for `create`.
wrk.headers["User-Agent"] = "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0 Safari/537.36"
wrk.headers["Accept"] = "application/json, text/html;q=0.9, */*;q=0.8"
wrk.headers["Accept-Language"] = "en-US,en;q=0.9"
wrk.headers["Accept-Encoding"] = "gzip, deflate, br"
wrk.headers["Cookie"] = "theme=dark; seen=1"
wrk.headers["Referer"] = "http://127.0.0.1/"

function init(args)
  math.randomseed(os.time() + tonumber(tostring({}):sub(8), 16) % 100000)
  if args[1] == "one" or args[1] == "page" then
    local path, last = "/products/", 10000
    if args[1] == "page" then path, last = "/categories/", 500 end
    request = function() return wrk.format("GET", path .. math.random(1, last)) end
  end
  if args[1] == "create" then
    wrk.method = "POST"
    wrk.headers["Content-Type"] = "application/json"
    wrk.body = '{"name":"A new product","price":1250,"tags":["blue","large"]}'
  end
end

function done(summary, latency, requests)
  io.write(string.format("RESULT %d %d %d %d %d\n", summary.requests, summary.duration, latency:percentile(50), latency:percentile(99),
    summary.errors.connect + summary.errors.read + summary.errors.write + summary.errors.status + summary.errors.timeout))
end
