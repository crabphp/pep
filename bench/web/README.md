# The same small API in five languages

Five kinds of request:

- `hello` gives a tiny JSON answer.
- `list` builds 20 products and gives them as JSON.
- `create` reads JSON, checks it and answers 201.
- `one` reads one of 10,000 products from MySQL by its id.
- `page` reads the 20 products of a category from MySQL.

Each program is what a normal developer would write, with the most used tools of its language and no tuning: Pep with its standard library, Go with `net/http` and go-sql-driver, Bun with `Bun.serve` and `Bun.sql`, Rust with axum, serde and sqlx, PHP with Crab. All use prepared statements and up to 10 connections, but for PHP: a worker of Crab has one and waits for it, unless told otherwise.

## Results

2026-12-25, Intel i5-9400F, Linux 7.0, everything on one machine. The server has one processor, wrk two others and MySQL 8.4 the last three. 64 connections with the headers of a browser, 3 rounds of 3 seconds in changing order, the middle one of the three. `run.php` first checks that all five give the same answers, and there were no errors.

Requests per second:

| | hello | list | create | one | page |
| --- | ---: | ---: | ---: | ---: | ---: |
| **Pep** | **113,097** | **63,785** | **105,440** | **48,126** | **38,670** |
| Bun 1.5.0 | 90,508 | 59,660 | 55,502 | 34,797 | 23,649 |
| Rust 1.100, axum, sqlx | 71,504 | 45,054 | 55,697 | 16,922 | 12,829 |
| Go 1.27 | 38,463 | 24,759 | 30,020 | 19,853 | 15,246 |
| PHP 8.4, Crab, no JIT | 42,074 | 29,236 | 22,036 | 8,889 | 5,682 |

CPU time for one request, in microseconds:

| | hello | list | create | one | page | memory |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| **Pep** | **5.3** | **11.7** | **5.9** | **13.0** | **17.1** | 1.3 MB |
| Bun | 7.4 | 12.3 | 13.2 | 20.5 | 32.1 | 47 MB |
| Rust | 9.7 | 17.1 | 13.2 | 42.2 | 59.3 | 4 MB |
| Go | 20.7 | 34.4 | 27.5 | 39.9 | 54.1 | 13 MB |
| PHP | 18.8 | 28.6 | 39.7 | 66.2 | 83.1 | 29 MB |

99 of 100 answers to `one` came within 1.45 ms from Pep, 2.35 ms from Bun, 4.0 ms from Rust, 12.9 ms from Go and 14.6 ms from PHP.

Building the program: Pep 0.1 seconds and less than 100 KB. Rust took 77 seconds from nothing for the version without a database.

## What this does not show

- **Real applications.** The database is on the same machine and has every row in memory. Where a query takes 5 ms, that is most of every answer, in any language.
- **The fastest Rust and Go.** These are the usual tools with their usual settings. sqlx for one asks the database whether a connection still lives before each use. Other libraries are faster.
- **All that the others can do.** Pep has no TLS, no HTTP/2, no chunked bodies and no compression, and its MySQL client knows only what it needs.
- One machine, one processor model, short runs.

An earlier version of this page had other numbers. They were from a time when nothing waited for a database, and the containers of Bun and wrk were not held to their processors as it said: Docker without root ignores that setting. Now `taskset` does it.

## Run it

```sh
W=~/.cache/pep-web; mkdir -p $W
bin/pep build bench/web/products.pep -o $W/pep-server
(cd bench/web && CGO_ENABLED=0 go build -o $W/go-server .)
(cd bench/web/rust && CARGO_TARGET_DIR=$W/rust cargo build --release)
cp -r ../crab $W/php    # the Crab skeleton, with web.php in routes/, NewProduct.php and Products.php in app/
# MySQL on port 13306 with a database and a user `bench`, both with that name, and schema.sql in it; then
taskset -apc 3-5 <its process>
WRK_IMAGE=<an image with wrk> php bench/web/run.php $W 3 3 1
```

Bun runs from the image `oven/bun:1-slim`.
