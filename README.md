# Watchstream

Watchstream is a web app for livestream communities. The planned flow lets viewers sign in with their streaming provider, earn points by participating in live chat, and redeem them for rewards. Points are whole numbers with no monetary value. Chat participation determines eligibility and does not measure watch time.

**Project status:** Horizon processes stored chat messages and credits eligible viewers once per window. The simulator supports reservations, delivery confirmation and cancellation with automatic refunds. Provider sign-in and live chat ingestion are still planned. The current chat ingestor is a placeholder that logs its status.

## Try the chat simulator

After [local setup](#local-setup), open [Watchstream](http://localhost:8080). The demo runs in local and testing environments. The illustrated stream and sample viewers are fictional. Your own messages create real database events and jobs on the Redis chat queue. Keep Horizon running.

1. Send a message and wait for **processed**. Your wallet should show 10 points.
2. Select **Replay event** to redeliver that job. Send another message in the same window. The balance stays at 10.
3. Select **Next window** and send a new message. Check the two credits under **Point history**.

Each browser session has a separate demo identity. The simulator retains up to 30 user messages in the session. Reset starts a fresh demo and leaves past ledger records intact. Skipping ahead advances only the simulated event clock. No provider credentials are needed.

## Case study: Two viewers, one reward

Two viewers can see the last unit at the same time. A viewer can also open two tabs and try to spend the same balance twice. In **Channel rewards**, confirm a purchase and inspect the debit in **Point history**. The catalog is shared across demo sessions. Reset starts a new wallet without replenishing stock.

[RedeemReward](app/Actions/Rewards/RedeemReward.php) locks the wallet and then the reward inside one MySQL transaction. The UI waits for the reservation result. A queue delay cannot turn an accepted reservation into an oversold item.

- A request UUID identifies one purchase per user. Replaying that UUID with the same reward and price returns the original receipt, even after stock reaches zero. Reusing it for different terms is rejected.
- The server checks availability, the current price against the displayed quote, and the locked balance. Only the stored price is charged.
- A pending claim snapshots the reward terms. Stock, balance, claim and debit commit together. Failed writes roll back together. Delivery and cancellation are outside this step.

After pulling the changes into an existing development checkout, run migrations and rebuild the assets. To restore the three demo stock levels explicitly, use the last command below only in a local sandbox. It preserves previous claims and balances.

```bash
docker compose exec web php artisan migrate
docker compose --profile tools run --rm node npm run build
docker compose exec web php artisan demo:restock
```

Run `./scripts/test.ps1 -Filter ConcurrentRedemptionTest` for the [two-process MySQL tests](tests/Integration/ConcurrentRedemptionTest.php). Both buyers see enough points and available stock before attempting the purchase. The suite covers competition for the last unit, different rewards competing for the same points, and simultaneous retries. Run `./scripts/test.ps1 -Filter RedeemRewardTest` for price conflicts, rollback, request validation and the simulator.

## Reward administration

After local setup, run `docker compose exec web php artisan demo:admin` once in the local environment. Save the generated password privately. The command refuses to replace an existing account. Sign in at [Admin](http://localhost:8080/admin) to see pending requests, search by request ID, reward or viewer name, and review past decisions.

- **Mark delivered** records that the viewer already received the item. It does not send anything or charge points again.
- **Cancel & refund** requires a reason. The original debit stays in the ledger. A separate credit restores the original price, even if the catalog changed, and one unit returns to stock.
- Both outcomes record the administrator and UTC timestamp. A completed request cannot switch outcomes.

[ResolveRedemption](app/Actions/Rewards/ResolveRedemption.php) locks the wallet, reward and request in purchase order, then checks the original debit. Repeated confirmations return the existing result. A competing decision is rejected. The refund, balance, stock and decision commit together.

Run `./scripts/test.ps1 -Filter ResolveRedemptionTest` for permissions, audit history and rollback. Run `./scripts/test.ps1 -Filter ConcurrentResolutionTest` to race two administrators against the same pending request in separate MySQL transactions.

## Case study: Preventing duplicate point credits

### The problem

A live chat event can arrive more than once, and a failed job can be retried. If each attempt inserts a fresh credit, a viewer can earn points twice for the same eligible activity. Even a check before the insert can miss a duplicate when two workers check at the same time.

### The decision

[AwardPoints](app/Actions/Points/AwardPoints.php) accepts a user ID, live session ID, zero-based window index, and positive integer amount. The caller must determine eligibility and supply a stable window and amount from the live session’s scoring rule. A wallet must already exist. Two different messages in the same eligible window represent one credit.

```php
$credit = app(\App\Actions\Points\AwardPoints::class)->execute(
    userId: 1, liveSessionId: 1, windowIndex: 0, points: 10,
);
```

1. Lock the viewer’s wallet with `SELECT ... FOR UPDATE` inside a MySQL transaction. Writers for the same wallet wait for one another.
2. Read the window using a locking read so a waiting worker sees the latest committed credit. An identical retry returns that entry. A conflicting amount raises a `DomainException` and leaves the balance unchanged.
3. Insert the ledger entry and increment the balance in the same transaction. If either write fails, both roll back. Laravel can retry a deadlocked transaction up to three total attempts.

The [unique indexes](database/migrations/2026_10_29_063042_create_watchstream_domain_tables.php) on `origin_key` (e.g. `live:1:window:0:user:1`) and the wallet/session/window tuple provide a second line of defense. Unrelated database errors propagate to the caller.

### Run the regression test

After [local setup](#local-setup), run these commands from the repository root in PowerShell:

```powershell
./scripts/test.ps1 -Filter AwardPoints
./scripts/test.ps1 -Filter test_ledger_origin_cannot_be_credited_twice
```

The [action tests](tests/Integration/AwardPointsTest.php) cover retries, independent windows, conflicting amounts, invalid input, and a forced failure after the balance update. The [concurrency test](tests/Integration/ConcurrentAwardPointsTest.php) starts two PHP processes with separate MySQL transactions. Both read a zero balance before either attempts the credit. They must return the same entry ID and leave one entry and a balance of 10. The [database test](tests/Integration/DomainFoundationTest.php) separately checks that a duplicate insert raises a unique constraint violation.

The runner uses a separate Compose project, `watchstream-tests`, with temporary MySQL and Redis services. It removes the test containers after the run, including on failure.

## Asynchronous chat processing

The scheduler runs [chat:dispatch](app/Console/Commands/DispatchChat.php) every minute. It claims up to 100 pending chat messages in MySQL and sends their IDs and claim timestamps to the Redis `chat` queue. If a dispatch is lost, the scheduler can reclaim it after five minutes. A stale job cannot overwrite a newer claim.

[ProcessChatEvent](app/Jobs/ProcessChatEvent.php) runs under Horizon. It locks the event, checks the channel and provider, resolves the external identity and uses the message timestamp in UTC. The live start is inclusive and the end is exclusive. A message received late can still qualify. Unmatched identities, invalid sources and messages outside the session are marked `ignored` with a reason.

Each session needs an existing wallet for each participating account and a stable `scoring_rule` JSON snapshot. For example, `{"window_seconds":300,"points":10}` grants ten points once per five-minute interval from the start of the live. There is no fallback award. Keep this snapshot unchanged once scoring begins.

Successful messages become `processed`, including repeats in the same window. Exceptions roll back the credit and event update together. Horizon tries up to three times with delays of 5 and 30 seconds. After exhaustion, inspect the `failed` event and repair the underlying problem before requeuing it.

```bash
docker compose exec web php artisan horizon:status
docker compose exec web php artisan chat:dispatch
docker compose exec web php artisan chat:dispatch --retry=42
```

Replace 42 with the failed event ID. To run the [chat tests](tests/Integration/ChatProcessingTest.php) with isolated MySQL and Redis, use `./scripts/test.ps1 -Filter ChatProcessingTest`. The delivery test pushes and consumes real Redis jobs without a separate worker daemon.

## Stack

| Layer | Technology |
| --- | --- |
| Backend | PHP 8.4 and Laravel 13 |
| Frontend | Blade, Tailwind CSS 4, and Vite |
| Database | MySQL 8.4 LTS |
| Queues, cache, and sessions | Redis 7.4 |
| Queue processing | Laravel Horizon |
| Application metrics | Laravel Pulse |
| Asset builds | Node.js 24 LTS and npm |
| Local environment | Docker Compose with Linux containers |
| Tests | PHPUnit 12 and Laravel Testing |

External container images are pinned by digest. Composer and npm dependencies are locked. OS packages still depend on the Debian repositories available at build time.

## Architecture

The Laravel services share one PHP image and run as separate processes.

| Service | Responsibility | Command |
| --- | --- | --- |
| `web` | HTTP requests | `php artisan serve --host=0.0.0.0 --port=8000` |
| `worker` | Queue processing | `php artisan horizon` |
| `scheduler` | Scheduled work | `php artisan schedule:work` |
| `ingestor` | Placeholder for live chat ingestion | `php artisan chat:consume` |
| `pulse` | Metrics collection | `php artisan pulse:check` |
| `mysql` | Durable storage for events, balances, and ledger entries | MySQL |
| `redis` | Queues, cache, and sessions | Redis |

Migrations run explicitly during setup. The `chat`, `points`, and `redemptions` queues are configured, with dedicated processing capacity for redemptions. The chat job calls AwardPoints directly so the credit and the event outcome commit together.

## Data model

| Table | Purpose |
| --- | --- |
| `users` | Local accounts and admin permissions |
| `external_identities` | Provider identities and encrypted tokens |
| `channels` | Channels and integration authorization |
| `live_sessions` | Streams and their timestamps |
| `received_events` | Incoming events and processing status |
| `wallets` | One wallet per user |
| `ledger_entries` | Credits, debits, and reversals with identifiable origins |
| `rewards` | Catalog, price, inventory, and availability |
| `redemptions` | Reward claims, snapshots, and administrative resolutions |

Wallet balances and reward inventory cannot be negative, and reward prices must be positive. Provider identities are unique by provider and stable identifier. Foreign keys protect related records from deletion.

## Local setup

Install Git, Docker with Compose and a running Linux container engine, and PowerShell for the repository scripts. PHP, Composer, MySQL, Redis, and Node run in containers.

```powershell
git clone https://github.com/kareninakvam/watchstream.git
cd watchstream
Copy-Item .env.example .env
./scripts/setup.ps1
```

Review the example credentials before starting. Keep `.env` out of Git and use dedicated credentials for any public environment. The setup builds the image, waits for MySQL and Redis, installs locked dependencies, generates `APP_KEY` if empty, runs migrations and seeds, builds frontend assets, and starts the services. It preserves an existing `.env`. The current seeder creates neither demo records nor admin accounts.

On Windows, if execution policy blocks a script, you can allow it for the current PowerShell session:

```powershell
Set-ExecutionPolicy -Scope Process -ExecutionPolicy RemoteSigned
```

Open [the app](http://localhost:8080) or [the health endpoint](http://localhost:8080/up). Only `127.0.0.1:8080` is exposed by default. MySQL and Redis stay on the Docker network. The `/admin`, `/horizon`, and `/pulse` routes require administrator access. For local credentials, see [Reward administration](#reward-administration).

## Daily development

```powershell
docker compose up -d --wait
docker compose ps
docker compose logs --tail 100 web worker scheduler ingestor pulse
docker compose stop
```

Use `docker compose down` to remove containers while retaining data. Adding `-v` also removes volumes and their data. Apply new migrations with `docker compose exec web php artisan migrate --no-interaction`.

To use Vite hot reload, run `docker compose --profile frontend up -d vite`. The profile exposes `127.0.0.1:5173`. Switch back to compiled assets with:

```powershell
docker compose --profile frontend stop vite
docker compose --profile tools run --rm node npm run build
Remove-Item -LiteralPath public/hot -ErrorAction SilentlyContinue
```

## Tests and formatting

[GitHub Actions](.github/workflows/ci.yml) runs Pint and the full PHPUnit suite on pushes, pull requests, and manual runs. It uses the same isolated Compose services as the PowerShell runner. On Linux, run the same checks from a clean checkout with Docker Compose:

```bash
export COMPOSE_FILE=compose.tests.yaml
docker compose build tests
docker compose run --rm --no-deps tests composer install --no-interaction --prefer-dist
docker compose run --rm --no-deps tests vendor/bin/pint --test
docker compose run --rm tests
docker compose down --volumes --remove-orphans
unset COMPOSE_FILE
```

Run the whole suite or select a test class:

```powershell
./scripts/test.ps1
./scripts/test.ps1 -Filter DomainFoundationTest
./scripts/test.ps1 -Filter AdministrativeAccessTest
```

The runner uses [compose.tests.yaml](compose.tests.yaml) and [phpunit.mysql.xml](phpunit.mysql.xml). Test services share neither public ports nor development volumes. Run one instance at a time. The integration tests check the environment, host, and database before running migrations. The suite covers domain constraints, external identities, encrypted tokens, UTC timestamps, admin access, and log redaction.

`docker compose exec web php artisan test` runs the lightweight Unit and Feature suites. Use the PowerShell runner for integration coverage. Format PHP with `docker compose exec web vendor/bin/pint`.

## Repository layout

| Path | Contents |
| --- | --- |
| `app/` | Actions, jobs, models, casts, middleware, logging, and commands |
| `bootstrap/`, `config/` | Application and service configuration |
| `database/` | Migrations, factories, and seeders |
| `docker/`, `Dockerfile` | PHP image and startup configuration |
| `public/`, `resources/`, `routes/` | HTTP entry point, assets, views, and routes |
| `scripts/`, `tests/` | Setup, test runner, and automated tests |
| `compose.yaml`, `compose.tests.yaml` | Development and isolated test environments |

## Configuration and deployment

Provider tokens are encrypted at rest and hidden from model serialization. Preserve `APP_KEY` to keep access to stored tokens. Rotating it requires a migration strategy. Log redaction covers known sensitive fields and patterns. Keep secrets and raw payloads out of logs.

Business timestamps are stored in UTC. `APP_DISPLAY_TIMEZONE` sets the intended display timezone. When upgrading an existing installation, preserve any compatibility settings for volumes and namespaces.

The current Docker setup targets local development and uses bind mounts and the Artisan server. A production deployment still needs a release image, a production HTTP server, separate processes and credentials, an explicit migration step, a deployment pipeline, and a recovery plan.
