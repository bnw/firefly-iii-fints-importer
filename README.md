# Firefly III FinTS Importer

Import bank transactions from FinTS/HBCI banks into [Firefly III](https://firefly-iii.org).

Modernized fork of [bnw/firefly-iii-fints-importer](https://github.com/bnw/firefly-iii-fints-importer)
with a dark UI, PHP 8.5+ compatibility (no more `create_sid()`/`curl_close()` deprecation
warnings), and a modern dependency stack.

## What's modernized

| Area | Change |
|---|---|
| **PHP** | 8.5-compatible runtime; `StrictSessionHandler` avoids the `create_sid()` deprecation chain |
| **Dependencies** | `nemiah/php-fints ^4.2.0` (fixes `curl_close()`), `symfony/http-foundation ^8.1`, PHP `>=8.3` |
| **UI** | Complete dark theme rewrite of all Twig templates (cards, step indicator, transaction rows, alerts) |
| **Templates** | Fixed calls to non-existent `getDate()`/`getApplicantName()`, undefined vars, broken WebSocket progress |
| **Config editor** | JSON editor with real-time validation, pretty-print on save, path-traversal guards |
| **Docker** | PHP 8.5 + Apache, healthcheck on `/health`, composer layer caching |

## Quick start

```bash
# 1. Clone
git clone https://github.com/hermesagentemails/firefly-iii-fints-importer.git
cd firefly-iii-fints-importer

# 2. Optional: tweak environment
cp .env.example .env

# 3. Build & run
docker compose up -d --build

# 4. Open
open http://localhost:8080
```

Your configurations live in `data/configurations/*.json` (created via the web UI) and
are mounted into the container, so they persist across rebuilds.

### Without Docker

Requires PHP 8.5+ with `curl`, `mbstring`, `xml`, `dom`, `zip`, `bcmath`, `intl`.

```bash
composer install
php -S 0.0.0.0:8080 app/index.php
```

## Configuration

Each bank account gets its own JSON configuration in `data/configurations/`:

```json
{
  "bank_url": "https://hbci11.fiducia.de/cgi-bin/hbciservlet",
  "bank_code": "51091500",
  "bank_username": "your-username",
  "bank_password": "your-password",
  "bank_2fa": "900",
  "firefly_url": "http://firefly:8080",
  "firefly_access_token": "ey...",
  "skip_transaction_review": "false",
  "description_regex_match": "",
  "description_regex_replace": "",
  "force_mt940": false,
  "choose_account_automation": {
    "bank_account_iban": "DE02120300000000202051",
    "firefly_account_id": "1",
    "from": "now - 7 days",
    "to": "now"
  }
}
```

Fields:
- `bank_url` — your bank's FinTS/HBCI endpoint
- `bank_code` — BLZ (Bankleitzahl)
- `bank_2fa` — TAN mode (`900` = TAN app, `944` = PIN/TAN, `25` = SMS-TAN, `NoPsd2TanMode` = classic HBCI)
- `bank_2fa_device` — optional TAN device name (chosen in the UI if omitted)
- `firefly_url` + `firefly_access_token` — your Firefly III instance and a personal access token
- `skip_transaction_review` — import directly without the review step
- `description_regex_match` / `description_regex_replace` — optional PCRE cleanup of descriptions
- `force_mt940` — force MT940 statement format (banks without CAMT XML support)
- `choose_account_automation` — pre-fill the account/date-range step (or automate fully with `?automate=true`)

> ⚠️ `data/configurations/` contains bank credentials. Keep it out of version control.

## Step indicator

The UI shows a 5-step pipeline: **Setup → Bank → Account → Review → Import**.
Each step maps to a `Step` class in `app/`, and the active step is highlighted.

## Development

```bash
composer install
php -S 0.0.0.0:8080 app/index.php
```

The `package.json` / Vite tooling is legacy from an earlier front-end experiment and is
not needed to run the PHP app.

## License

MIT — see [LICENSE](LICENSE).
