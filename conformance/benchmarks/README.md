# Demo HTTP baseline

This measures warmed HTTP requests to the Laravel PHP, Rust and Go demo applications, including their normal middleware, session writes and SQLite access. It does not measure the development portals, network latency to a user, asset downloads, React rendering or maximum capacity.

## Initial results, 12 December 2026

Revision `27601ddd61424039e4b681e0991b1fef887276c3` includes the aligned nine-page Admin panels, authenticated App panels and ordered records. It excludes the separate actions and modals, read-only entries and upload lifecycle work. No framework optimizations were applied.

The client and servers shared one Debian 13 x86-64 orb with two Intel Xeon 2.60 GHz vCPUs and 3,931 MiB RAM. Versions: Node 26.13.1, nginx 1.26.3, PHP-FPM 8.4.28 with Laravel 13.46, Rust 1.100.1 and Go 1.27.5 with their respective Laravel 0.2.0 releases. The hosts ran sequentially in PHP, Rust, Go order. All 36,000 measured requests passed the response checks.

Each value is the median of three rounds for the same workload, 1,000 requests per round. The range shows the lowest and highest throughput across rounds.

| Request | Host | p50 ms | p95 ms | req/s | Range (req/s) | CPU cores | PSS MiB | Body bytes |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Dashboard | PHP | 15.37 | 20.59 | 247 | 237–255 | 1.67 | 55.8 | 5452 |
| Dashboard | Rust | 1.61 | 5.08 | 1543 | 1512–1547 | 1.15 | 43.0 | 5282 |
| Dashboard | Go | 2.41 | 11.24 | 875 | 835–1085 | 1.19 | 34.6 | 5256 |
| Settings | PHP | 17.62 | 26.01 | 198 | 172–214 | 1.66 | 55.9 | 10277 |
| Settings | Rust | 1.92 | 5.06 | 1451 | 1357–1486 | 1.32 | 43.2 | 10325 |
| Settings | Go | 4.24 | 12.66 | 532 | 492–644 | 1.39 | 34.6 | 10321 |
| Teams | PHP | 22.22 | 29.29 | 170 | 166–173 | 1.73 | 55.9 | 3887 |
| Teams | Rust | 1.82 | 5.17 | 1412 | 1313–1483 | 1.31 | 42.9 | 3899 |
| Teams | Go | 4.56 | 13.84 | 613 | 534–679 | 1.37 | 35.0 | 3887 |
| Projects | PHP | 25.81 | 35.97 | 145 | 141–148 | 1.76 | 55.9 | 3751 |
| Projects | Rust | 5.67 | 9.12 | 653 | 630–763 | 1.48 | 42.7 | 3791 |
| Projects | Go | 4.43 | 12.66 | 644 | 587–656 | 1.47 | 34.9 | 3795 |

Rust had the lowest p95 on all four routes. Go used the least proportional memory and had the lowest median Projects latency. The Projects throughput ranges for Rust and Go overlap. Short batches, a shared CPU budget, SQLite write contention, native server stacks and fixed run order limit comparisons. These numbers describe these deployments at four clients, not the languages in isolation or a production-readiness threshold.

## Reproducing the run

Use a disposable Linux checkout, a non-root account, the repository toolchains, nginx and PHP-FPM with OPcache and PDO SQLite. The supplied server configs use Debian paths. Stop development servers first. Start with no `public/hot` files, cached PHP configuration or benchmark databases. `.agents/demo prepare` retains existing `.env` files: check them against `.env.example` and use the explicit overrides below. Don't overwrite your regular databases.

From the repository root:

```sh
set -e
.agents/demo prepare laravel-php laravel-rust laravel-go
for host in php rust go; do npm --prefix laravel-$host/demo run build; done
(cd laravel-php/demo && composer install --no-dev --optimize-autoloader --no-interaction)
(cd laravel-rust/demo && cargo build --release --locked)
(cd laravel-go/demo && go build -o app .)
```

Run each server block in its own terminal from the root, with these exports in **each** shell:

```sh
set -e
export APP_ENV=production APP_DEBUG=false SESSION_DRIVER=database CACHE_STORE=database
```

PHP (two static workers and one nginx worker):

```sh
cd laravel-php/demo
export DB_CONNECTION=sqlite DB_URL='' SESSION_CONNECTION=sqlite DB_CACHE_CONNECTION=sqlite
export DB_DATABASE="$PWD/database/perf.sqlite"
export APP_URL=http://127.0.0.1:18101 ASSET_URL=http://127.0.0.1:18101
touch "$DB_DATABASE"
php artisan migrate --force --seed
php artisan optimize
/usr/sbin/php-fpm8.4 -p "$PWD" -y "$PWD/../../conformance/benchmarks/fpm.conf"
```

```sh
cd laravel-php/demo
/usr/sbin/nginx -p "$PWD/" -e stderr -c "$PWD/../../conformance/benchmarks/nginx.conf"
```

Rust and Go (one process each):

```sh
cd laravel-rust/demo
export APP_URL=http://127.0.0.1:18102
export DATABASE_URL='sqlite://storage/app/baseline.sqlite?mode=rwc&journal_mode=wal&synchronous=full&busy_timeout=5000'
../target/release/demo migrate --force --seed
../target/release/demo serve --host 127.0.0.1 --port 18102
```

```sh
cd laravel-go/demo
export APP_URL=http://127.0.0.1:18103
export DATABASE_URL='sqlite:storage/baseline.sqlite?_pragma=synchronous(full)'
./app migrate --force --seed
./app serve --host 127.0.0.1 --port 18103
```

All three use separate local SQLite files with WAL, FULL synchronous mode and a 5 s busy timeout. Go sets WAL and the timeout in its driver. The seeders create a demo administrator and two authors with one distinct post each. The hosts' HTTP suites test `/app/posts` outside the timed workload.

Check `ps` and pass only the benchmark server PIDs, including both masters and all workers for PHP. The commands assume no other matching processes. Run sequentially on an otherwise idle host. The short pass and full pass each create four sessions and projects. During measurement each database has eight sessions, eight projects, sixteen tasks and eight briefs.

```sh
set -e
for count in 3 250; do
    # Each pass signs in four times per host. Login allows six attempts per minute.
    if [ "$count" = 250 ]; then sleep 60; fi
    export CLIENTS=4 REQUESTS=$count
    node conformance/benchmarks/demo.mjs 18101 $(pgrep -x 'nginx|php-fpm8.4') > php-$count.jsonl
    node conformance/benchmarks/demo.mjs 18102 $(pgrep -x demo) > rust-$count.jsonl
    node conformance/benchmarks/demo.mjs 18103 $(pgrep -x app) > go-$count.jsonl
done
```

Discard all output from a failed run. Stop the servers after measuring. Before returning to development, run `php artisan optimize:clear --except=cache` and `composer install` in `laravel-php/demo`.

## What each sample measures

Each client signs in as the seeded administrator, visits all ten admin pages, checks navigation, and creates a session-owned project with two ordered tasks and a brief. Login is outside the timed workload. The initial results above predate admin authentication and the file uploads page. Each of three rounds runs these workloads in order:

| Request | Checked result |
| --- | --- |
| Dashboard HTML | Inertia bootstrap includes the text presentation examples |
| Settings Inertia GET | Seven sections, default site name and five-star custom field |
| Teams JSON POST | Validates and submits Engineering with Ada and Grace, then checks persisted membership after the run |
| Projects Inertia GET | Loads the saved project, both tasks in order and the brief |

Each workload warms up with 10 requests per client, then measures 250 each. Four HTTP/1.1 keep-alive clients run closed loop, one outstanding request per client, no think time or retries. The client checks HTTP status and parses every response. Latency runs through receipt of the body, excluding JSON checks. Throughput includes client checks. `bytes` is mean uncompressed response body size. `cores` is summed server user and system CPU time divided by elapsed time. `pss` is summed proportional memory in MiB at the end of the batch, not peak memory. Both come from Linux `/proc` and exclude the load generator.
