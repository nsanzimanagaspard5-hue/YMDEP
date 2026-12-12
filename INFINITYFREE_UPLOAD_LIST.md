# InfinityFree Upload List — Groq AI Migration

Use this as the deployment checklist. All paths are relative to the website root
(`htdocs` locally → the web root on InfinityFree).

---

## 1. Upload these files

| ✔ | File | Why it changed |
|---|---|---|
| ☐ | `.htaccess` | **New.** Blocks direct download of `YMDEP Paypack*.docx` and hidden/backup files. |
| ☐ | `config/ai.php` | Groq key lookup, model, URL, timeout, temperature and index limits. |
| ☐ | `config/config.php` | Groq aliases and the existing `YMDEP_AI_ENABLED` switch. |
| ☐ | `includes/ai/indexer.php` | **New.** RAG index, page/DB/document discovery, DOCX/PDF/TXT extraction, chunking, run logs, retrieval. |
| ☐ | `includes/ai/core.php` | Groq calls, error handling, prompt, citations, retrieval merge. |
| ☐ | `includes/ai/knowledge.php` | Approval/protection filters for live DB knowledge. |
| ☐ | `api/ai/chat.php` | Unified chat endpoint, CSRF, size limit, cooldown, safe errors. |
| ☐ | `api/ai.php` | Backward-compatible delegate to the unified endpoint. |
| ☐ | `api/ymdep_ai.php` | Backward-compatible delegate to the unified endpoint. |
| ☐ | `dashboard/admin/ai.php` | Groq settings, index controls, failed-source table, usage log. |
| ☐ | `assets/js/ai-assistant.js` | Safe source-link rendering for the floating assistant. |
| ☐ | `assets/js/ymdep-ai.js` | Embedded assistant integration update. |

### Folders represented by the list

```text
htdocs/
├── .htaccess                         ← NEW
├── assets/js/
│   ├── ai-assistant.js              ← changed
│   └── ymdep-ai.js                  ← changed
├── config/
│   ├── ai.php                        ← changed
│   └── config.php                    ← changed
├── includes/ai/
│   ├── indexer.php                  ← NEW
│   ├── core.php                     ← changed
│   └── knowledge.php                ← changed
├── api/
│   ├── ai.php                       ← changed
│   ├── ymdep_ai.php                 ← changed
│   └── ai/
│       └── chat.php                 ← changed
└── dashboard/admin/
    └── ai.php                       ← changed
```

Do **not** upload these folders wholesale. Upload only the files above, because
`config/secrets.php` and `config/database.local.php` must stay server-specific.

---

## 2. Database step (not a web-file upload)

Import this file through **InfinityFree hPanel → phpMyAdmin → Import**:

```text
database/migrations/010_groq_ai_knowledge.sql
```

The application can also create the tables at runtime, but the explicit import
is safer. It creates:

```text
ai_index_sources
ai_index_chunks
ai_index_runs
```

and adds `ai_settings.temperature` / widens the run-status column.

---

## 3. Do NOT upload these

| File / folder | Reason |
|---|---|
| `config/secrets.php` | Contains production SMTP/Brevo secrets and the Groq key. Edit the **server copy** or use an environment variable; do not overwrite it with the local copy. |
| `config/database.local.php` | Local-development database override only. |
| `uploads/` | Existing user content and media; not part of this change. |
| `database/ymdep.sql` | Existing full schema dump, not changed here; database already exists on production. |
| Local test scripts | Only in the local temp folder; not part of the website. |

Optional documentation only, not required for the site to run:

```text
GROQ_AI_MIGRATION_REPORT.md
.gitignore
```

`.gitignore` matters only if you deploy through Git; InfinityFree file uploads
do not need it.

---

## 4. Add the Groq key on the server

Choose one:

**A — InfinityFree environment variable (recommended)**

hPanel → PHP Settings → Environment Variables:

```text
GROQ_API_KEY=gsk_your_real_key_here
```

**B — server-side `config/secrets.php`**

Edit the file **on the server**, under:

```text
GROQ AI API KEY — PASTE YOUR KEY HERE
```

Uncomment and replace:

```php
define('YMDEP_SECRET_GROQ_API_KEY', 'PASTE_YOUR_GROQ_API_KEY_HERE');
```

The local placeholder is at line 130, but edit the server copy — do not upload
the local secrets file over it.

---

## 5. After upload

1. If the production root already has a `.htaccess`, **merge** the Paypack block from the new file instead of replacing the existing file.
2. Log in as administrator.
3. Open `/dashboard/admin/ai.php`.
4. Confirm “Groq API Key — Configured (hidden)”.
5. Run **Re-index Pages**, then **Re-index Published DB content**, then **Re-index DOCX / PDF / TXT**.
6. Check the failed-source table:
   - `YMDEP Paypack` → expected security-policy exclusion.
   - `YMDEP Schedule 2026-2027` → expected scanned-PDF exclusion.
7. Test the floating widget and embedded assistant.
8. Rotate the Paypack credentials, because the DOCX files were publicly reachable before the new `.htaccess` block.
