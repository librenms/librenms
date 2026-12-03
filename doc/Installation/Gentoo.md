# Gentoo

The [inode64-overlay](https://github.com/inode64/inode64-overlay) has a
`net-analyzer/librenms` package. The community maintains this overlay,
not the LibreNMS project. The overlay is in the list of Gentoo
repositories.

The package installs a LibreNMS release in `/opt/librenms`. It also
installs the `librenms` user, the `lnms` command, the bash completion
for `lnms` and the logrotate configuration. Portage supplies the
updates.

These instructions assume that you are the **root** user.

## Install the package

Enable the overlay and synchronize it:

```
eselect repository enable inode64-overlay
emaint sync -r inode64-overlay
```

Install LibreNMS:

```
emerge --ask net-analyzer/librenms
```

The package and some of its dependencies have the `~amd64` keyword.
The package also needs PHP USE flags, for example `fpm`, `gd`, `mysql`
and `snmp`. If Portage asks for these changes, write them with
`emerge --ask --autounmask-write net-analyzer/librenms` and merge them
with `dispatch-conf`. Then run the `emerge` command again.

The USE flags `amqp`, `ipmi`, `ldap`, `radius` and `redis` add the
dependencies of the related LibreNMS features.

## Configure the server

Use the [installation guide](Install-LibreNMS.md) for the steps that
follow. Do not do these steps, because the package does them:

- [Add librenms user](Install-LibreNMS.md#add-librenms-user)
- [Download LibreNMS](Install-LibreNMS.md#download-librenms)
- [Enable lnms command completion](Install-LibreNMS.md#enable-lnms-command-completion)
- [Enable logrotate](Install-LibreNMS.md#enable-logrotate)

Also do not do these steps. The command in [Complete the
setup](#complete-the-setup) does them:

- [Install PHP dependencies](Install-LibreNMS.md#install-php-dependencies)
- [Cron job](Install-LibreNMS.md#cron-job)
- [Enable the scheduler](Install-LibreNMS.md#enable-the-scheduler)

Do the other steps of the guide, with these differences for Gentoo:

- [Set permissions](Install-LibreNMS.md#set-permissions): only run
  `chmod 771 /opt/librenms`, so that the web server can enter the
  directory. The package sets the owner. The first run of the command
  in [Complete the setup](#complete-the-setup) sets the ACLs.
- [Set timezone](Install-LibreNMS.md#set-timezone): the PHP
  configuration files are `/etc/php/cli-php8.x/php.ini` and
  `/etc/php/fpm-php8.x/php.ini`. Use your PHP version for `8.x`. When
  you change the PHP version with `eselect php`, set the timezone again
  in the files of the new version.
- [Configure MariaDB](Install-LibreNMS.md#configure-mariadb): for a new
  MariaDB installation, first run `emerge --config dev-db/mariadb`.
- [Configure PHP-FPM](Install-LibreNMS.md#configure-php-fpm): put the
  pool file in `/etc/php/fpm-php8.x/fpm.d/`. Gentoo's `www.conf` leaves
  `listen.owner` commented out, so the socket belongs to root and the web
  server cannot connect to it: also set `listen.owner = nginx` (`apache`
  for Apache). Start PHP-FPM with `rc-update add php-fpm default` and
  `rc-service php-fpm start`. The `php-fpm` service runs the version
  selected with `eselect php` and reads only the `fpm.d` of that
  version: when you change the version, copy the pool file to its
  `fpm.d` too.
- [Configure Web Server](Install-LibreNMS.md#configure-web-server): for
  NGINX, install `www-servers/nginx`, create the directory
  `/etc/nginx/conf.d` and put the `server` block in
  `/etc/nginx/conf.d/librenms.conf`. The Gentoo `nginx.conf` does not
  read that directory, so add `include /etc/nginx/conf.d/*.conf;` to its
  `http` block. Gentoo also renames `fastcgi.conf` to `fastcgi_params`:
  write `include fastcgi_params;` instead of `include fastcgi.conf;`.
  There is no default site to remove.
- The package depends on `virtual/cron`, which installs
  `sys-process/cronie` if the system has no cron daemon. OpenRC does not
  start it: run `rc-update add cronie default` and `rc-service cronie
  start`, or the same for the cron service you use.
- Use `rc-update` and `rc-service` instead of `systemctl` on OpenRC.

## Complete the setup

Run this command before the [web
installer](Install-LibreNMS.md#web-installer):

```
emerge --config net-analyzer/librenms
```

The command does these steps:

- It installs the cron jobs, the scheduler included, in the crontab of
  the `librenms` user.
- It installs the PHP dependencies. The web installer needs them.
- It updates the database and runs `validate.php`.

On the first run, the database update and the validation report
errors, because LibreNMS does not have the database settings yet. Open
the web installer. Then run the command again.

If the `librenms` user already has a crontab, for example from an
earlier installation, the command does not change it. Compare that
crontab with `/opt/librenms/dist/librenms.cron` and
`/opt/librenms/dist/librenms-scheduler.cron`, and add the lines that
are missing. Do not copy the user column (`librenms`) of
`librenms.cron`. If the scheduler line is missing, `validate.php`
reports `Scheduler is not running`.

`validate.php` always shows the warning `Non-git install, updates are
manual or from package`. This is normal, because Portage supplies the
updates.

## Updates

Portage supplies the updates of LibreNMS. The LibreNMS updater uses
git, so on this package it fails every night. Disable it:

```
sudo -u librenms lnms config:set update false
```

After each update of the package, run
`emerge --config net-analyzer/librenms` again.
