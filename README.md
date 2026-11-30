# IDA Computer Health

A dashboard for monitoring computers reporting system metrics to PostgreSQL/TimescaleDB. It shows the latest measurements for each computer and historical plots of CPU utilisation, available RAM, free disk space and swap usage.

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

The overview shows CPU utilisation, available RAM, free disk space, swap usage, uptime and the time of the last measurement. RAM and disk capacity are shown in GiB and as percentages of the total. Uptime is calculated at the last measurement.

| Condition | Status |
| --- | --- |
| Available RAM at or below 10% | Warning |
| Free disk space at or below 15% | Warning |
| Available RAM or free disk space at or below 5% | Critical |
| No sample for over five minutes | Not reporting |

Not reporting indicates missing telemetry; the computer may still be running. Its last known values remain visible while retained in the database. CPU and swap are displayed for diagnosis without triggering warnings.

Select a computer to explore its history over the last hour, 24 hours, seven days or 30 days. The plots use mean CPU, minimum available RAM and free disk space, and maximum swap used per time bucket. The bucket widths are 1, 2, 15 and 60 minutes respectively. Missing buckets are left as gaps. Monitoring queries use read-only transactions.

### Computer descriptions and AnyDesk

Descriptions from `computers.description` appear in grey below the computer name
and alongside the name in the history selector. Click the pencil beside a
computer to edit its database description. Save to update the description, or
Cancel to discard changes. An empty description is allowed. All authenticated
dashboard users (or local users in localhost mode) can edit descriptions;
demo mode disables editing. The editor updates only the description, leaving
AnyDesk and health data unchanged. A concurrent change is detected and must
be refreshed before editing again. If a local JSON override is active, the
editor displays the database value and indicates that the override remains in
use. Automatic refresh pauses while the editor is open.
The AnyDesk column displays the last reported address. Clicking a valid address
opens the standard AnyDesk client on the computer running the browser, if the
client and its URL handler are installed. Normal AnyDesk authentication still
applies. Hover over the address for its last report timestamp. A small warning
appears if the address has not been reported for over five minutes or its
verification time is unknown. This does not change the computer health status
or imply that AnyDesk is offline. Demo addresses are not clickable.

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

To display only particular computers, copy `config.example.php` to `config.local.php` and set the `computers` array to their names. An empty array (or no configuration file) displays all discovered computers. Explicitly selected computers remain visible as not reporting even if they have never reported or their measurements have expired. This selection is a display preference, not an access-control mechanism.

Measurements are collected by [`monitor_computer_health.py`](https://github.com/project-ida/ida-scripts/blob/main/monitor_computer_health.py) in `ida-scripts`. Data retention is managed by the database.

## Further information

- [Optional Apache deployment](deploy/README.md)
- [Tests](tests/test_health.php): run `php tests/test_health.php` from the repository root.
