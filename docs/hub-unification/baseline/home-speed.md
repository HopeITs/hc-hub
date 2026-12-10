# Home page first load: hc-hr against the hub

2026-12-10 · hc-hr http://127.0.0.1:8020/ · hub http://127.0.0.1:8002/home · median of 7 runs after one warm-up, 1440×900

| | hc-hr | hub |
| --- | --- | --- |
| Page loaded (load event) | 2776 ms | 548 ms |
| Every card on the first screen loaded | 5101 ms | 1006 ms |
| Requests | 29 | 21 |
| Transferred | 2205 KB | 2234 KB |
| Tiles on the first screen | 4 | 2 |
Two rounds of 7 runs each gave the same picture (hub 1002 / 1006 ms, hc-hr 5970 / 5101 ms until the first screen is complete).

## Limits

- The hub was measured on the local demo database `hc_hub_demo` (factory data for `demo@hub.test`), because the
  hub's own local database has no Tracking data: every card is empty there, so the home shows no card at all.
- The hub's first screen holds 2 tiles, hc-hr's 4 to 5: the hub's cards are taller, so it loads fewer of them
  before the fold. Per card the hub is still faster (about 500 ms against more than 1 s).
- Both run on this machine on PHP's single-request server (`php -S` / `php artisan serve`), not the real server.
