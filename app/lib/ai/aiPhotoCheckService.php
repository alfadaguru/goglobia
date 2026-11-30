<?php

namespace App\lib\ai;

/**
 * AI passport/visa PHOTO COMPLIANCE CHECKER (Tier 1).
 *
 * Sibling of aiExtractionService, but instead of reading passport TEXT it asks the
 * configured vision model to JUDGE a head-shot against common ICAO / visa-photo rules
 * and returns a structured, advisory verdict (per-rule pass/warn/fail + a summary).
 * It reuses the SAME provider config chain, upload validation, rate limit and billing-
 * safe error handling as the OCR service; it does NOT touch the shared providers (which
 * are hard-coded to the passport-extraction prompt), issuing its own vision call via the
 * shared aiHttpPost primitive with a photo-rubric prompt.
 *
 * ADVISORY ONLY: the verdict guides the customer; it never blocks submission and never
 * claims embassy acceptance — the embassy is the authority.
 */
class aiPhotoCheckService
{
    private $db;

    /** The rules we ask the model to assess. Keep in sync with the prompt + the UI. */
    public const RULES = [
        'face_visible'    => 'Face clearly visible, centered, facing the camera',
        'neutral'         => 'Neutral expression, mouth closed, eyes open',
        'head_size'       => 'Head fills roughly 70–80% of the frame height',
        'background'      => 'Plain, light, uniform background (white/off-white/light grey)',
        'lighting'        => 'Even lighting, no harsh shadows or over/under-exposure',
        'no_obstruction'  => 'Nothing covering the face (no hat; glasses only if eyes clear, no glare)',
        'single_person'   => 'Exactly one person, no other faces or hands in frame',
        'quality'         => 'Sharp and high enough resolution, not blurry or pixelated',
    ];

    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * @return array{status:bool,message:string,verdict?:array,error_code?:string}
     */
    public function checkUpload(array $file, string $bookingHash): array
    {
        if (!function_exists('passportAiIsEnabled') || !passportAiIsEnabled($this->db)) {
            return $this->fail('AI_DISABLED', 'Photo checking is currently disabled.');
        }

        $chain = function_exists('passportAiProviderConfigChain') ? passportAiProviderConfigChain($this->db) : [];
        if ($chain === [] && function_exists('passportAiActiveProviderConfig')) {
            $single = passportAiActiveProviderConfig($this->db);
            if (is_array($single)) { $chain = [$single]; }
        }
        if ($chain === []) {
            return $this->fail('AI_NOT_CONFIGURED', 'Photo AI is not configured. Add a valid API key under Admin → Settings → AI.');
        }
        $config = $chain[0];

        if ($bookingHash === '' || !preg_match('/^[a-f0-9]{16}$/', $bookingHash)) {
            return $this->fail('AI_INVALID_BOOKING', 'Invalid booking session.');
        }
        if (!$this->db->get('logs_bookings', ['hash'], ['hash' => $bookingHash])) {
            return $this->fail('AI_INVALID_BOOKING', 'Booking session not found.');
        }
        if (!$this->checkRateLimit($bookingHash)) {
            return $this->fail('AI_RATE_LIMITED', 'Too many photo checks. Please wait a few minutes and try again.');
        }

        $validation = $this->validateImage($file, $config);
        if ($validation['status'] !== true) {
            return $validation;
        }

        $binary = @file_get_contents($validation['tmp_path']);
        if ($binary === false || $binary === '') {
            return $this->fail('AI_CORRUPT_IMAGE', 'The uploaded photo could not be read. Please try another image.');
        }

        // Walk the key chain; fail over on key-fixable errors (same policy as OCR).
        $result = null;
        for ($ci = 0; $ci < count($chain); $ci++) {
            $cfg = $chain[$ci];
            error_log('[ai] photo_check_initiated ' . json_encode(['provider' => $cfg['key'] ?? '?', 'booking' => substr($bookingHash, 0, 6) . '…']));

            $result = $this->callVision($cfg, $binary, $validation['mime']);
            if (!empty($result['status'])) { break; }

            $errCode = (string) ($result['error_code'] ?? 'UNKNOWN');
            $failover = in_array($errCode, ['AI_INVALID_API_KEY', 'AI_QUOTA_EXCEEDED', 'AI_PROVIDER_UNAVAILABLE', 'AI_PROVIDER_UNSUPPORTED'], true);
            if ($failover && ($ci + 1) < count($chain)) {
                error_log('[ai] photo check key failed (' . $errCode . ') — trying next backup key');
                continue;
            }
            break;
        }

        if (empty($result['status'])) {
            return [
                'status' => false,
                'message' => (string) ($result['message'] ?? 'Could not check the photo. Please try again or upload manually.'),
                'error_code' => (string) ($result['error_code'] ?? 'AI_PROVIDER_UNAVAILABLE'),
            ];
        }

        return [
            'status' => true,
            'message' => 'Photo checked.',
            'verdict' => $result['verdict'],
        ];
    }

    /**
     * Dispatch the vision call per provider. Reuses aiHttpPost. Returns either
     * {status:true, verdict:[...]} or {status:false, error_code, message}.
     */
    private function callVision(array $cfg, string $binary, string $mime): array
    {
        $provider = strtolower((string) ($cfg['key'] ?? ''));
        $apiKey   = trim((string) ($cfg['api_key'] ?? ''));
        $model    = trim((string) ($cfg['model'] ?? ''));
        $endpoint = trim((string) ($cfg['endpoint'] ?? ''));
        $timeout  = max(5, (int) ($cfg['timeout'] ?? 30));
        if ($apiKey === '') {
            return ['status' => false, 'error_code' => 'AI_NOT_CONFIGURED', 'message' => 'Photo AI is not configured.'];
        }
        if (!function_exists('aiHttpPost')) {
            return ['status' => false, 'error_code' => 'AI_PROVIDER_UNAVAILABLE', 'message' => 'AI HTTP helper missing.'];
        }

        $prompt = $this->prompt();
        $b64 = base64_encode($binary);

        if ($provider === 'claude') {
            $endpoint = $endpoint !== '' ? $endpoint : 'https://api.anthropic.com/v1/messages';
            $model = $model !== '' ? $model : 'claude-sonnet-4-6';
            $payload = [
                'model' => $model,
                'max_tokens' => 1024,
                'messages' => [[
                    'role' => 'user',
                    'content' => [
                        ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mime, 'data' => $b64]],
                        ['type' => 'text', 'text' => $prompt],
                    ],
                ]],
            ];
            $http = aiHttpPost($endpoint, $payload, [
                'Content-Type: application/json',
                'x-api-key: ' . $apiKey,
                'anthropic-version: 2023-06-01',
            ], $timeout);
            return $this->parseHttp($http, 'claude');
        }

        if ($provider === 'openai') {
            $endpoint = $endpoint !== '' ? $endpoint : 'https://api.openai.com/v1/chat/completions';
            $model = $model !== '' ? $model : 'gpt-4o';
            $payload = [
                'model' => $model,
                'max_tokens' => 1024,
                'messages' => [[
                    'role' => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => $prompt],
                        ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $mime . ';base64,' . $b64]],
                    ],
                ]],
            ];
            $http = aiHttpPost($endpoint, $payload, [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $apiKey,
            ], $timeout);
            return $this->parseHttp($http, 'openai');
        }

        if ($provider === 'gemini') {
            $model = $model !== '' ? $model : 'gemini-2.0-flash';
            $base = $endpoint !== '' ? $endpoint : 'https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent';
            $url = str_replace('{model}', $model, $base) . (strpos($base, 'key=') === false ? ('?key=' . $apiKey) : '');
            $payload = [
                'contents' => [[
                    'parts' => [
                        ['text' => $prompt],
                        ['inline_data' => ['mime_type' => $mime, 'data' => $b64]],
                    ],
                ]],
            ];
            $http = aiHttpPost($url, $payload, ['Content-Type: application/json'], $timeout);
            return $this->parseHttp($http, 'gemini');
        }

        return ['status' => false, 'error_code' => 'AI_PROVIDER_UNSUPPORTED', 'message' => 'The selected AI provider is not available for photo checks yet.'];
    }

    /** Normalize an aiHttpPost result + provider payload into a verdict or a clean error. */
    private function parseHttp(array $http, string $provider): array
    {
        $code = (int) ($http['http'] ?? 0);
        $json = $http['json'] ?? null;

        if ($code >= 400 || empty($http['ok'])) {
            $msg = '';
            if (is_array($json)) {
                $msg = (string) ($json['error']['message'] ?? ($json['error']['status'] ?? ''));
            }
            error_log('[ai][' . $provider . '] photo http_error http=' . $code . ' msg=' . $msg);
            if ($code === 429 || stripos($msg, 'rate') !== false || stripos($msg, 'quota') !== false || stripos($msg, 'credit') !== false || stripos($msg, 'billing') !== false) {
                return ['status' => false, 'error_code' => 'AI_QUOTA_EXCEEDED', 'message' => $msg !== '' ? ('Photo AI unavailable: ' . $msg) : 'Photo AI quota/rate limit reached. Try again later.'];
            }
            if ($code === 401 || $code === 403 || stripos($msg, 'api key') !== false) {
                return ['status' => false, 'error_code' => 'AI_INVALID_API_KEY', 'message' => 'Photo AI key is invalid.'];
            }
            return ['status' => false, 'error_code' => 'AI_PROVIDER_UNAVAILABLE', 'message' => $msg !== '' ? ('Photo check failed: ' . $msg) : 'Photo service is temporarily unavailable.'];
        }

        // Pull the model's text out per provider shape.
        $text = '';
        if ($provider === 'claude') {
            foreach ((array) ($json['content'] ?? []) as $block) {
                if (($block['type'] ?? '') === 'text') { $text .= (string) ($block['text'] ?? ''); }
            }
        } elseif ($provider === 'openai') {
            $text = (string) ($json['choices'][0]['message']['content'] ?? '');
        } elseif ($provider === 'gemini') {
            foreach ((array) ($json['candidates'][0]['content']['parts'] ?? []) as $part) {
                $text .= (string) ($part['text'] ?? '');
            }
        }

        $verdict = $this->parseVerdict($text);
        if ($verdict === null) {
            return ['status' => false, 'error_code' => 'AI_EXTRACTION_FAILED', 'message' => 'The photo could not be assessed. Please try a clearer image.'];
        }
        return ['status' => true, 'verdict' => $verdict];
    }

    /** Parse the model's JSON into a normalized verdict (defensive: strip code fences). */
    private function parseVerdict(string $text): ?array
    {
        $text = trim($text);
        if ($text === '') { return null; }
        // Strip ```json fences if present.
        $text = preg_replace('/^```[a-z]*\s*|\s*```$/i', '', $text) ?? $text;
        // Grab the first {...} block.
        if (preg_match('/\{.*\}/s', $text, $m)) { $text = $m[0]; }
        $parsed = json_decode($text, true);
        if (!is_array($parsed)) { return null; }

        $checks = [];
        $rawChecks = is_array($parsed['checks'] ?? null) ? $parsed['checks'] : [];
        foreach (self::RULES as $key => $label) {
            $row = $rawChecks[$key] ?? null;
            $result = 'warn';
            $note = '';
            if (is_array($row)) {
                $result = strtolower((string) ($row['result'] ?? 'warn'));
                $note = (string) ($row['note'] ?? '');
            } elseif (is_string($row)) {
                $result = strtolower($row);
            }
            if (!in_array($result, ['pass', 'warn', 'fail'], true)) { $result = 'warn'; }
            $checks[] = [
                'key' => $key,
                'label' => $label,
                'result' => $result,
                'note' => mb_substr($note, 0, 200),
            ];
        }

        $fails = array_filter($checks, fn($c) => $c['result'] === 'fail');
        $warns = array_filter($checks, fn($c) => $c['result'] === 'warn');
        $overall = count($fails) > 0 ? 'fail' : (count($warns) > 0 ? 'warn' : 'pass');

        $summary = (string) ($parsed['summary'] ?? '');
        if ($summary === '') {
            $summary = $overall === 'pass'
                ? 'This photo looks good against the common requirements.'
                : ($overall === 'warn'
                    ? 'This photo may be acceptable, but review the flagged points.'
                    : 'This photo likely needs to be retaken — see the failed points.');
        }

        return [
            'overall' => $overall,
            'summary' => mb_substr($summary, 0, 300),
            'checks' => $checks,
        ];
    }

    private function prompt(): string
    {
        $rules = '';
        foreach (self::RULES as $key => $label) {
            $rules .= "- \"$key\": $label\n";
        }
        return "You are a strict passport/visa photo compliance assistant. Assess the attached photo against standard ICAO / visa head-shot requirements.\n\n"
            . "Evaluate EACH of these rules and judge it \"pass\", \"warn\" (borderline), or \"fail\":\n"
            . $rules
            . "\nReturn ONLY a JSON object, no prose, no markdown fences, in EXACTLY this shape:\n"
            . "{\n  \"checks\": {\n    \"face_visible\": {\"result\": \"pass|warn|fail\", \"note\": \"short reason\"},\n    \"neutral\": {\"result\": \"...\", \"note\": \"...\"},\n    \"head_size\": {\"result\": \"...\", \"note\": \"...\"},\n    \"background\": {\"result\": \"...\", \"note\": \"...\"},\n    \"lighting\": {\"result\": \"...\", \"note\": \"...\"},\n    \"no_obstruction\": {\"result\": \"...\", \"note\": \"...\"},\n    \"single_person\": {\"result\": \"...\", \"note\": \"...\"},\n    \"quality\": {\"result\": \"...\", \"note\": \"...\"}\n  },\n  \"summary\": \"one short sentence of overall guidance\"\n}\n"
            . "Keep every note under 15 words. Be honest and specific. Do NOT claim the photo is guaranteed to be accepted by any embassy.";
    }

    private function validateImage(array $file, array $config): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return $this->fail('AI_UPLOAD_FAILED', 'No photo was uploaded.');
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            return $this->fail('AI_UPLOAD_FAILED', 'Invalid upload.');
        }
        $maxSize = (int) ($config['max_file_size'] ?? 5242880);
        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > $maxSize) {
            $mb = max(1, (int) round($maxSize / 1048576));
            return $this->fail('AI_FILE_TOO_LARGE', "Photo is too large. Maximum size is {$mb} MB.");
        }
        $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        $allowed = ['jpg', 'jpeg', 'png', 'webp'];
        if ($ext === '' || !in_array($ext, $allowed, true)) {
            return $this->fail('AI_INVALID_FILE_TYPE', 'Unsupported file type. Please upload a JPG, PNG, or WEBP photo.');
        }
        $mimeMap = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
        $mime = $finfo ? (string) finfo_file($finfo, $tmp) : '';
        if ($finfo) { finfo_close($finfo); }
        if ($mime === '' || ($mimeMap[$ext] ?? '') !== $mime) {
            return $this->fail('AI_INVALID_FILE_TYPE', 'The file content does not match a supported image type.');
        }
        $info = @getimagesize($tmp);
        if ($info === false) {
            return $this->fail('AI_CORRUPT_IMAGE', 'The image appears corrupted. Please try another file.');
        }
        if ((int) ($info[0] ?? 0) < 150 || (int) ($info[1] ?? 0) < 150) {
            return $this->fail('AI_LOW_RESOLUTION', 'The photo is too small. Please use a larger, clearer image.');
        }
        return ['status' => true, 'tmp_path' => $tmp, 'mime' => $mime, 'extension' => $ext];
    }

    private function checkRateLimit(string $bookingHash): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
        $now = time();
        $window = 900;
        $max = 10;
        if (!isset($_SESSION['ai_photo_rate']) || !is_array($_SESSION['ai_photo_rate'])) {
            $_SESSION['ai_photo_rate'] = [];
        }
        $entry = $_SESSION['ai_photo_rate'][$bookingHash] ?? ['start' => $now, 'count' => 0];
        if (($now - (int) $entry['start']) > $window) { $entry = ['start' => $now, 'count' => 0]; }
        if ((int) $entry['count'] >= $max) {
            $_SESSION['ai_photo_rate'][$bookingHash] = $entry;
            return false;
        }
        $entry['count'] = (int) $entry['count'] + 1;
        $_SESSION['ai_photo_rate'][$bookingHash] = $entry;
        return true;
    }

    private function fail(string $code, string $message): array
    {
        return ['status' => false, 'message' => $message, 'error_code' => $code];
    }
}
