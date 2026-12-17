# IDA Computer Health

A dashboard and central alert job for computers reporting system metrics to PostgreSQL/TimescaleDB. The dashboard shows recent measurements and plots their history. The alert job can send Telegram messages for urgent disk and RAM conditions.

## Getting started

Requires PHP 8.1 or later with the PDO PostgreSQL driver. On Ubuntu, install these if they are not already available:

```sh
sudo apt install php-cli php-pgsql
```

Clone the repository into your home directory:

```sh
cd ~
git clone https://github.com/project-ida/ida-computer-health.git
cd ida-computer-health
```

Copy your existing `psql_credentials.py` into the root of the repository, beside this README. Alternatively, copy `psql_credentials.example.py` to `psql_credentials.py` and fill in the connection settings. The credentials file is gitignored. Use the standard five literal Python assignments with single- or double-quoted strings and an integer (or quoted integer) port. The application reads these values without executing Python. The database must contain `public.computer_health`. The dashboard also reads descriptions and AnyDesk addresses from `public.computers` (`computer_name`, `description`, `anydesk_address`, `anydesk_updated_at`). The configured account must have read access to both tables and permission to insert computer names/descriptions and update descriptions in `computers` to use the editor.

Start the local server:

```sh
php -S 127.0.0.1:8080 -t public
```

Open [http://localhost:8080/](http://localhost:8080/) in a browser on the same computer. Press Ctrl+C in the terminal to stop the server. No Apache configuration or login is needed for local use. Keep the server bound to loopback and use `public/` as the document root so credentials cannot be served.

For a preview without credentials or a database, start the server with synthetic data instead:

```sh
IDA_HEALTH_DEMO=1 php -S 127.0.0.1:8080 -t public
```

## Monitoring behaviour

Computers are discovered automatically from `computer_health` and the `computers` registry. Registered computers remain visible even when all their health measurements have expired. There is no list of computers to maintain. The dashboard refreshes every minute and also has a manual refresh button.

The overview shows each computer's IP address and AnyDesk address, CPU utilisation, available RAM, free disk space, swap usage, uptime and the time of the last measurement. RAM and disk capacity are shown in GiB and as percentages of the total. Uptime is calculated at the last measurement. The dashboard uses up to 1800 pixels of width; the table scrolls horizontally on smaller screens.

| Condition | Status |
| --- | --- |
| Available RAM at or below 10% | Warning |
| Free disk space at or below 15% | Warning |
| Available RAM at or below both 5% and 1 GiB | Critical |
| Free disk space at or below both 5% and 20 GiB | Critical |
| No sample for over five minutes | Not reporting |

Not reporting indicates missing telemetry; the computer may still be running. Its last known values remain visible while retained in the database. CPU and swap are displayed for diagnosis without triggering warnings.

Select a computer to explore its history over the last hour, 24 hours, seven days or 30 days. The plots use mean CPU, minimum available RAM and free disk space, and maximum swap used per time bucket. The bucket widths are 1, 2, 15 and 60 minutes respectively. Missing buckets are left as gaps. Monitoring queries use read-only transactions.

### Computer descriptions and connection details

Descriptions from `computers.description` appear in grey below the computer name
and alongside the name in the history selector. Click the pencil beside a
computer to edit its database description. Save to update the description, or
Cancel to discard changes. An empty description is allowed. All authenticated
dashboard users (or local users in localhost mode) can edit descriptions;
demo mode disables editing. The editor updates only the description, leaving
IP addresses, SSH usernames, AnyDesk and health data unchanged. A concurrent change is detected and must
be refreshed before editing again. If a local JSON override is active, the
editor displays the database value and indicates that the override remains in
use. Automatic refresh pauses while the editor is open.

The IP address column reads `computers.ip_address` and appears between Computer
and AnyDesk. The SSH username from `computers.username` appears in grey beneath
the address when available. Click the copy button to copy a terminal-ready SSH
command, for example `ssh example@192.0.2.11` or
`ssh 'Example User'@192.0.2.11`. Usernames containing spaces or shell-special
characters are quoted for POSIX shells. Without a usable username, the button
copies the address alone. IPv4 and IPv6 addresses are displayed without subnet
suffixes. A missing address appears as a dash with no copy button. If clipboard
access is unavailable, the connection details can be copied manually.

Add the optional database columns once, using an account that can alter the table:

```sql
ALTER TABLE public.computers
ADD COLUMN IF NOT EXISTS ip_address INET;

ALTER TABLE public.computers
ADD COLUMN IF NOT EXISTS username TEXT;
```

The migrations are also provided in [deploy/add-ip-address.sql](deploy/add-ip-address.sql)
and [deploy/add-username.sql](deploy/add-username.sql). The monitoring script
in `ida-scripts` reports the current internal address and SSH username,
matching `computer_name`. Connection-detail updates preserve descriptions and
the separate AnyDesk reporting timestamp. The dashboard reads these values on
its next refresh; it does not discover or edit them. Existing databases without
either optional column continue to display the other metadata and health measurements.

The AnyDesk column displays the last reported address. Clicking a valid address
opens the standard AnyDesk client on the computer running the browser, if the
client and its URL handler are installed. Normal AnyDesk authentication still
applies. Demo addresses are not clickable.

Hover over the address to see when the monitor last reported AnyDesk online.
The monitor checks status every 15 minutes and saves the ID locally for 24
hours. If the ID changes, the previous address can appear until the next
successful ID lookup. A failed status check or ID lookup leaves the last
report time unchanged. The dashboard shows a warning when that report is
over 20 minutes old or its time is unknown. This warning is independent of
the computer's five-minute “Not reporting” threshold.

### Optional local description overrides

For local descriptions, edit `computer_descriptions.json` in the repository root:

```json
{
    "computer-01": "Temperature monitoring",
    "computer-02": ""
}
```

Non-blank strings override the corresponding database descriptions. Empty or
absent entries use the database description. The dashboard does not create or
modify this optional file. Delete an entry (or the entire file) to return to
database descriptions. Changes appear on the next refresh. The file is
gitignored and outside the web root. An invalid file is ignored with a warning.
Demo mode does not read it.

### Optional computer selection

To monitor only particular computers, copy `config.example.php` to `config.local.php` and set the `computers` array to their names. An empty array (or no configuration file) includes all discovered computers. Explicitly selected computers remain visible as not reporting even if they have never reported or their measurements have expired. The web server controls dashboard access.

Measurements are collected by [`monitor_computer_health.py`](https://github.com/project-ida/ida-scripts/blob/main/monitor_computer_health.py) in `ida-scripts`. Data retention is managed by the database.

## Central Telegram alerts

The CLI job reads PostgreSQL using the same credentials and computer selection as the dashboard. Run it independently of the web server every five minutes.

- **Disk.** Three consecutive minute readings at or below the critical reserve trigger an alert. The job also alerts when the disk is projected to reach that reserve within 12 hours. From Friday at 13:00, it looks through Monday at 09:00. The schedule uses `alert_timezone` in `config.local.php`, which defaults to `America/New_York`.
- **RAM.** Ten minutes of consecutive readings at or below the critical threshold trigger an alert. Dry runs and replays also log trial RAM forecasts.

The disk reserve is the smaller of 5% of disk capacity and 20 GiB. Forecasts use a straight line through half-hour medians from the last six hours. Both halves must show comparable declines. The longer weekend forecast also requires agreement with a 24-hour trend. A substantial disk cleanup or capacity change starts a new trend, and stale measurements suspend evaluation.

Each computer and resource can send an initial alert and one urgent update if a forecast moves within two hours or the readings reach critical. A new incident can alert after 30 minutes above 120% of the reserve with the forecast clear. Recoveries go to the job log. Successful Telegram responses are recorded in the gitignored `.alert-state/` directory, and failed deliveries retry with backoff.

### Replay and dry run

```sh
php bin/health_alerts.php --replay 2026-12-04 2026-12-08
php bin/health_alerts.php --dry-run
```

Choose a replay period covered by the retained measurements. Dates are local to the alert timezone, with the end date exclusive. The replay simulates a five-minute schedule and prints the time and text of each candidate alert. A dry run evaluates current measurements and uses its own incident state so it can be scheduled for a trial.

### Enable delivery

On Ubuntu, install the PHP cURL extension.

```sh
sudo apt install php-curl
```

Place `telegram_credentials.py` in the repository root or copy [`telegram_credentials.example.py`](telegram_credentials.example.py) and fill it in. Set `TELEGRAM_BOT_TOKEN` and `TELEGRAM_CHAT_ID` as quoted strings. The job reads them as literal assignments without running Python. Keep this gitignored file readable only by the alert job account. Set `alert_dashboard_url` in `config.local.php` to include a dashboard link in messages.

After checking the replay and running a scheduled dry run, add the following crontab entry on the dashboard server. Adjust the checkout and PHP paths. The account running the job needs write access to `.alert-state/` and to the log destination. Use the same entry with `--dry-run` to schedule the trial.

```cron
*/5 * * * * /usr/bin/php /srv/ida-computer-health/bin/health_alerts.php --send >> /srv/ida-computer-health/health_alerts.log 2>&1
```

Once central delivery is working, retire the legacy disk-alert jobs on the monitored computers.

## Further information

- [Optional Apache deployment](deploy/README.md)
- [Tests](tests/test_health.php): run `php tests/test_health.php` from the repository root.
- [Alert tests](tests/test_alerts.php). Run `php tests/test_alerts.php` from the repository root.
- [SSH copy tests](tests/test_ssh_copy.js). Run `node tests/test_ssh_copy.js` from the repository root.
