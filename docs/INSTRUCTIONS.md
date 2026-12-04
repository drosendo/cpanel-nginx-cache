# cPanel NGINX Cache Manager — Instructions

Everything you need to install, configure and operate the plugin. Written for someone who has never used it before.

- [1. Requirements](#1-requirements)
- [2. Install](#2-install)
- [3. Create a cPanel API token](#3-create-a-cpanel-api-token)
- [4. Enter the settings](#4-enter-the-settings)
- [5. Test the connection](#5-test-the-connection)
- [6. Turn on automatic purging](#6-turn-on-automatic-purging)
- [7. Trigger reference](#7-trigger-reference)
- [8. Purging by hand](#8-purging-by-hand)
- [9. WP-CLI reference](#9-wp-cli-reference)
- [10. Keeping credentials safe](#10-keeping-credentials-safe)
- [11. Environments and staging](#11-environments-and-staging)
- [12. Health checks](#12-health-checks)
- [13. Troubleshooting](#13-troubleshooting)
- [14. Filters](#14-filters)
- [15. Uninstall](#15-uninstall)

---

## 1. Requirements

| | |
|---|---|
| WordPress | 5.7 or later (tested to 7.1) |
| PHP | 7.4 – 8.4 |
| Host | cPanel with NGINX caching enabled |
| Network | The site must be able to reach your cPanel host on its HTTPS port (usually **2083**) |
| Optional | PHP `sodium` (preferred) or `openssl` for encrypted credential storage |

Check that NGINX caching is actually on for your account before doing anything else. In cPanel look for **NGINX Cache Manager**, or ask your host. The plugin can switch it on for you once configured (`wp cpanel-cache enable`).

## 2. Install

### Upload a release

1. Download `cpanel-nginx-cache-<version>.zip` from [Releases](https://github.com/drosendo/cpanel-nginx-cache/releases/latest).
2. **Plugins → Add New → Upload Plugin**.
3. Choose the zip → **Install Now** → **Activate**.

### Install from source

```bash
cd wp-content/plugins
git clone https://github.com/drosendo/cpanel-nginx-cache.git
wp plugin activate cpanel-nginx-cache
```

After activation a new menu appears at **Settings → cPanel NGINX Cache**.

> The zip unpacks to a single `cpanel-nginx-cache/` folder. If you unzip manually, make sure the plugin file sits at `wp-content/plugins/cpanel-nginx-cache/cpanel-nginx-cache.php`.

## 3. Create a cPanel API token

A token is better than a password: it can be revoked on its own, and it never has to be stored in WordPress.

1. Log in to cPanel.
2. Open **Security → Manage API Tokens**.
3. **Create** a token. Give it a name such as `wordpress-cache`.
4. Leave the expiry blank, or set a date you will remember.
5. Copy the token now — cPanel shows it once.

If your host hides API tokens, you can use the cPanel password instead; see [§10](#10-keeping-credentials-safe).

## 4. Enter the settings

Go to **Settings → cPanel NGINX Cache** and fill in:

| Field | Example | Notes |
|---|---|---|
| **cPanel URL** | `https://server.example.com:2083` | Must include the scheme and the cPanel port. `https://` is strongly preferred — a password sent over plain HTTP is readable on the network. |
| **cPanel username** | `myaccount` | The account name, not the email address. |
| **Authentication** | *API token* | Choose *API token* unless your host has tokens disabled. |
| **API token** | `ABCDEF…` | Paste the token from §3. |
| **Automatic purge** | on | Enables the trigger system. |
| **Queue delay** | `15s` | How long to wait before flushing, so a burst of edits becomes one API call. |

**Clear cache now** flushes immediately. **Test connection** checks the settings without purging.

## 5. Test the connection

Click **Test connection**. The result distinguishes between the failures you will actually hit:

| Result | Meaning |
|---|---|
| Success | Credentials and UAPI access are correct. Proceed. |
| `401` / *authentication failed* | Wrong username, wrong token, or the token was revoked. |
| `403` | The account lacks permission for the cache endpoint. |
| *cURL error 60 / certificate* | The cPanel hostname does not match its certificate. Use the exact hostname from cPanel, with `https://`. |
| *cURL error 28 / timed out* | The server cannot reach the cPanel port. Ask the host to allow outbound `2083`. |
| *Could not resolve host* | Typo in the URL. |

## 6. Turn on automatic purging

1. Tick **Automatic purge**.
2. Tick the events you want to react to (see the next section).
3. **Save changes**.
4. Confirm cron is running — the settings screen shows the next scheduled run. If it says *"no scheduled event"* while events are queued, see [§13](#13-troubleshooting).

## 7. Trigger reference

Triggers are grouped. Enabling a group does not enable its members — tick each event you need.

| Trigger | Group | Fires when |
|---|---|---|
| Post, page, product, and custom post type saves | content | Content is created or updated (`save_post`) |
| Post trash, delete, and restore actions | content | Content is trashed, deleted or restored |
| Publish, unpublish, and status transitions | content | Status moves between draft, pending, private and published |
| Categories, tags, and custom taxonomy changes | taxonomy | Terms are created, edited, deleted or assigned |
| Comment creates, edits, deletes, and moderation | taxonomy | Comments appear or their moderation state changes |
| Navigation menu updates | site | A menu is edited |
| Widget changes | site | `sidebars_widgets` changes |
| Settings changes | site | An option is added, updated or deleted |
| Plugin activation and deactivation | site | A plugin is activated or deactivated |
| Theme switch and Customizer saves | site | The theme changes or Customizer settings are saved |

**Recommended starting point:** *content*, *status transitions*, *menu updates* and *settings changes*. Add the rest only if your cached pages display comments, widgets or taxonomy listings.

Every trigger is additive — more triggers mean more purges, never stale pages.

## 8. Purging by hand

- **Settings → cPanel NGINX Cache → Clear cache now** — purges immediately and records the result.
- **Admin bar** — a purge link appears for administrators when the plugin is configured.
- **WP-CLI** — see the next section.

## 9. WP-CLI reference

```bash
wp cpanel-cache status            # configuration, queue depth, last purge result
wp cpanel-cache test              # validate credentials without purging
wp cpanel-cache purge             # purge now, print the UAPI response
wp cpanel-cache enable            # switch NGINX caching on for the account
wp cpanel-cache disable           # switch NGINX caching off for the account
wp cpanel-cache queue             # list queued events (trigger, reason, user, request URI)
wp cpanel-cache reset_queue       # unschedule cron and drop the pending queue
wp cpanel-cache reset_config      # reset the account's NGINX caching configuration
```

Useful for deploys:

```bash
# After a release, flush and confirm.
wp cpanel-cache purge && wp cpanel-cache status
```

`purge` exits non-zero when the request fails, so it is safe in a CI script with `set -e`.

## 10. Keeping credentials safe

The plugin supports three levels, best first.

**1 — Token in `wp-config.php` (recommended).** The token never touches the database, so dumps, backups and staging clones cannot leak it:

```php
define( 'WC_CPANEL_API_TOKEN', 'your-token-here' );
```

The settings screen then shows the token as *provided by wp-config.php* and hides the field.

**2 — Encrypted in the database.** Set a dedicated key:

```bash
php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
```

```php
define( 'WC_CPANEL_CACHE_KEY', 'the-base64-value' );
```

Without that constant the plugin generates `.wc-cache-key` **next to** the document root (not inside it), so a web-root file read or a database export never includes it. Encryption uses libsodium secretbox, falling back to AES-256-GCM.

**3 — Plain text.** If neither key is available, the value is stored as-is and the settings screen says so in plain language. Use this only on a server you fully trust.

Notes:

- WordPress runs the same PHP that would decrypt the secret, so encryption protects database dumps and clones — not a compromised server.
- Rotating the WordPress salts makes values encrypted with the derived key unreadable; the screen reports *"cannot decrypt"* and asks you to re-enter the credential.

## 11. Environments and staging

**The plugin will not purge unless the site is production.** That is deliberate: cPanel accounts commonly serve both staging and live from one account, and therefore one NGINX cache.

A site counts as production only when **all** of these hold:

1. `wp_get_environment_type()` is `production` (or the function is unavailable),
2. `WP_ENV` is undefined or `production`,
3. the hostname does not match `staging`, `stage`, `dev`, `test`, `local`, `localhost` or `sandbox`.

Typical results:

| Site | Purges? |
|---|---|
| `https://example.com` | yes |
| `https://staging.example.com` | no |
| `https://example.test` | no |
| `http://example.local` | no |

If a staging site genuinely has its own cache and you want it to purge, opt in explicitly:

```php
add_filter( 'wc_cpanel_cache_allow_non_production', '__return_true' );
```

or force the detection itself:

```php
add_filter( 'wc_is_production_environment', '__return_true' );
```

## 12. Health checks

**Settings → cPanel NGINX Cache** shows a diagnostics table:

- **Environment** — production or not (and therefore whether purging is allowed)
- **NGINX caching** — on, off or unknown
- **Secret source** — constant, encrypted, plain text, or unreadable
- **Queue** — pending count and the next scheduled run
- **Last purge** — when, by whom, and the UAPI response

Treat these as alarms:

| Symptom | Meaning |
|---|---|
| Queue grows, *Next run: none* | WP-Cron is not running. See §13. |
| *Not production* but you expected purges | Hostname or `wp_get_environment_type()` looks like staging. |
| *Secret: cannot decrypt* | The encryption key changed. Re-enter the credential. |

## 13. Troubleshooting

**The page still shows old content after a purge.**
The cPanel cache was flushed, but something else is caching: a CDN, a page cache plugin, or the browser. Purge those too. A hard reload (`Cmd/Ctrl + Shift + R`) rules out the browser.

**Nothing is written to the queue at all.**
Automatic purge is off, no triggers are ticked, or the site is not considered production (§11). Check `wp cpanel-cache status`.

**`DISABLE_WP_CRON` is set to `true`.**
The plugin's queue is drained by WP-Cron. If you disabled it, add a real cron job:

```bash
*/5 * * * * cd /path/to/wp && wp cron event run --due-now >/dev/null 2>&1
```

**Purges fire far too often.**
Untick broad triggers such as *Settings changes* — WordPress touches options constantly (transients, counters). Start with content-only triggers.

**`Test connection` fails but the credentials are obviously right.**
Port 2083 is often blocked outbound from shared hosting. Ask the host to allow it, or run the test from the server: `wp cpanel-cache test`.

**An update never appears in Plugins.**
Update detection reads the public GitHub releases feed. Check **Plugins** for a warning notice from the plugin; it names the failure. Then force a refresh at **Dashboard → Updates → Check again**.

## 14. Filters

| Filter | Arguments | Default | Purpose |
|---|---|---|---|
| `wc_is_production_environment` | `bool` | auto-detected | Override the production check |
| `wc_cpanel_cache_allow_non_production` | `bool` | `false` | Permit purging outside production |
| `wc_cpanel_cache_key_file` | `string` | `dirname(ABSPATH)/.wc-cache-key` | Location of the auto-generated key |
| `wc_cpanel_cache_spawn_cron` | `bool` | `true` | Stop the plugin spawning its own cron run |
| `wc_cpanel_cache_debug_log` | `bool` | `WP_DEBUG` | Log diagnostics when WP_DEBUG is off (`true`) or silence them (`false`) |

```php
// Keep the key outside the account home entirely.
add_filter( 'wc_cpanel_cache_key_file', function () {
    return '/etc/wc-cache/.key';
} );
```

## 15. Uninstall

- **Deactivate** — cancels scheduled events and clears the queue. **Settings are kept**, so reactivating restores your configuration.
- **Delete** — removes the settings, status history, queue and scheduled events.

The generated key file (`.wc-cache-key`) sits outside the plugin folder and is not deleted automatically; remove it manually if you are decommissioning the site.
