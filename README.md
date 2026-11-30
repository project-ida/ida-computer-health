# IDA Computer Health

A lightweight, read-only dashboard for monitoring computers that report system
metrics to PostgreSQL/TimescaleDB. The overview shows CPU utilisation, available
RAM, free disk space, swap usage, uptime and the latest measurement. Select a
computer to inspect its history over the last hour, day, week or month.

## Local preview

Requires PHP 8.1 or later. The synthetic demo needs no database, credentials,
JavaScript package manager or external services.

```sh
IDA_HEALTH_DEMO=1 php -S 127.0.0.1:8080 -t public
```

Open <http://127.0.0.1:8080/>. Demo mode is available only through PHP's built-in
server and uses fictitious data. Do not use the built-in server for deployment.

## Deployment

Requires Apache with PHP 8.1+ and the PDO PostgreSQL driver (`php-pgsql` on
Ubuntu). The database must already contain the `public.computer_health` table.
The measurement client is `monitor_computer_health.py` in `ida-scripts`.

1. Create a dedicated database login with SELECT permission only on the
   monitoring table. For example, in `psql` as an authorised database administrator:

   ```sql
   CREATE ROLE computer_health_reader LOGIN;
   \password computer_health_reader
   GRANT USAGE ON SCHEMA public TO computer_health_reader;
   GRANT SELECT ON public.computer_health TO computer_health_reader;
   ```

   Ensure the role can connect to the target database and has no write privileges
   or membership in privileged roles. Use a separate credential from the writer.
2. Copy `config.example.php` to `/etc/ida-computer-health/config.php`. Configure
   the PostgreSQL DSN, user and password. Keep this file outside both the Git
   checkout and the web root; restrict its permissions to the administrator and
   the PHP service account. The `IDA_HEALTH_CONFIG` environment variable can
   specify an alternative absolute configuration path. Use a local or otherwise
   secured database connection appropriate to the server configuration.
3. Configure Apache to expose only the `public/` directory. Use
   `deploy/apache.conf.example` as a starting point inside an HTTPS virtual host.
   Configure an authentication password file outside the web root, e.g. with
   `htpasswd -c /etc/ida-computer-health/htpasswd dashboard_user` (use `-c` only
   when creating the file). Adjust the paths and restrict the allowed network to
   the intended private network/VPN. Keep the application inaccessible from the
   public internet at the network or firewall layer as well. The example allows
   loopback only until configured. Validate with `apache2ctl configtest` before
   reloading Apache. Do not expose the repository root or credentials.
4. Verify that unauthenticated requests to both the page and `?api=overview`
   are denied, and that authenticated requests can read monitoring data. Check
   the dashboard from an allowed network and from outside that network.

The application requires Apache's authenticated `REMOTE_USER` in production;
requests without it fail with HTTP 403. Database errors are reported generically
without returning connection details. All queries run in read-only transactions
with statement and lock timeouts. The app does not modify data or database
configuration. All assets are served locally.

## Monitoring behaviour

The overview refreshes every minute. A computer is marked not reporting after
five minutes without a sample; this indicates missing telemetry, not necessarily
that the computer is powered off. Stale rows retain the last known measurements.
By default, computers are discovered from retained measurements. Set
`expected_computers` in the local config to keep known computers visible even
if all of their historical data has expired or they have never reported.

Initial warning thresholds are 10% available RAM and 15% free disk space;
5% or less of either is critical. CPU and swap are displayed for diagnosis.
The history uses mean CPU, minimum available RAM and disk space, and maximum
swap used per time bucket; empty buckets are not interpolated. The selected
window determines the bucket width (1, 2, 15 or 60 minutes). Unless overridden
in config, the dashboard uses the database session time zone for display.

The dashboard is a viewer. Retention is configured on the hypertable, and
alert delivery is a separate service.

## Tests

```sh
php tests/test_health.php
php -l public/index.php
php -l src/health.php
node --check public/app.js
```
