# Deployment (alwaysdata Free + Pusher Sandbox)

Everything here is free: no credit card, no trial. You run every step yourself; no secret
ever needs to be shared or committed.

Values for this group's accounts:

| Thing | Value |
|---|---|
| alwaysdata account | `clashhub` |
| Site URL | `https://clashhub.alwaysdata.net` |
| SSH | `clashhub@ssh-clashhub.alwaysdata.net` |
| MySQL host | `mysql-clashhub.alwaysdata.net` |
| Database | `clashhub_data` |

## 1. alwaysdata panel (once)

1. **Databases → MySQL**: database `clashhub_data` exists. Under **Users**, make sure one user has
   full rights on it and note its name and password.
2. **Remote access → SSH**: edit the SSH user, set a password and tick **Enable password login**
   (or add your SSH public key).
3. **Environment → PHP**: choose the newest version (8.3+).
4. **Web → Sites → clashhub.alwaysdata.net**: type **PHP**, *Root directory* `clash-hub/public`.
   In the **SSL** tab, enable **Force HTTPS**.

## 2. Pusher (once)

dashboard.pusher.com → **Channels → Create app** (name `clash-hub`, cluster `sa1` — São Paulo,
closest to Brazil). Pick the *Vanilla JS* front end and *PHP* back end if asked; it doesn't matter.
Open **App Keys**: you need `app_id` (digits), `key`, `secret` (20 hex chars each) and `cluster`.
Leave *client events* disabled. Skip this step and the app still works with 30 s polling.

## 3. First deploy (from GitHub)

The code is public at https://github.com/SoNdA11/clash-hub, so the server can download it with
`git` — no key needed. Connect to the server:

```bash
ssh clashhub@ssh-clashhub.alwaysdata.net
```

Then, on the server:

```bash
git clone https://github.com/SoNdA11/clash-hub.git ~/clash-hub
cd ~/clash-hub
bash bin/server-update.sh        # first run only creates .env and stops
nano .env                        # fill it in as below, save with Ctrl+O, exit with Ctrl+X
```

```ini
APP_ENV=production
APP_URL=https://clashhub.alwaysdata.net
APP_TIMEZONE=UTC
APP_DEBUG=false
DB_HOST=mysql-clashhub.alwaysdata.net
DB_PORT=3306
DB_NAME=clashhub_data
DB_USER=<your MySQL user>
DB_PASS=<your MySQL password>
PUSHER_APP_ID=<app_id>
PUSHER_KEY=<key>
PUSHER_SECRET=<secret>
PUSHER_CLUSTER=<cluster, e.g. sa1>
SYNC_POLL_SECONDS=30
```

```bash
bash bin/server-update.sh        # migrations, champion import, then the host check
```

The host check must end with **All required checks passed**. It also confirms the Pusher keys
work (if a Pusher line fails, re-copy the keys from the Pusher dashboard).

Create the admin account (it asks for the password; use a strong one that you don't use anywhere
else — not one of your local test passwords):

```bash
php bin/create-admin.php <username> "<Display Name>"
```

Open https://clashhub.alwaysdata.net, sign in, and send invite links from **Members → New invite**
(choose the *strategist* role for co-planners).

`.env` stays only on the server: it is listed in `.gitignore` and is never committed.

## 4. Scheduled tasks (alwaysdata → Advanced → Scheduled tasks)

| Command | Frequency |
|---|---|
| `php $HOME/clash-hub/bin/sync-champions.php` | daily (new champions / patches) |
| `php $HOME/clash-hub/bin/backup.php` | daily (JSON backup, last 14 kept in `storage/backups`) |

## 5. Updating

After pushing changes to GitHub:

```bash
ssh clashhub@ssh-clashhub.alwaysdata.net 'cd ~/clash-hub && git pull && bash bin/server-update.sh'
```

Safe to re-run: migrations apply only once. Reload the site; browsers pick up the new files
automatically (asset URLs change with every update).

Alternative without GitHub: `bin/deploy.sh clashhub` from your computer uploads your local copy
over SSH and runs the same update script. It doesn't delete files removed locally; `git pull` does.

## Limits and risks

- alwaysdata Free: 1 GB disk, shared CPU/RAM, subdomain only. Fine for a group of friends.
- Pusher Sandbox: 200k messages/day, 100 simultaneous connections. If it is unavailable,
  clients automatically fall back to checking for changes every 30 s.
- Backups: download **Settings → Export JSON** before each Clash, as an extra copy.
  The JSON backup does not include profile photos (`storage/avatars`); if they are lost, members
  just upload them again (the champion avatar or initials are shown meanwhile).
- Profile photos need PHP's GD extension with JPEG and WebP (present on alwaysdata;
  `bin/check-host.php` checks it). About 15 KB per photo.
