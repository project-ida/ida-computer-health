# Apache deployment (optional)

Local use does not require Apache. See the [main README](../README.md) to start the dashboard on localhost.

For a shared installation, use PHP 8.1+ with the PDO PostgreSQL driver and Apache. The application expects an authenticated `REMOTE_USER` on web-server requests. Configure HTTPS and authentication before allowing access from other computers.

1. Install the repository on the server and configure `psql_credentials.py` as described in the main README. Make the credentials readable only by the appropriate administrator and PHP service account. Keep the repository outside the public document root.
2. Use [apache.conf.example](apache.conf.example) inside an HTTPS virtual host as a starting point. Adjust its paths, provide a password file outside the web root, and restrict the allowed network to the intended internal network or VPN. The example allows loopback only. Ensure that Apache exposes only the `public/` directory, never the repository root.
3. If necessary, set `IDA_HEALTH_CREDENTIALS` to an alternative absolute credentials file path and `IDA_HEALTH_CONFIG` to an alternative optional PHP settings file. These settings are not needed for a normal checkout.
4. Validate the configuration (`apache2ctl configtest`) before reloading Apache. Confirm that unauthenticated and disallowed-network requests to both the dashboard and `?api=overview` are denied, and authenticated requests can read the data. Do not expose the PHP development server to the network.

Monitoring queries use read-only transactions with timeouts. All authenticated dashboard users can edit computer descriptions through a same-origin POST endpoint. The optional computer selection is not an authorisation boundary.
