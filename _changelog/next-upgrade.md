# Upgrading to version %%VERSION%%

## Overview

Authentication now runs in the Svelte app under `/new/auth/*`. The legacy Blade
gateway (old `/login`, `/register`, `/handshake` pages) is disabled with this
upgrade. No identity-provider changes are required — the IdP callback stays on
the existing `/req/login`.

## Steps

### 1. Publish the usage policy

Registration now requires consent to a usage policy. If no `policy`-type
announcement is currently in effect, publish one:

```bash
php artisan announcement:publish
```

### 2. Switch to the SPA gateway

```dotenv
HAWKI_SPA_AUTH=true
```

Then refresh Laravel's configuration cache.

### 3. Sync the model configuration

The GWDG models now carry a `max_tokens` default, and `default_params.max_tokens` is honoured in all model lists. Run the model sync once so the database picks the new budgets up:

```bash
php artisan ai:config:sync
```

GWDG reasoning models such as `qwen3.8-27b` and `glm-5.3-flash` then answer completely instead of returning an empty answer. To change a budget for your instance, set `MODELS_GWDG_<MODEL>_PARAMS_MAX_TOKENS` before syncing.

## Notes

- Visitors with a still-open legacy tab during the switch may complete a
  half-old, half-new registration once; they will simply be asked to accept
  the policy again. Keep the switch-over window short.
- Optional: `APP_SECURITY_PASSKEY_AUTO_GENERATE=true` lets the browser
  generate registration passkeys (users get a downloadable backup code)
  instead of asking them to choose one.
