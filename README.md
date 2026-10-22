# osTicket on PHP-FPM

A small, generic Docker image for [osTicket](https://osticket.com/): the official osTicket release
on the official `php:<version>-fpm` image, served by nginx in the same container.

- osTicket **1.18.4** (release zip, SHA-256 checked at build time)
- PHP **8.4.27** (includes the fixes for CVE-2026-109618 and CVE-2026-109619)
- Extensions: mysqli, gd, intl, zip, apcu, opcache (plus everything the base image ships)
- One container: nginx, php-fpm and the osTicket cron loop, under `tini`

Nothing in the image belongs to one installation. Your configuration file and any local additions
are mounted at run time.

## Tags

| Tag                   | Meaning                                     |
| --------------------- | ------------------------------------------- |
| `1.18.4-php8.4.27`    | exact osTicket and PHP versions — pin this  |
| `1.18.4`              | that osTicket release on the latest PHP fix |
| `latest`              | newest osTicket on the newest PHP fix       |

## Run an existing installation

osTicket keeps its state in the database and in `include/ost-config.php`. Mount that file
read-only:

```bash
docker run -d --name osticket -p 8080:80 \
  -v /srv/osticket/ost-config.php:/var/www/osticket/include/ost-config.php:ro \
  -e TIMEZONE=Europe/London \
  <namespace>/osticket:1.18.4-php8.4.27
```

The database host in `ost-config.php` must be reachable from the container (for Docker Compose,
put both on one network and use the service name).

**Upgrading from an older osTicket:** back up the database first. On the first start the
helpdesk is offline until a staff administrator signs in at `/scp/` and runs the upgrader. The
database changes cannot be undone by going back to the old image — restore the backup instead.

## New installation

Start the container without a configuration file. The entrypoint brings back the web installer:

```bash
docker run -d --name osticket -p 8080:80 <namespace>/osticket:1.18.4-php8.4.27
```

Open `http://localhost:8080/setup/`, complete the installer, then copy the configuration out and
mount it from then on:

```bash
docker cp osticket:/var/www/osticket/include/ost-config.php /srv/osticket/ost-config.php
```

Recreate the container with the file mounted (as above); the installer is gone again.

## Local additions

Mount single files or folders over the osTicket tree, read-only:

```yaml
volumes:
  - ./ost-config.php:/var/www/osticket/include/ost-config.php:ro
  - ./plugins:/var/www/osticket/include/plugins:ro
  - ./api/custom.php:/var/www/osticket/api/custom.php:ro
```

OPcache re-checks files every 2 seconds, so a changed mounted file takes effect without a restart.
When you update a single-file mount, write it in place (`rsync --inplace`, `cp`): a tool that
replaces the file by renaming leaves the container reading the old copy until it restarts.

## Environment

| Variable        | Default | Purpose                                                       |
| --------------- | ------- | ------------------------------------------------------------- |
| `TIMEZONE`      | `UTC`   | PHP `date.timezone`                                           |
| `CRON_INTERVAL` | `5`     | minutes between `api/cron.php` runs (mail fetching); `0` = off |
| `SMTP_HOST`     | —       | when set, PHP `mail()` sends through msmtp to this server     |
| `SMTP_PORT`     | `587`   | `465` means TLS from the start, other ports use STARTTLS      |
| `SMTP_TLS`      | `1`     | `0` to send without TLS                                       |
| `SMTP_USER`     | —       | enables SMTP authentication                                   |
| `SMTP_PASS`     | —       |                                                               |
| `SMTP_FROM`     | —       | envelope sender                                               |

Mail accounts configured inside osTicket (Admin panel → Emails) do not need the SMTP variables.

## Logs

nginx and php-fpm log to the container output (`docker logs`). msmtp writes
`/var/log/osticket/msmtp.log`; mount `/var/log/osticket` to keep it.

## Security defaults

- php-fpm listens on `127.0.0.1:9000` only. The official PHP image listens on every interface,
  which lets any neighbour on the container network send FastCGI requests to PHP.
- `session.upload_progress.enabled = 0`, `expose_php = Off`, `post_max_size = 32M`.
- `/include/` and dot files are not served; the installer exists only while there is no
  configuration file.
- nginx trusts `X-Forwarded-For` from private networks (10/8, 172.16/12, 192.168/16), so a reverse
  proxy in front passes the real client address.

## Build

```bash
docker buildx build --platform linux/amd64,linux/arm64 \
  --build-arg PHP_VERSION=8.4.27 \
  --build-arg OSTICKET_VERSION=1.18.4 \
  --build-arg OSTICKET_SHA256=a4187df5f52dd41625e6b61b322245853542e12b5969a45f0a6d81f7ab8151a7 \
  -t <namespace>/osticket:1.18.4-php8.4.27 .
```

The SHA-256 of each osTicket release is listed as the asset digest on its GitHub release page.

## License

osTicket is licensed under the GNU GPL v2. This image redistributes the unmodified official
release; its source is at <https://github.com/osTicket/osTicket>.
