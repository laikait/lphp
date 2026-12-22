# Metrics

`GET /metrics` serves [Prometheus](https://prometheus.io/) metrics: how many
requests each route answers and how long they take, how many jobs succeed,
fail and are retried, and what is waiting on each queue. It is off until you
turn it on, and it needs a token when it is on.

```bash
METRICS_ENABLED=true
METRICS_TOKEN=<a long random string>
```

```yaml
# prometheus.yml
scrape_configs:
  - job_name: shop
    metrics_path: /metrics
    authorization:
      credentials: <the same string>
    static_configs:
      - targets: ['shop-1.internal:80', 'shop-2.internal:80']
```

`php laika metrics` prints the same page from the command line, without a
token or a web server.

## What is measured

| Metric | Type | Labels |
|---|---|---|
| `lphp_http_requests_total` | counter | `method`, `route`, `status` |
| `lphp_http_request_duration_seconds` | histogram | `method`, `route` |
| `lphp_jobs_total` | counter | `queue`, `outcome`: `succeeded`, `failed` (gave up) or `retried` |
| `lphp_job_duration_seconds` | histogram | `queue` |
| `lphp_queue_jobs` | gauge | `queue`; jobs waiting or running, read when scraped. Not for `QUEUE_STORE=sync` |
| `lphp_info` | gauge | `version`, `php`; always 1 |

**`route` is the route's pattern** — `/customers/{id}`, never `/customers/42` —
and `(none)` for anything no route answered: a 404, an asset, MCP. A raw path
would be a new series for every id, and a client could invent as many as it
liked. `method` is one of the standard methods or `OTHER` for the same reason.

A request's duration runs from when its trace began until its response was
ready to send, so it includes every response listener but not the time spent
writing the body to the client.

Some useful queries:

```promql
# Requests per second, by route
sum by (route) (rate(lphp_http_requests_total[5m]))

# Share of requests answered with a 5xx
sum(rate(lphp_http_requests_total{status=~"5.."}[5m])) / sum(rate(lphp_http_requests_total[5m]))

# 95th percentile response time, by route
histogram_quantile(0.95, sum by (le, route) (rate(lphp_http_request_duration_seconds_bucket[5m])))

# Jobs giving up
sum by (queue) (rate(lphp_jobs_total{outcome="failed"}[15m]))
```

## Where the numbers are kept

A PHP process ends with its request, so a count kept in memory would be gone
before Prometheus asked for it. Counts and histograms are added to a store
instead; gauges are read from where they live when the page is scraped.

| `METRICS_STORE` | Where | Scrape |
|---|---|---|
| `file` (default) | `system/Metrics/metrics.json`, one per machine | **every instance**: each answers for itself, its workers included |
| `redis` | the Redis at `REDIS_URL` and `REDIS_PREFIX`, shared by every machine | **one address only**: any instance answers with everyone's totals |
| `memory` | this process | tests |

The file store takes an exclusive lock for each request it records. That is
cheap for the few dozen series an application has, and a queue of lock waits on
a very busy machine — the point at which to use Redis.

Recording never fails a request. If the store cannot be written, those samples
are lost and the response goes out regardless; the scrape is where a broken
store shows, as an error.

`php laika metrics --clear` starts every count again from zero. Prometheus
reads that as a restart, which its `rate()` and `increase()` already allow for.

## Your own metrics

Declare a metric once, then record it. `Metrics` is in the container.

```php
use App\Engine\Metrics\Metrics;

$module->onBoot(static function (Metrics $metrics): void {
    $metrics->counter('shop_orders_total', 'Orders placed.', ['channel']);
    $metrics->histogram('shop_checkout_seconds', 'Time to check out.', [], [0.1, 0.5, 1, 5]);
    $metrics->gauge('shop_carts_open', 'Carts not yet checked out.', [], static fn(): array => [[[], Cart::open()]]);
});

$metrics->increment('shop_orders_total', ['channel' => 'web']);
$metrics->observe('shop_checkout_seconds', [], $seconds);

// Several at once, as one write to the store:
$metrics->batch(static function (Metrics $metrics) use ($seconds): void {
    $metrics->increment('shop_orders_total', ['channel' => 'web']);
    $metrics->observe('shop_checkout_seconds', [], $seconds);
});
```

- **Recording a metric that was never declared throws**, and so does recording
  one with labels other than the declared ones. A typo would otherwise be a new
  series that no dashboard reads.
- **Label by what has a few values**: a route pattern, a status, a queue, a
  plan. Never by a user id, an email address, a raw path or anything a client
  chooses. Every distinct value is a series, kept forever and sent on every
  scrape.
- **With metrics off, recording does nothing**, so code may record without
  checking whether anybody is collecting.
- A gauge's closure returns a list of `[labels, value]` pairs and runs on every
  scrape, so keep it cheap.

## Settings

| Key | Default | What it does |
|---|---|---|
| `metrics.enabled` | `false` (`METRICS_ENABLED`) | Record metrics and serve `GET /metrics`. Off means nothing is attached and the page answers 404. |
| `metrics.token` | unset (`METRICS_TOKEN`) | The bearer token Prometheus must send. Without one the page answers 403. |
| `metrics.store` | `file` (`METRICS_STORE`) | `file`, `redis` or `memory`. |
| `metrics.buckets` | `null` | Histogram bounds in seconds for the framework's histograms. `null` is Prometheus's defaults, 5 ms to 10 s. |

## If it doesn't work

| What you see | Why | Fix |
|---|---|---|
| 404 from `/metrics` | Metrics are off | `METRICS_ENABLED=true` |
| 403 from `/metrics` | No token is configured | Set `METRICS_TOKEN` |
| 401 from `/metrics` | Prometheus sent no token, or the wrong one | `authorization: credentials:` in the scrape config |
| Counts double across machines | `METRICS_STORE=redis`, and every instance is scraped | Scrape one address |
| Job counts missing from a web node's page | `METRICS_STORE=file`, and the workers run on another machine | Scrape the worker machines too, or use Redis |
| `lphp_queue_jobs` is missing | `QUEUE_STORE=sync`: nothing ever waits | Nothing to fix |
