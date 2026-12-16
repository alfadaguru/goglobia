<?php
// app/lib/crm/kb.php — Care CRM knowledge base (help-center articles).
//
// Admin-authored articles for self-service deflection. Published articles are
// readable on a PUBLIC help-center page; drafts are admin-only. Plain-text/simple
// body (escaped on output). Bootstrap lib — no @$SECURE; global + guarded; fail-soft.

if (!function_exists('crm_kb_ensure_schema')) {
    function crm_kb_ensure_schema($db): void
    {
        static $done = false;
        if ($done) { return; }
        $done = true;
        try {
            $db->query("CREATE TABLE IF NOT EXISTS `crm_kb_articles` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `slug` VARCHAR(80) NOT NULL,
                `title` VARCHAR(200) NOT NULL,
                `body` MEDIUMTEXT NOT NULL,
                `category` VARCHAR(60) DEFAULT NULL,
                `published` TINYINT(1) NOT NULL DEFAULT 0,
                `views` INT NOT NULL DEFAULT 0,
                `created_by` VARCHAR(255) DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                `updated_at` DATETIME DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uq_slug` (`slug`),
                KEY `idx_pub` (`published`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (\Throwable $e) { error_log('crm_kb_ensure_schema: ' . $e->getMessage()); }
    }
}

if (!function_exists('crm_kb_slugify')) {
    function crm_kb_slugify(string $s): string
    {
        $s = strtolower(trim($s));
        $s = preg_replace('/[^a-z0-9]+/', '-', $s);
        return mb_substr(trim($s, '-'), 0, 80) ?: ('kb-' . substr(md5($s . uniqid('', true)), 0, 8));
    }
}

if (!function_exists('crm_kb_save')) {
    /** Create/update an article. Ensures a unique slug. Returns id or 0. */
    function crm_kb_save($db, int $id, string $title, string $body, string $category, bool $published, string $staffId = ''): int
    {
        $title = mb_substr(trim($title), 0, 200);
        if ($title === '' || trim($body) === '') { return 0; }
        try {
            crm_kb_ensure_schema($db);
            $now = date('Y-m-d H:i:s');
            if ($id > 0) {
                $db->update('crm_kb_articles', [
                    'title' => $title, 'body' => $body,
                    'category' => $category !== '' ? mb_substr($category, 0, 60) : null,
                    'published' => $published ? 1 : 0, 'updated_at' => $now,
                ], ['id' => $id]);
                return $id;
            }
            // New: derive a unique slug.
            $base = crm_kb_slugify($title); $slug = $base; $i = 2;
            while ($db->has('crm_kb_articles', ['slug' => $slug])) { $slug = $base . '-' . $i; $i++; if ($i > 50) { $slug = $base . '-' . substr(md5(uniqid('', true)), 0, 6); break; } }
            $db->insert('crm_kb_articles', [
                'slug' => $slug, 'title' => $title, 'body' => $body,
                'category' => $category !== '' ? mb_substr($category, 0, 60) : null,
                'published' => $published ? 1 : 0, 'created_by' => $staffId !== '' ? $staffId : null, 'created_at' => $now,
            ]);
            return (int) $db->id();
        } catch (\Throwable $e) { error_log('crm_kb_save: ' . $e->getMessage()); return 0; }
    }
}

if (!function_exists('crm_kb_delete')) {
    function crm_kb_delete($db, int $id): bool
    {
        if ($id <= 0) { return false; }
        try { $db->delete('crm_kb_articles', ['id' => $id]); return true; }
        catch (\Throwable $e) { error_log('crm_kb_delete: ' . $e->getMessage()); return false; }
    }
}

if (!function_exists('crm_kb_list')) {
    /** List articles. $publishedOnly for the public help-center; optional search. */
    function crm_kb_list($db, bool $publishedOnly = true, string $q = '', int $limit = 100): array
    {
        try {
            crm_kb_ensure_schema($db);
            $where = [];
            if ($publishedOnly) { $where['published'] = 1; }
            $q = trim($q);
            if ($q !== '') { $where['OR'] = ['title[~]' => $q, 'body[~]' => $q]; }
            $where['ORDER'] = ['updated_at' => 'DESC', 'id' => 'DESC'];
            $where['LIMIT'] = $limit;
            return $db->select('crm_kb_articles', ['id', 'slug', 'title', 'category', 'published', 'views', 'updated_at', 'created_at'], $where) ?: [];
        } catch (\Throwable $e) { error_log('crm_kb_list: ' . $e->getMessage()); return []; }
    }
}

if (!function_exists('crm_kb_get')) {
    /** Fetch one article by slug or id. $publishedOnly gates the public reader. */
    function crm_kb_get($db, string $slugOrId, bool $publishedOnly = true): ?array
    {
        try {
            crm_kb_ensure_schema($db);
            $where = ctype_digit($slugOrId) ? ['id' => (int) $slugOrId] : ['slug' => preg_replace('/[^a-z0-9\-]/', '', strtolower($slugOrId))];
            if ($publishedOnly) { $where = ['AND' => array_merge($where, ['published' => 1])]; }
            return $db->get('crm_kb_articles', '*', $where) ?: null;
        } catch (\Throwable $e) { error_log('crm_kb_get: ' . $e->getMessage()); return null; }
    }
}

if (!function_exists('crm_kb_bump_views')) {
    function crm_kb_bump_views($db, int $id): void
    {
        try { $db->update('crm_kb_articles', ['views[+]' => 1], ['id' => $id]); } catch (\Throwable $e) {}
    }
}
