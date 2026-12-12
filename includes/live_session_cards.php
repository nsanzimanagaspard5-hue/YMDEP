<?php
/**
 * includes/live_session_cards.php — PUBLISHED LIVE SESSIONS UNDER A PROGRAM
 * ────────────────────────────────────────────────────────────────────────────
 * A small, reusable partial used by the EXISTING program pages
 * (pages/programs/*.php). It does not replace or restructure those pages: it
 * renders one additional, clearly-labelled section that lists the published
 * live sessions belonging to a YMDEP program.
 *
 * USAGE (from a program page, after the header is included):
 *     $liveSessionPillar = 'digital_literacy';
 *     include __DIR__ . '/../../includes/live_session_cards.php';
 *
 * Each card shows: session title, short description, date, start time, end
 * time, status, session leader and program, plus the [VIEW] and
 * [JOIN SESSION] buttons.
 *
 * The [JOIN SESSION] button is rendered for everyone; join.php itself decides,
 * server-side, whether this particular visitor may enter right now (signed in,
 * session published, inside the attendance window). An anonymous visitor is
 * simply routed into the existing YMDEP login flow — there is no second login
 * system and no second session system anywhere in this code.
 */
if (!defined('APP_URL')) {
    require_once __DIR__ . '/helpers.php';
}

$liveSessionPillar = $liveSessionPillar ?? '';
$liveSessionTitle  = $liveSessionTitle  ?? 'Live Sessions';
$liveSessionLimit  = isset($liveSessionLimit) ? (int)$liveSessionLimit : 6;

$liveCards = liveSessionsForPillar((string)$liveSessionPillar, $liveSessionLimit);
?>

<section class="section section-alt">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">Live Learning</span>
      <h2 class="section-title"><?= e($liveSessionTitle) ?></h2>
      <p class="section-sub mx-auto">
        Join a YEI live session in <?= e(pillarLabel((string)$liveSessionPillar)) ?>.
        Every member of YEI is welcome.
      </p>
    </div>

    <?php if ($liveCards): ?>
      <div class="row g-4">
        <?php foreach ($liveCards as $ls):
          $lsId   = (int)$ls['id'];
          $lsUid  = liveSessionUidOf($ls);
          $lsLive   = liveSessionEffectiveStatus($ls);
          $lsWin    = liveSessionWindow($ls);
          $lsJoin   = liveSessionJoinCheck($ls);
          $lsLeader = trim(((string)($ls['creator_first'] ?? '')) . ' ' . ((string)($ls['creator_last'] ?? '')));
          if ($lsLeader === '') $lsLeader = 'YEI facilitator';
        ?>
          <div class="col-md-6 col-lg-4">
            <div class="resource-card h-100 d-flex flex-column">

              <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                <span class="badge badge-<?= $ls['pillar'] === 'mental_health' ? 'mental' : ($ls['pillar'] === 'financial_literacy' ? 'financial' : 'digital') ?>">
                  <?= e(pillarLabel((string)$ls['pillar'])) ?>
                </span>
                <span class="badge <?= liveSessionStatusBadge($lsLive) ?> text-capitalize"><?= e($lsLive) ?></span>
              </div>

              <span class="badge bg-light text-dark text-uppercase mb-2 align-self-start"><?= e($lsUid) ?></span>

              <h5 class="fw-700"><?= e((string)$ls['title']) ?></h5>

              <p class="text-gray small">
                <?= e(mb_strimwidth(trim(strip_tags((string)($ls['description'] ?? ''))), 0, 120, '…')) ?>
              </p>

              <div class="small text-gray mb-3">
                <div><i class="fa fa-calendar-day me-1"></i><?= e(formatDate((string)$ls['session_date'])) ?></div>
                <div>
                  <i class="fa fa-clock me-1"></i>
                  <?= e(substr((string)$ls['start_time'], 0, 5)) ?> &ndash;
                  <?= e(substr((string)$ls['end_time'], 0, 5)) ?> (CAT)
                </div>
                <div><i class="fa fa-chalkboard-user me-1"></i><?= e($lsLeader) ?></div>
              </div>

              <?php if (!$lsJoin['ok'] && $lsLive !== 'cancelled'): ?>
                <div class="small text-gray mb-2">
                  <i class="fa fa-clock-rotate-left me-1"></i><?= e($lsJoin['message']) ?>
                </div>
              <?php endif; ?>

              <div class="d-flex gap-2 mt-auto">
                <a href="<?= APP_URL ?>/modules/sessions/view.php?id=<?= $lsId ?>"
                   class="btn btn-sm btn-outline-dark flex-grow-1">
                  <i class="fa fa-eye me-1"></i>View
                </a>
                <a href="<?= APP_URL ?>/modules/sessions/join.php?session=<?= $lsId ?>"
                   class="btn btn-sm btn-navy flex-grow-1">
                  <i class="fa fa-video me-1"></i>Join session
                </a>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <div class="text-center py-4">
        <p class="text-gray mb-2">
          No live sessions are published for this program yet.
        </p>
        <p class="text-gray small mb-0">
          <a href="<?= APP_URL ?>/auth/register.php">Create a free YEI account</a>
          to be notified as soon as one is scheduled.
        </p>
      </div>
    <?php endif; ?>
  </div>
</section>
