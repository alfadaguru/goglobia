<?php
// app/lib/traveller_vault.php
//
// REUSABLE DOCUMENT VAULT — documents (passport scan, photo, national ID) attached
// to a saved traveller (user_travellers), so a returning customer reuses them across
// bookings instead of re-uploading every time. Pairs with the existing identity vault
// (gia_travellers.php / user_travellers). See docs/VISA-DOCUMENT-VAULT-SCOPE-2026-11-30.
//
// Security model (the part that must be right):
//   * EVERY function is user-scoped — always filter by user_id so one customer can
//     never read/attach/delete another's documents (IDOR).
//   * Files live under uploads/vault/ and are served ONLY via a guarded route
//     (GET /vault/document/{id}, owner + realpath) — NOT by the public uploads URL.
//   * Uploads validated via secureUploadCheck (real-MIME, anti-polyglot, no SVG).
//   * Attaching to a booking COPIES the file into the booking's own upload path, so a
//     later vault deletion never corrupts a historical booking.
//
// Self-healing schema (mirrors ensureGiaTravellersSchema). Idempotent, fail-soft.

if (!function_exists('ensureTravellerDocumentsSchema')) {
    function ensureTravellerDocumentsSchema($db): void
    {
        static $done = false;
        if ($done) { return; }
        $done = true;
        try {
            $db->query("CREATE TABLE IF NOT EXISTS `user_traveller_documents` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `user_id` varchar(255) NOT NULL,
                `traveller_id` int(11) NOT NULL,
                `doc_type` varchar(48) NOT NULL DEFAULT 'other',
                `title` varchar(191) DEFAULT NULL,
                `file_path` varchar(255) NOT NULL,
                `original_name` varchar(255) DEFAULT NULL,
                `mime` varchar(80) DEFAULT NULL,
                `size_bytes` int(11) NOT NULL DEFAULT 0,
                `expires_on` date DEFAULT NULL,
                `created_at` datetime NOT NULL DEFAULT current_timestamp(),
                `updated_at` datetime DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_user` (`user_id`),
                KEY `idx_user_traveller` (`user_id`,`traveller_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
        } catch (\Throwable $e) {
            error_log('ensureTravellerDocumentsSchema: ' . $e->getMessage());
        }
    }
}

if (!function_exists('vault_allowed_doc_types')) {
    /** Canonical document types the vault accepts. */
    function vault_allowed_doc_types(): array
    {
        return ['passport', 'photo', 'national_id_front', 'national_id_back', 'other'];
    }
}

if (!function_exists('vault_doc_type_normalize')) {
    function vault_doc_type_normalize(string $t): string
    {
        $t = strtolower(trim($t));
        return in_array($t, vault_allowed_doc_types(), true) ? $t : 'other';
    }
}

if (!function_exists('vault_docs_list')) {
    /**
     * List a user's vault documents, optionally filtered to one saved traveller.
     * ALWAYS scoped to the owning user. Returns [] on any error.
     */
    function vault_docs_list($db, string $userId, ?int $travellerId = null): array
    {
        if ($userId === '') { return []; }
        ensureTravellerDocumentsSchema($db);
        $where = ['user_id' => $userId];
        if ($travellerId !== null) { $where['traveller_id'] = $travellerId; }
        $where['ORDER'] = ['created_at' => 'DESC'];
        try {
            return $db->select('user_traveller_documents',
                ['id', 'traveller_id', 'doc_type', 'title', 'file_path', 'original_name', 'mime', 'size_bytes', 'expires_on', 'created_at'],
                $where) ?: [];
        } catch (\Throwable $e) {
            error_log('vault_docs_list: ' . $e->getMessage());
            return [];
        }
    }
}

if (!function_exists('vault_doc_get')) {
    /** Fetch ONE vault document, scoped to the owning user. Null if not theirs. */
    function vault_doc_get($db, string $userId, int $id): ?array
    {
        if ($userId === '' || $id <= 0) { return null; }
        ensureTravellerDocumentsSchema($db);
        try {
            $row = $db->get('user_traveller_documents', '*', ['AND' => ['id' => $id, 'user_id' => $userId]]);
            return is_array($row) ? $row : null;
        } catch (\Throwable $e) {
            error_log('vault_doc_get: ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('vault_doc_add')) {
    /**
     * Validate + store an uploaded file as a vault document for a saved traveller.
     * The traveller MUST belong to this user. File is validated via secureUploadCheck
     * and written under uploads/vault/<user-hash>/ with a random, MIME-derived name.
     *
     * @param array       $file       a $_FILES[...] entry
     * @param string|null $expiresOn  optional Y-m-d (e.g. passport expiry)
     * @return array{ok:bool, id?:int, message?:string}
     */
    function vault_doc_add($db, string $userId, int $travellerId, array $file, string $docType, ?string $title = null, ?string $expiresOn = null): array
    {
        if ($userId === '') { return ['ok' => false, 'message' => 'Login required.']; }
        ensureTravellerDocumentsSchema($db);

        // The traveller must be this user's.
        if (function_exists('ensureGiaTravellersSchema')) { ensureGiaTravellersSchema($db); }
        $owns = $db->get('user_travellers', ['id'], ['AND' => ['id' => $travellerId, 'user_id' => $userId]]);
        if (!$owns) { return ['ok' => false, 'message' => 'Traveller not found.']; }

        if (!function_exists('secureUploadCheck')) {
            return ['ok' => false, 'message' => 'Upload validation unavailable.'];
        }
        $chk = secureUploadCheck($file, ['pdf', 'png', 'jpg', 'jpeg', 'webp'], 8 * 1024 * 1024);
        if (empty($chk['ok'])) {
            return ['ok' => false, 'message' => (string) ($chk['error'] ?? 'Invalid file.')];
        }
        $ext = (string) $chk['ext'];

        // Per-user subdir keyed by a hash of the user id (no raw id on disk).
        $sub = substr(hash('sha256', $userId), 0, 16);
        $dirFs  = rtrim((string) uploads, '/') . '/vault/' . $sub . '/';
        $relWeb = 'uploads/vault/' . $sub . '/';
        if (!is_dir($dirFs)) { @mkdir($dirFs, 0755, true); }

        $fname = 'vault_' . vault_doc_type_normalize($docType) . '_' . bin2hex(random_bytes(10)) . '.' . $ext;
        if (!move_uploaded_file($file['tmp_name'], $dirFs . $fname)) {
            return ['ok' => false, 'message' => 'Could not save the file.'];
        }
        @chmod($dirFs . $fname, 0644);

        $exp = null;
        if ($expiresOn !== null && $expiresOn !== '') {
            $d = \DateTime::createFromFormat('Y-m-d', $expiresOn);
            if ($d && $d->format('Y-m-d') === $expiresOn) { $exp = $expiresOn; }
        }

        try {
            $db->insert('user_traveller_documents', [
                'user_id'       => $userId,
                'traveller_id'  => $travellerId,
                'doc_type'      => vault_doc_type_normalize($docType),
                'title'         => $title !== null && $title !== '' ? mb_substr($title, 0, 191) : null,
                'file_path'     => $relWeb . $fname,
                'original_name' => mb_substr((string) ($file['name'] ?? ''), 0, 255),
                'mime'          => mb_substr((string) ($chk['mime'] ?? ''), 0, 80),
                'size_bytes'    => (int) ($file['size'] ?? 0),
                'expires_on'    => $exp,
                'created_at'    => date('Y-m-d H:i:s'),
            ]);
            return ['ok' => true, 'id' => (int) $db->id()];
        } catch (\Throwable $e) {
            @unlink($dirFs . $fname);
            error_log('vault_doc_add: ' . $e->getMessage());
            return ['ok' => false, 'message' => 'Could not save the document.'];
        }
    }
}

if (!function_exists('vault_doc_delete')) {
    /** Delete a vault document (DB row + file), scoped to the owning user. */
    function vault_doc_delete($db, string $userId, int $id): bool
    {
        $row = vault_doc_get($db, $userId, $id);
        if (!$row) { return false; }
        try {
            $db->delete('user_traveller_documents', ['AND' => ['id' => $id, 'user_id' => $userId]]);
        } catch (\Throwable $e) {
            error_log('vault_doc_delete: ' . $e->getMessage());
            return false;
        }
        // Best-effort file removal; realpath-contain to uploads/vault before unlinking.
        $rel = str_replace('\\', '/', ltrim((string) ($row['file_path'] ?? ''), '/'));
        if (strpos($rel, 'uploads/vault/') === 0) {
            $full = rtrim((string) uploads, '/') . '/' . substr($rel, strlen('uploads/'));
            $real = realpath($full);
            $base = realpath(rtrim((string) uploads, '/') . '/vault');
            if ($real !== false && $base !== false && strpos($real, $base) === 0 && is_file($real)) {
                @unlink($real);
            }
        }
        return true;
    }
}

if (!function_exists('vault_doc_copy_to')) {
    /**
     * Copy a vault document's FILE into a destination subtree (e.g. uploads/visa/) and
     * return the new web-relative path, so a booking owns its own immutable copy
     * (vault deletion never corrupts a past booking). User-scoped. Returns '' on failure.
     *
     * @param string $destRelDir e.g. 'uploads/visa/' (web-relative, must live under uploads/)
     */
    function vault_doc_copy_to($db, string $userId, int $id, string $destRelDir): string
    {
        $row = vault_doc_get($db, $userId, $id);
        if (!$row) { return ''; }

        $srcRel = str_replace('\\', '/', ltrim((string) ($row['file_path'] ?? ''), '/'));
        if (strpos($srcRel, 'uploads/vault/') !== 0 || strpos($srcRel, '..') !== false) { return ''; }
        $srcFull = rtrim((string) uploads, '/') . '/' . substr($srcRel, strlen('uploads/'));
        $srcReal = realpath($srcFull);
        $vaultBase = realpath(rtrim((string) uploads, '/') . '/vault');
        if ($srcReal === false || $vaultBase === false || strpos($srcReal, $vaultBase) !== 0 || !is_file($srcReal)) {
            return '';
        }

        // Destination must be a web-relative dir under uploads/.
        $destRelDir = rtrim(str_replace('\\', '/', ltrim($destRelDir, '/')), '/') . '/';
        if (strpos($destRelDir, 'uploads/') !== 0 || strpos($destRelDir, '..') !== false) { return ''; }
        $destFsDir = rtrim((string) uploads, '/') . '/' . substr($destRelDir, strlen('uploads/'));
        if (!is_dir($destFsDir)) { @mkdir($destFsDir, 0755, true); }

        $ext = strtolower(pathinfo($srcReal, PATHINFO_EXTENSION)) ?: 'dat';
        $fname = 'vault_copy_' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (!@copy($srcReal, $destFsDir . $fname)) { return ''; }
        @chmod($destFsDir . $fname, 0644);
        return $destRelDir . $fname;
    }
}
