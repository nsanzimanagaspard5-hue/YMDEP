<?php
/**
 * pages/social.php — Public Social Growth Platform page
 */
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/social.php';
startSecureSession();

$pageTitle       = 'Social — Grow Your Digital Presence';
$pageDescription = 'Discover YEI community members, explore their work, and grow your own digital presence.';
$pagePillar      = '';

ensureSocialSchema();

// Search / filter params
$q         = mb_substr(sanitize($_GET['q']         ?? ''), 0, 120);
$platform  = sanitize($_GET['platform']  ?? '');
$expertise = mb_substr(sanitize($_GET['expertise'] ?? ''), 0, 120);
$page      = max(1, (int)($_GET['page'] ?? 1));

if (!array_key_exists($platform, socialPlatforms())) $platform = '';

// Rate-limit search requests
$searchBlocked = false;
if ($q !== '' || $platform !== '' || $expertise !== '') {
    if (!socialSearchAllowed()) $searchBlocked = true;
}

$result = $searchBlocked
    ? ['cards' => [], 'total' => 0, 'page' => 1, 'total_pages' => 1]
    : socialCardsQuery($q, $platform, $expertise, $page);

// Approved testimonials
$testimonials = [];
try {
    $stmt = db()->prepare(
        'SELECT st.*, sp.photo FROM social_testimonials st
         LEFT JOIN social_profiles sp ON sp.id = st.profile_id
         WHERE st.status = "approved" AND st.consent_public = 1
         ORDER BY st.moderated_at DESC LIMIT 6'
    );
    $stmt->execute();
    $testimonials = $stmt->fetchAll();
} catch (Throwable $e) {}

$platforms = socialPlatforms();

// Verified quotations for the hero rotator
$quotes = [
    ['Your personal brand is what people say about you when you\'re not in the room.', 'Jeff Bezos'],
    ['The richest people in the world look for and build networks; everyone else looks for work.', 'Robert Kiyosaki'],
    ['It\'s not what you know, it\'s who you know — and who knows you.', 'YEI Community'],
    ['In the digital age, your online presence is your first impression.', 'YEI Digital Literacy Program'],
    ['Share your knowledge. It is a way to achieve immortality.', 'Dalai Lama XIV'],
    ['Opportunities don\'t happen. You create them.', 'Chris Grosser'],
];
?>
<?php include __DIR__ . '/../includes/header.php'; ?>

<!-- ═══════════ HERO ═══════════ -->
<section style="background:linear-gradient(135deg,#1F3864 0%,#2E75B6 60%,#1a5276 100%);padding:72px 0 56px;overflow:hidden;">
  <div class="container">
    <div class="row align-items-center g-4">
      <div class="col-lg-7">
        <!-- Animated platform icons -->
        <div class="d-flex flex-wrap gap-3 mb-4" id="socialIconsRow" aria-hidden="true">
          <?php foreach ($platforms as $key => [$name,$icon,$color]): ?>
            <div class="social-hero-icon" style="--ic:<?= $color ?>;" title="<?= e($name) ?>">
              <i class="fab <?= $icon ?>"></i>
            </div>
          <?php endforeach; ?>
        </div>

        <h1 class="fw-800 text-white mb-3" style="font-size:clamp(1.8rem,4vw,2.8rem);line-height:1.2;">
          Grow Your Digital Presence<br>
          <span style="color:#f0c040;">with the YEI Community</span>
        </h1>

        <!-- Rotating quote -->
        <div id="quoteBox" class="mb-4" style="min-height:72px;">
          <blockquote class="text-white mb-0" style="font-size:1.05rem;font-style:italic;opacity:.92;">
            "<span id="quoteText"><?= e($quotes[0][0]) ?></span>"
          </blockquote>
          <cite class="text-white-50 small">— <span id="quoteAuthor"><?= e($quotes[0][1]) ?></span></cite>
        </div>

        <p class="text-white-50 mb-4" style="max-width:540px;">
          A consistent, professional online presence helps you showcase skills, build networks,
          discover opportunities, and connect with mentors — responsibly and authentically.
        </p>

        <?php if (isLoggedIn()): ?>
          <a href="<?= APP_URL ?>/modules/social/manage.php" class="btn btn-gold btn-lg me-2">
            <i class="fa fa-plus me-2"></i>Manage My Socials
          </a>
        <?php else: ?>
          <a href="<?= APP_URL ?>/auth/login.php?redirect=<?= urlencode(APP_URL . '/modules/social/manage.php') ?>"
             class="btn btn-gold btn-lg me-2">
            <i class="fa fa-share-nodes me-2"></i>Add Your Social Media to Grow Online
          </a>
        <?php endif; ?>
        <a href="#community" class="btn btn-outline-light btn-lg">
          <i class="fa fa-users me-2"></i>Browse Community
        </a>
      </div>
      <div class="col-lg-5 d-none d-lg-block text-center" aria-hidden="true">
        <div class="social-globe-wrap">
          <i class="fa fa-globe" style="font-size:9rem;color:rgba(255,255,255,.08);"></i>
          <div class="social-orbit" style="--delay:0s;"><i class="fab fa-youtube" style="color:#FF0000;"></i></div>
          <div class="social-orbit" style="--delay:.8s;"><i class="fab fa-instagram" style="color:#E1306C;"></i></div>
          <div class="social-orbit" style="--delay:1.6s;"><i class="fab fa-linkedin" style="color:#0A66C2;"></i></div>
          <div class="social-orbit" style="--delay:2.4s;"><i class="fab fa-tiktok" style="color:#fff;"></i></div>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- ═══════════ MOTIVATION ═══════════ -->
<section class="section section-alt">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">Why Digital Presence Matters</span>
      <h2 class="section-title">Build Your Digital Identity Responsibly</h2>
      <p class="text-gray mx-auto" style="max-width:640px;">
        A thoughtful online presence opens doors — but authenticity, privacy awareness and
        respectful communication are the foundation of lasting digital success.
      </p>
    </div>
    <div class="row g-4">
      <?php foreach ([
        ['fa-briefcase','Showcase Your Skills','Share projects, portfolios and practical achievements with potential employers and collaborators.'],
        ['fa-people-arrows','Build Professional Networks','Connect with mentors, peers and industry professionals who can support your growth.'],
        ['fa-lightbulb','Share Knowledge','Teach what you know. Sharing expertise builds credibility and helps others learn.'],
        ['fa-magnifying-glass-dollar','Discover Opportunities','Visible profiles attract scholarships, internships, freelance work and entrepreneurship openings.'],
        ['fa-shield-halved','Stay Safe Online','Protect your privacy, verify information, and communicate respectfully across all platforms.'],
        ['fa-seedling','Grow a Portfolio','Document your YEI journey and turn learning into a professional story others can see.'],
      ] as [$icon,$title,$desc]): ?>
        <div class="col-md-6 col-lg-4">
          <div class="feature-card h-100">
            <div class="f-icon digital-bg"><i class="fa <?= $icon ?>"></i></div>
            <h5><?= $title ?></h5>
            <p class="text-gray mb-0 small"><?= $desc ?></p>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- ═══════════ MISSION & VISION ═══════════ -->
<section class="section">
  <div class="container">
    <div class="row g-4 align-items-stretch">
      <div class="col-md-6">
        <div class="card border-0 h-100" style="background:linear-gradient(135deg,#1F3864,#2E75B6);border-radius:16px;">
          <div class="card-body p-4 text-white">
            <div class="mb-3"><i class="fa fa-bullseye fa-2x" style="color:#f0c040;"></i></div>
            <h4 class="fw-700 mb-3">Our Mission</h4>
            <p class="mb-0" style="opacity:.92;">
              To empower YEI beneficiaries to showcase their skills, share meaningful work,
              connect with opportunities, and grow responsible digital identities through an
              inclusive community platform.
            </p>
          </div>
        </div>
      </div>
      <div class="col-md-6">
        <div class="card border-0 h-100" style="background:linear-gradient(135deg,#2E8B57,#27ae60);border-radius:16px;">
          <div class="card-body p-4 text-white">
            <div class="mb-3"><i class="fa fa-eye fa-2x" style="color:#f0c040;"></i></div>
            <h4 class="fw-700 mb-3">Our Vision</h4>
            <p class="mb-0" style="opacity:.92;">
              To build a connected community of digitally empowered young people whose ideas,
              skills, creativity, and achievements can reach wider audiences and create positive
              social and economic opportunities.
            </p>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- ═══════════ COMMUNITY CARDS ═══════════ -->
<section class="section section-alt" id="community">
  <div class="container">
    <div class="text-center mb-4">
      <span class="kicker center">Community</span>
      <h2 class="section-title">Meet Our Community</h2>
    </div>

    <!-- Search bar -->
    <form method="get" action="<?= APP_URL ?>/pages/social.php" class="mb-4">
      <div class="row g-2 justify-content-center">
        <div class="col-12 col-md-4">
          <input class="form-control" type="search" name="q" value="<?= e($q) ?>"
                 placeholder="Search by name, skill or content title...">
        </div>
        <div class="col-6 col-md-2">
          <select class="form-select" name="platform">
            <option value="">All Platforms</option>
            <?php foreach ($platforms as $key => [$name]): ?>
              <option value="<?= $key ?>" <?= $platform === $key ? 'selected' : '' ?>><?= e($name) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="col-6 col-md-3">
          <input class="form-control" type="text" name="expertise" value="<?= e($expertise) ?>"
                 placeholder="Expertise / interest...">
        </div>
        <div class="col-auto">
          <button class="btn btn-navy" type="submit"><i class="fa fa-search me-1"></i>Search</button>
          <?php if ($q || $platform || $expertise): ?>
            <a href="<?= APP_URL ?>/pages/social.php" class="btn btn-outline-secondary ms-1">Clear</a>
          <?php endif; ?>
        </div>
      </div>
    </form>

    <?php if ($searchBlocked): ?>
      <div class="alert alert-warning text-center">
        <i class="fa fa-shield-halved me-2"></i>
        Too many search requests. Please wait a moment before searching again.
      </div>
    <?php elseif ($result['cards']): ?>
      <p class="text-gray small mb-3">
        Showing <?= count($result['cards']) ?> of <?= number_format($result['total']) ?> community member<?= $result['total'] !== 1 ? 's' : '' ?>.
      </p>
      <div class="row g-4">
        <?php foreach ($result['cards'] as $card): ?>
          <div class="col-md-6 col-lg-4">
            <div class="card card-shadow border-0 h-100">
              <div class="card-body d-flex flex-column">
                <!-- Profile header -->
                <div class="d-flex align-items-center gap-3 mb-3">
                  <?php $profilePhotoUrl = uploadedMediaUrl($card['photo'] ?? null, 'social'); ?>
                  <?php if ($profilePhotoUrl !== ''): ?>
                    <img src="<?= e($profilePhotoUrl) ?>"
                         alt="<?= e($card['display_name']) ?>"
                         class="rounded-circle" style="width:52px;height:52px;object-fit:cover;flex-shrink:0;">
                  <?php else: ?>
                    <div class="rounded-circle d-flex align-items-center justify-content-center"
                         style="width:52px;height:52px;background:var(--navy);color:#fff;font-size:1.3rem;flex-shrink:0;">
                      <?= mb_strtoupper(mb_substr($card['display_name'], 0, 1)) ?>
                    </div>
                  <?php endif; ?>
                  <div>
                    <div class="fw-700"><?= e($card['display_name']) ?></div>
                    <?php if ($card['expertise']): ?>
                      <div class="small text-gray"><?= e($card['expertise']) ?></div>
                    <?php endif; ?>
                  </div>
                </div>

                <?php if ($card['introduction']): ?>
                  <p class="small text-gray mb-3"><?= e(mb_strimwidth($card['introduction'], 0, 120, '…')) ?></p>
                <?php endif; ?>

                <!-- Social links -->
                <?php if ($card['links']): ?>
                  <div class="social-links mt-auto">
                    <?php foreach (array_slice($card['links'], 0, 3) as $link):
                      [$pName,$pIcon,$pColor,$pCta] = socialPlatformMeta($link['platform']);
                      $safeUrl  = safeExternalUrl($link['url']);
                      if (!$safeUrl) continue;
                      $thumbUrl = uploadedMediaUrl($link['thumbnail'] ?? null, 'social');
                    ?>
                      <div class="social-link-row">
                        <?php if ($thumbUrl !== ''): ?>
                          <a href="<?= e($safeUrl) ?>" target="_blank" rel="noopener noreferrer"
                             class="social-link-thumb" aria-hidden="true" tabindex="-1">
                            <img src="<?= e($thumbUrl) ?>" alt="" loading="lazy">
                          </a>
                        <?php else: ?>
                          <span class="social-link-thumb social-link-thumb-fallback"
                                style="background:<?= $pColor ?>14;color:<?= $pColor ?>;">
                            <i class="fab <?= $pIcon ?>"></i>
                          </span>
                        <?php endif; ?>
                        <div class="social-link-main">
                          <div class="social-link-platform" style="color:<?= $pColor ?>;">
                            <i class="fab <?= $pIcon ?>"></i> <?= e($pName) ?>
                          </div>
                          <a href="<?= e($safeUrl) ?>" target="_blank" rel="noopener noreferrer"
                             class="social-link-title"><?= e($link['title'] ?: $pName) ?></a>
                          <?php if (!empty($link['description'])): ?>
                            <div class="social-link-desc" title="<?= e((string)$link['description']) ?>">
                              <?= e(mb_strimwidth((string)$link['description'], 0, 100, '…')) ?>
                            </div>
                          <?php endif; ?>
                        </div>
                        <a href="<?= e($safeUrl) ?>" target="_blank" rel="noopener noreferrer"
                           class="btn btn-sm social-link-cta" style="background:<?= $pColor ?>;color:#fff;">
                          <?= e($link['cta_label'] ?: $pCta) ?>
                        </a>
                      </div>
                    <?php endforeach; ?>
                    <?php if (count($card['links']) > 3): ?>
                      <div class="small text-muted text-center">+<?= count($card['links']) - 3 ?> more link<?= count($card['links']) - 3 > 1 ? 's' : '' ?></div>
                    <?php endif; ?>
                  </div>
                <?php else: ?>
                  <div class="mt-auto small text-muted fst-italic">No social links added yet.</div>
                <?php endif; ?>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>

      <!-- Pagination -->
      <?php if ($result['total_pages'] > 1): ?>
        <nav class="mt-4" aria-label="Social page navigation">
          <ul class="pagination justify-content-center">
            <?php for ($p = 1; $p <= $result['total_pages']; $p++): ?>
              <li class="page-item <?= $p === $result['page'] ? 'active' : '' ?>">
                <a class="page-link" href="?<?= http_build_query(array_merge($_GET, ['page' => $p])) ?>"><?= $p ?></a>
              </li>
            <?php endfor; ?>
          </ul>
        </nav>
      <?php endif; ?>

    <?php else: ?>
      <div class="text-center py-5">
        <i class="fa fa-users-slash fa-3x text-muted mb-3"></i>
        <h5>No community profiles found</h5>
        <p class="text-gray">
          <?= ($q || $platform || $expertise) ? 'Try different search terms.' : 'Be the first to add your social media and grow online!' ?>
        </p>
        <?php if (isLoggedIn()): ?>
          <a href="<?= APP_URL ?>/modules/social/manage.php" class="btn btn-navy">
            <i class="fa fa-plus me-2"></i>Add My Socials
          </a>
        <?php else: ?>
          <a href="<?= APP_URL ?>/auth/register.php" class="btn btn-navy">
            <i class="fa fa-user-plus me-2"></i>Join YEI
          </a>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<!-- ═══════════ TESTIMONIALS ═══════════ -->
<section class="section">
  <div class="container">
    <div class="text-center mb-5">
      <span class="kicker center">Community Voices</span>
      <h2 class="section-title">What Our Community Says</h2>
    </div>
    <?php if ($testimonials): ?>
      <div class="row g-4">
        <?php foreach ($testimonials as $t): ?>
          <div class="col-md-6 col-lg-4">
            <div class="card border-0 card-shadow h-100">
              <div class="card-body">
                <div class="mb-3" style="color:#f0c040;">
                  <?php for ($s = 0; $s < 5; $s++): ?><i class="fa fa-star"></i><?php endfor; ?>
                </div>
                <p class="text-gray mb-3">"<?= e(mb_strimwidth($t['content'], 0, 200, '…')) ?>"</p>
                <div class="d-flex align-items-center gap-2">
                  <?php if ($t['photo'] && ($tPhotoUrl = uploadedMediaUrl($t['photo'], 'social')) !== ''): ?>
                    <img src="<?= e($tPhotoUrl) ?>"
                         class="rounded-circle" style="width:36px;height:36px;object-fit:cover;" alt="">
                  <?php else: ?>
                    <div class="rounded-circle d-flex align-items-center justify-content-center"
                         style="width:36px;height:36px;background:var(--navy);color:#fff;font-size:.9rem;flex-shrink:0;">
                      <?= mb_strtoupper(mb_substr($t['display_name'], 0, 1)) ?>
                    </div>
                  <?php endif; ?>
                  <div>
                    <div class="fw-600 small"><?= e($t['display_name']) ?></div>
                    <div class="text-muted" style="font-size:.75rem;"><?= formatDate($t['created_at']) ?></div>
                  </div>
                </div>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php else: ?>
      <div class="text-center py-4">
        <i class="fa fa-comment-dots fa-3x text-muted mb-3"></i>
        <p class="text-gray">No testimonials yet. Share your YEI experience through Manage Socials!</p>
      </div>
    <?php endif; ?>
  </div>
</section>

<!-- ═══════════ CTA ═══════════ -->
<section class="section section-alt">
  <div class="container">
    <div class="cta-band text-center">
      <h2>Add Your Social Media to Grow Online</h2>
      <p class="mx-auto mb-4" style="max-width:520px;">
        Join the YEI community, share your work, and let the world discover your skills and achievements.
      </p>
      <?php if (isLoggedIn()): ?>
        <a href="<?= APP_URL ?>/modules/social/manage.php" class="btn btn-gold btn-lg">
          <i class="fa fa-share-nodes me-2"></i>Manage My Socials
        </a>
      <?php else: ?>
        <a href="<?= APP_URL ?>/auth/login.php?redirect=<?= urlencode(APP_URL . '/modules/social/manage.php') ?>"
           class="btn btn-gold btn-lg me-2">
          <i class="fa fa-right-to-bracket me-2"></i>Log In to Add Your Socials
        </a>
        <a href="<?= APP_URL ?>/auth/register.php" class="btn btn-outline-light btn-lg">
          <i class="fa fa-user-plus me-2"></i>Join Free
        </a>
      <?php endif; ?>
    </div>
  </div>
</section>

<style>
.social-hero-icon {
    width:44px;height:44px;border-radius:12px;
    background:rgba(255,255,255,.12);
    display:flex;align-items:center;justify-content:center;
    font-size:1.3rem;color:var(--ic,#fff);
    animation:socialPop .6s ease both;
    transition:transform .2s;
}
.social-hero-icon:hover{transform:scale(1.15);}
@keyframes socialPop{from{opacity:0;transform:scale(.6)}to{opacity:1;transform:scale(1)}}
.social-globe-wrap{position:relative;display:inline-block;width:220px;height:220px;}
.social-orbit{
    position:absolute;top:50%;left:50%;
    width:180px;height:180px;margin:-90px 0 0 -90px;
    animation:orbit 8s linear infinite;
    animation-delay:var(--delay,0s);
}
.social-orbit i{position:absolute;top:-14px;left:50%;transform:translateX(-50%);font-size:1.6rem;}
@keyframes orbit{from{transform:rotate(0deg)}to{transform:rotate(360deg)}}
.social-links{display:flex;flex-direction:column;gap:.65rem;}
.social-link-row{display:flex;align-items:center;gap:.7rem;border:1px solid var(--border,#e5e7eb);
  border-radius:.6rem;padding:.5rem;background:#fbfcfe;min-width:0;}
.social-link-thumb{width:48px;height:48px;border-radius:.45rem;overflow:hidden;flex:0 0 48px;
  display:flex;align-items:center;justify-content:center;background:#eef1f6;text-decoration:none;}
.social-link-thumb img{width:100%;height:100%;object-fit:cover;display:block;}
.social-link-thumb-fallback{font-size:1.2rem;}
.social-link-main{flex:1 1 auto;min-width:0;}
.social-link-platform{font-size:.68rem;text-transform:uppercase;letter-spacing:.04em;font-weight:700;}
.social-link-title{display:block;font-size:.86rem;font-weight:600;color:var(--navy,#1F3864);
  text-decoration:none;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.social-link-title:hover{text-decoration:underline;}
.social-link-desc{font-size:.75rem;color:#6b7280;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.social-link-cta{flex:0 0 auto;font-size:.72rem;padding:.25rem .55rem;border:0;}
@media(max-width:420px){.social-link-cta{display:none;}}
@media(prefers-reduced-motion:reduce){
    .social-hero-icon,.social-orbit{animation:none;}
}
</style>

<script>
(function(){
    var quotes = <?= json_encode($quotes) ?>;
    var i = 0;
    var tEl = document.getElementById('quoteText');
    var aEl = document.getElementById('quoteAuthor');
    if (!tEl || !aEl) return;
    setInterval(function(){
        i = (i + 1) % quotes.length;
        tEl.style.opacity = '0';
        aEl.style.opacity = '0';
        setTimeout(function(){
            tEl.textContent = quotes[i][0];
            aEl.textContent = quotes[i][1];
            tEl.style.opacity = '1';
            aEl.style.opacity = '1';
        }, 400);
    }, 6000);
    tEl.style.transition = aEl.style.transition = 'opacity .4s';
})();
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
