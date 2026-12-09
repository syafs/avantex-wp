# avantex.com.my

WordPress (Elementor + Rank Math) on cPanel. This repo holds **only** site-specific code.

| Thing | Where it lives | How it changes |
|---|---|---|
| Pages, layouts, text | Database (Elementor) | WP admin or REST API (`scripts/wp-api.sh`) |
| SEO title/description | Database (Rank Math) | WP admin or REST API |
| Custom PHP | `mu-plugins/` in this repo | Push → cPanel Git Version Control → Deploy |
| Core, themes, plugins, uploads | Server | WordPress updates — not in Git |

## Deploy
1. `git push`
2. cPanel → Git Version Control → Manage → Pull or Deploy → **Update from Remote** → **Deploy HEAD Commit**

`.cpanel.yml` copies `mu-plugins/` into `/home/avantexc/public_html/wp-content/mu-plugins/`.

## Never commit
Softaculous backups (`*.tar.gz`), `*.sql`, `wp-config.php`, `.env`.
