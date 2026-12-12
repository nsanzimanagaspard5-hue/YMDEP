<?php
/**
 * dashboard/admin/ai.php — Administrator Groq AI Configuration, Usage Monitor
 * and Knowledge Index Manager.
 *
 * The Groq API key is never displayed, echoed or returned by this page.
 */
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/ai/core.php';
startSecureSession();
requireLogin();

if (!isAdmin()) {
    http_response_code(403);
    include __DIR__ . '/../../includes/403.php';
    exit;
}

$u = currentUser();
$dashTitle = 'AI Assistant Settings';
ensureYeiAiSchema();
yeiAiEnsureIndexSchema();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $action = (string)($_POST['action'] ?? 'save');

    if ($action === 'run_index') {
        $type = strtolower(trim((string)($_POST['index_type'] ?? 'all')));
        if (!in_array($type, ['all', 'pages', 'documents', 'database'], true)) {
            $type = 'all';
        }
        @set_time_limit(180);
        $result = yeiAiIndexRun([$type], (int)$u['id']);
        logActivity('ai_index_run', 'Knowledge index run (' . $type . '): ' . (string)($result['message'] ?? ''), (int)$u['id']);
        if (!empty($result['ok'])) {
            $stats = $result['stats'] ?? [];
            if (!empty($stats['failed'])) {
                flash('error', (string)$result['message'] . ' Open the failed-documents table below for details.');
            } else {
                flash('success', (string)$result['message']);
            }
        } else {
            flash('error', (string)($result['message'] ?? 'The knowledge index could not be updated.'));
        }
        redirect(APP_URL . '/dashboard/admin/ai.php');
    }

    if ($action === 'clear_index') {
        $type = strtolower(trim((string)($_POST['index_type'] ?? 'all')));
        if (!in_array($type, ['all', 'pages', 'documents', 'database'], true)) {
            $type = 'all';
        }
        $removed = yeiAiIndexClear($type);
        logActivity('ai_index_clear', 'Cleared ' . $removed . ' indexed sources (' . $type . ')', (int)$u['id']);
        flash('success', 'Removed ' . number_format($removed) . ' indexed source(s). Re-index to rebuild them.');
        redirect(APP_URL . '/dashboard/admin/ai.php');
    }

    /* ── Save runtime settings ── */
    $aiEnabled        = isset($_POST['ai_enabled']) ? 1 : 0;
    $modelChoice      = trim((string)($_POST['model_choice'] ?? ''));
    $customModel      = trim((string)($_POST['custom_model'] ?? ''));
    $model            = ($modelChoice === '__custom__' && $customModel !== '') ? $customModel : $modelChoice;
    $model            = yeiAiNormalizeModel($model);

    $maxOutputTokens  = max(100, min(4096, (int)($_POST['max_output_tokens'] ?? AI_DEFAULT_MAX_OUTPUT_TOKENS)));
    $temperature      = max(0.0, min(1.0, (float)($_POST['temperature'] ?? AI_DEFAULT_TEMPERATURE)));
    $maxHistoryTurns  = max(1, min(20, (int)($_POST['max_history_turns'] ?? AI_DEFAULT_HISTORY_TURNS)));
    $rateLimitPerHour = max(1, min(500, (int)($_POST['rate_limit_per_hour'] ?? AI_DEFAULT_RATE_PER_HOUR)));
    $maxInputChars    = max(100, min(4000, (int)($_POST['max_input_chars'] ?? AI_DEFAULT_MAX_INPUT_CHARS)));
    $welcomeMessage   = trim((string)($_POST['welcome_message'] ?? ''));

    try {
        $stmt = db()->prepare(
            "INSERT INTO `ai_settings`
                (`id`, `ai_enabled`, `model`, `max_output_tokens`, `temperature`, `max_history_turns`, `rate_limit_per_hour`, `max_input_chars`, `welcome_message`, `updated_by`)
             VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                `ai_enabled` = VALUES(`ai_enabled`),
                `model` = VALUES(`model`),
                `max_output_tokens` = VALUES(`max_output_tokens`),
                `temperature` = VALUES(`temperature`),
                `max_history_turns` = VALUES(`max_history_turns`),
                `rate_limit_per_hour` = VALUES(`rate_limit_per_hour`),
                `max_input_chars` = VALUES(`max_input_chars`),
                `welcome_message` = VALUES(`welcome_message`),
                `updated_by` = VALUES(`updated_by`)"
        );
        $stmt->execute([
            $aiEnabled, $model, $maxOutputTokens, $temperature, $maxHistoryTurns,
            $rateLimitPerHour, $maxInputChars, $welcomeMessage, (int)$u['id'],
        ]);
        logActivity('ai_settings_updated', 'Updated Groq AI settings (model: ' . $model . ', enabled: ' . $aiEnabled . ')', (int)$u['id']);
        flash('success', 'Groq AI settings saved successfully.');
    } catch (Throwable $e) {
        error_log('AI settings save error: ' . $e->getMessage());
        flash('error', 'Could not save AI settings. Please verify database permissions.');
    }
    redirect(APP_URL . '/dashboard/admin/ai.php');
}

$settings      = yeiAiGetSettings();
$gatewayReady  = yeiAiKeyConfigured();
$curlAvailable = function_exists('curl_init');
$index         = yeiAiIndexStatus();

$usageStats = ['total_24h' => 0, 'total_30d' => 0, 'tokens_30d' => 0, 'errors_24h' => 0, 'rate_24h' => 0];
$recentLogs = [];
try {
    $pdo = db();
    $usageStats['total_24h']  = (int)$pdo->query("SELECT COUNT(*) FROM `ai_usage` WHERE `created_at` > (NOW() - INTERVAL 24 HOUR)")->fetchColumn();
    $usageStats['errors_24h'] = (int)$pdo->query("SELECT COUNT(*) FROM `ai_usage` WHERE `status` != 'ok' AND `created_at` > (NOW() - INTERVAL 24 HOUR)")->fetchColumn();
    $usageStats['rate_24h']   = (int)$pdo->query("SELECT COUNT(*) FROM `ai_usage` WHERE `status` IN ('rate_limited','quota_exhausted') AND `created_at` > (NOW() - INTERVAL 24 HOUR)")->fetchColumn();
    $usageStats['total_30d']  = (int)$pdo->query("SELECT COUNT(*) FROM `ai_usage` WHERE `created_at` > (NOW() - INTERVAL 30 DAY)")->fetchColumn();
    $usageStats['tokens_30d'] = (int)$pdo->query("SELECT COALESCE(SUM(`tokens_estimate`), 0) FROM `ai_usage` WHERE `created_at` > (NOW() - INTERVAL 30 DAY)")->fetchColumn();
    $recentLogs = $pdo->query("SELECT `user_id`, `model`, `input_tokens`, `output_tokens`, `tokens_estimate`, `status`, `created_at` FROM `ai_usage` ORDER BY `id` DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
}

$knownModels = [
    'openai/gpt-oss-20b'       => 'openai/gpt-oss-20b (Fast, low-cost — recommended)',
    'openai/gpt-oss-120b'      => 'openai/gpt-oss-120b (Higher quality)',
    'llama-3.3-70b-versatile'  => 'llama-3.3-70b-versatile (Balanced)',
    'llama-3.1-8b-instant'     => 'llama-3.1-8b-instant (Fastest)',
];
$isCustomModel = !array_key_exists($settings['model'], $knownModels);
$lastRun = is_array($index['last_run'] ?? null) ? $index['last_run'] : null;
?>
<?php include __DIR__ . '/../../includes/dash_header.php'; ?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <div>
    <h4 class="fw-bold text-navy mb-1"><i class="fa fa-robot me-2 text-primary"></i>YEI AI Assistant Configuration</h4>
    <p class="text-muted mb-0 small">Groq API · server-side key · public website and document knowledge index.</p>
  </div>
  <a href="<?= APP_URL ?>/dashboard/ymdep-ai.php" class="btn btn-outline-primary btn-sm">
    <i class="fa fa-comments me-1"></i> Open YEI AI Chat
  </a>
</div>

<div class="row g-3 mb-4">
  <div class="col-md-3 col-6">
    <div class="card card-shadow border-0 h-100"><div class="card-body">
      <div class="small text-muted">Requests (24h)</div>
      <div class="h4 fw-bold text-navy mb-0"><?= number_format($usageStats['total_24h']) ?></div>
    </div></div>
  </div>
  <div class="col-md-3 col-6">
    <div class="card card-shadow border-0 h-100"><div class="card-body">
      <div class="small text-muted">Requests (30d)</div>
      <div class="h4 fw-bold text-navy mb-0"><?= number_format($usageStats['total_30d']) ?></div>
    </div></div>
  </div>
  <div class="col-md-3 col-6">
    <div class="card card-shadow border-0 h-100"><div class="card-body">
      <div class="small text-muted">Tokens Logged (30d)</div>
      <div class="h4 fw-bold text-success mb-0"><?= number_format($usageStats['tokens_30d']) ?></div>
    </div></div>
  </div>
  <div class="col-md-3 col-6">
    <div class="card card-shadow border-0 h-100"><div class="card-body">
      <div class="small text-muted">Errors / Rate Limits (24h)</div>
      <div class="h4 fw-bold <?= $usageStats['errors_24h'] > 0 ? 'text-danger' : 'text-navy' ?> mb-0">
        <?= number_format($usageStats['errors_24h']) ?> <span class="small text-muted fw-normal">(<?= (int)$usageStats['rate_24h'] ?> limit)</span>
      </div>
    </div></div>
  </div>
</div>

<div class="row g-4">
  <div class="col-lg-7">
    <div class="card card-shadow border-0">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-700 text-navy mb-0"><i class="fa fa-sliders me-2"></i>Groq Runtime Controls</h6>
      </div>
      <div class="card-body">
        <form method="POST">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="save">

          <div class="mb-3 p-3 rounded border bg-light">
            <div class="form-check form-switch">
              <input class="form-check-input" type="checkbox" name="ai_enabled" id="ai_enabled" value="1" <?= !empty($settings['ai_enabled']) ? 'checked' : '' ?>>
              <label class="form-check-label fw-bold text-navy" for="ai_enabled">Enable YEI AI Assistant site-wide</label>
            </div>
            <div class="form-text">Turn off temporarily without editing server configuration files.</div>
          </div>

          <div class="row g-3">
            <div class="col-md-6">
              <label class="form-label small fw-bold" for="model_choice">Groq Model</label>
              <select class="form-select" id="model_choice" name="model_choice" onchange="document.getElementById('custom_model_wrap').style.display = (this.value === '__custom__' ? 'block' : 'none');">
                <?php foreach ($knownModels as $mVal => $mLabel): ?>
                  <option value="<?= e($mVal) ?>" <?= (!$isCustomModel && $settings['model'] === $mVal) ? 'selected' : '' ?>><?= e($mLabel) ?></option>
                <?php endforeach; ?>
                <option value="__custom__" <?= $isCustomModel ? 'selected' : '' ?>>Custom Groq model ID…</option>
              </select>
            </div>
            <div class="col-md-6" id="custom_model_wrap" style="display:<?= $isCustomModel ? 'block' : 'none' ?>;">
              <label class="form-label small fw-bold" for="custom_model">Custom Model ID</label>
              <input type="text" class="form-control" id="custom_model" name="custom_model" value="<?= e($isCustomModel ? $settings['model'] : '') ?>" placeholder="openai/gpt-oss-20b">
            </div>

            <div class="col-md-6">
              <label class="form-label small fw-bold" for="max_output_tokens">Max Output Tokens (100–4096)</label>
              <input type="number" class="form-control" id="max_output_tokens" name="max_output_tokens" min="100" max="4096" value="<?= (int)$settings['max_output_tokens'] ?>">
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-bold" for="temperature">Temperature (0.00–1.00)</label>
              <input type="number" class="form-control" id="temperature" name="temperature" min="0" max="1" step="0.05" value="<?= e(number_format((float)$settings['temperature'], 2, '.', '')) ?>">
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-bold" for="max_history_turns">Conversation History Turns (1–20)</label>
              <input type="number" class="form-control" id="max_history_turns" name="max_history_turns" min="1" max="20" value="<?= (int)$settings['max_history_turns'] ?>">
            </div>

            <div class="col-md-6">
              <label class="form-label small fw-bold" for="rate_limit_per_hour">Hourly Request Limit per User/Session</label>
              <input type="number" class="form-control" id="rate_limit_per_hour" name="rate_limit_per_hour" min="1" max="500" value="<?= (int)$settings['rate_limit_per_hour'] ?>">
            </div>
            <div class="col-md-6">
              <label class="form-label small fw-bold" for="max_input_chars">Max Question Length (chars)</label>
              <input type="number" class="form-control" id="max_input_chars" name="max_input_chars" min="100" max="4000" value="<?= (int)$settings['max_input_chars'] ?>">
            </div>

            <div class="col-12">
              <label class="form-label small fw-bold" for="welcome_message">Assistant Welcome Message</label>
              <textarea class="form-control" id="welcome_message" name="welcome_message" rows="3"><?= e($settings['welcome_message']) ?></textarea>
            </div>
          </div>

          <button type="submit" class="btn btn-navy mt-3"><i class="fa fa-save me-1"></i> Save AI Settings</button>
        </form>
      </div>
    </div>
  </div>

  <div class="col-lg-5">
    <div class="card card-shadow border-0 mb-4">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-700 text-navy mb-0"><i class="fa fa-shield-halved me-2"></i>Groq Provider Status</h6>
      </div>
      <div class="card-body small">
        <div class="d-flex justify-content-between py-2 border-bottom">
          <span>Groq API Key (<code>config/secrets.php</code>)</span>
          <span class="badge <?= $gatewayReady ? 'bg-success' : 'bg-danger' ?>">
            <?= $gatewayReady ? 'Configured (hidden)' : 'Not configured' ?>
          </span>
        </div>
        <div class="d-flex justify-content-between py-2 border-bottom">
          <span>PHP cURL Extension</span>
          <span class="badge <?= $curlAvailable ? 'bg-success' : 'bg-warning text-dark' ?>">
            <?= $curlAvailable ? 'Enabled' : 'Stream fallback' ?>
          </span>
        </div>
        <div class="d-flex justify-content-between py-2 border-bottom">
          <span>Active AI Provider</span>
          <code>Groq</code>
        </div>
        <div class="d-flex justify-content-between py-2 border-bottom">
          <span>Endpoint</span>
          <code class="text-end" style="word-break:break-all;"><?= e(GROQ_API_URL) ?></code>
        </div>
        <div class="d-flex justify-content-between py-2 border-bottom">
          <span>Active Model</span>
          <code class="text-end" style="word-break:break-all;"><?= e($settings['model']) ?></code>
        </div>
        <div class="d-flex justify-content-between py-2 border-bottom">
          <span>Timeout</span>
          <span class="fw-bold text-navy"><?= (int)AI_DEFAULT_TIMEOUT ?> seconds</span>
        </div>
        <div class="alert alert-light border mt-3 mb-0">
          <strong>Key safety:</strong> the Groq key is read by <code>config/ai.php</code> from <code>config/secrets.php</code>
          (or the <code>GROQ_API_KEY</code> environment variable). It is never rendered in HTML, JavaScript or API responses.
          See the deployment notes for the exact line to edit.
        </div>
      </div>
    </div>

    <div class="card card-shadow border-0">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-700 text-navy mb-0"><i class="fa fa-clock-rotate-left me-2"></i>Recent Usage Log</h6>
      </div>
      <div class="card-body pt-0">
        <?php if ($recentLogs): ?>
          <div class="table-responsive">
            <table class="table table-sm small mb-0">
              <thead><tr><th>Time</th><th>Model</th><th>Tokens</th><th>Status</th></tr></thead>
              <tbody>
                <?php foreach ($recentLogs as $lg): ?>
                  <tr>
                    <td><?= e((string)$lg['created_at']) ?></td>
                    <td><code><?= e((string)$lg['model']) ?></code></td>
                    <td><?= number_format((int)$lg['tokens_estimate']) ?></td>
                    <td><span class="badge bg-<?= $lg['status'] === 'ok' ? 'success' : 'warning text-dark' ?>"><?= e((string)$lg['status']) ?></span></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php else: ?>
          <p class="text-muted small mb-0">No AI usage records recorded yet.</p>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<div class="card card-shadow border-0 mt-4">
  <div class="card-header bg-white border-0 pt-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
    <div>
      <h6 class="fw-700 text-navy mb-0"><i class="fa fa-database me-2"></i>Website &amp; Document Knowledge Index</h6>
      <div class="small text-muted mt-1">Indexes public pages, published database content, and public DOCX / PDF / TXT documents.</div>
    </div>
    <div class="d-flex flex-wrap gap-2">
      <form method="POST" class="d-inline" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Indexing…';">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="run_index">
        <input type="hidden" name="index_type" value="all">
        <button type="submit" class="btn btn-navy btn-sm"><i class="fa fa-rotate me-1"></i> Re-index everything</button>
      </form>
    </div>
  </div>
  <div class="card-body">
    <div class="row g-3 mb-4">
      <div class="col-md-3 col-6">
        <div class="border rounded p-3 h-100">
          <div class="small text-muted">Indexed sources</div>
          <div class="h4 fw-bold text-navy mb-0"><?= number_format((int)$index['sources']) ?></div>
        </div>
      </div>
      <div class="col-md-3 col-6">
        <div class="border rounded p-3 h-100">
          <div class="small text-muted">Searchable chunks</div>
          <div class="h4 fw-bold text-navy mb-0"><?= number_format((int)$index['chunks']) ?></div>
        </div>
      </div>
      <div class="col-md-3 col-6">
        <div class="border rounded p-3 h-100">
          <div class="small text-muted">Failed sources</div>
          <div class="h4 fw-bold <?= (int)$index['failed'] > 0 ? 'text-danger' : 'text-success' ?> mb-0"><?= number_format((int)$index['failed']) ?></div>
        </div>
      </div>
      <div class="col-md-3 col-6">
        <div class="border rounded p-3 h-100">
          <div class="small text-muted">Last successful index</div>
          <div class="small fw-bold text-navy mb-0"><?= $index['last_indexed'] ? e((string)$index['last_indexed']) : 'Never' ?></div>
        </div>
      </div>
    </div>

    <?php if ($lastRun): ?>
      <div class="alert alert-light border small">
        <strong>Last run:</strong> <?= e((string)($lastRun['status'] ?? '')) ?>
        · <?= e((string)($lastRun['message'] ?? '')) ?>
        · started <?= e((string)($lastRun['started_at'] ?? '')) ?>
        <?= !empty($lastRun['finished_at']) ? ' · finished ' . e((string)$lastRun['finished_at']) : '' ?>
      </div>
    <?php endif; ?>

    <div class="d-flex flex-wrap gap-2 mb-4">
      <?php foreach ([
          'pages'     => ['Pages', 'fa-file-lines'],
          'documents' => ['DOCX / PDF / TXT', 'fa-file-word'],
          'database'  => ['Published DB content', 'fa-table'],
      ] as $type => [$label, $icon]): ?>
        <form method="POST" class="d-inline" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Indexing…';">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="run_index">
          <input type="hidden" name="index_type" value="<?= e($type) ?>">
          <button type="submit" class="btn btn-outline-primary btn-sm"><i class="fa <?= e($icon) ?> me-1"></i> Re-index <?= e($label) ?></button>
        </form>
      <?php endforeach; ?>
      <form method="POST" class="d-inline" onsubmit="return confirm('Remove all indexed pages and documents? The assistant will lose YEI website/document knowledge until you re-index.');">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="clear_index">
        <input type="hidden" name="index_type" value="all">
        <button type="submit" class="btn btn-outline-danger btn-sm"><i class="fa fa-trash me-1"></i> Clear index</button>
      </form>
    </div>

    <div class="table-responsive mb-4">
      <table class="table table-sm align-middle">
        <thead><tr><th>Source type</th><th class="text-end">Indexed</th><th class="text-end">Failed</th><th class="text-end">Total</th></tr></thead>
        <tbody>
          <?php if (!empty($index['by_type'])): ?>
            <?php foreach ($index['by_type'] as $type => $counts): ?>
              <tr>
                <td><code><?= e((string)$type) ?></code></td>
                <td class="text-end text-success fw-bold"><?= number_format((int)$counts['indexed']) ?></td>
                <td class="text-end <?= (int)$counts['failed'] > 0 ? 'text-danger fw-bold' : 'text-muted' ?>"><?= number_format((int)$counts['failed']) ?></td>
                <td class="text-end"><?= number_format((int)$counts['total']) ?></td>
              </tr>
            <?php endforeach; ?>
          <?php else: ?>
            <tr><td colspan="4" class="text-muted small">Nothing indexed yet. Click “Re-index everything” after adding the Groq key.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <h6 class="fw-bold text-navy mb-2">Failed documents / pages</h6>
    <?php if (!empty($index['failed_sources'])): ?>
      <div class="table-responsive">
        <table class="table table-sm small align-middle">
          <thead><tr><th>Title</th><th>Type</th><th>Error</th><th>Last attempt</th></tr></thead>
          <tbody>
            <?php foreach ($index['failed_sources'] as $failed): ?>
              <tr>
                <td>
                  <div class="fw-semibold"><?= e((string)$failed['title']) ?></div>
                  <?php if (!empty($failed['file_path'])): ?><div class="text-muted"><code><?= e((string)$failed['file_path']) ?></code></div><?php endif; ?>
                </td>
                <td><code><?= e((string)$failed['source_type']) ?></code></td>
                <td class="text-danger"><?= e((string)$failed['error_message']) ?></td>
                <td class="text-muted"><?= e((string)$failed['updated_at']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php else: ?>
      <p class="text-muted small mb-0">No failed sources. Documents that are corrupt, scanned, unsupported or inaccessible will appear here after indexing.</p>
    <?php endif; ?>

    <div class="alert alert-light border small mt-3 mb-0">
      <strong>How this works:</strong> indexing runs only from this administrator page — visitors cannot trigger it. Unchanged pages and documents are
      hashed and skipped automatically; changed files are re-extracted. If your host times out on “Re-index everything”, run the Pages, Documents and
      Database buttons one at a time.
    </div>
  </div>
</div>

<?php include __DIR__ . '/../../includes/dash_footer.php'; ?>
