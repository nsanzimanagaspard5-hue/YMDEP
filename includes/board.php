<?php
/**
 * includes/board.php
 * YEI (Young Empowerment Initiative) Board of Directors & Leadership Module
 *
 * Provides:
 * - Schema initialization (ensureYeiBoardSchema)
 * - Public tree & leadership card rendering
 * - Shared responsibilities display
 * - Administrative CRUD helpers
 * - Resilient database queries with prepared statements
 */

require_once __DIR__ . '/helpers.php';

/**
 * Centralized YEI official logo resolver.
 * Ensures the official uploaded YEI logo is used seamlessly across headers,
 * footers, login pages, dashboards, and reports without stretching or falling back
 * to the outdated brand.
 */
function getYeiLogoUrl(): string {
    $candidates = [
        'uploads/logo/yei-logo.png',
        'uploads/logo/yei-logo.jpg',
        'uploads/logo/yei-logo.jpeg',
        'uploads/logo/yei-logo.webp',
        'uploads/logo/yei-logo.svg',
        'assets/images/yei-logo.jpg',
        'assets/images/yei-logo.png',
    ];
    foreach ($candidates as $rel) {
        if (is_file(__DIR__ . '/../' . $rel)) {
            return APP_URL . '/' . $rel;
        }
    }
    $matches = glob(__DIR__ . '/../uploads/logo/yei-logo.*');
    if (!empty($matches)) {
        return APP_URL . '/uploads/logo/' . basename($matches[0]);
    }
    return APP_URL . '/uploads/logo/yei-logo.jpg';
}

/**
 * Ensure database schema exists for YEI Board of Directors.
 * Safe, idempotent, non-destructive.
 */
function ensureYeiBoardSchema(): bool {
    static $initialized = null;
    if ($initialized !== null) {
        return $initialized;
    }

    try {
        $pdo = db();
    } catch (Throwable $e) {
        error_log('YEI Board: Database unavailable during schema check: ' . $e->getMessage());
        $initialized = false;
        return false;
    }

    try {
        // 1. Board Members Table
        $pdo->exec("CREATE TABLE IF NOT EXISTS `yei_board_members` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `parent_id` INT NULL,
            `name` VARCHAR(150) NOT NULL,
            `position` VARCHAR(150) NOT NULL,
            `biography` TEXT NULL,
            `portrait` VARCHAR(255) NULL,
            `hierarchy_level` INT NOT NULL DEFAULT 1,
            `display_order` INT NOT NULL DEFAULT 0,
            `is_vacant` TINYINT(1) NOT NULL DEFAULT 0,
            `show_homepage` TINYINT(1) NOT NULL DEFAULT 1,
            `show_about` TINYINT(1) NOT NULL DEFAULT 1,
            `is_published` TINYINT(1) NOT NULL DEFAULT 1,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX `idx_parent` (`parent_id`),
            INDEX `idx_hierarchy` (`hierarchy_level`, `display_order`),
            INDEX `idx_visibility` (`is_published`, `show_homepage`, `show_about`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Non-destructive column check/repair for older InfinityFree tables
        $colsStmt = $pdo->query("SHOW COLUMNS FROM `yei_board_members`");
        $existingCols = [];
        foreach ($colsStmt->fetchAll(PDO::FETCH_ASSOC) as $col) {
            $existingCols[strtolower((string)$col['Field'])] = true;
        }
        $alterAdds = [
            'parent_id'       => "ALTER TABLE `yei_board_members` ADD COLUMN `parent_id` INT NULL AFTER `id`",
            'biography'       => "ALTER TABLE `yei_board_members` ADD COLUMN `biography` TEXT NULL AFTER `position`",
            'portrait'        => "ALTER TABLE `yei_board_members` ADD COLUMN `portrait` VARCHAR(255) NULL AFTER `biography`",
            'hierarchy_level' => "ALTER TABLE `yei_board_members` ADD COLUMN `hierarchy_level` INT NOT NULL DEFAULT 1 AFTER `portrait`",
            'display_order'   => "ALTER TABLE `yei_board_members` ADD COLUMN `display_order` INT NOT NULL DEFAULT 0 AFTER `hierarchy_level`",
            'is_vacant'       => "ALTER TABLE `yei_board_members` ADD COLUMN `is_vacant` TINYINT(1) NOT NULL DEFAULT 0 AFTER `display_order`",
            'show_homepage'   => "ALTER TABLE `yei_board_members` ADD COLUMN `show_homepage` TINYINT(1) NOT NULL DEFAULT 1 AFTER `is_vacant`",
            'show_about'      => "ALTER TABLE `yei_board_members` ADD COLUMN `show_about` TINYINT(1) NOT NULL DEFAULT 1 AFTER `show_homepage`",
            'is_published'    => "ALTER TABLE `yei_board_members` ADD COLUMN `is_published` TINYINT(1) NOT NULL DEFAULT 1 AFTER `show_about`",
        ];
        foreach ($alterAdds as $colName => $alterSql) {
            if (!isset($existingCols[$colName])) {
                $pdo->exec($alterSql);
            }
        }
        // Ensure NULL flags from legacy rows never hide published members
        $pdo->exec("UPDATE `yei_board_members`
            SET `hierarchy_level` = COALESCE(`hierarchy_level`, 1),
                `display_order`   = COALESCE(`display_order`, 0),
                `is_vacant`       = COALESCE(`is_vacant`, 0),
                `show_homepage`   = COALESCE(`show_homepage`, 1),
                `show_about`      = COALESCE(`show_about`, 1),
                `is_published`    = COALESCE(`is_published`, 1)
            WHERE `hierarchy_level` IS NULL
               OR `display_order` IS NULL
               OR `is_vacant` IS NULL
               OR `show_homepage` IS NULL
               OR `show_about` IS NULL
               OR `is_published` IS NULL");

        // 2. Individual Board Responsibilities Table
        $pdo->exec("CREATE TABLE IF NOT EXISTS `yei_board_responsibilities` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `member_id` INT NOT NULL,
            `responsibility_text` TEXT NOT NULL,
            `sort_order` INT NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_member` (`member_id`),
            INDEX `idx_sort` (`sort_order`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // 3. Shared Responsibilities Table
        $pdo->exec("CREATE TABLE IF NOT EXISTS `yei_shared_responsibilities` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `responsibility_text` TEXT NOT NULL,
            `sort_order` INT NOT NULL DEFAULT 0,
            `is_published` TINYINT(1) NOT NULL DEFAULT 1,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_sort` (`sort_order`, `is_published`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // 4. Shared Responsibilities Metadata Table
        $pdo->exec("CREATE TABLE IF NOT EXISTS `yei_shared_responsibilities_meta` (
            `id` INT PRIMARY KEY DEFAULT 1,
            `title` VARCHAR(255) NOT NULL DEFAULT 'Shared Responsibilities of All YEI Committee Members',
            `intro_text` TEXT NOT NULL,
            `is_published` TINYINT(1) NOT NULL DEFAULT 1,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Seed initial metadata if empty
        $stmtMeta = $pdo->query("SELECT COUNT(*) FROM `yei_shared_responsibilities_meta`");
        if ((int)$stmtMeta->fetchColumn() === 0) {
            $intro = "These responsibilities apply to every YEI committee member, whatever their position. Each person also has specific duties connected to their leadership role.";
            $insMeta = $pdo->prepare("INSERT INTO `yei_shared_responsibilities_meta` (`id`, `title`, `intro_text`, `is_published`) VALUES (1, 'Shared Responsibilities of All YEI Committee Members', ?, 1)");
            $insMeta->execute([$intro]);
        }

        // Seed 11 Shared Responsibilities if empty
        $stmtShared = $pdo->query("SELECT COUNT(*) FROM `yei_shared_responsibilities`");
        if ((int)$stmtShared->fetchColumn() === 0) {
            $defaultShared = [
                1 => "Attend all committee meetings and activities, and arrive on time.",
                2 => "Follow the YEI constitution, values, and code of conduct.",
                3 => "Respect, listen to, and support every member and every young person we serve.",
                4 => "Do assigned tasks on time and with good quality.",
                5 => "Report progress to the President and the Project Manager regularly.",
                6 => "Keep private information safe, especially the personal and mental health information of youth.",
                7 => "Protect the name and good image of YEI online and offline.",
                8 => "Work as a team, share ideas, and solve problems in a peaceful way.",
                9 => "Be a good role model for the youth of Rwanda and Africa.",
                10 => "Take part in planning, evaluation, and fundraising activities.",
                11 => "Hand over all files, money, and materials when leaving a position.",
            ];
            $insShared = $pdo->prepare("INSERT INTO `yei_shared_responsibilities` (`responsibility_text`, `sort_order`, `is_published`) VALUES (?, ?, 1)");
            foreach ($defaultShared as $idx => $text) {
                $insShared->execute([$text, $idx]);
            }
        }

        // Seed 12 Official Board Members and duties if empty
        $stmtMembers = $pdo->query("SELECT COUNT(*) FROM `yei_board_members`");
        if ((int)$stmtMembers->fetchColumn() === 0) {
            seedDefaultYeiBoardData($pdo);
        }

        $initialized = true;
        return true;
    } catch (Throwable $e) {
        error_log('YEI Board Schema initialization error: ' . $e->getMessage());
        $initialized = false;
        return false;
    }
}

/**
 * Seed initial official 12 committee members and their exact responsibilities.
 */
function seedDefaultYeiBoardData(PDO $pdo): void {
    $membersData = [
        [
            'key' => 'founder',
            'parent_key' => null,
            'name' => 'Elie Ufashijwenimana',
            'position' => 'Founder',
            'biography' => 'Elie started YEI, leads the whole initiative, and makes sure it helps young people in Rwanda and across Africa. He decides what the initiative does and where it goes in the future.',
            'hierarchy_level' => 1,
            'display_order' => 1,
            'is_vacant' => 0,
            'duties' => [
                'Share the vision and goals of YEI with everyone.',
                'Plan how the initiative will grow and improve.',
                'Meet with government, donors, and partners on behalf of YEI.',
                'Make sure the three pillars, digital skills, mindset, and saving, work well together.',
                'Find schools, NGOs, and partners to work with.',
                'Make sure YEI helps young people in a fair and equal way.',
                'Check that the initiative is running well in all places.',
                'Support in all corners.',
                'Use AI and digital tools to help more young people learn.',
            ]
        ],
        [
            'key' => 'president',
            'parent_key' => 'founder',
            'name' => 'Niyomugabo Desire',
            'position' => 'President',
            'biography' => 'Niyomugabo leads the committee and runs YEI every day. They make sure all activities happen on time, the team works well together, and young people get the help they need.',
            'hierarchy_level' => 2,
            'display_order' => 1,
            'is_vacant' => 0,
            'duties' => [
                'Lead the committee, chair meetings, and manage all programme activities from start to finish.',
                'Help all committee members work together well.',
                'Make sure all tasks are done on time.',
                'Talk to donors, partners, and the Founder to share updates.',
                'Check that training sessions are good quality.',
                'Write and send reports about how the initiative is going.',
                'Supervise and support the programme units, trainers, and volunteers.',
                'Make sure online and in person sessions run smoothly.',
                'Follow the rules and requirements of donors and the YEI constitution.',
            ]
        ],
        [
            'key' => 'vice_president',
            'parent_key' => 'founder',
            'name' => 'Hammad Ashraf',
            'position' => 'Vice President',
            'biography' => 'Hammad supports the President in running YEI. When the President is not available, Hammad takes over. They make sure everything keeps moving and the team stays on track.',
            'hierarchy_level' => 2,
            'display_order' => 2,
            'is_vacant' => 0,
            'duties' => [
                'Help the President plan and run daily activities.',
                'Lead the committee when the President is away.',
                'Help create and improve training materials.',
                'Pass information between the programme units and committee leaders.',
                'Check that youth are joining and staying active in the initiative.',
                'Help plan workshops, mentorship sessions, and community events.',
                'Help find and solve problems before they affect the initiative.',
                'Help write proposals and reports for donors.',
                'Support youth ambassadors and peer mentors.',
            ]
        ],
        [
            'key' => 'secretary',
            'parent_key' => 'president',
            'name' => 'Niyigena Joselyne',
            'position' => 'Secretary',
            'biography' => 'Joselyne keeps the committee organized. They handle letters, meetings, and files. They make sure information reaches the right people at the right time.',
            'hierarchy_level' => 3,
            'display_order' => 1,
            'is_vacant' => 0,
            'duties' => [
                'Write and send official letters and emails for YEI.',
                'Prepare agendas and organize meetings and events.',
                'Keep records of participants, partners, and programme files.',
                'Write meeting minutes and share action points with the committee.',
                'Keep all documents organized and easy to find.',
                'Help prepare reports, letters, and presentations.',
                'Follow up on decisions made by the committee.',
                'Keep the list of members and a list of contacts of partners, donors, and committee members.',
                'Help the committee with office tasks and supplies.',
            ]
        ],
        [
            'key' => 'project_manager',
            'parent_key' => 'president',
            'name' => 'Mbonyimana Fidele',
            'position' => 'Project Manager',
            'biography' => 'Fidele plans and follows all YEI projects. They check if YEI is really making a difference by collecting information, measuring results, and helping the committee improve the initiative.',
            'hierarchy_level' => 3,
            'display_order' => 2,
            'is_vacant' => 0,
            'duties' => [
                'Plan, schedule, and follow up all YEI projects with the programme units.',
                'Create a system to track and measure YEI\'s impact.',
                'Make tests and surveys to see how much youth are learning.',
                'Track key results: how many youth trained, how grades improve, how savings grow, and how stress reduces.',
                'Collect and study data from all programme activities.',
                'Write project and impact reports for donors and partners.',
                'Check how well the initiative is working at different points and manage risks and deadlines.',
                'Keep data safe and use it in a fair and honest way.',
                'Find what is working well and what needs to improve.',
                'Track whether 70% of graduates find work or start a business within 6 months.',
            ]
        ],
        [
            'key' => 'financial_officer',
            'parent_key' => 'president',
            'name' => 'Ihimbazwe M. Claire',
            'position' => 'Financial Admin Officer',
            'biography' => 'Claire manages the money of YEI. They make sure funds are used correctly and that donors can see how their money is helping young people.',
            'hierarchy_level' => 3,
            'display_order' => 3,
            'is_vacant' => 0,
            'duties' => [
                'Record all money coming in and going out of YEI.',
                'Prepare the budget with the President and the Project Manager.',
                'Make sure YEI follows donor financial rules.',
                'Pay trainers, suppliers, and service providers on time.',
                'Prepare financial reports every month, quarter, and year.',
                'Help plan future budgets and look for more funding.',
                'Manage the initiative\'s bank account and cash.',
                'Work with auditors when they review YEI\'s finances.',
                'Keep receipts and financial documents safe and organized.',
                'Support the Financial Literacy Unit with budgeting and savings sessions.',
            ]
        ],
        [
            'key' => 'mental_health_lead',
            'parent_key' => 'project_manager',
            'name' => 'Hategekimana Placide',
            'position' => 'Mental Health Department Lead',
            'biography' => 'Placide helps youth feel strong inside. They teach youth how to manage stress, believe in themselves, and study better. They take care of the mental health of participants.',
            'hierarchy_level' => 4,
            'display_order' => 1,
            'is_vacant' => 0,
            'duties' => [
                'Teach sessions on self confidence, motivation, and positive thinking.',
                'Help youth manage stress, emotions, and difficult feelings.',
                'Teach good study habits, time management, and how to focus.',
                'Check on how youth are feeling during the initiative.',
                'Help youth who are struggling and connect them to further support.',
                'Help create lessons on mindset and well being.',
                'Work with the Project Manager to track mental health improvements.',
                'Teach youth to think positively and overcome negative thoughts.',
                'Create a safe and supportive space for youth to share and grow.',
                'Use simple African examples to make lessons relatable and easy to understand.',
            ]
        ],
        [
            'key' => 'digital_lead',
            'parent_key' => 'project_manager',
            'name' => 'Gaspard Nsanzimana',
            'position' => 'Digital Department Lead',
            'biography' => 'Gaspard teaches youth how to use computers and digital tools. They help youth learn skills they can use to find jobs, work online, and create opportunities for themselves.',
            'hierarchy_level' => 4,
            'display_order' => 2,
            'is_vacant' => 0,
            'duties' => [
                'Teach how to use Word, Excel, PowerPoint, Google tools, and AI.',
                'Teach youth about staying safe online and using the internet wisely.',
                'Show youth how to create content, work online, and start freelancing.',
                'Help youth use online learning platforms like Google Classroom.',
                'Fix computers and make sure digital tools are ready for each session.',
                'Help youth find online job and earning opportunities.',
                'Create and update digital training materials and exercises.',
                'Show youth how to use AI tools for learning and work.',
                'Work with the Project Manager to track digital skills progress.',
                'Learn about new digital tools that can help Rwandan and African youth.',
            ]
        ],
        [
            'key' => 'financial_lead',
            'parent_key' => 'project_manager',
            'name' => 'Noel Ndayishimiye',
            'position' => 'Financial Literacy Department Lead',
            'biography' => 'Noel teaches youth how to manage money well. They help youth start saving, avoid wasting money, and understand how financial programmes like Ejo Heza can help them.',
            'hierarchy_level' => 4,
            'display_order' => 3,
            'is_vacant' => 0,
            'duties' => [
                'Teach sessions on budgeting, saving money, and spending wisely.',
                'Train youth on how to join and run savings groups (VSLA).',
                'Explain national savings programmes like Ejo Heza to youth.',
                'Run savings challenges and group saving activities.',
                'Create simple and fun financial literacy lessons for youth.',
                'Help youth start small projects and income generating activities.',
                'Work with the Project Manager to track how savings habits change.',
                'Connect youth to mobile money services and savings groups.',
                'Teach youth to think about their financial future and plan ahead.',
                'Stay updated on Rwanda\'s financial programmes for young people.',
            ]
        ],
        [
            'key' => 'communication_officer',
            'parent_key' => 'secretary',
            'name' => 'Mathias Hatunguramye',
            'position' => 'Communication Officer',
            'biography' => 'Mathias tells the world about YEI. They share stories of youth success, post on social media, and make sure people know what YEI does and why it matters.',
            'hierarchy_level' => 5,
            'display_order' => 1,
            'is_vacant' => 0,
            'duties' => [
                'Create and run YEI\'s social media pages and posts.',
                'Write and share news, stories, and updates about YEI.',
                'Design flyers, posters, and newsletters about the initiative.',
                'Share youth success stories and testimonials online.',
                'Manage YEI\'s website and online presence.',
                'Run youth ambassador and alumni outreach campaigns.',
                'Create videos, photos, and graphics about YEI\'s work.',
                'Check how many people are seeing and engaging with YEI\'s posts.',
                'Make sure YEI looks professional and consistent in all communications.',
                'Help donors see how their support is making a difference.',
            ]
        ],
        [
            'key' => 'protocol_officer',
            'parent_key' => 'secretary',
            'name' => 'Mukeshimana Alice',
            'position' => 'Protocol Officer',
            'biography' => 'Alice welcomes members and guests and keeps order at YEI events. They also support membership registration, so more young people can join the initiative and feel at home.',
            'hierarchy_level' => 5,
            'display_order' => 2,
            'is_vacant' => 0,
            'duties' => [
                'Welcome guests, partners, and members at YEI events.',
                'Manage order, time, and seating during meetings and events.',
                'Help youth sign up as members, including those in rural areas.',
                'Keep the membership list up to date together with the Secretary.',
                'Build relationships with school clubs, youth centres, and local leaders.',
                'Organize community meetings and initiative launch events.',
                'Check that members are attending sessions and staying engaged.',
                'Collect feedback from members and communities and share it with the committee.',
                'Organize graduation events and community celebrations.',
                'Make sure the culture and values of YEI are respected.',
            ]
        ],
        [
            'key' => 'advisory_member',
            'parent_key' => 'founder',
            'name' => 'Iradukunda Patience',
            'position' => 'Advisory Board Member',
            'biography' => 'Patience gives guidance and expert advice to the committee. They help the committee make good decisions, solve big challenges, and connect YEI to partners and funding.',
            'hierarchy_level' => 6,
            'display_order' => 1,
            'is_vacant' => 0,
            'duties' => [
                'Give guidance and expert advice to the committee.',
                'Review plans and give feedback to the President and committee.',
                'Help the committee solve big challenges.',
                'Support networking with NGOs, schools, companies, and government.',
                'Share funding opportunities, grants, and donor contacts.',
                'Review funding applications and project proposals.',
                'Advise on partnership agreements with new partners.',
                'Represent YEI at events, forums, and partner meetings when asked.',
                'Help YEI grow to new schools and districts.',
                'Support the long term growth and direction of YEI.',
            ]
        ],
    ];

    $insMember = $pdo->prepare("INSERT INTO `yei_board_members` 
        (`parent_id`, `name`, `position`, `biography`, `hierarchy_level`, `display_order`, `is_vacant`, `show_homepage`, `show_about`, `is_published`)
        VALUES (?, ?, ?, ?, ?, ?, ?, 1, 1, 1)");

    $insDuty = $pdo->prepare("INSERT INTO `yei_board_responsibilities` (`member_id`, `responsibility_text`, `sort_order`) VALUES (?, ?, ?)");

    $insertedIds = [];

    foreach ($membersData as $m) {
        $parentId = null;
        if (!empty($m['parent_key']) && isset($insertedIds[$m['parent_key']])) {
            $parentId = $insertedIds[$m['parent_key']];
        }

        $insMember->execute([
            $parentId,
            $m['name'],
            $m['position'],
            $m['biography'],
            $m['hierarchy_level'],
            $m['display_order'],
            $m['is_vacant']
        ]);

        $newId = (int)$pdo->lastInsertId();
        $insertedIds[$m['key']] = $newId;

        // Insert duties
        foreach ($m['duties'] as $dutyIndex => $dutyText) {
            $insDuty->execute([$newId, $dutyText, $dutyIndex + 1]);
        }
    }
}

/**
 * Create or update a board member.
 */
function saveYeiBoardMember(array $data, ?array $file = null): int {
    ensureYeiBoardSchema();
    $pdo = db();

    $id             = !empty($data['id']) ? (int)$data['id'] : 0;
    $parentId       = !empty($data['parent_id']) ? (int)$data['parent_id'] : null;
    $name           = trim($data['name'] ?? '');
    $position       = trim($data['position'] ?? '');
    $biography      = trim($data['biography'] ?? '');
    $hierarchyLevel = max(1, (int)($data['hierarchy_level'] ?? 1));
    $displayOrder   = (int)($data['display_order'] ?? 0);
    $isVacant       = !empty($data['is_vacant']) ? 1 : 0;
    $showHomepage   = isset($data['show_homepage']) ? (int)$data['show_homepage'] : 1;
    $showAbout      = isset($data['show_about']) ? (int)$data['show_about'] : 1;
    $isPublished    = isset($data['is_published']) ? (int)$data['is_published'] : 1;

    // Prevent self-parenting
    if ($id > 0 && $parentId === $id) {
        $parentId = null;
    }

    $existingPortrait = null;
    if ($id > 0) {
        $stmtEx = $pdo->prepare("SELECT `portrait` FROM `yei_board_members` WHERE `id` = ?");
        $stmtEx->execute([$id]);
        $existingPortrait = $stmtEx->fetchColumn();
    }

    $portrait = $existingPortrait;
    if ($file && !empty($file['tmp_name'])) {
        $uploaded = uploadYeiBoardPortrait($file, $existingPortrait);
        if ($uploaded) {
            $portrait = $uploaded;
        }
    }

    if ($id > 0) {
        $stmt = $pdo->prepare("UPDATE `yei_board_members` SET 
            `parent_id` = ?,
            `name` = ?,
            `position` = ?,
            `biography` = ?,
            `portrait` = ?,
            `hierarchy_level` = ?,
            `display_order` = ?,
            `is_vacant` = ?,
            `show_homepage` = ?,
            `show_about` = ?,
            `is_published` = ?
            WHERE `id` = ?");
        $stmt->execute([
            $parentId, $name, $position, $biography, $portrait,
            $hierarchyLevel, $displayOrder, $isVacant,
            $showHomepage, $showAbout, $isPublished, $id
        ]);
        return $id;
    } else {
        $stmt = $pdo->prepare("INSERT INTO `yei_board_members` 
            (`parent_id`, `name`, `position`, `biography`, `portrait`, `hierarchy_level`, `display_order`, `is_vacant`, `show_homepage`, `show_about`, `is_published`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $parentId, $name, $position, $biography, $portrait,
            $hierarchyLevel, $displayOrder, $isVacant,
            $showHomepage, $showAbout, $isPublished
        ]);
        return (int)$pdo->lastInsertId();
    }
}

/**
 * Delete a board member safely. Reassigns children to the member's parent.
 */
function deleteYeiBoardMember(int $id): bool {
    ensureYeiBoardSchema();
    $pdo = db();

    try {
        $pdo->beginTransaction();

        // Find parent of member being deleted
        $stmtParent = $pdo->prepare("SELECT `parent_id`, `portrait` FROM `yei_board_members` WHERE `id` = ?");
        $stmtParent->execute([$id]);
        $curr = $stmtParent->fetch(PDO::FETCH_ASSOC);
        if (!$curr) {
            $pdo->rollBack();
            return false;
        }

        $newParent = $curr['parent_id'];

        // Reassign subordinate children to grandparent
        $stmtReassign = $pdo->prepare("UPDATE `yei_board_members` SET `parent_id` = ? WHERE `parent_id` = ?");
        $stmtReassign->execute([$newParent, $id]);

        // Delete responsibilities
        $stmtResp = $pdo->prepare("DELETE FROM `yei_board_responsibilities` WHERE `member_id` = ?");
        $stmtResp->execute([$id]);

        // Delete member
        $stmtDel = $pdo->prepare("DELETE FROM `yei_board_members` WHERE `id` = ?");
        $stmtDel->execute([$id]);

        // Unlink portrait if custom
        if (!empty($curr['portrait']) && str_starts_with($curr['portrait'], 'uploads/board/')) {
            $f = __DIR__ . '/../' . ltrim($curr['portrait'], '/');
            if (is_file($f)) @unlink($f);
        }

        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Error deleting YEI board member: ' . $e->getMessage());
        return false;
    }
}

/**
 * Save an individual responsibility for a member.
 */
function saveYeiMemberResponsibility(int $memberId, string $text, int $sortOrder = 0): int {
    ensureYeiBoardSchema();
    $pdo = db();
    $stmt = $pdo->prepare("INSERT INTO `yei_board_responsibilities` (`member_id`, `responsibility_text`, `sort_order`) VALUES (?, ?, ?)");
    $stmt->execute([$memberId, trim($text), $sortOrder]);
    return (int)$pdo->lastInsertId();
}

/**
 * Update a specific member responsibility.
 */
function updateYeiMemberResponsibility(int $respId, string $text, int $sortOrder): bool {
    ensureYeiBoardSchema();
    $pdo = db();
    $stmt = $pdo->prepare("UPDATE `yei_board_responsibilities` SET `responsibility_text` = ?, `sort_order` = ? WHERE `id` = ?");
    return $stmt->execute([trim($text), $sortOrder, $respId]);
}

/**
 * Delete a specific member responsibility.
 */
function deleteYeiMemberResponsibility(int $respId): bool {
    ensureYeiBoardSchema();
    $pdo = db();
    $stmt = $pdo->prepare("DELETE FROM `yei_board_responsibilities` WHERE `id` = ?");
    return $stmt->execute([$respId]);
}

/**
 * Save or update a shared responsibility.
 */
function saveYeiSharedResponsibility(int $id, string $text, int $sortOrder, int $isPublished = 1): int {
    ensureYeiBoardSchema();
    $pdo = db();
    if ($id > 0) {
        $stmt = $pdo->prepare("UPDATE `yei_shared_responsibilities` SET `responsibility_text` = ?, `sort_order` = ?, `is_published` = ? WHERE `id` = ?");
        $stmt->execute([trim($text), $sortOrder, $isPublished, $id]);
        return $id;
    } else {
        $stmt = $pdo->prepare("INSERT INTO `yei_shared_responsibilities` (`responsibility_text`, `sort_order`, `is_published`) VALUES (?, ?, ?)");
        $stmt->execute([trim($text), $sortOrder, $isPublished]);
        return (int)$pdo->lastInsertId();
    }
}

/**
 * Delete a shared responsibility.
 */
function deleteYeiSharedResponsibility(int $id): bool {
    ensureYeiBoardSchema();
    $pdo = db();
    $stmt = $pdo->prepare("DELETE FROM `yei_shared_responsibilities` WHERE `id` = ?");
    return $stmt->execute([$id]);
}

/**
 * Update metadata for shared responsibilities.
 */
function saveYeiSharedMeta(string $title, string $intro, int $isPublished = 1): bool {
    ensureYeiBoardSchema();
    $pdo = db();
    $stmt = $pdo->prepare("UPDATE `yei_shared_responsibilities_meta` SET `title` = ?, `intro_text` = ?, `is_published` = ? WHERE `id` = 1");
    return $stmt->execute([trim($title), trim($intro), $isPublished]);
}

/**
 * Fetch Board Members based on visibility and publication criteria.
 */
function getYeiBoardMembers(?bool $homepageOnly = null, ?bool $aboutOnly = null, bool $publishedOnly = true): array {
    ensureYeiBoardSchema();

    try {
        $pdo = db();
        $where = [];
        $params = [];

        if ($publishedOnly) {
            $where[] = "COALESCE(m.`is_published`, 1) = 1";
        }
        if ($homepageOnly === true) {
            $where[] = "COALESCE(m.`show_homepage`, 1) = 1";
        }
        if ($aboutOnly === true) {
            $where[] = "COALESCE(m.`show_about`, 1) = 1";
        }

        $whereClause = !empty($where) ? "WHERE " . implode(" AND ", $where) : "";
        $sql = "SELECT m.*,
                       p.name AS parent_name,
                       p.position AS parent_position
                FROM `yei_board_members` m
                LEFT JOIN `yei_board_members` p ON m.parent_id = p.id
                {$whereClause}
                ORDER BY COALESCE(m.hierarchy_level, 1) ASC, COALESCE(m.display_order, 0) ASC, m.id ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $members = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Fetch individual responsibilities connected to each returned member
        if (!empty($members)) {
            $memberIds = array_map('intval', array_column($members, 'id'));
            $placeholders = implode(',', array_fill(0, count($memberIds), '?'));
            $respSql = "SELECT * FROM `yei_board_responsibilities`
                        WHERE `member_id` IN ({$placeholders})
                        ORDER BY `member_id` ASC, `sort_order` ASC, `id` ASC";
            $respStmt = $pdo->prepare($respSql);
            $respStmt->execute($memberIds);
            $allResp = $respStmt->fetchAll(PDO::FETCH_ASSOC);

            $respByMember = [];
            foreach ($allResp as $r) {
                $mid = (int)$r['member_id'];
                $respByMember[$mid][] = $r['responsibility_text'];
            }

            foreach ($members as &$mem) {
                $mid = (int)$mem['id'];
                $mem['responsibilities'] = $respByMember[$mid] ?? [];
            }
            unset($mem);
        }

        return $members;
    } catch (Throwable $e) {
        error_log('Error fetching YEI board members: ' . $e->getMessage());
        return [];
    }
}

/**
 * Fetch a single board member with responsibilities.
 */
function getYeiBoardMemberById(int $id): ?array {
    ensureYeiBoardSchema();
    try {
        $pdo = db();
        $stmt = $pdo->prepare("SELECT * FROM `yei_board_members` WHERE `id` = ?");
        $stmt->execute([$id]);
        $member = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$member) return null;

        $respStmt = $pdo->prepare("SELECT * FROM `yei_board_responsibilities` WHERE `member_id` = ? ORDER BY `sort_order` ASC, `id` ASC");
        $respStmt->execute([$id]);
        $member['responsibilities'] = $respStmt->fetchAll(PDO::FETCH_ASSOC);

        return $member;
    } catch (Throwable $e) {
        error_log('Error fetching YEI board member by ID: ' . $e->getMessage());
        return null;
    }
}

/**
 * Fetch shared responsibilities.
 */
function getYeiSharedResponsibilities(bool $publishedOnly = true): array {
    ensureYeiBoardSchema();
    try {
        $pdo = db();
        $where = $publishedOnly ? "WHERE `is_published` = 1" : "";
        $stmt = $pdo->query("SELECT * FROM `yei_shared_responsibilities` {$where} ORDER BY `sort_order` ASC, `id` ASC");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('Error fetching YEI shared responsibilities: ' . $e->getMessage());
        return [];
    }
}

/**
 * Fetch shared responsibilities metadata (title, intro).
 */
function getYeiSharedResponsibilitiesMeta(): array {
    ensureYeiBoardSchema();
    try {
        $pdo = db();
        $stmt = $pdo->query("SELECT * FROM `yei_shared_responsibilities_meta` WHERE `id` = 1");
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) return $row;
    } catch (Throwable $e) {
        error_log('Error fetching YEI shared responsibilities meta: ' . $e->getMessage());
    }

    return [
        'title' => 'Shared Responsibilities of All YEI Committee Members',
        'intro_text' => 'These responsibilities apply to every YEI committee member, whatever their position. Each person also has specific duties connected to their leadership role.',
        'is_published' => 1,
    ];
}

/**
 * Secure portrait upload handler.
 */
function uploadYeiBoardPortrait(array $file, ?string $existingPath = null): ?string {
    if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        return null;
    }

    $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    if (!in_array($mime, $allowedMimes, true)) {
        throw new InvalidArgumentException("Invalid portrait file format. Please upload JPG, PNG, or WebP.");
    }

    if ($file['size'] > 5 * 1024 * 1024) {
        throw new InvalidArgumentException("Portrait file size exceeds 5MB limit.");
    }

    $ext = match ($mime) {
        'image/png' => 'png',
        'image/webp' => 'webp',
        default => 'jpg',
    };

    $targetDir = __DIR__ . '/../uploads/board';
    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0755, true);
    }

    $fileName = 'portrait_' . bin2hex(random_bytes(8)) . '_' . time() . '.' . $ext;
    $targetPath = $targetDir . '/' . $fileName;

    if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
        throw new RuntimeException("Failed to save uploaded portrait.");
    }

    // Delete previous portrait if present and inside uploads/board
    if ($existingPath && str_starts_with($existingPath, 'uploads/board/')) {
        $oldFile = __DIR__ . '/../' . ltrim($existingPath, '/');
        if (is_file($oldFile)) {
            @unlink($oldFile);
        }
    }

    return 'uploads/board/' . $fileName;
}

/**
 * Render the YEI Board of Directors Section for Homepage or About Page.
 *
 * @param string $context 'homepage' | 'about'
 * @return string HTML
 */
function renderYeiBoardSection(string $context = 'homepage'): string {
    $homepageOnly = ($context === 'homepage');
    $aboutOnly    = ($context === 'about');

    $members = getYeiBoardMembers($homepageOnly, $aboutOnly, true);

    if (empty($members)) {
        return '';
    }

    ob_start();
    ?>
    <section class="section yei-board-section" id="yei-board" aria-labelledby="yei-board-heading">
      <div class="container">
        <!-- Section Header -->
        <div class="text-center mb-5">
          <span class="kicker center text-uppercase" style="letter-spacing:1.5px;color:var(--gold,#C9971A);font-weight:700;">Governance &amp; Leadership</span>
          <h2 class="section-title" id="yei-board-heading" style="color:var(--navy,#1F3864);font-family:'Poppins',sans-serif;font-weight:800;font-size:clamp(1.8rem,3vw,2.5rem);">
            YEI Board of Directors
          </h2>
          <p class="section-sub mx-auto text-muted" style="max-width:760px;font-size:1.05rem;line-height:1.7;">
            The Young Empowerment Initiative (YEI) is steered by dedicated youth leaders committed to educational excellence, psychological resilience, and sustainable economic independence across Rwanda and Africa.
          </p>
        </div>

        <!-- Hierarchy & Organisational Tree Structure -->
        <div class="yei-tree-wrapper">
          <div class="text-center mb-4">
            <span class="badge bg-light text-dark border px-3 py-2 rounded-pill small">
              <i class="fa fa-sitemap me-1 text-primary"></i> Organisational Structure &amp; Leadership Tree
            </span>
            <p class="small text-muted mt-2 mb-0">Select any leader card to view their biography and full responsibilities.</p>
          </div>

          <?= renderYeiBoardHierarchyTree($members) ?>
        </div>

      </div>
    </section>

    <!-- Modals for all members -->
    <?php foreach ($members as $m): ?>
      <?= renderYeiMemberModal($m) ?>
    <?php endforeach; ?>
    <script>
    (function () {
      document.addEventListener('keydown', function (e) {
        if ((e.key === 'Enter' || e.key === ' ') && e.target && e.target.classList && e.target.classList.contains('yei-tree-node')) {
          e.preventDefault();
          e.target.click();
        }
      });
    })();
    </script>
    <?php
    return ob_get_clean();
}

/**
 * Shared CSS for the visual organizational tree diagram (rendered once per page).
 */
function renderYeiBoardTreeStyles(): string {
    static $printed = false;
    if ($printed) {
        return '';
    }
    $printed = true;
    ob_start();
    ?>
    <style>
    .yei-board-section {
      padding: 4.5rem 0;
      background: linear-gradient(180deg, #fafcff 0%, #f2f7fd 100%);
      overflow-x: clip;
    }
    .yei-tree-wrapper {
      position: relative;
      margin: 0 auto;
      max-width: 1200px;
      width: 100%;
    }
    .yei-org-chart {
      background: linear-gradient(180deg, #f8fbff 0%, #ffffff 45%, #f5faf7 100%);
      border: 1px solid rgba(31,56,100,0.12);
      border-radius: 22px;
      padding: 2rem 1.25rem 2.25rem;
      box-shadow: 0 12px 36px rgba(31,56,100,0.07);
      position: relative;
      max-width: 100%;
      box-sizing: border-box;
      overflow-x: clip;
    }
    .yei-org-banner {
      text-align: center;
      margin-bottom: 1.75rem;
    }
    .yei-org-banner h3 {
      font-family: 'Poppins', sans-serif;
      font-weight: 800;
      color: #1F3864;
      font-size: clamp(1.25rem, 2.2vw, 1.65rem);
      margin-bottom: .25rem;
    }
    .yei-org-banner .yei-org-slogan {
      font-size: .88rem;
      font-weight: 700;
      color: #2E8B57;
      letter-spacing: .5px;
    }

    /* Tree levels & connecting lines */
    .yei-tier {
      position: relative;
      display: flex;
      flex-direction: column;
      align-items: center;
      width: 100%;
    }
    .yei-tier-nodes {
      display: flex;
      justify-content: center;
      align-items: stretch;
      flex-wrap: wrap;
      gap: 1.2rem;
      position: relative;
      width: 100%;
    }
    .yei-stem-down {
      width: 3px;
      height: 26px;
      background: #1F3864;
      margin: 0 auto;
      flex-shrink: 0;
    }
    .yei-branch-row {
      position: relative;
      display: flex;
      justify-content: center;
      align-items: stretch;
      flex-wrap: nowrap;
      gap: 0;
      width: 100%;
      box-sizing: border-box;
    }
    .yei-branch-col {
      position: relative;
      display: flex;
      flex-direction: column;
      align-items: center;
      flex: 0 1 270px;
      padding: 22px 10px 0;
      max-width: 100%;
      min-width: 0;
      box-sizing: border-box;
    }
    /* Vertical drop stem from horizontal crossbar to node center */
    .yei-branch-col::before {
      content: "";
      position: absolute;
      top: 0;
      left: 50%;
      transform: translateX(-50%);
      width: 3px;
      height: 22px;
      background: #1F3864;
    }
    /* Exact per-node horizontal crossbar segments — never overshoots 2- or 3-node rows */
    .yei-branch-row.has-multi > .yei-branch-col::after {
      content: "";
      position: absolute;
      top: 0;
      height: 3px;
      background: #1F3864;
    }
    .yei-branch-row.has-multi > .yei-branch-col:first-child::after {
      left: 50%;
      width: 50%;
    }
    .yei-branch-row.has-multi > .yei-branch-col:last-child::after {
      left: 0;
      width: 50%;
    }
    .yei-branch-row.has-multi > .yei-branch-col:not(:first-child):not(:last-child)::after {
      left: 0;
      width: 100%;
    }
    .yei-branch-row.has-multi > .yei-branch-col:only-child::after {
      display: none;
    }

    /* Section Divider Banner (e.g. Program Units / Sub-units) */
    .yei-unit-divider {
      display: flex;
      align-items: center;
      gap: .85rem;
      width: 100%;
      margin: 1.1rem 0 .4rem;
    }
    .yei-unit-divider::before,
    .yei-unit-divider::after {
      content: "";
      flex: 1;
      height: 2px;
      background: linear-gradient(90deg, rgba(46,139,87,.2), #2E8B57, rgba(46,139,87,.2));
    }
    .yei-unit-divider span {
      font-family: 'Poppins', sans-serif;
      font-weight: 700;
      font-size: .88rem;
      color: #2E75B6;
      background: #eef6ff;
      border: 1.5px solid #2E75B6;
      padding: .3rem 1rem;
      border-radius: 999px;
      text-align: center;
    }

    /* Tree Node Card */
    .yei-tree-node {
      background: #ffffff;
      border: 2px solid #2E75B6;
      border-radius: 16px;
      box-shadow: 0 6px 20px rgba(31,56,100,0.08);
      width: 100%;
      max-width: 260px;
      min-width: 0;
      padding: 1.05rem .9rem .95rem;
      text-align: center;
      position: relative;
      transition: transform .22s ease, box-shadow .22s ease, border-color .22s ease;
      cursor: pointer;
      display: flex;
      flex-direction: column;
      align-items: center;
      height: 100%;
      box-sizing: border-box;
      overflow-wrap: anywhere;
      word-break: break-word;
    }
    .yei-tree-node.accent-navy { border-color: #1F3864; }
    .yei-tree-node.accent-green { border-color: #2E8B57; }
    .yei-tree-node.accent-gold { border-color: #C9971A; }
    .yei-tree-node:hover {
      transform: translateY(-3px);
      box-shadow: 0 14px 30px rgba(31,56,100,0.16);
    }
    .yei-node-avatar {
      width: 76px;
      height: 76px;
      border-radius: 50%;
      margin-bottom: .65rem;
      border: 3px solid #1F3864;
      background: #eef3f9;
      display: flex;
      align-items: center;
      justify-content: center;
      overflow: hidden;
      box-shadow: 0 4px 10px rgba(0,0,0,0.08);
      flex-shrink: 0;
    }
    .yei-tree-node.accent-green .yei-node-avatar { border-color: #2E8B57; }
    .yei-tree-node.accent-gold .yei-node-avatar { border-color: #C9971A; }
    .yei-node-avatar img {
      width: 100%;
      height: 100%;
      object-fit: cover;
    }
    .yei-node-avatar i {
      font-size: 2rem;
      color: #5b6b82;
    }
    .yei-node-role-pill {
      font-size: .74rem;
      font-weight: 700;
      color: #2E8B57;
      text-transform: uppercase;
      letter-spacing: .45px;
      margin-bottom: .22rem;
      line-height: 1.3;
      max-width: 100%;
    }
    .yei-tree-node.accent-navy .yei-node-role-pill { color: #1F3864; }
    .yei-tree-node.accent-gold .yei-node-role-pill { color: #9a7009; }
    .yei-node-name {
      font-family: 'Poppins', sans-serif;
      font-size: .96rem;
      font-weight: 700;
      color: #1F3864;
      margin-bottom: .3rem;
      line-height: 1.28;
      max-width: 100%;
    }
    .yei-node-vacant {
      border: 2px dashed #dc3545 !important;
      background: #fff9f9;
    }
    .yei-node-vacant .yei-node-name {
      color: #dc3545;
    }
    .yei-node-parent {
      font-size: .72rem;
      color: #64748b;
      margin-bottom: .5rem;
      max-width: 100%;
    }
    .yei-node-duties {
      width: 100%;
      text-align: left;
      margin: .35rem 0 .6rem;
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      border-radius: 10px;
      padding: .35rem .55rem;
      font-size: .78rem;
      color: #334155;
    }
    .yei-node-duties summary {
      cursor: pointer;
      font-weight: 600;
      color: #1F3864;
      list-style: none;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: .4rem;
    }
    .yei-node-duties summary::-webkit-details-marker { display: none; }
    .yei-node-duties ol {
      margin: .45rem 0 .1rem;
      padding-left: 1.15rem;
      line-height: 1.45;
    }
    .yei-node-duties li {
      margin-bottom: .25rem;
    }

    /* Parent-child nested branch cluster styling */
    .yei-subtree-group {
      width: 100%;
      margin-top: 1.35rem;
      padding-top: 1rem;
      border-top: 2px dashed rgba(31,56,100,0.16);
    }

    /* Lower Split: Communication/Protocol + Advisory Board Panel */
    .yei-lower-split {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 1.35rem;
      margin-top: 1.5rem;
      padding-top: 1.35rem;
      border-top: 2px dashed rgba(31,56,100,0.16);
      align-items: start;
      width: 100%;
    }
    .yei-wing-box {
      background: #f8fbff;
      border: 1.5px solid rgba(46,117,182,0.22);
      border-radius: 18px;
      padding: 1.15rem;
      height: 100%;
      min-width: 0;
    }
    .yei-wing-title {
      font-family: 'Poppins', sans-serif;
      font-weight: 700;
      font-size: .92rem;
      color: #1F3864;
      margin-bottom: .95rem;
      display: flex;
      align-items: center;
      justify-content: center;
      flex-wrap: wrap;
      text-align: center;
      gap: .5rem;
    }
    .yei-advisory-box {
      background: linear-gradient(135deg, #102A56 0%, #1F3864 100%);
      border-radius: 18px;
      padding: 1.15rem;
      color: #fff;
      box-shadow: 0 10px 26px rgba(16,42,86,0.2);
      height: 100%;
      min-width: 0;
    }
    .yei-advisory-header {
      display: flex;
      align-items: center;
      justify-content: center;
      gap: .6rem;
      background: linear-gradient(90deg, rgba(201,151,26,0.25), rgba(201,151,26,0.12));
      border: 1px solid rgba(255,216,120,0.45);
      color: #ffd878;
      font-family: 'Poppins', sans-serif;
      font-weight: 800;
      font-size: 1rem;
      padding: .5rem 1rem;
      border-radius: 12px;
      margin-bottom: 1rem;
    }
    .yei-wing-cards {
      display: flex;
      justify-content: center;
      flex-wrap: wrap;
      gap: .95rem;
      width: 100%;
    }
    .yei-wing-cards .yei-tree-node {
      flex: 0 1 230px;
      max-width: 100%;
    }

    @media (max-width: 1199.98px) {
      .yei-branch-col {
        flex: 1 1 0;
        padding: 22px 6px 0;
      }
    }

    @media (max-width: 991.98px) {
      .yei-org-chart {
        padding: 1.15rem .7rem;
        border-radius: 16px;
      }
      .yei-branch-row,
      .yei-branch-row.has-wrap {
        flex-direction: column;
        align-items: stretch;
        padding-top: 0;
        padding-left: 1rem;
        border-left: 3px solid #1F3864;
        margin-left: .35rem;
        gap: .9rem;
        width: calc(100% - .35rem);
      }
      .yei-branch-row.has-multi > .yei-branch-col::after {
        display: none;
      }
      .yei-branch-col {
        flex: 1 1 auto;
        width: 100%;
        padding: 0;
        align-items: stretch;
      }
      .yei-branch-col::before {
        top: 34px;
        left: -1rem;
        transform: none;
        width: 1rem;
        height: 3px;
      }
      .yei-stem-down {
        height: 18px;
        margin: 0 0 0 .35rem;
      }
      .yei-tier[data-level="1"] {
        align-items: flex-start;
      }
      .yei-tier[data-level="1"] .yei-tier-nodes {
        justify-content: flex-start;
      }
      .yei-tree-node,
      .yei-wing-cards .yei-tree-node {
        width: 100%;
        max-width: 100%;
        flex: 1 1 100%;
      }
      .yei-lower-split {
        grid-template-columns: 1fr;
      }
      .yei-unit-divider span {
        white-space: normal;
      }
    }

    /* Switch 5+ custom items on desktop to vertical connected trunk too so nothing clips */
    .yei-branch-row.has-wrap {
      flex-direction: column;
      align-items: stretch;
      padding-top: 0;
      padding-left: 1.15rem;
      border-left: 3px solid #1F3864;
      margin-left: .5rem;
      gap: .9rem;
      width: calc(100% - .5rem);
    }
    .yei-branch-row.has-wrap > .yei-branch-col::after { display: none; }
    .yei-branch-row.has-wrap > .yei-branch-col { flex: 1 1 auto; width: 100%; padding: 0; align-items: stretch; }
    .yei-branch-row.has-wrap > .yei-branch-col::before { top: 34px; left: -1.15rem; transform: none; width: 1.15rem; height: 3px; }
    .yei-branch-row.has-wrap .yei-tree-node { max-width: 100%; }

    @media (max-width: 400px) {
      .yei-org-chart { padding: .95rem .5rem; }
      .yei-wing-box, .yei-advisory-box { padding: .85rem .65rem; }
      .yei-tree-node { padding: .9rem .65rem .8rem; }
      .yei-branch-row { padding-left: .85rem; margin-left: .2rem; width: calc(100% - .2rem); }
      .yei-branch-col::before { left: -.85rem; width: .85rem; }
    }
    </style>
    <?php
    return ob_get_clean();
}

/**
 * Resolve portrait URL safely for board members (local uploads/ or full URLs).
 */
function resolveYeiPortraitUrl(?string $portrait): string {
    $portrait = trim((string)($portrait ?? ''));
    if ($portrait === '') {
        return '';
    }
    if (preg_match('~^https?://~i', $portrait)) {
        return $portrait;
    }
    return APP_URL . '/' . ltrim($portrait, '/');
}

/**
 * Render one compact tree node card with expandable individual duties & modal trigger.
 */
function renderYeiTreeNodeCard(array $m, string $accentClass = ''): string {
    $isVacant = !empty($m['is_vacant']);
    $modalId = "yeiMemberModal_" . (int)$m['id'];
    $portraitUrl = resolveYeiPortraitUrl($m['portrait'] ?? null);
    $duties = array_values(array_filter((array)($m['responsibilities'] ?? []), static fn($d) => trim((string)$d) !== ''));
    ob_start();
    ?>
    <div class="yei-tree-node <?= e($accentClass) ?> <?= $isVacant ? 'yei-node-vacant' : '' ?>"
         data-member-id="<?= (int)$m['id'] ?>"
         data-parent-id="<?= (int)($m['parent_id'] ?? 0) ?>"
         data-bs-toggle="modal"
         data-bs-target="#<?= $modalId ?>"
         role="button"
         tabindex="0"
         aria-label="View profile of <?= e($isVacant ? 'Position Vacant' : $m['name']) ?>, <?= e($m['position']) ?>">
      <div class="yei-node-avatar">
        <?php if ($isVacant): ?>
          <i class="fa fa-user-slash text-danger"></i>
        <?php elseif ($portraitUrl): ?>
          <img src="<?= e($portraitUrl) ?>" alt="<?= e($m['name']) ?>" loading="lazy">
        <?php else: ?>
          <i class="fa fa-user-tie"></i>
        <?php endif; ?>
      </div>
      <div class="yei-node-role-pill"><?= e($m['position']) ?></div>
      <div class="yei-node-name">
        <?= $isVacant ? 'Position Vacant' : e($m['name']) ?>
      </div>
      <?php if (!empty($m['parent_name'])): ?>
        <div class="yei-node-parent">
          <i class="fa fa-arrow-turn-up me-1"></i>Reports to <?= e($m['parent_name']) ?>
        </div>
      <?php endif; ?>

      <?php if (!empty($duties)): ?>
        <details class="yei-node-duties" onclick="event.stopPropagation();">
          <summary>
            <span><i class="fa fa-list-check me-1 text-primary"></i>Individual Duties (<?= count($duties) ?>)</span>
            <i class="fa fa-chevron-down small"></i>
          </summary>
          <ol>
            <?php foreach ($duties as $dutyText): ?>
              <li><?= e($dutyText) ?></li>
            <?php endforeach; ?>
          </ol>
        </details>
      <?php endif; ?>

      <div class="mt-auto pt-1 w-100">
        <button type="button" class="btn btn-outline-primary btn-sm rounded-pill px-3" style="font-size:.74rem;font-weight:600;">
          <i class="fa fa-circle-info me-1"></i> Full Profile &amp; Bio
        </button>
      </div>
    </div>
    <?php
    return ob_get_clean();
}

/**
 * Organize members dynamically using DB parent-child relationships & hierarchy levels.
 */
function renderYeiBoardHierarchyTree(array $members): string {
    if (empty($members)) {
        return '<div class="alert alert-info text-center">No published leadership members are configured for this section yet.</div>';
    }

    $byId = [];
    $grouped = [];
    foreach ($members as $m) {
        $mid = (int)$m['id'];
        if (isset($byId[$mid])) {
            continue; // prevent any accidental duplicate node
        }
        $byId[$mid] = $m;
        $lvl = max(1, (int)($m['hierarchy_level'] ?? 1));
        $grouped[$lvl][] = $m;
    }
    ksort($grouped);

    $extraLevels = array_filter(array_keys($grouped), static fn($k) => $k > 6);
    sort($extraLevels);

    // Build parent-child lookup for Program Units (Level 4) and Communication/Protocol (Level 5)
    // so if an admin moves members under custom parents, connectors reflect real parent links.
    $execCount = (!empty($grouped[1]) ? 1 : 0) + (!empty($grouped[2]) ? 1 : 0) + (!empty($grouped[3]) ? 1 : 0);

    ob_start();
    echo renderYeiBoardTreeStyles();
    ?>
    <div class="yei-org-chart">
      <div class="yei-org-banner">
        <h3>YEI Organizational Structure</h3>
        <div class="yei-org-slogan"><?= e(APP_SLOGAN) ?></div>
      </div>

      <?php if (!empty($grouped[1])): ?>
        <!-- Level 1: Top Executive / Founder -->
        <div class="yei-tier" data-level="1">
          <div class="yei-tier-nodes">
            <?php foreach ($grouped[1] as $m): ?>
              <?= renderYeiTreeNodeCard($m, 'accent-navy') ?>
            <?php endforeach; ?>
          </div>
          <?php if (!empty($grouped[2]) || !empty($grouped[3]) || !empty($grouped[4])): ?>
            <div class="yei-stem-down"></div>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <?php if (!empty($grouped[2])): ?>
        <!-- Level 2: Presidency & Vice Presidency -->
        <div class="yei-tier" data-level="2">
          <div class="yei-branch-row <?= count($grouped[2]) > 4 ? 'has-wrap' : (count($grouped[2]) > 1 ? 'has-multi' : '') ?>">
            <?php foreach ($grouped[2] as $idx => $m): ?>
              <div class="yei-branch-col">
                <?= renderYeiTreeNodeCard($m, $idx % 2 === 0 ? 'accent-navy' : 'accent-green') ?>
              </div>
            <?php endforeach; ?>
          </div>
          <?php if (!empty($grouped[3]) || !empty($grouped[4])): ?>
            <div class="yei-stem-down"></div>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <?php if (!empty($grouped[3])): ?>
        <!-- Level 3: Secretary, Project Manager, Financial Admin Officer -->
        <div class="yei-tier" data-level="3">
          <div class="yei-branch-row <?= count($grouped[3]) > 4 ? 'has-wrap' : (count($grouped[3]) > 1 ? 'has-multi' : '') ?>">
            <?php foreach ($grouped[3] as $idx => $m): ?>
              <div class="yei-branch-col">
                <?= renderYeiTreeNodeCard($m, $idx % 2 === 1 ? 'accent-green' : 'accent-navy') ?>
              </div>
            <?php endforeach; ?>
          </div>
          <?php if (!empty($grouped[4])): ?>
            <div class="yei-stem-down"></div>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <?php if (!empty($grouped[4])): ?>
        <!-- Level 4: Program Units -->
        <div class="yei-tier" data-level="4">
          <div class="yei-unit-divider">
            <span><i class="fa fa-layer-group me-1"></i> Program Units</span>
          </div>
          <div class="yei-branch-row <?= count($grouped[4]) > 4 ? 'has-wrap' : (count($grouped[4]) > 1 ? 'has-multi' : '') ?>">
            <?php foreach ($grouped[4] as $m):
              $posLower = strtolower((string)($m['position'] ?? ''));
              $accent = str_contains($posLower, 'mental') ? 'accent-green' : (str_contains($posLower, 'financial') ? 'accent-gold' : 'accent-navy');
            ?>
              <div class="yei-branch-col">
                <?= renderYeiTreeNodeCard($m, $accent) ?>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endif; ?>

      <?php if (!empty($grouped[5]) || !empty($grouped[6])): ?>
        <!-- Levels 5 & 6: Communication / Protocol Officers & Advisory Board -->
        <div class="yei-lower-split" style="<?= (empty($grouped[5]) || empty($grouped[6])) ? 'grid-template-columns: 1fr;' : '' ?>">
          <?php if (!empty($grouped[5])): ?>
            <div class="yei-wing-box" data-level="5">
              <div class="yei-wing-title">
                <i class="fa fa-bullhorn text-primary"></i> Communication &amp; Protocol Officers
              </div>
              <div class="yei-wing-cards">
                <?php foreach ($grouped[5] as $idx => $m): ?>
                  <?= renderYeiTreeNodeCard($m, $idx % 2 === 0 ? 'accent-navy' : 'accent-green') ?>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endif; ?>

          <?php if (!empty($grouped[6])): ?>
            <div class="yei-advisory-box" data-level="6">
              <div class="yei-advisory-header">
                <i class="fa fa-award"></i> Advisory Board
              </div>
              <div class="yei-wing-cards">
                <?php foreach ($grouped[6] as $m): ?>
                  <?= renderYeiTreeNodeCard($m, 'accent-gold') ?>
                <?php endforeach; ?>
              </div>
            </div>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <?php foreach ($extraLevels as $lvlNum): ?>
        <div class="yei-tier mt-4" data-level="<?= (int)$lvlNum ?>">
          <div class="yei-unit-divider"><span>Additional Leadership (Level <?= (int)$lvlNum ?>)</span></div>
          <div class="yei-branch-row <?= count($grouped[$lvlNum]) > 4 ? 'has-wrap' : (count($grouped[$lvlNum]) > 1 ? 'has-multi' : '') ?>">
            <?php foreach ($grouped[$lvlNum] as $m): ?>
              <div class="yei-branch-col">
                <?= renderYeiTreeNodeCard($m, 'accent-navy') ?>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <?php
    return ob_get_clean();
}

/**
 * Render individual profile modal with full biography and specific responsibilities.
 */
function renderYeiMemberModal(array $m): string {
    $modalId = "yeiMemberModal_" . (int)$m['id'];
    $isVacant = !empty($m['is_vacant']);
    $portraitUrl = resolveYeiPortraitUrl($m['portrait'] ?? null);
    $responsibilities = $m['responsibilities'] ?? [];

    ob_start();
    ?>
    <div class="modal fade" id="<?= $modalId ?>" tabindex="-1" aria-labelledby="<?= $modalId ?>Label" aria-hidden="true">
      <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow-lg" style="border-radius:20px;overflow:hidden;">
          
          <div class="modal-header text-white" style="background:linear-gradient(135deg, #1F3864 0%, #2E75B6 100%);padding:1.4rem 1.8rem;border:none;">
            <div class="d-flex align-items-center gap-3">
              <div style="width:54px;height:54px;border-radius:50%;overflow:hidden;border:2px solid rgba(255,255,255,0.8);background:#fff;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
                <?php if ($isVacant): ?>
                  <i class="fa fa-user-slash text-danger" style="font-size:1.6rem;"></i>
                <?php elseif ($portraitUrl): ?>
                  <img src="<?= e($portraitUrl) ?>" alt="<?= e($m['name']) ?>" style="width:100%;height:100%;object-fit:cover;">
                <?php else: ?>
                  <i class="fa fa-user-tie text-secondary" style="font-size:1.6rem;"></i>
                <?php endif; ?>
              </div>
              <div>
                <h5 class="modal-title mb-0 fw-bold" id="<?= $modalId ?>Label">
                  <?= $isVacant ? 'Position Vacant' : e($m['name']) ?>
                </h5>
                <span class="badge bg-gold text-dark fw-bold px-2 py-1 mt-1" style="background:#ffd878;font-size:.78rem;">
                  <?= e($m['position']) ?>
                </span>
              </div>
            </div>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>

          <div class="modal-body p-4 p-md-5">
            <?php if ($isVacant): ?>
              <div class="alert alert-warning mb-4">
                <i class="fa fa-triangle-exclamation me-2"></i>
                This leadership position is currently open. Qualified applicants and partners are encouraged to reach out to the Executive Directorate.
              </div>
            <?php endif; ?>

            <?php if (!empty($m['biography'])): ?>
              <div class="mb-4">
                <h6 class="fw-bold text-uppercase text-muted small" style="letter-spacing:1px;">Leadership Biography</h6>
                <p class="text-secondary" style="font-size:1.02rem;line-height:1.75;">
                  <?= nl2br(e($m['biography'])) ?>
                </p>
              </div>
            <?php endif; ?>

            <div>
              <h6 class="fw-bold text-uppercase text-muted small mb-3" style="letter-spacing:1px;">
                <i class="fa fa-clipboard-check text-primary me-1"></i> Specific Leadership Duties &amp; Responsibilities
              </h6>

              <?php if (!empty($responsibilities)): ?>
                <div class="list-group list-group-flush border rounded-3 p-2 bg-light">
                  <?php foreach ($responsibilities as $dIndex => $duty): ?>
                    <div class="list-group-item bg-transparent d-flex align-items-start gap-3 py-3 border-bottom-0">
                      <span class="badge rounded-circle d-flex align-items-center justify-content-center" style="width:26px;height:26px;background:#1F3864;color:#fff;font-size:.78rem;flex-shrink:0;">
                        <?= $dIndex + 1 ?>
                      </span>
                      <div class="text-dark" style="font-size:.95rem;line-height:1.55;font-weight:500;">
                        <?= e($duty) ?>
                      </div>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php else: ?>
                <p class="text-muted small fst-italic">No individual responsibilities recorded yet.</p>
              <?php endif; ?>
            </div>

            <?php if (!empty($m['parent_name'])): ?>
              <div class="mt-4 pt-3 border-top d-flex align-items-center justify-content-between text-muted small">
                <span><strong>Organizational Line:</strong> Reports to <?= e($m['parent_name']) ?> (<?= e($m['parent_position']) ?>)</span>
                <span class="badge bg-light text-secondary border">Level <?= (int)$m['hierarchy_level'] ?></span>
              </div>
            <?php endif; ?>

          </div>

          <div class="modal-footer bg-light border-top p-3 px-4">
            <button type="button" class="btn btn-secondary btn-sm px-4" data-bs-dismiss="modal">Close</button>
          </div>

        </div>
      </div>
    </div>
    <?php
    return ob_get_clean();
}
