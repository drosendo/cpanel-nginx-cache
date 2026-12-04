# cPanel NGINX Cache Manager

**Purge the cPanel NGINX cache from WordPress — on demand, on a schedule, or the moment content changes.**

[![Latest release](https://img.shields.io/github/v/release/drosendo/cpanel-nginx-cache?sort=semver&label=release&color=221F72)](https://github.com/drosendo/cpanel-nginx-cache/releases/latest)
[![WordPress](https://img.shields.io/badge/WordPress-5.7%2B-21759B)](https://wordpress.org/)
[![PHP](https://img.shields.io/badge/PHP-7.4%2B-777BB4)](https://www.php.net/)
[![License](https://img.shields.io/badge/license-GPL--2.0--or--later-blue)](LICENSE)

---

If your host serves pages through cPanel's NGINX cache, editing a post does not update the page a visitor sees until that cache is flushed. This plugin flushes it from inside WordPress, through WP-CLI, and automatically when content, menus, widgets or settings change.

It talks to the cPanel UAPI, so it needs no shell access, no cron job and no server configuration — just a cPanel account and an API token.

> **Safety first:** the plugin **refuses to purge outside production**. On a host where staging and production share one cPanel account, a staging purge would flush the live site. Detection is based on `wp_get_environment_type()`, `WP_ENV`, and the site hostname, and it can be overridden with a filter when you know what you are doing.

## Features

| | |
|---|---|
| **One-click purge** | A **Clear cache now** button on the settings screen, with live status. |
| **Automatic triggers** | Queue a purge when content, terms, comments, menus, widgets, settings, plugins or the active theme change. |
| **Background queue** | Triggers are coalesced and flushed by cron after a short delay, so ten edits do not mean ten API calls. |
| **WP-CLI** | `wp cpanel-cache purge`, `status`, `test`, `enable`, `disable`, `queue`, `reset_config`, `reset_queue`. |
| **Proof before purge** | **Test connection** validates the URL, credentials and UAPI access without touching the cache. |
| **Credentials kept safe** | Prefer an API token from `wp-config.php` so it never enters the database. Passwords can be stored encrypted (libsodium secretbox or AES-256-GCM). |
| **Honest diagnostics** | The settings screen reports the environment, cipher, key source, cron health and the result of the last purge. |
| **No lock-in** | One folder, no Composer, no build step, no external service. Deactivate and it is gone. |

## How it works

```mermaid
flowchart LR
    A[Editor saves a post] --> B[Trigger fires]
    B --> C{Settings valid?<br/>Production?}
    C -- no --> X[Ignored, logged]
    C -- yes --> D[Event appended to queue]
    D --> E[Cron after delay]
    E --> F[cPanel UAPI<br/>cache purge]
    F --> G[Result stored]
    G --> H[Settings screen<br/>+ WP-CLI status]
```

The queue exists because editing one page often touches several objects (post, terms, menu). A short delay coalesces them into a single UAPI call instead of a burst.

## Install

**From a release (recommended)**

1. Download `cpanel-nginx-cache-<version>.zip` from [Releases](https://github.com/drosendo/cpanel-nginx-cache/releases/latest).
2. In WordPress: **Plugins → Add New → Upload Plugin**, choose the zip, **Install Now**, then **Activate**.

**From source**

```bash
cd wp-content/plugins
git clone https://github.com/drosendo/cpanel-nginx-cache.git
wp plugin activate cpanel-nginx-cache
```

Updates are delivered through GitHub releases and appear as the normal "update available" row in **Plugins**. Nothing is ever installed without an administrator clicking **Update**.

## Configure

1. In cPanel, open **Manage API Tokens** and create a token with the *Cache Manager* / file-management scope your host exposes.
2. In WordPress, open **Settings → cPanel NGINX Cache**.
3. Enter the cPanel URL (`https://server.example.com:2083`), the cPanel username, and paste the token.
4. Click **Test connection**. A green result means the credentials and UAPI access are correct.
5. Turn on automatic purging and tick the events you want to react to.

Step-by-step detail, including keeping the token out of the database, is in **[docs/INSTRUCTIONS.md](docs/INSTRUCTIONS.md)**.

## WP-CLI

```bash
wp cpanel-cache status          # configuration, queue and last purge
wp cpanel-cache test            # validate credentials, do not purge
wp cpanel-cache purge           # purge now
wp cpanel-cache enable          # turn NGINX caching on for the account
wp cpanel-cache disable         # turn NGINX caching off for the account
wp cpanel-cache queue           # show queued events
wp cpanel-cache reset_queue     # drop scheduled events and the queue
```

## Filters

| Filter | Default | Purpose |
|---|---|---|
| `wc_is_production_environment` | auto-detected | Override the production check. |
| `wc_cpanel_cache_allow_non_production` | `false` | Permit purging outside production. |
| `wc_cpanel_cache_key_file` | `dirname(ABSPATH)/.wc-cache-key` | Where the auto-generated encryption key lives. |
| `wc_cpanel_cache_spawn_cron` | `true` | Return `false` to stop the plugin spawning its own cron run. |
| `wc_cpanel_cache_debug_log` | `WP_DEBUG` | Write diagnostics to the error log when WP_DEBUG is off (`true`), or silence them (`false`). |

```php
// Allow purging on a staging site that has its own NGINX cache.
add_filter( 'wc_cpanel_cache_allow_non_production', '__return_true' );
```

## Requirements

- WordPress 5.7 or later (tested up to 7.1)
- PHP 7.4 or later (7.4 – 8.4)
- A cPanel account with the NGINX cache enabled and API access
- PHP `sodium` or `openssl` for encrypted credential storage (both are standard)

## Documentation

- **[docs/INSTRUCTIONS.md](docs/INSTRUCTIONS.md)** — complete setup, trigger reference, troubleshooting

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
