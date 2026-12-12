<?php
/**
 * includes/social.php — Social Growth Platform helpers
 */
if (!defined('APP_NAME')) require_once __DIR__ . '/helpers.php';

function socialPlatforms(): array {
    return [
        'youtube'   => ['YouTube',           'fa-youtube',   '#FF0000', 'Watch'],
        'instagram' => ['Instagram',         'fa-instagram', '#E1306C', 'Follow'],
        'facebook'  => ['Facebook',          'fa-facebook',  '#1877F2', 'Follow'],
        'linkedin'  => ['LinkedIn',          'fa-linkedin',  '#0A66C2', 'Connect'],
        'x'         => ['X (Twitter)',       'fa-x-twitter', '#000000', 'Follow'],
        'tiktok'    => ['TikTok',            'fa-tiktok',    '#010101', 'Follow'],
        'whatsapp'  => ['WhatsApp Channel',  'fa-whatsapp',  '#25D366', 'Join'],
        'website'   => ['Website/Portfolio', 'fa-globe',     '#2E75B6', 'Visit'],
        'other'     => ['Other',             'fa-link',      '#6c757d', 'Visit'],
    ];
}

function socialPlatformMeta(string $platform): array {
    return socialPlatforms()[$platform] ?? ['Other', 'fa-link', '#6c757d', 'Visit'];
}

function ensureSocialSchema(): bool {
    static $done = false;
    if ($done) return true;
    try {
        $pdo = db();
        $pdo->exec("CREATE TABLE IF NOT EXISTS `social_profiles` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
          `user_id` INT UNSIGNED NOT NULL,
          `display_name` VARCHAR(150) NOT NULL,
          `introduction` TEXT DEFAULT NULL,
          `expertise` VARCHAR(200) DEFAULT NULL,
          `photo` VARCHAR(255) DEFAULT NULL,
          `is_public` TINYINT(1) NOT NULL DEFAULT 1,
          `consent_public` TINYINT(1) NOT NULL DEFAULT 0,
          `show_contact` TINYINT(1) NOT NULL DEFAULT 0,
          `is_approved` TINYINT(1) NOT NULL DEFAULT 1,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          UNIQUE KEY `uq_social_user` (`user_id`),
          KEY `idx_social_public` (`is_public`,`is_approved`),
          CONSTRAINT `fk_social_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS `social_links` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
          `profile_id` INT UNSIGNED NOT NULL,
          `platform` VARCHAR(50) NOT NULL,
          `url` VARCHAR(500) NOT NULL,
          `content_title` VARCHAR(255) DEFAULT NULL,
          `content_description` TEXT DEFAULT NULL,
          `thumbnail` VARCHAR(255) DEFAULT NULL,
          `cta_label` VARCHAR(80) DEFAULT NULL,
          `sort_order` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
          `is_active` TINYINT(1) NOT NULL DEFAULT 1,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `profile_id` (`profile_id`),
          KEY `platform` (`platform`),
          CONSTRAINT `fk_sl_profile` FOREIGN KEY (`profile_id`) REFERENCES `social_profiles` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Repair installations whose social_links table predates thumbnails.
        try {
            $linkCols = [];
            foreach ($pdo->query('SHOW COLUMNS FROM `social_links`')->fetchAll(PDO::FETCH_ASSOC) as $col) {
                $linkCols[strtolower((string)$col['Field'])] = true;
            }
            if (!isset($linkCols['thumbnail'])) {
                $pdo->exec("ALTER TABLE `social_links` ADD COLUMN `thumbnail` VARCHAR(255) DEFAULT NULL AFTER `content_description`");
            }
        } catch (Throwable $e) {
            error_log('ensureSocialSchema thumbnail: ' . $e->getMessage());
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS `social_testimonials` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
          `user_id` INT UNSIGNED DEFAULT NULL,
          `profile_id` INT UNSIGNED DEFAULT NULL,
          `display_name` VARCHAR(150) NOT NULL,
          `content` TEXT NOT NULL,
          `consent_public` TINYINT(1) NOT NULL DEFAULT 0,
          `status` ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
          `moderated_by` INT UNSIGNED DEFAULT NULL,
          `moderated_at` DATETIME DEFAULT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `user_id` (`user_id`),
          KEY `status` (`status`),
          CONSTRAINT `fk_st_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
          CONSTRAINT `fk_st_profile` FOREIGN KEY (`profile_id`) REFERENCES `social_profiles` (`id`) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS `social_moderation_log` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
          `actor_id` INT UNSIGNED NOT NULL,
          `target_type` ENUM('profile','link','testimonial') NOT NULL,
          `target_id` INT UNSIGNED NOT NULL,
          `action` VARCHAR(50) NOT NULL,
          `note` VARCHAR(500) DEFAULT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `actor_id` (`actor_id`),
          KEY `target` (`target_type`,`target_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS `social_search_log` (
          `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
          `ip_hash` CHAR(64) NOT NULL,
          `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (`id`),
          KEY `ip_created` (`ip_hash`,`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $done = true;
        return true;
    } catch (Throwable $e) {
        error_log('ensureSocialSchema: ' . $e->getMessage());
        return false;
    }
}

function getOrCreateSocialProfile(int $userId): ?array {
    if ($userId <= 0 || !ensureSocialSchema()) return null;
    $stmt = db()->prepare('SELECT * FROM social_profiles WHERE user_id = ?');
    $stmt->execute([$userId]);
    $profile = $stmt->fetch() ?: null;
    if (!$profile) {
        $u = db()->prepare('SELECT first_name, last_name FROM users WHERE id = ?');
        $u->execute([$userId]);
        $user = $u->fetch();
        if (!$user) return null;
        db()->prepare('INSERT INTO social_profiles (user_id, display_name) VALUES (?,?)')
            ->execute([$userId, $user['first_name'] . ' ' . $user['last_name']]);
        $stmt->execute([$userId]);
        $profile = $stmt->fetch() ?: null;
    }
    return $profile;
}

function validateSocialUrl(string $url): bool {
    $url = trim($url);
    if ($url === '') return false;
    $parts = parse_url($url);
    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) return false;
    return in_array(strtolower($parts['scheme']), ['http','https'], true);
}

function socialSearchAllowed(): bool {
    try {
        $ipHash = hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '');
        $cs = db()->prepare(
            'SELECT COUNT(*) FROM social_search_log WHERE ip_hash = ? AND created_at > (NOW() - INTERVAL 1 MINUTE)'
        );
        $cs->execute([$ipHash]);
        if ((int)$cs->fetchColumn() >= 20) return false;
        db()->prepare('INSERT INTO social_search_log (ip_hash) VALUES (?)')->execute([$ipHash]);
        if (random_int(1, 50) === 1) {
            db()->exec('DELETE FROM social_search_log WHERE created_at < (NOW() - INTERVAL 1 HOUR)');
        }
        return true;
    } catch (Throwable $e) {
        return true; // fail open — never block a legitimate visitor
    }
}

function socialCardsQuery(string $q = '', string $platform = '', string $expertise = '', int $page = 1, int $perPage = 12): array {
    $empty = ['cards' => [], 'total' => 0, 'page' => 1, 'total_pages' => 1];
    if (!ensureSocialSchema()) return $empty;

    $where  = ['sp.is_public = 1', 'sp.is_approved = 1', 'sp.consent_public = 1'];
    $params = [];

    if ($q !== '') {
        $where[]  = '(sp.display_name LIKE ? OR sp.expertise LIKE ? OR sl.content_title LIKE ?)';
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like);
    }
    if ($platform !== '' && array_key_exists($platform, socialPlatforms())) {
        $where[]  = 'sl.platform = ?';
        $params[] = $platform;
    }
    if ($expertise !== '') {
        $where[]  = 'sp.expertise LIKE ?';
        $params[] = '%' . $expertise . '%';
    }

    $whereSql = implode(' AND ', $where);
    $perPage  = max(6, min(48, $perPage));

    try {
        $cs = db()->prepare(
            "SELECT COUNT(DISTINCT sp.id)
             FROM social_profiles sp
             LEFT JOIN social_links sl ON sl.profile_id = sp.id AND sl.is_active = 1
             WHERE $whereSql"
        );
        $cs->execute($params);
        $total = (int)$cs->fetchColumn();

        $totalPages = max(1, (int)ceil($total / $perPage));
        $page       = max(1, min($page, $totalPages));
        $offset     = ($page - 1) * $perPage;

        $stmt = db()->prepare(
            "SELECT sp.id AS profile_id, sp.display_name, sp.introduction, sp.expertise, sp.photo,
                    sp.user_id, sp.show_contact, u.phone, u.email,
                    sl.id AS link_id, sl.platform, sl.url, sl.content_title,
                    sl.content_description, sl.thumbnail, sl.cta_label
             FROM social_profiles sp
             JOIN users u ON u.id = sp.user_id
             LEFT JOIN social_links sl ON sl.profile_id = sp.id AND sl.is_active = 1
             WHERE $whereSql
             ORDER BY sp.updated_at DESC, sp.id DESC
             LIMIT $perPage OFFSET $offset"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $profiles = [];
        foreach ($rows as $row) {
            $pid = $row['profile_id'];
            if (!isset($profiles[$pid])) {
                $profiles[$pid] = [
                    'profile_id'   => $pid,
                    'display_name' => $row['display_name'],
                    'introduction' => $row['introduction'],
                    'expertise'    => $row['expertise'],
                    'photo'        => $row['photo'],
                    'user_id'      => $row['user_id'],
                    'show_contact' => $row['show_contact'],
                    'phone'        => $row['show_contact'] ? $row['phone'] : null,
                    'email'        => $row['show_contact'] ? $row['email'] : null,
                    'links'        => [],
                ];
            }
            if ($row['link_id']) {
                $profiles[$pid]['links'][] = [
                    'id'          => $row['link_id'],
                    'platform'    => $row['platform'],
                    'url'         => $row['url'],
                    'title'       => $row['content_title'],
                    'description' => $row['content_description'],
                    'thumbnail'   => $row['thumbnail'],
                    'cta_label'   => $row['cta_label'],
                ];
            }
        }

        return ['cards' => array_values($profiles), 'total' => $total, 'page' => $page, 'total_pages' => $totalPages];
    } catch (Throwable $e) {
        error_log('socialCardsQuery: ' . $e->getMessage());
        return $empty;
    }
}

function logSocialModeration(int $actorId, string $targetType, int $targetId, string $action, string $note = ''): void {
    try {
        db()->prepare(
            'INSERT INTO social_moderation_log (actor_id, target_type, target_id, action, note) VALUES (?,?,?,?,?)'
        )->execute([$actorId, $targetType, $targetId, $action, $note ?: null]);
    } catch (Throwable $e) {
        error_log('logSocialModeration: ' . $e->getMessage());
    }
}
