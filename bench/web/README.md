# The same small API in five languages

Three kinds of request: `hello` gives a tiny JSON answer, `list` builds 20 products and gives them as JSON, and `create` reads JSON, checks it and answers 201. Each program is what a normal developer would write, with the most used tools of its language and no tuning: Ceb with its standard library, Go with `net/http`, Bun with `Bun.serve`, Rust with axum and serde, PHP with Crab.

## Results

2026-12-25, Intel i5-9400F, Linux 7.0, server and load on the same machine. wrk with 64 connections and the headers of a browser, 3 rounds of 4 seconds in changing order, the middle one of the three. No errors, and `run.php` first checks that all five give the same answers.

CPU time for one request, in microseconds. This is what to look at: it was nearly the same in both runs.

| | hello | list | create |
| --- | ---: | ---: | ---: |
| **Ceb** | **5.4** | **11.7** | **5.7** |
| Bun 1.5.0 | 7.8 | 13.2 | 13.0 |
| Rust 1.100, axum 0.8 | 10.8 | 17.9 | 13.8 |
| PHP 8.4, Crab, no JIT | 19.4 | 29.1 | 40.6 |
| Go 1.27 | 20.9 | 34.7 | 27.9 |

Requests per second with two processors:

| | hello | list | create | memory |
| --- | ---: | ---: | ---: | ---: |
| **Ceb** | 224,683 | 128,481 | 211,999 | 0.2 MB |
| Bun | 178,239 | 116,706 | 112,076 | 47 MB |
| Rust | 132,302 | 84,848 | 105,253 | 3 MB |
| PHP | 84,334 | 57,647 | 43,890 | 27 MB |
| Go | 73,311 | 47,164 | 58,078 | 13 MB |

The fast servers were not busy all the time here, so the load generator held them back, and Ceb most of all. The same with one processor each gave the same order, but the machine had other work, and single runs differed by up to half.

Building the program: Ceb 0.1 seconds and 39 KB, Rust 77 seconds from nothing and 2 MB (and 121 MB on the way).

## What this does not show

- **Nothing here waits.** A real request mostly waits for a database, and Ceb cannot do that yet. The others carry what that takes in every request; Ceb does not. This is the largest advantage it has here, and it will get smaller.
- **Ceb does less.** No TLS, no HTTP/2, no chunked bodies, no compression. The others have those, used or not.
- **This is not the fastest Rust or Go.** Other libraries and settings are faster than the usual ones.
- One machine, one processor model, short runs, small answers.

## Run it

```sh
W=~/.cache/ceb-web; mkdir -p $W
bin/ceb build bench/web/products.ceb -o $W/ceb-server
(cd bench/web && CGO_ENABLED=0 go build -o $W/go-server .)
(cd bench/web/rust && CARGO_TARGET_DIR=$W/rust cargo build --release)
cp -r ../crab $W/php    # the Crab skeleton, with web.php in routes/ and NewProduct.php in app/
WRK_IMAGE=<an image with wrk> php bench/web/run.php $W 3 4 2
```

Bun runs from the image `oven/bun:1-slim`.
