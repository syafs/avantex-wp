# avantex.com.my

WordPress (Elementor + Rank Math) on cPanel. This repo holds **only** site-specific code.

| Thing | Where it lives | How it changes |
|---|---|---|
| Pages, layouts, text | Database (Elementor) | WP admin or REST API (`scripts/wp-api.sh`) |
| SEO title/description | Database (Rank Math) | WP admin or REST API |
| Custom PHP | `mu-plugins/` in this repo | Push → cPanel Git Version Control → Deploy |
| Core, themes, plugins, uploads | Server | WordPress updates — not in Git |

## mu-plugins
- `avantex-core.php` — exposes Rank Math text fields in the REST API (Rank Math is currently inactive).
- `bca-elementor-bridge.php` — admin-only REST endpoints (`/wp-json/bca-elementor/v1`) to read/write Elementor pages, the Kit, and files in `public_html` (`wp-config.php` blocked). Anyone with an admin Application Password can write PHP files through it, so guard that password.

**Edit these here, not on the server.** Every deploy overwrites the server copies with the repo versions.

## Deploy
1. `git push`
2. cPanel → Git Version Control → Manage → Pull or Deploy → **Update from Remote** → **Deploy HEAD Commit**

`.cpanel.yml` copies `mu-plugins/` into `/home/avantexc/public_html/wp-content/mu-plugins/`.

## Never commit
Softaculous backups (`*.tar.gz`), `*.sql`, `wp-config.php`, `.env`.
