# osTicket on PHP-FPM

A small, generic Docker image for [osTicket](https://osticket.com/): the official osTicket release
on the official `php:<version>-fpm` image, served by nginx in the same container.

- osTicket **1.18.4** (release zip, SHA-256 checked at build time)
- PHP **8.4.29** (includes the fixes for CVE-2026-109618 and CVE-2026-109619)
- Extensions: mysqli, gd, intl, zip, apcu, opcache (plus everything the base image ships)
- One container: nginx, php-fpm and the osTicket cron loop, under `tini`

Nothing in the image belongs to one installation. The configuration comes from environment
variables (or a mounted `ost-config.php`), and local additions are mounted at run time.

The image has three start modes, picked in this order:

1. **`DB_HOST` is set** — `include/ost-config.php` is written from the environment on every start.
   An empty database is installed automatically from the `INSTALL_*` / `ADMIN_*` variables.
2. **A configuration file is mounted** — it is used as is.
3. **Neither** — the web installer is served at `/setup/`.

## Tags

| Tag                   | Meaning                                     |
| --------------------- | ------------------------------------------- |
| `1.18.4-php8.4.29`    | exact osTicket and PHP versions — pin this  |
| `1.18.4`              | that osTicket release on the latest PHP fix |
| `latest`              | newest osTicket on the newest PHP fix       |

## Configure from the environment

```yaml
services:
  osticket:
    image: restovuds/osticket:1.18.4-php8.4.29
    ports: ["8080:80"]
    environment:
      DB_HOST: db
      DB_NAME: osticket
      DB_USER: osticket
      DB_PASS: secret
      INSTALL_SECRET: a-long-random-string # keep it stable
      # Used only when the database is empty:
      INSTALL_URL: https://help.example.com/
      INSTALL_NAME: Example Helpdesk
      INSTALL_EMAIL: help@example.com
      ADMIN_FIRSTNAME: Jane
      ADMIN_LASTNAME: Doe
      ADMIN_EMAIL: jane@example.com
      ADMIN_USER: jdoe
      ADMIN_PASS: a-strong-password
```

The container waits for the database (up to `DB_WAIT_TIMEOUT` seconds). If the osTicket tables
are missing, it installs osTicket and creates the administrator, then writes the configuration and
starts. If the tables exist, the `INSTALL_*` and `ADMIN_*` values are ignored, except that
`ADMIN_EMAIL` becomes the address osTicket sends database errors to.

`INSTALL_SECRET` becomes osTicket's `SECRET_SALT`. It signs sessions and encrypts stored
secrets such as mail account passwords, so it must never change for an installation. When you move
an existing installation to this image, set it to the `SECRET_SALT` from its old `ost-config.php`.

The installer refuses the usernames `admin`, `admins`, `username` and `osticket`, an
`ADMIN_EMAIL` equal to `INSTALL_EMAIL`, and a password that fails osTicket's password policy.

## Run with a configuration file

Without `DB_HOST`, mount an existing `include/ost-config.php` read-only:

```bash
docker run -d --name osticket -p 8080:80 \
  -v /srv/osticket/ost-config.php:/var/www/osticket/include/ost-config.php:ro \
  -e TIMEZONE=Europe/London \
  restovuds/osticket:1.18.4-php8.4.29
```

The database host in `ost-config.php` must be reachable from the container (for Docker Compose,
put both on one network and use the service name).

## Upgrading from an older osTicket

A newer image on an older database starts with the helpdesk offline ("Offline" on the public
pages) until the database schema is upgraded. The schema changes cannot be undone by going back
to the old image, so **back up the database first** — the only way back is to restore it.

Upgrade from the command line, no sign-in needed:

```bash
# list the patches that will run
docker exec osticket runuser -u www-data -- php manage.php upgrade --summary

# apply them
docker exec osticket runuser -u www-data -- php manage.php upgrade
```

It prints each patch and ends with `Yay! All finished!`. Alternatively, a staff administrator can
sign in at `/scp/` and run the upgrader in the browser.

## New installation with the web installer

Start the container with neither `DB_HOST` nor a configuration file. The entrypoint brings back the
web installer:

```bash
docker run -d --name osticket -p 8080:80 restovuds/osticket:1.18.4-php8.4.29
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

| Variable          | Default            | Purpose                                                       |
| ----------------- | ------------------ | ------------------------------------------------------------- |
| `DB_HOST`         | —                  | database host; when set, the configuration comes from the environment |
| `DB_PORT`         | `3306`             |                                                               |
| `DB_NAME`         | —                  | required with `DB_HOST`                                       |
| `DB_USER`         | —                  | required with `DB_HOST`                                       |
| `DB_PASS`         | —                  | required with `DB_HOST`                                       |
| `DB_PREFIX`       | `ost_`             | table prefix, must end with `_`                               |
| `DB_WAIT_TIMEOUT` | `120`              | seconds to wait for the database at start                     |
| `INSTALL_SECRET`  | —                  | required with `DB_HOST`; osTicket's `SECRET_SALT`, never change it |
| `TRUSTED_PROXIES` | —                  | osTicket `TRUSTED_PROXIES`, e.g. `*` behind a reverse proxy   |
| `INSTALL_URL`     | `http://localhost/`| helpdesk URL, first install only                              |
| `INSTALL_NAME`    | `osTicket`         | helpdesk name, first install only                             |
| `INSTALL_EMAIL`   | —                  | helpdesk email, required for the first install                |
| `ADMIN_FIRSTNAME` | `Admin`            | first install only                                            |
| `ADMIN_LASTNAME`  | `User`             | first install only                                            |
| `ADMIN_EMAIL`     | —                  | administrator email, required for the first install           |
| `ADMIN_USER`      | —                  | administrator username, required for the first install        |
| `ADMIN_PASS`      | —                  | administrator password, required for the first install        |
| `TIMEZONE`        | `UTC`              | PHP `date.timezone`, and the helpdesk time zone on first install |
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

## Patches

`patches/` holds fixes for bugs in the osTicket release itself, applied when the image is built:

- `login-after-ended-session.patch` — after a session ended (inactivity, an IP address change, a
  dropped connection), logging in again failed with "Valid CSRF Token Required" or "Session timed
  out due to inactivity" until the browser's cookies were cleared.

A file you mount over `include/class.auth.php` or `include/class.ostsession.php` replaces the
patched one.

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
  --build-arg PHP_VERSION=8.4.29 \
  --build-arg OSTICKET_VERSION=1.18.4 \
  --build-arg OSTICKET_SHA256=a4187df5f52dd41625e6b61b322245853542e12b5969a45f0a6d81f7ab8151a7 \
  -t restovuds/osticket:1.18.4-php8.4.29 .
```

The SHA-256 of each osTicket release is listed as the asset digest on its GitHub release page.

## License

osTicket is licensed under the GNU GPL v2. This image redistributes the official release with the
changes in `patches/` applied (see [Patches](#patches)); the osTicket source is at
<https://github.com/osTicket/osTicket>.
