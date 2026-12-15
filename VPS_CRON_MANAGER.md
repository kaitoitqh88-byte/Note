# VPS Cron Job Manager

Open `cron_manager.php` to list and manage the crontab belonging to the SSH
account saved for each VPS in `vps.json`.

The tool only edits that user's crontab. It does not access `/etc/crontab`,
`/etc/cron.d`, or system cron directories. Deleting all jobs removes scheduled
job lines while retaining comments and environment assignments. The page asks
for an exact confirmation before deleting all jobs and rejects a delete if the
remote crontab changed after it was loaded.

## Access setup

Set `VPS_DNS_TOOL_PASSWORD` to a secret of at least 16 characters for the PHP
web server, then restart Apache/PHP. For Apache, the variable can be provided
in the server configuration, for example:

```apache
SetEnv VPS_DNS_TOOL_PASSWORD "replace-with-a-long-random-secret"
```

Use HTTPS when accessing the tool from another device. Plain HTTP is allowed
only from localhost. Do not put the password in a URL or commit it to source
control.

The web server must have the Composer dependencies installed. The SSH account
for each selected VPS must be able to run `crontab -l` and `crontab -`.
