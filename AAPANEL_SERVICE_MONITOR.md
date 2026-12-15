# aaPanel Nginx/MySQL Service Monitor

The monitor checks the saved VPS profiles in `vps.json` over SSH and reads the
Nginx and MySQL/MariaDB service states. It only inspects status; it does not
start, stop, or restart services.

## Requirements

- PHP CLI with `phpseclib/phpseclib` installed (`vendor/autoload.php`).
- SSH credentials (`ip`, `username`, `password`) in each VPS profile.
- Optional SSH port in `ssh_port` or `port` (defaults to `22`).
- The SSH account must be able to query `systemctl` or the service init scripts.

## Schedule every 3 minutes

### Windows / WAMP

Use Windows Task Scheduler to run WAMP's `php-win.exe` directly. This binary
runs PHP CLI scripts without opening a console window; do not use a `.bat`,
CMD, or `php.exe` action:

1. Create a basic task and select **Daily**.
2. Set the trigger to repeat every **3 minutes** indefinitely.
3. Set **Program/script** to `C:\wamp64\bin\php\php8.1.33\php-win.exe`.
4. Set **Add arguments** to `"D:\Note\check_aapanel_services.php"`.
5. Set **Start in** to `D:\Note`.
6. Run it as the same Windows account that can access the project and PHP.
7. Use **Run** once in Task Scheduler; check **Last Run Result** and the
   `aapanel_service_status.json` cache.

Update these paths if the PHP executable or project folder is different.

### Linux / aaPanel

Add a cron job on the server hosting this application. Replace the PHP binary
and application paths with the actual paths on that server:

```cron
*/3 * * * * /usr/bin/php /var/www/html/check_aapanel_services.php >> /var/log/aapanel-service-monitor.log 2>&1
```

In aaPanel, this can be added under **Cron** as a shell script using the same
command. Run one manual check first:

```sh
/usr/bin/php /var/www/html/check_aapanel_services.php
```

Results are saved to `aapanel_service_status.json`. Open
`aapanel_service_monitor.php` in the application to view the latest results.
The dashboard refreshes every 30 seconds; the cron job controls the actual
three-minute SSH polling interval.

The scheduled user needs write permission in the application directory for
the status cache and lock file. The cache contains service states, not SSH
passwords. On Linux, the cache is restricted to the file owner; on Windows,
it inherits access control from the application directory.
