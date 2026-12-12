<?php
/**
 * includes/ai/knowledge.php
 * YMDEP AI — knowledge-base retrieval engine (RAG-lite).
 *
 * Retrieves relevant passages from the YMDEP database (resources,
 * articles/blog posts, opportunities, sessions, departments, admin
 * knowledge entries) plus the official, already-published program
 * content that appears on the website. It is a genuine keyword
 * retrieval layer — the LLM / answer composer combines the top hits
 * with the user question to produce source-aware answers.
 */

if (!defined('APP_FULL_NAME')) {
    require_once __DIR__ . '/../../includes/helpers.php';
}

/* ── Official program / pillar / module content (as published on the site) ── */
function ymdep_ai_static_programs(): array {
    $programs = [];

    $programs[] = [
        'type' => 'program',
        'title' => 'Digital Literacy Program (Pillar 1)',
        'pillar' => 'digital_literacy',
        'url' => pageUrl('pages/programs/digital-literacy.php'),
        'content' => "Digital Literacy Program by YEI: Equip yourself with the skills to thrive in the digital economy — " .
            "from applying digital literacy in daily life to unlocking online opportunities, creating content and using AI for personal and professional growth. " .
            "Supported by UR-CE Computer Science students. Modules: " .
            "1) Applying Digital Literacy and Online Safety in Daily Life — use digital technologies confidently and responsibly, protect your identity, avoid scams and stay secure online. " .
            "2) Effective Use of AI and Digital Literacy for Personal and Professional Development — use modern AI tools to learn faster, work smarter and create more. " .
            "3) Unlocking Youth Online Opportunities — freelancing, remote jobs and online opportunities; find clients, build a portfolio and earn online from Rwanda. " .
            "4) Digital Content Creation — create useful digital content from writing, design, video and social media. " .
            "5) Online Productivity — master practical digital tools: task management, collaboration platforms, cloud storage and professional communication tools.",
    ];
    $programs[] = [
        'type' => 'program',
        'title' => 'Mental Health Literacy Program (Pillar 2)',
        'pillar' => 'mental_health',
        'url' => pageUrl('pages/programs/mental-health.php'),
        'content' => "Mental Health Literacy Program by YEI: Develop psychological coping skills, emotional well-being and mental health literacy so you can thrive under pressure, support others and lead with confidence. " .
            "Supported by UR-CE Educational Psychology students and professional psychologists. Modules: " .
            "1) Mental Health Awareness — understand what mental health means and recognize signs of challenges. " .
            "2) Self-Efficacy and Mindset Growth — build belief in your abilities and a growth mindset. " .
            "3) Motivation and Goal Setting — set meaningful goals and stay motivated. " .
            "4) Abnormal Behaviors and Their Prevention — recognize abnormal patterns and practical prevention. " .
            "5) Study Skills and Time Management — effective study techniques and stress-reducing time management. " .
            "6) Self-Regulation and Stress Management — manage emotions and handle stress. " .
            "7) Socio-Emotional Intelligence — understand, manage and express emotions in social situations. " .
            "8) Metacognition and Cognitive Dissonance — think about your own thinking and make clearer decisions. " .
            "9) Building a Peer-Supporting System — support networks where young people help each other. " .
            "10) Conducting Mental Health Awareness Campaigns — lead awareness campaigns to reduce stigma.",
    ];
    $programs[] = [
        'type' => 'program',
        'title' => 'Financial Literacy Program (Pillar 3)',
        'pillar' => 'financial_literacy',
        'url' => pageUrl('pages/programs/financial-literacy.php'),
        'content' => "Financial Literacy Program by YEI: Build smart money habits — personal budgeting, financial discipline, savings groups, national programs and project-based opportunities. " .
            "Supported by UR-CE Mathematics and Economics students and financial experts. Modules: " .
            "1) Personal Budgeting Skills — plan income and expenses; the Three-Jar Method (Save · Spend · Give). " .
            "2) Financial Discipline Habits — consistent small actions: saving regularly, avoiding unnecessary debt, tracking spending. " .
            "3) Youth Savings Groups — how youth savings groups and cooperatives create a safe space for collective saving and shared opportunities. " .
            "4) Introduction to National Programs Like Ejo Heza — Rwanda's national savings and social protection programs. " .
            "5) Unlocking Youth Opportunities Through Creating Different Projects — turn financial skills into income-generating projects and social ventures. " .
            "Upcoming advanced topics: Stock Market and Bonds Investment, Buying Shares, Real Estate Investment, Digital Finance (Forex & Cryptocurrency Awareness), Starting and Growing Your Own Company.",
    ];
    $programs[] = [
        'type' => 'program',
        'title' => 'Youth in Action (Pillar 4)',
        'pillar' => 'general',
        'url' => pageUrl('pages/programs/youth-in-action.php'),
        'content' => "Youth in Action — YEI's fourth pillar empowering young people to identify opportunities, design projects, build solutions and create community impact across Rwanda. " .
            "Young people are not only learning — they are taking action, creating solutions and building a better Rwanda. " .
            "It connects participants with scholarships, fellowships, grants, competitions, internships and community works.",
    ];

    return $programs;
}

/* ── Small text utilities ── */
function ymdep_ai_normalize(string $s): string {
    $s = mb_strtolower($s, 'UTF-8');
    $s = str_replace(['’', '‘', '“', '”', '–', '—'], ["'", "'", '"', '"', '-', '-'], $s);
    $s = preg_replace('/[^a-z0-9\s]/u', ' ', $s) ?? $s;
    return trim(preg_replace('/\s+/u', ' ', $s));
}

function ymdep_ai_tokenize(string $s): array {
    return array_values(array_filter(array_unique(explode(' ', ymdep_ai_normalize($s))), fn($t) => strlen($t) >= 3));
}

/**
 * Cached column lookup used to respect approval/protection flags on older
 * installations where those columns may not exist yet.
 */
function ymdep_ai_db_columns(string $table): array {
    static $cache = [];
    if (isset($cache[$table])) {
        return $cache[$table];
    }
    $cache[$table] = [];
    try {
        foreach (db()->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC) as $col) {
            $cache[$table][strtolower((string)($col['Field'] ?? ''))] = true;
        }
    } catch (Throwable $e) {
        // Table unavailable on this installation.
    }
    return $cache[$table];
}

/* Word → importance weight (topic words weigh more than filler). */
function ymdep_ai_word_weight(string $w): int {
    $stop = ['what','which','when','where','why','how','the','and','for','with','that','this','from','your','you','are','tell','me','about','can','should','learn','learning','want','know','there','their','help','please','some','any','will','who','whose','has','have','does','did','not','they','them','all','but','our','out','into','than','then','very','just','also'];
    if (in_array($w, $stop, true)) return 1;
    return 2;
}

/* Simple term-overlap score on title (weight tw) and body (weight bw). */
function ymdep_ai_score(string $q, string $title, string $body): int {
    $tokens = ymdep_ai_tokenize($q);
    if (!$tokens) return 0;
    $titleN = ymdep_ai_normalize($title);
    $bodyN  = ymdep_ai_normalize($body);
    $score  = 0;
    // Phrase bonus: full normalized query inside title/body
    $qn = ymdep_ai_normalize($q);
    if ($qn !== '' && mb_strlen($qn) > 6) {
        if (mb_strpos($titleN, $qn) !== false) $score += 30;
        if (mb_strpos($bodyN,  $qn) !== false) $score += 12;
    }
    foreach ($tokens as $t) {
        $w = ymdep_ai_word_weight($t);
        if (mb_strpos($titleN, $t) !== false) $score += $w * 5;
        if (mb_strpos($bodyN,  $t) !== false) $score += $w;
    }
    return $score;
}

function ymdep_ai_rank_filter(array $results, int $max, string $q = ''): array {
    // Focus on a named program/pillar when the question explicitly mentions one
    // (drops unrelated program entries, but keeps cross-pillar resources/articles).
    $pillar = $q !== '' ? ymdep_ai_detect_pillar($q) : '';
    if ($pillar !== '' && $pillar !== 'general') {
        $hasPillarProgram = false;
        foreach ($results as $r) {
            if (($r['type'] ?? '') === 'program' && ($r['pillar'] ?? '') === $pillar) { $hasPillarProgram = true; break; }
        }
        if ($hasPillarProgram) {
            $results = array_values(array_filter($results, function ($r) use ($pillar) {
                if (($r['type'] ?? '') === 'program') return ($r['pillar'] ?? '') === $pillar;
                return true;
            }));
        }
    }

    usort($results, fn($a, $b) => $b['score'] <=> $a['score']);
    $top = $results[0]['score'] ?? 0;
    if ($top <= 0) return [];
    $filtered = [];
    foreach ($results as $r) {
        if (($r['score'] ?? 0) >= max(6, (int)round($top * 0.5))) $filtered[] = $r;
    }
    return array_slice($filtered ?: $results, 0, $max);
}

/**
 * Detect an explicitly-named YMDEP pillar/program in the question so
 * answers can be focused on the right program instead of listing all.
 */
function ymdep_ai_detect_pillar(string $q): string {
    $n = ymdep_ai_normalize($q);
    if (mb_strpos($n, 'mental health') !== false || mb_strpos($n, 'mental health literacy') !== false || mb_strpos($n, 'stress') !== false || mb_strpos($n, 'anxiety') !== false || mb_strpos($n, 'wellbeing') !== false || mb_strpos($n, 'emotional intelligence') !== false) return 'mental_health';
    if (mb_strpos($n, 'financial literacy') !== false || mb_strpos($n, 'budget') !== false || mb_strpos($n, 'saving') !== false || mb_strpos($n, 'money') !== false || mb_strpos($n, 'ejo heza') !== false || mb_strpos($n, 'invest') !== false) return 'financial_literacy';
    if (mb_strpos($n, 'digital literacy') !== false || mb_strpos($n, 'digital') !== false || mb_strpos($n, 'programming') !== false || mb_strpos($n, 'coding') !== false || mb_strpos($n, 'computer') !== false || mb_strpos($n, 'online') !== false) return 'digital_literacy';
    if (mb_strpos($n, 'youth in action') !== false || mb_strpos($n, 'community work') !== false) return 'general';
    return '';
}

/**
 * Search the whole YMDEP knowledge base and return ranked passages.
 * Each item: ['type','title','pillar','url','snippet','content','score']
 */
function ymdep_ai_search_knowledge(string $q, int $max = AI_KNOWLEDGE_MAX_RESULTS): array {
    $results = [];
    $push = function (array $item) use (&$results): void {
        if (($item['score'] ?? 0) > 0) $results[] = $item;
    };

    // 1) Static program / pillar / module content (already published on site).
    //    This always works — even if the database is temporarily unreachable.
    foreach (ymdep_ai_static_programs() as $p) {
        $sc = ymdep_ai_score($q, $p['title'], $p['content']);
        if ($sc > 0) {
            $results[] = [
                'type' => 'program', 'title' => $p['title'], 'pillar' => $p['pillar'] ?? 'general',
                'url' => $p['url'], 'snippet' => mb_substr(strip_tags($p['content']), 0, 220),
                'content' => $p['content'], 'score' => $sc,
            ];
        }
    }

    $pdo = null;
    try { $pdo = db(); } catch (Throwable $e) { $pdo = null; }
    if ($pdo === null) {
        return ymdep_ai_rank_filter($results, $max, $q);
    }

    // 2) Resources (public + approved + not protected)
    try {
        $rCols = ymdep_ai_db_columns('resources');
        $rWhere = ['is_public = 1'];
        if (isset($rCols['approval_status'])) {
            $rWhere[] = "(approval_status = 'approved' OR approval_status IS NULL)";
        }
        if (isset($rCols['is_protected'])) {
            $rWhere[] = '(is_protected = 0 OR is_protected IS NULL)';
        }
        $stmt = $pdo->query("SELECT id,title,description,pillar,resource_type,created_at FROM resources WHERE " . implode(' AND ', $rWhere));
        foreach ($stmt->fetchAll() as $r) {
            $sc = ymdep_ai_score($q, $r['title'], (string)$r['description']);
            $push([
                'type' => 'resource', 'title' => $r['title'], 'pillar' => $r['pillar'],
                'url' => pageUrl('pages/resources.php?q=' . urlencode($r['title'])),
                'snippet' => mb_substr(strip_tags((string)$r['description']), 0, 220),
                'content' => 'Resource (' . strtoupper($r['resource_type']) . '): ' . $r['title'] . ($r['description'] ? ' — ' . $r['description'] : ''),
                'score' => $sc,
            ]);
        }
    } catch (Throwable $e) {}

    // 3) Blog posts / articles (published + approved)
    try {
        $bCols = ymdep_ai_db_columns('blog_posts');
        $bWhere = ["status = 'published'"];
        if (isset($bCols['approval_status'])) {
            $bWhere[] = "(approval_status = 'approved' OR approval_status IS NULL)";
        }
        $stmt = $pdo->query("SELECT id,title,excerpt,content,pillar,slug,published_at FROM blog_posts WHERE " . implode(' AND ', $bWhere));
        foreach ($stmt->fetchAll() as $b) {
            $sc = ymdep_ai_score($q, $b['title'], (string)$b['excerpt'] . ' ' . mb_substr((string)$b['content'], 0, 1200));
            $push([
                'type' => 'article', 'title' => $b['title'], 'pillar' => $b['pillar'],
                'url' => pageUrl('pages/blog/index.php?slug=' . urlencode($b['slug'])),
                'snippet' => mb_substr(strip_tags((string)($b['excerpt'] ?: $b['content'])), 0, 220),
                'content' => 'Article: ' . $b['title'] . '. ' . mb_substr(strip_tags((string)$b['content']), 0, 900),
                'date' => $b['published_at'], 'score' => $sc,
            ]);
        }
    } catch (Throwable $e) {}

    // 4) Opportunities (published)
    try {
        $stmt = $pdo->query("SELECT id,title,organization,category,description,eligibility,benefits,requirements,deadline,application_link FROM opportunities WHERE is_published = 1");
        foreach ($stmt->fetchAll() as $o) {
            $text = $o['title'] . ' ' . $o['organization'] . ' ' . $o['category'] . ' ' . (string)$o['description'] . ' ' . (string)$o['eligibility'];
            $sc = ymdep_ai_score($q, $o['title'] . ' ' . $o['organization'] . ' ' . $o['category'], $text);
            $push([
                'type' => 'opportunity', 'title' => $o['title'], 'pillar' => 'general',
                'url' => pageUrl('pages/opportunity-detail.php?id=' . (int)$o['id']),
                'snippet' => ($o['organization'] ? $o['organization'] . ' · ' : '') .
                    ($o['category'] ? $o['category'] . ' · ' : '') .
                    ($o['deadline'] ? 'Deadline ' . $o['deadline'] : '') .
                    ($o['description'] ? ' | ' . mb_substr(strip_tags($o['description']), 0, 180) : ''),
                'content' => 'Opportunity: ' . $o['title'] . ' (' . $o['category'] . ') by ' . $o['organization'] .
                    ($o['deadline'] ? ', deadline ' . $o['deadline'] : '') .
                    '. ' . $o['description'] .
                    ($o['eligibility'] ? ' Eligibility: ' . $o['eligibility'] : '') .
                    ($o['application_link'] ? ' Apply: ' . $o['application_link'] : ''),
                'date' => $o['deadline'], 'opportunity' => $o, 'score' => $sc,
            ]);
        }
    } catch (Throwable $e) {}

    // 5) Sessions (published only)
    try {
        $stmt = $pdo->query("SELECT id,title,description,pillar,session_date,start_time,end_time,meeting_type,status FROM sessions WHERE COALESCE(publication_status, 'published') = 'published'");
        foreach ($stmt->fetchAll() as $s) {
            $descPlain = trim(strip_tags((string)($s['description'] ?? '')));
            $sc = ymdep_ai_score($q, $s['title'], $descPlain . ' ' . $s['pillar']);
            if ($sc > 0) {
                $push([
                    'type' => 'session', 'title' => $s['title'], 'pillar' => $s['pillar'],
                    'url' => pageUrl('modules/sessions/view.php?id=' . (int)$s['id']),
                    'snippet' => ($s['session_date'] ? 'On ' . $s['session_date'] . ' ' : '') .
                        ($s['start_time'] ? substr($s['start_time'], 0, 5) . ' CAT · ' : '') .
                        ucfirst(str_replace('_', ' ', $s['meeting_type'])) . ' · ' . $s['status'],
                    'content' => 'YEI session: ' . $s['title'] . ' (' . $s['pillar'] . ', ' . ($s['session_date'] ?? '') . ') — ' . mb_substr($descPlain, 0, 400),
                    'date' => $s['session_date'], 'score' => $sc,
                ]);
            }
        }
    } catch (Throwable $e) {}

    // 5b) Published Courses (public info only)
    try {
        $stmt = $pdo->query("SELECT c.id, c.title, c.description, c.pillar, d.name AS dept_name FROM courses c LEFT JOIN departments d ON d.id = c.department_id WHERE COALESCE(c.is_published, 0) = 1");
        foreach ($stmt->fetchAll() as $c) {
            $descPlain = trim(strip_tags((string)($c['description'] ?? '')));
            $sc = ymdep_ai_score($q, $c['title'] . ' ' . ($c['dept_name'] ?? ''), $descPlain . ' ' . $c['pillar']);
            if ($sc > 0) {
                $push([
                    'type' => 'course', 'title' => $c['title'], 'pillar' => $c['pillar'],
                    'url' => pageUrl('modules/courses/view.php?id=' . (int)$c['id']),
                    'snippet' => mb_substr($descPlain, 0, 220),
                    'content' => 'Published YEI Course: ' . $c['title'] . ($c['dept_name'] ? ' (Department: ' . $c['dept_name'] . ')' : '') . ' — ' . mb_substr($descPlain, 0, 500),
                    'score' => $sc,
                ]);
            }
        }
    } catch (Throwable $e) {}

    // 5c) Published Leadership / Board Members (public governance info only)
    try {
        $stmt = $pdo->query("SELECT id, name, position, biography, is_vacant FROM yei_board_members WHERE COALESCE(is_published, 1) = 1 ORDER BY hierarchy_level ASC, display_order ASC");
        foreach ($stmt->fetchAll() as $bm) {
            $label = !empty($bm['is_vacant']) ? ('Position Vacant — ' . $bm['position']) : ($bm['name'] . ' (' . $bm['position'] . ')');
            $sc = ymdep_ai_score($q, $label . ' leadership board committee director', (string)($bm['biography'] ?? ''));
            if ($sc > 0) {
                $push([
                    'type' => 'leadership', 'title' => $label, 'pillar' => 'general',
                    'url' => pageUrl('pages/about.php#yei-board'),
                    'snippet' => mb_substr((string)($bm['biography'] ?? ''), 0, 200),
                    'content' => 'YEI Leadership: ' . $label . (!empty($bm['biography']) ? ' — ' . $bm['biography'] : ''),
                    'score' => $sc,
                ]);
            }
        }
    } catch (Throwable $e) {}

    // 6) Departments (information from DB)
    try {
        $stmt = $pdo->query("SELECT name,description,pillar FROM departments");
        foreach ($stmt->fetchAll() as $d) {
            $sc = ymdep_ai_score($q, $d['name'], (string)$d['description']);
            $push([
                'type' => 'department', 'title' => $d['name'], 'pillar' => $d['pillar'] ?? 'general',
                'url' => $d['pillar'] ? ymdep_ai_pillar_url($d['pillar']) : pageUrl('pages/about.php'),
                'snippet' => mb_substr(strip_tags((string)$d['description']), 0, 220),
                'content' => 'Department: ' . $d['name'] . ($d['description'] ? ' — ' . $d['description'] : ''),
                'score' => $sc,
            ]);
        }
    } catch (Throwable $e) {}

    // 7) Admin-maintained knowledge entries (ai_knowledge table)
    try {
        $stmt = $pdo->query("SELECT id,title,content,category,pillar,source_url FROM ai_knowledge WHERE is_active = 1");
        foreach ($stmt->fetchAll() as $k) {
            $sc = ymdep_ai_score($q, $k['title'], (string)$k['content']);
            $push([
                'type' => 'knowledge', 'title' => $k['title'], 'pillar' => $k['pillar'],
                'url' => $k['source_url'] ?: pageUrl('pages/resources.php'),
                'snippet' => mb_substr(strip_tags((string)$k['content']), 0, 220),
                'content' => (string)$k['content'],
                'score' => $sc,
            ]);
        }
    } catch (Throwable $e) {}

    // Focus on a named program/pillar when the question explicitly mentions one
    // (drops unrelated program entries, but keeps cross-pillar resources/articles).
    $pillar = ymdep_ai_detect_pillar($q);
    if ($pillar !== '' && $pillar !== 'general') {
        $hasPillarProgram = false;
        foreach ($results as $r) {
            if (($r['type'] ?? '') === 'program' && ($r['pillar'] ?? '') === $pillar) { $hasPillarProgram = true; break; }
        }
        if ($hasPillarProgram) {
            $results = array_values(array_filter($results, function ($r) use ($pillar) {
                if (($r['type'] ?? '') === 'program') return ($r['pillar'] ?? '') === $pillar;
                return true;
            }));
        }
    }

    usort($results, fn($a, $b) => $b['score'] <=> $a['score']);
    return ymdep_ai_rank_filter($results, $max);
}

/**
 * Convenience: pull a pillar's own resources for "context-aware"
 * program questions even if the wording doesn't score high.
 */
function ymdep_ai_pillar_passages(string $pillar, int $max = 4): array {
    $results = [];
    foreach (ymdep_ai_static_programs() as $p) {
        if ($p['pillar'] === $pillar) {
            $results[] = ['type' => 'program', 'title' => $p['title'], 'pillar' => $p['pillar'], 'url' => $p['url'], 'snippet' => mb_substr(strip_tags($p['content']), 0, 220), 'content' => $p['content'], 'score' => 1];
        }
    }
    try {
        $rCols = ymdep_ai_db_columns('resources');
        $rWhere = ['is_public = 1'];
        if (isset($rCols['approval_status'])) {
            $rWhere[] = "(approval_status = 'approved' OR approval_status IS NULL)";
        }
        if (isset($rCols['is_protected'])) {
            $rWhere[] = '(is_protected = 0 OR is_protected IS NULL)';
        }
        $stmt = db()->prepare("SELECT id,title,description,pillar,resource_type FROM resources WHERE " . implode(' AND ', $rWhere) . " AND pillar = ? ORDER BY created_at DESC LIMIT " . (int)$max);
        $stmt->execute([$pillar]);
        foreach ($stmt->fetchAll() as $r) {
            $results[] = ['type' => 'resource', 'title' => $r['title'], 'pillar' => $pillar, 'url' => pageUrl('pages/resources.php?pillar=' . $pillar), 'snippet' => mb_substr(strip_tags((string)$r['description']), 0, 220), 'content' => 'Resource: ' . $r['title'] . ($r['description'] ? ' — ' . $r['description'] : ''), 'score' => 1];
        }
    } catch (Throwable $e) {}
    if (count($results) > $max) $results = array_slice($results, 0, $max);
    return $results;
}

function ymdep_ai_pillar_url(string $pillar): string {
    return match ($pillar) {
        'digital_literacy'   => pageUrl('pages/programs/digital-literacy.php'),
        'mental_health'      => pageUrl('pages/programs/mental-health.php'),
        'financial_literacy' => pageUrl('pages/programs/financial-literacy.php'),
        default              => pageUrl('pages/programs/youth-in-action.php'),
    };
}

/**
 * ymdep_ai_course_context - Pulls the public details of a course the learner
 * is currently studying (title, description, program/pillar, department,
 * facilitator and course content excerpt). Used by the Learning AI to give
 * context-aware explanations. Only public course data is returned — never
 * private participant/other-user information.
 */
function ymdep_ai_course_context(string $courseId): ?array {
    $id = (int)$courseId;
    if ($id <= 0) return null;
    try {
        $stmt = db()->prepare(
            "SELECT c.id, c.title, c.description, c.pillar, c.content, d.name AS department_name,
                    u.first_name AS fac_first, u.last_name AS fac_last
             FROM courses c
             LEFT JOIN departments d ON d.id = c.department_id
             LEFT JOIN users u ON u.id = c.facilitator_id
             WHERE c.id = ?"
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) return null;
        return [
            'id'          => (int)$row['id'],
            'title'       => (string)$row['title'],
            'description' => trim(strip_tags((string)($row['description'] ?? ''))),
            'pillar'      => (string)($row['pillar'] ?? ''),
            'department'  => (string)($row['department_name'] ?? ''),
            'facilitator' => trim(($row['fac_first'] ?? '') . ' ' . ($row['fac_last'] ?? '')),
            'content'     => mb_substr(strip_tags((string)($row['content'] ?? '')), 0, 6000),
        ];
    } catch (Throwable $e) { return null; }
}

/**
 * Compact verified organizational summary (public pages & published counts only)
 * injected into system instructions so the model never invents navigation,
 * contact info, or available published courses.
 */
function yei_ai_verified_org_context(): string {
    $lines = [
        'Official Organisation Name: Young Empowerment Initiative (YEI)',
        'Official Slogan: Think well, Learn well, Earn well.',
        'Programs & Departments: Digital Literacy, Mental Health Literacy, Financial Literacy, plus cross-cutting Youth in Action pillar.',
        'Key Website Pages: Homepage (/), About & Leadership (/pages/about.php), Programs (/pages/programs/digital-literacy.php, mental-health.php, financial-literacy.php, youth-in-action.php), Resources (/pages/resources.php), Opportunities (/pages/opportunities.php), Blog (/pages/blog/index.php), Contact (/pages/contact.php), Register (/auth/register.php), Sign In (/auth/login.php).',
    ];
    try {
        $pdo = db();
        $courses = $pdo->query("SELECT title, pillar FROM courses WHERE COALESCE(is_published, 0) = 1 ORDER BY id DESC LIMIT 12")->fetchAll();
        if ($courses) {
            $titles = array_map(static fn($c) => $c['title'] . ' [' . $c['pillar'] . ']', $courses);
            $lines[] = 'Published Courses currently on YEI: ' . implode('; ', $titles);
        } else {
            $lines[] = 'Published Courses currently on YEI: None listed yet.';
        }
    } catch (Throwable $e) {
        // DB unavailable; omit live course list rather than guessing
    }
    if (defined('CONTACT_EMAIL')) {
        $lines[] = 'Public Contact Email: ' . CONTACT_EMAIL;
    }
    return implode("\n", $lines);
}


