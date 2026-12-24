# BCC Capacity Model

How we estimate and measure how many people BCC can hold. This page keeps the
**method**. Measured results depend on the hosting plan and the day, so the
maintainers keep them privately, with the date and the setup of each run.

> **Architecture scope:** Vercel hosts only the Next.js frontend. All data comes
> from the WordPress backend (`bcc-frontend/src/lib/api/client.ts`), so PHP and
> MySQL set the ceiling. Hidden browser tabs don't poll (`useBadges.tsx`,
> `refetchIntervalInBackground: false`): only visible sessions make load.

---

## Population terminology (read before quoting any number)

Four populations get mixed up. They differ by a factor of about ten each, and
only the last one is what a load test's virtual users stand for.

| Term | Meaning |
|---|---|
| **Registered members** | All accounts. Almost free at rest |
| **Daily active members (DAU)** | Distinct members on one day, a fraction of the registered ones |
| **Peak active sessions** | Sessions open at the busiest moment, a fraction of DAU |
| **Requests in flight** | Requests being served at one instant |

A number of registered members is never a number of daily active members. Say
which one you mean, and whether it was **measured** or **calculated**.

## The formulas

| What | Formula |
|---|---|
| Concurrent sessions | `C = DAU × peak share` |
| Requests per second | `RPS = C × (badge rate + feed rate + other rate)` |
| Badge polling | `C × Σ(share of sessions / their poll interval)` |
| Database queries per second | `Σ(endpoint RPS × queries per endpoint)` |
| PHP workers | Little's law: `busy = RPS × latency`; provide `busy / 0.7` |
| Memory | `workers × memory per worker + InnoDB buffer pool + object cache + system` |
| Storage per month | `DAU × events per day × 30 × (row + index)` |
| CPU ceiling | `cores / CPU seconds per request` |

Size to 70% of the resource that runs out first. The biggest unknowns are the
peak share and the requests per session: they are assumptions until real traffic
replaces them. Everything calculated from them moves in step.

**Badge polling and its cache:** the per-user badge cache must live at least as
long as the most common poll interval. Otherwise most polls miss it. A real badge
event still refreshes it at once, through the generation counter.

**Find the limit, don't assume it.** Watch CPU, PHP workers, memory, database
connections and the network layer in the same run. The first one that stops
growing while requests queue up is the limit. An estimate of the limit from the
formulas alone has been wrong before.

## Running the harness

[`scripts/perf/load-test.js`](../scripts/perf/load-test.js) (k6). It is
**local only by default**: any other host stops it (exit 108) unless
`-e ALLOW_NON_LOCAL=1` is given. Local runs are capped at 25 virtual users and
5 minutes. Run it from the repo root:

```bash
k6 run scripts/perf/load-test.js                                        # smoke: one pass over the hot reads
k6 run -e SCENARIO=baseline -e DURATION=60s scripts/perf/load-test.js   # one user, trends per endpoint
k6 run -e SCENARIO=ramp scripts/perf/load-test.js                       # staged ramp, weighted mix
k6 run -e SCENARIO=authed -e AUTH_IDENTIFIER=<email> -e AUTH_PASSWORD=<pw> scripts/perf/load-test.js
```

- **`baseline`** compares single requests with a warm cache. **`ramp`** shows how
  latency grows with load. Failures and checks have hard thresholds; latency has
  none locally.
- **`-e URL=<full url> -e VUS=… -e DURATION=…`** tests one endpoint, for a
  comparison with and without a cache.
- **`-e CACHE_BUST=1`** makes every request miss the edge cache, so the origin
  answers all of them.
- **`authed`** signs in once in `setup()`. Credentials come from the environment
  only and are never committed. `-e MAILPIT_URL=` sets the local mail address
  (GOLDEN_PATHS §6.2).
- **Results** go to `scripts/perf/results/`, which git ignores.

## Rules for a run

1. **Local numbers are not capacity.** The local PHP pool has very few workers,
   so requests queue there long before anything else is busy. Use local runs to
   compare endpoints, not to promise a number of members.
2. **A run against a shared or public host needs the owner's yes**, with an upper
   limit and stop rules agreed first: failures above 1%, p95 above 2 seconds, or
   any 429 or 5xx.
3. **Use a throwaway member** with a short-lived token, and remove both after.
4. **Say which layer answered.** An answer from the edge cache says nothing about
   the origin. The harness counts cache hits and misses; signed-in reads go to
   the origin.
5. **Write down the setup:** cache state, CDN on or off, the plugins that are
   active, where the test client is, and for how long it ran.
6. **Read the server beside the client:** CPU, workers, memory and database
   threads, sampled every few seconds. Summed worker memory counts shared pages
   several times.
7. **One client address is a limit of the test.** Protection in front of the
   server can stop it before the server is busy. Then the run is void, not a
   result.
8. **Don't flush caches just before measuring.** The next cron tick refills them
   and occupies a worker.
9. **Compare settings A-B-A.** Go back to the first setting at the end; the
   difference between both A runs is the noise.
10. **One kind of request proves nothing about another.** Reads, comments, votes,
    vouches and sign-ins cost different things.

---

## Related

- Deploy and operations gates: [testnet-deploy-checklist.md](testnet-deploy-checklist.md)
  (§1.5 object cache, §1.6 LiteSpeed edge cache).
- Boot-floor probe: `scripts/bcc-query-floor-probe.php`.
