# E2E preparation tax — what a scenario actually pays for

How much of an end-to-end scenario is spent preparing or re-exercising behavior
unrelated to its actual test objective? Where the cross-process experiment
measured database lifecycle costs, this experiment measures the remaining HTTP
and browser preparation costs — with preparation, execution and cleanup
disciplined separately.

## P5.1 — Audit of the existing browser scenarios

The pre-existing Playwright suite (`cross-process.spec.mjs` and companions)
is almost entirely **HTTP-level**: scenarios drive JSON API endpoints through
the request context; exactly one scenario (`browser-driven order creation and
cancellation`) uses a real page. Classification of operations in that suite:

- **Required fixture preparation**: world restoration via `ensure-clean`
  (implicit per scenario in the fixture harness).
- **Required application preconditions**: order creation/cancellation API calls.
- **Behavior under test**: isolation and restoration semantics themselves —
  the cross-process suite's objective is lifecycle correctness, so its HTTP
  calls ARE the behavior, not preparation.
- **Redundant preparation**: none significant — but also almost no browser
  cost to analyze, because the application surface was a single page.

Conclusion of the audit: the existing application did not provide enough
navigation depth for a meaningful preparation comparison — the screen under
test was always one click away. Rather than deferring the axis, the
experiment adds the **minimum realistic surface**: a server-rendered customer
list (`/ui/customers`) and customer detail page (`/ui/customer?id=N`) with
rendered order history, so that "reaching the screen under test" has a real
cost. No authentication system, no framework — the roadmap explicitly forbids
building either for this benchmark.

## Protocol

Scenario objective, identical across all variants: **a newly created order
reference is visible in the customer's rendered order history**.

| Variant | Strategy |
| --- | --- |
| B1 | Full navigation for everything: preconditions and the screen under test are reached by clicking through the rendered application |
| B2 | Direct navigation: same browser interactions, no click-through path |
| B3 | HTTP-based preparation (order created through the API), browser limited to the behavior under test |
| B4 | HTTP-only verification — proves the data is in the HTML; proves nothing about DOM behavior, JavaScript or interaction |

Same restoration strategy (E4 dirty tracking) across variants, so fixture
performance does not obscure the preparation comparison. The harness fixture
normally auto-restores the world once per test outside any measurement; this
experiment neutralizes that automatic restoration and restores explicitly at
the start of every repetition, inside the timer. Phase timers per repetition:
restoration, HTTP preparation, browser context creation, navigations (time
and count — form submissions count as navigations), preparation (everything
before the behavior under test starts), behavior-under-test time, assertion
time, browser cleanup (`context.close()`), total. 5 repetitions per variant;
raw repetitions are preserved in the artifact, ratios are computed per
repetition before being aggregated — never ratio of medians.
Artifact: `benchmarks/results/e2e-preparation.json`.

## Measured results

Playwright/Chromium, probe profile, strategy E4. Milliseconds, medians of 5.

| Variant | Restoration | Navigations | Preparation | Execution (behavior+assert) | Prep/execution ratio | Cleanup | Total |
| --- | --- | --- | --- | --- | --- | --- | --- |
| B1 full navigation | 71 | 7 | 603 | 119 | 5.5 | 33 | 746 |
| B2 direct navigation | 44 | 3 | 223 | 50 | 4.5 | 12 | 284 |
| B3 HTTP prep + browser | 48 | 1 | 104 | 50 | 2.1 | 10 | 166 |
| B4 HTTP only | 52 | 0 | 75 | 18 | 4.2 | 0 | 93 |

Findings:

1. **Preparation dominates every variant** — even the cheapest browser
   variant spends 2–5× its execution time before the behavior under test
   begins. Full navigation is the most expensive preparation shape: B1 pays
   5.8× the preparation cost of B3 for identical correctness evidence.
2. **Removing click-through preparation is the largest single saving in
   this artifact**: moving from full navigation to direct navigation saves
   462 ms per scenario (746 → 284 ms), more than half the total cost. Note
   that B1 and B2 do not prove exactly the same thing: they verify the same
   business objective, but B1 additionally exercises the navigation path
   itself — which is only worth paying when navigation IS the contract.
3. **HTTP preparation is the second saving**: B3 versus B2 removes the
   UI-driven precondition entirely (284 → 166 ms, −118 ms). The browser then
   verifies exactly one thing — what it alone can verify.
4. **B4 is cheapest but proves something different**: HTTP-only verification
   confirms the reference string is present in the rendered HTML. It proves
   nothing about DOM visibility, JavaScript or interaction — the roadmap's
   boundary is real and must be stated per layer. Browser assertions target
   the rendered history row with `toBeVisible()`, not merely `body` text
   presence. What each layer proves:
   - B4: the data reaches the HTML response;
   - B3/B2: the data is actually visible to a user in a real browser;
   - B1 additionally: the navigation path itself works (which is only worth
     paying when navigation IS the contract).
5. **Restoration is a shared floor, not a differentiator**: ~44–71 ms per
   scenario in every variant. Browser cleanup is cheap but not free (10–33 ms
   per scenario, 4–12% of browser-variant totals). At this application size the database
   restoration measured in P0/P1 is a minority of scenario cost — browser
   context creation and navigation dominate preparation. The
   preparation-to-execution ratio is therefore application-shape-dependent:
   it grows with navigation depth and shrinks when preconditions move to
   HTTP; whether it grows superlinearly as applications grow is an
   extrapolation question this experiment does not answer.

Interpretation guidance (not a universal rule): the preparation strategy
should match what the scenario must prove. Clicking through the application
to prepare data re-exercises behavior unrelated to the test objective — and
also **silently couples the test to unrelated behavior**: a broken navigation
fails every scenario that merely needed the data.

## Limitations

- Single tiny application surface; absolute numbers are illustrative. The
  ratios are the transferable signal, not the milliseconds.
- Probe profile and E4 restoration; different fixture shapes shift the floor
  but not the ordering evidence.
- Browser timing includes first-page compilation effects; medians of 5
  repetitions mitigate but do not eliminate noise.
- The scenario objective is read-only verification; write-path browser
  behavior (form validation, JS-driven interaction) would widen the B4 gap.

## Reproduction

```sh
make bench-e2e-preparation      # full artifact (5 reps) + assertions
make bench-e2e-preparation-ci   # CI gate (2 reps)
```
