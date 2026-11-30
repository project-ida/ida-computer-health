<?php
// Copy to /etc/ida-computer-health/config.php and restrict file permissions.
return [
    'dsn' => 'pgsql:host=127.0.0.1;port=5432;dbname=your_database;connect_timeout=3',
    'user' => 'computer_health_reader',
    'password' => 'REPLACE_LOCALLY',
    // Optional: keep expected computers visible even with no retained samples.
    'expected_computers' => [],
    // Optional: use an IANA timezone instead of the database session timezone.
    // 'display_timezone' => 'UTC',
];
