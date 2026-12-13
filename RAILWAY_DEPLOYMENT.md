# Deploying Chicago Chicken City to Railway

This guide sets up the integrated application (Modules 2, 3 and 4) on Railway.
It uses three services in one Railway project and one environment:

| Service | What it runs | Public domain | Health check |
|---|---|---|---|
| `web` | the Laravel site (Railpack's FrankenPHP server) | yes | `/up` |
| `scheduler` | `php artisan schedule:work` | no | none |
| `MySQL` | Railway's MySQL template | no (private network) | managed by Railway |

Both application services are built from the same repository and branch
(`deployment/railway`). They share the MySQL database but **not** their files:
each container has its own temporary disk, which is wiped on every deploy.

The production database is a **new, empty** Railway MySQL database. None of
the local databases (`chicago_chicken_inventory`,
`chicago_chicken_inventory_uat`, `chicago_chicken_inventory_test`) is
imported. The migrations create the tables, and the first administrator is
created with `admin:create-first` (section 5). No seeders run.

Railway's config-as-code files (`railway.json` / `railway.toml`) are
deprecated and stop working for legacy services on 2027-01-01, so the settings
below are entered in the Railway dashboard instead.

Sources: Railpack's PHP provider (`core/providers/php` in
github.com/railwayapp/railpack) and Railway's documentation, read on
2026-12-14. Re-check them if this guide is used much later.

---

## 1. What the application needs

### PHP version

- The application was tested on **PHP 8.2.12**. Use the **PHP 8.2** line on
  Railway.
- Railpack reads `require.php` from `composer.json` (`"^8.2"`). Its code
  removes the `^` and asks for `8.2`. It then uses the newest PHP 8.2.x release
  that has a FrankenPHP image (`dunglas/frankenphp:php8.2…-trixie`). On
  2026-12-12 the newest 8.2 image carried PHP 8.2.36.
- If no matching image exists, the build stops with an error. It does not
  switch to another version.
- Without `require.php`, Railpack would use PHP 8.4.
- **Keep `"php": "^8.2"`.** Do not write an exact version such as `"8.2.12"`:
  Railpack passes such a value unchanged, there is no image for that exact
  patch release, and the build would fail. Patch releases inside 8.2 only fix
  bugs and security problems.
- Railpack's own documentation describes `^` constraints differently from its
  code. Confirm the version in the **first build log**. It names the PHP
  version and its source, `composer.json > require > php`. If the log shows
  8.3 or 8.4, stop and review before going live.
- Optional: update the local XAMPP PHP to the latest 8.2.x as well, so local
  tests use the same patch level.

### PHP extensions

Railpack installs:

- the extensions Laravel needs: `ctype`, `curl`, `dom`, `fileinfo`, `filter`,
  `hash`, `mbstring`, `openssl`, `pcre`, `pdo`, `session`, `tokenizer`, `xml`;
- every `ext-*` entry in `composer.json`. This project requires
  `ext-pdo_mysql`, so the MySQL driver is always installed;
- `pdo_mysql` again when it sees `DB_CONNECTION=mysql`.

dompdf (PDF reports) needs `dom` and `mbstring`, which are in that list.

### Build and start

- **Composer**: production packages are `laravel/framework`,
  `barryvdh/laravel-dompdf` and `laravel/tinker`. No development package (such
  as Faker) is needed at run time.
- **CSS and JavaScript**: served as static files from `public/css`, `public/js`
  and `public/images`. Railpack also runs `npm run build` (Vite) because
  `package.json` has a build script; its output is not used by the views and is
  harmless.
- **Caches built at build time**: because `package.json` exists, Railpack runs
  `config:cache`, `event:cache`, `route:cache` and `view:cache` while
  building. The configuration cache contains the values of the variables at
  build time.
  - Set **all variables, including `APP_KEY`, before the first build**.
  - The commands in section 2 re-read the configuration at start, so a later
    variable change is picked up.
- **Railpack's default start script** for Laravel (`/start-container.sh`) does,
  in order:
  1. runs `php artisan migrate --force`, unless `RAILPACK_SKIP_MIGRATIONS` is
     exactly `true`;
  2. `php artisan storage:link`;
  3. `php artisan optimize:clear`;
  4. `php artisan optimize`;
  5. starts FrankenPHP (Caddy) on Railway's `PORT` (80 if unset), with the
     document root `/app/public`.

### Database, files and HTTPS

- **Database**: MySQL. Sessions, cache, cache locks and the (unused) queue are
  all stored in MySQL, so no Redis service and no queue worker are needed.
  Notifications are saved directly to the database.
- **Files**: no uploads and no `storage:link` needed. Logs go to stderr. **No
  volume is needed** for the application services.
- **HTTPS**: Railway ends HTTPS at its proxy. `bootstrap/app.php` trusts the
  proxy's `X-Forwarded-*` headers (`trustProxies(at: '*')`), so links,
  assets and redirects use `https://`.

## 2. Create the services

1. Create a Railway project and add **MySQL** from Railway's database templates.
2. Add a service from the GitHub repository, branch `deployment/railway`, and
   name it `web`.
3. Add a second service from the same repository and branch, and name it
   `scheduler`.
4. Enter the variables (section 3) **before** the first deploy.

### `web` service settings

| Setting | Value |
|---|---|
| Builder | Railpack (default) |
| Custom start command | *leave empty* (Railpack's start script, see section 1) |
| Pre-deploy command | `php artisan config:clear && php artisan migrate --force` |
| Healthcheck path | `/up` |
| Public networking | generate a Railway domain |
| Replicas | 1 |
| Restart policy | On failure |

**Migrations are owned by the `web` service's pre-deploy command.**

- They run once per deploy, against the Railway MySQL database only.
- A failed migration stops the deploy before the new version goes live.
- `config:clear` makes the migration read the current variables instead of
  the configuration cached at build time.
- `RAILPACK_SKIP_MIGRATIONS=true` (section 3) stops the start script from
  migrating a second time every time a container starts.

**`/up`** returns:

- **200** when the app has started and MySQL answers a `SELECT 1`;
- **500**, with no details, when MySQL does not answer.

Laravel's own `/up` only checks that the application starts. This app adds the
MySQL check (`DiagnosingHealth` listener in `AppServiceProvider`). It does
**not** need the scheduler's heartbeat file (`HEALTH_HEARTBEAT_REQUIRED=false`).

### `scheduler` service settings

| Setting | Value |
|---|---|
| Builder | Railpack (default) |
| Custom start command | `php artisan config:cache && php artisan schedule:work` |
| Pre-deploy command | *none* (the `web` service migrates) |
| Healthcheck path | *none* |
| Public networking | none (no domain) |
| Replicas | 1 |
| Restart policy | Always |

**The scheduler never migrates.**

- Its custom start command replaces Railpack's start script, which is the only
  place Railpack runs migrations, and it has no pre-deploy command.
- `RAILPACK_SKIP_MIGRATIONS=true` is set on this service as well, as a
  safeguard: if the custom start command is ever removed, Railpack's script
  still will not migrate.
- `config:cache` rebuilds the configuration from the current variables before
  the scheduler starts.

The scheduler runs these tasks (times are Asia/Kuala_Lumpur, the app's time zone):

| Task | When |
|---|---|
| `health:heartbeat` | every minute |
| `model:prune` (deleted waste records past the restore window) | daily 02:00 |
| `waste:backup` | daily 02:30, **skipped when `WASTE_BACKUP_ENABLED=false`** |
| `inventory:check-alerts` | daily 07:00 |

Every task uses `onOneServer()`: the scheduler takes a lock in MySQL
(`cache_locks` table, `CACHE_STORE=database`) before running it. If two
scheduler containers overlap for a moment during a redeploy, each task still
runs only once.

## 3. Variables

Use Railway's **shared variables** for everything both services need, and
reference the MySQL service's variables rather than copying them. Never put any
value below in a file in the repository.

| Variable | `web` | `scheduler` | Value |
|---|---|---|---|
| `APP_NAME` | ✓ | ✓ | `Chicago Chicken City` |
| `APP_ENV` | ✓ | ✓ | `production` |
| `APP_DEBUG` | ✓ | ✓ | `false` |
| `APP_KEY` | ✓ | ✓ | a **new** key (see below); the same value on both services |
| `APP_URL` | ✓ | ✓ | `https://<the web service's Railway domain>` |
| `LOG_CHANNEL` | ✓ | ✓ | `stderr` |
| `LOG_LEVEL` | ✓ | ✓ | `info` |
| `DB_CONNECTION` | ✓ | ✓ | `mysql` |
| `DB_HOST` | ✓ | ✓ | `${{MySQL.MYSQLHOST}}` |
| `DB_PORT` | ✓ | ✓ | `${{MySQL.MYSQLPORT}}` |
| `DB_DATABASE` | ✓ | ✓ | `${{MySQL.MYSQLDATABASE}}` |
| `DB_USERNAME` | ✓ | ✓ | `${{MySQL.MYSQLUSER}}` |
| `DB_PASSWORD` | ✓ | ✓ | `${{MySQL.MYSQLPASSWORD}}` |
| `SESSION_DRIVER` | ✓ | ✓ | `database` |
| `SESSION_SECURE_COOKIE` | ✓ | ✓ | `true` |
| `CACHE_STORE` | ✓ | ✓ | `database` |
| `QUEUE_CONNECTION` | ✓ | ✓ | `database` |
| `HEALTH_HEARTBEAT_REQUIRED` | ✓ | ✓ | `false` |
| `HEALTH_PROCESSES` | ✓ | ✓ | `(empty)` |
| `WASTE_BACKUP_ENABLED` | ✓ | ✓ | `false` |
| `RAILPACK_SKIP_MIGRATIONS` | ✓ | ✓ | `true` (exactly this word: any other value still migrates) |

Notes:

- `MySQL` in `${{MySQL.…}}` is the name of the MySQL service in the project.
  If it is named differently, use that name.
- Use the separate `DB_*` variables above, not `DB_URL`.
- If a `DB_*` variable is missing, Laravel falls back to `127.0.0.1` inside
  the container, where no database runs. The app then fails to connect; it can
  never reach a local database.
- **`APP_KEY`**: generate a new key for production on your own computer with
  `php artisan key:generate --show`. That prints a key without changing any
  file. Paste the key into Railway. Do not reuse the local or UAT key.
- **`APP_URL`** is used where there is no browser request (the scheduler and
  Artisan commands). Notification links are stored as relative paths, so they
  work with any domain.
- **`HEALTH_PROCESSES=(empty)`** turns off the `mysqld` process check in
  `php artisan health:check`, because MySQL runs in its own Railway service.
- **`HEALTH_HEARTBEAT_REQUIRED=false`**: the heartbeat file is written to the
  scheduler container's own disk, which the `web` service cannot read.

## 4. First deploy

1. Create the services and enter all variables (sections 2 and 3), including
   `APP_KEY`, before anything is built.
2. Deploy `web`.
   - Check the build log for the PHP version (8.2.x, section 1).
   - The pre-deploy step creates the tables in the new, empty Railway database.
   - Wait until `/up` is healthy.
3. Deploy `scheduler`. Its log should show the heartbeat running every minute
   and no migration output.
4. Create the first administrator (section 5).
5. Sign in at `https://<domain>/login`. Check that the address bar shows a
   padlock and that the pages load their CSS.

## 5. Creating the first administrator

A fresh database has no accounts, there is no public registration page, and
the admin area only creates staff accounts. Use the Artisan command once:

1. Open a shell in the running `web` service with the Railway CLI
   (`railway ssh`, then choose the project, environment and `web` service).
   Check the exact options with `railway ssh --help`.
   Do **not** use `railway run`: that runs the command on your own computer.
2. Run:

   ```bash
   php artisan admin:create-first
   ```

3. Answer the prompts: full name, email address, password (hidden), and the
   password again. The password needs at least 12 characters, with upper and
   lower case letters, a number and a symbol.
4. Check the summary and confirm.

The command:

- creates an active account with the `admin` role and a hashed password;
- never prints or logs the password, and logs only the new account's id;
- refuses to run when an active administrator already exists;
- never changes or promotes an existing account with the same email;
- does not run with `--no-interaction` and has no password option, so the
  password never ends up in shell history or Railway's logs.

**Two runs at the same time cannot both create an administrator.**

- The final check and the insert happen while the command holds a lock in
  MySQL: a row in `cache_locks` named `admin:create-first`, lasting at most
  60 seconds.
- A second run that starts meanwhile stops with "Another admin:create-first
  run is in progress". Run it again after a minute.
- The lock is always released, also after an error.

If the database fails, the command shows only "The database could not complete
the request. No account was created." It never shows SQL, connection details or
the password hash.

Further staff accounts are created by the administrator in the app.

## 6. Backups (Railway-managed)

On Railway the database is backed up by Railway, not by the application:

- The nightly `waste:backup` (Module 4) is taken off the schedule with
  `WASTE_BACKUP_ENABLED=false`. A file written inside a container would be lost
  on the next deploy, and the container has no `mysqldump`. Do not run
  `waste:backup` or `storage:backup` by hand on Railway for the same reason.
- On XAMPP nothing changes: `WASTE_BACKUP_ENABLED` defaults to `true`, and
  `php artisan waste:backup` works as before.
- Module 4's in-app recovery (undo, restore of deleted records, pruning after
  `WASTE_PRUNE_AFTER_DAYS`) lives in the database and works unchanged.

### Backup availability depends on the Railway plan

> **Whether backups are available, and which schedules are on, depends on the
> plan of the Railway workspace. Check it in the Railway dashboard (MySQL
> service → Backups tab) before going live.** Railway describes backups as "a
> newer feature that is still under development", so re-check the
> documentation when deploying.

What Railway's documentation said on 2026-12-14:

**On by default**

- Only a MySQL (or PostgreSQL, MongoDB, Redis) database created from Railway's
  templates in a workspace on the **Pro or Enterprise** plan. It starts with
  the **daily, weekly and monthly** schedules turned on.

**Off by default, can be turned on in the Backups tab**

- Every other case starts with **no schedule**: databases in workspaces on
  other plans (Free, Trial, Hobby), databases created before this default
  existed, and other services with a volume.
- The documentation says schedules "can be turned on from the Backups tab", but
  it does **not** say which plans are allowed to. Whether Free, Trial or Hobby
  can use backups at all is **not stated**. Check this in the dashboard.
- Manual backups can be created at any time, and are limited to 50% of the
  volume's size.
- Point-in-time recovery for MySQL (restore to any moment in the last
  7 days) is switched on from the Backups tab. It covers only the time after
  it was switched on. Plan availability is not stated.

**Retention**

| Schedule | Taken | Kept |
|---|---|---|
| Daily | every 24 hours | 6 days |
| Weekly | every 7 days | 27 days |
| Monthly | every 30 days | 89 days |

Several schedules can be selected for one volume. The retention of manual
backups is not stated.

**Restoring**

- Restoring creates a new volume from the backup and stages the change. It is
  applied when you deploy. The old volume is kept, unmounted.
- A backup can only be restored into the same project and environment.
- Wiping a volume deletes all of its backups.

**Cost and limits**

- Backups are incremental and billed like volume storage ($0.15 per GB per
  month on 2026-12-14). Point-in-time recovery has no separate fee.
- Volume size limit per service: Free and Trial 0.5 GB, Hobby 5 GB,
  Pro 1 TB.

### Checklist before go-live

1. Note the workspace's plan. Open the MySQL service, then the **Backups** tab,
   and confirm backups are available on that plan.
2. Confirm the daily, weekly and monthly schedules are on. On plans where they
   start off, switch them on and confirm they stay on.
3. Decide whether to switch on point-in-time recovery.
4. Create a manual backup and confirm it appears with a date and size.
5. Practise a restore in a **separate Railway environment** (for example
   `staging`), using a backup taken in that environment: restore, deploy, then
   sign in and check the record counts. Never practise on production.
6. Write down who can restore, and how long a restore took.

If the plan has no backups, do not go live with real data until a backup
method is agreed. `waste:backup` is not a replacement on Railway, because its
files would be lost on the next deploy.

## 7. What not to do

- Do not run migrations, seeders or `admin:create-first` from your own computer
  against Railway, and never against the local
  (`chicago_chicken_inventory`) or UAT (`chicago_chicken_inventory_uat`)
  databases.
- Do not import any local database into Railway. Production starts empty.
- Do not run `php artisan db:seed` in production. The seeders create demo data,
  and `DatabaseSeeder` needs Faker, a development package.
- Do not set `APP_DEBUG=true` in production.
- Do not set `RAILPACK_SKIP_MIGRATIONS` to anything other than `true` (for
  example `1` or `yes`): Railpack would then migrate at every container start.
- Do not scale the `scheduler` service beyond one replica. `onOneServer()`
  prevents duplicate runs, but a second replica serves no purpose.
