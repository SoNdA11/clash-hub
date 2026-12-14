# Clash Hub

A collaborative planner for a League of Legends group: champion pools, Clash lineups,
team compositions, bans and opponent scouting — shared live between every member.

> Clash Hub is a fan project and isn't endorsed by Riot Games. League of Legends and Riot Games
> are trademarks or registered trademarks of Riot Games, Inc. Champion data and portraits come
> from Riot's public Data Dragon CDN.

## Features

- **Champion pools** per player and lane, with mastery, notes and pick priority (reorderable).
- **Compositions** with five slots, strategies (Engage, Poke, Split Push…), game plan, strengths,
  weaknesses and win conditions. Duplicate, favorite, search and filter.
- **LineUps**: who plays what for a Clash, built from a composition, with versions.
- **Bans & priorities**: bans, priority picks, situational picks and champions to avoid, globally
  or for one Clash match.
- **Opponent scouting**: paste the enemy lobby; get op.gg / u.gg / dpm.lol links for each opponent
  and an op.gg multi-search, without any Riot API key.
- **Live collaboration**: changes appear for everyone within a second (Pusher) or ~30 s (polling
  fallback). Simultaneous edits are merged field by field; real conflicts ask what to keep. Nothing
  is overwritten silently.
- **Accounts & roles**: invite-only sign-up, admin-issued password reset links, roles
  admin / strategist / member, guest players without accounts.
- **Profile pictures**: upload your own photo (JPEG, PNG or WebP, up to 8 MB) or pick a champion
  portrait; initials are shown otherwise. Photos are cropped to 256×256, stripped of location and
  camera data, and only visible to signed-in members. Strategists and admins can give guest
  players a photo or champion portrait too.
- **Group settings**: group name, what members may edit, server region for opponent links,
  JSON export.
- Dark, responsive UI that works on phones and can be installed as an app.

## Stack

| Layer | Choice |
|---|---|
| Backend | PHP 8.2+ (no framework, no Composer runtime deps), PDO + prepared statements |
| Database | MariaDB / MySQL (SQL migrations in `database/migrations`) |
| Frontend | HTML, CSS, vanilla JS (ES modules, no build step), Fetch API |
| Realtime | Pusher Channels (free Sandbox) + polling fallback |
| Hosting | alwaysdata Free plan (PHP + MariaDB + HTTPS) |

Design decisions and trade-offs: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Run locally (Docker)

```bash
cp .env.example .env
# edit .env: APP_ENV=local, APP_URL=http://localhost:8080, APP_DEBUG=true,
#            DB_HOST=db, DB_PORT=3306, DB_NAME=clashhub, DB_USER=clashhub, DB_PASS=clashhub
docker compose up -d --build
docker compose exec app php bin/migrate.php
docker compose exec app php bin/sync-champions.php
docker compose exec app php bin/create-admin.php <username> "<Display Name>"   # asks for a password
```

Open http://localhost:8080 and sign in. Invite the rest of the group from **Members → New invite**.

## Tests

```bash
export ADMIN_USER=<local admin> ADMIN_PASS='<its password>'
tests/run.sh                 # every suite against the local Docker stack
tests/run.sh security        # one: api | security | permissions | concurrency | persistence | realtime | cli | browser
```

About 210 checks: API behaviour, security, the full role × action permission matrix, truly
simultaneous requests, persistence, the CLI tools and headless-browser tests. They create data, so
use a local or disposable database. Details: [docs/TESTING.md](docs/TESTING.md).

## Deployment

Free hosting on alwaysdata with Pusher for realtime, step by step:
[docs/DEPLOYMENT.md](docs/DEPLOYMENT.md).

## Project layout

```
public/            web root: front controller, .htaccess, assets, icons  ← the only public directory
src/Core           router, request/response, DB, session, CSRF, validation
src/Auth           authentication, permissions (Gate), rate limiting, tokens
src/Http/Controllers
src/Repositories   all SQL lives here
src/Services       activity log, realtime, champion sync, export
src/Domain         enums (Role, Lane)
config/routes.php  API routes
database/migrations
bin/               CLI: migrate, create-admin, sync-champions, backup, check-host, deploy, server-update
tests/             PHP API suites, browser tests (tests/browser), runner (tests/run.sh)
docs/              architecture, deployment, testing
docker/            local development image
```

## License

[MIT](LICENSE). The license covers this code only, not League of Legends assets or data.
