<?php
/**
 * config/paypack-config.example.php — TEMPLATE (do NOT put real secrets here)
 * ─────────────────────────────────────────────────────────────────────────
 * YMDEP Donation System — Paypack configuration template.
 *
 * To go live:
 *   1) Copy this file to  config/paypack-config.php
 *   2) Open  config/paypack-config.php  in a text editor.
 *   3) Paste your Paypack Application credentials into the two fields below:
 *          PAYPACK_CLIENT_ID     = (Paypack → Dashboard → Applications → Application/Client ID)
 *          PAYPACK_CLIENT_SECRET = (Paypack → Dashboard → Applications → Application/Client Secret)
 *   4) Save and upload. No other code change is required.
 *
 * SECURITY: keep this file server-side only. Never paste these values
 * into JavaScript, HTML, the browser console or public documents.
 *
 * The commented-out line at the bottom is how to pre-seed the values from
 * the project's own "YMDEP Paypack.docx" (kept commented so they are
 * never committed to source control). Un-comment only in the private file.
 */
if (!defined('APP_URL')) { require_once __DIR__ . '/../includes/helpers.php'; }

// ── Paypack API base (current official)
define('PAYPACK_BASE_URL', 'https://payments.paypack.rw/api');

// ── Paypack Application credentials (REQUIRED — from your Paypack dashboard) ──
define('PAYPACK_CLIENT_ID',     'PUT_YOUR_PAYPACK_APPLICATION_ID_HERE');
define('PAYPACK_CLIENT_SECRET', 'PUT_YOUR_PAYPACK_APPLICATION_SECRET_HERE');

// ── Webhook mode: MUST match the webhook mode registered in your Paypack
// │  dashboard (typically 'production' when the site is live, 'development' when
// │  testing against the dev sandbox). Sent as the 'X-Webhook-Mode' header on
// │  every Cash-In request so Paypack delivers events to the matching webhook.
// ─────────────────────────────────────────────────────────────────────────
define('PAYPACK_WEBHOOK_MODE', 'production');

// ── Optional shared webhook secret.
// │  If you add a shared secret when registering/updating the webhook URL in your
// │  Paypack dashboard, enter it here; the webhook endpoint will then require it
// │  in the 'X-Webhook-Secret' header. Leave '' if no secret is configured.
// ─────────────────────────────────────────────────────────────────────────
define('PAYPACK_WEBHOOK_SECRET', '');

// ── Provider label + currency (stored per donation row) ──
define('PAYPACK_PROVIDER', 'PAYPACK_MTN');
define('PAYPACK_CURRENCY', 'RWF');

// ── Amount limits (RWF). Paypack requires a minimum of 100 RWF per Cash-In. ──
//     The generous cap only guards against accidental fat-finger amounts.
define('PAYPACK_MIN_AMOUNT', 100);
define('PAYPACK_MAX_AMOUNT', 1000000);

// ── HTTP timeouts (seconds) ──
define('PAYPACK_AUTH_TIMEOUT', 15);
define('PAYPACK_CASHIN_TIMEOUT', 30);

// ── Token cache (stored server-side in the settings table) ──
define('PAYPACK_TOKEN_CACHE_KEY', 'paypack_auth_cache');
define('PAYPACK_TOKEN_TTL_SECONDS', 3300); // ~55min (Paypack tokens ~1h)

/*
 * PRE-SEED (optional — used only in the private config/paypack-config.php file):
 * When you have your Application ID + Application Secret, paste them into the
 * PAYPACK_CLIENT_ID / PAYPACK_CLIENT_SECRET lines above and delete this block.
 */