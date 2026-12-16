<?php
$requirements = [
    'name' => 'Green API',
    'fields' => ['instance_id', 'token'],
    'icon' => 'call'
];

class GreenapiProvider {
    private $config;
    private $lastError;
    private $baseUrl = 'https://api.green-api.com';

    public function __construct($config) {
        $this->config = $config;
        // Green API recommends the INSTANCE-SPECIFIC host (https://{first4ofId}.api
        // .greenapi.com) over the generic one "to avoid technical issues". Derive it
        // from instance_id so sends + SetSettings hit the right endpoint; an explicit
        // config['api_url'] overrides; falls back to the generic host.
        $explicit = trim((string) ($config['api_url'] ?? ''));
        if ($explicit !== '' && preg_match('#^https://[a-z0-9.\-]+$#i', rtrim($explicit, '/'))) {
            $this->baseUrl = rtrim($explicit, '/');
        } else {
            $iid = preg_replace('/[^0-9]/', '', (string) ($config['instance_id'] ?? ''));
            if (strlen($iid) >= 4) {
                $this->baseUrl = 'https://' . substr($iid, 0, 4) . '.api.greenapi.com';
            }
        }
    }

    /** The resolved instance API host (so callers like SetSettings use the same). */
    public function getBaseUrl() { return $this->baseUrl; }

    /**
     * Send a file by PUBLIC URL (sendFileByUrl). This goes through the normal API
     * host (the SAME alive host as text sends), NOT the separate media-upload host
     * which is frequently unreachable (times out / NXDOMAIN) and has no reliable
     * per-instance address. So this is the PREFERRED way to deliver a document
     * (e.g. the ticket PDF) when we have a publicly-fetchable URL for it.
     * Verified live: returns HTTP 200 + idMessage on the instance API host.
     *
     * @param string $to       recipient phone
     * @param string $urlFile  a PUBLICLY reachable URL to the file
     * @param string $fileName file name shown to the recipient (incl. extension)
     * @param string $caption  optional caption (<=1024)
     */
    public function sendFileByUrl($to, $urlFile, $fileName = '', $caption = '') {
        try {
            if (empty($this->config['instance_id']) || empty($this->config['token'])) {
                throw new Exception('Green API configuration incomplete.');
            }
            if (!is_string($urlFile) || !preg_match('#^https?://#i', $urlFile)) {
                throw new Exception('A public file URL is required for sendFileByUrl.');
            }
            $phone  = $this->cleanPhoneNumber($to);
            // Same silent-drop guard as send(): a document to a non-WhatsApp number is
            // accepted by Green API (returns an idMessage) but never delivered. Fail
            // closed on a DEFINITIVE non-user so a ticket/QR isn't logged as 'sent' into
            // the void. null (inconclusive check) / true proceeds. Opt-out via config.
            if (empty($this->config['skip_whatsapp_check']) && $this->checkWhatsapp($phone) === false) {
                $this->lastError = 'recipient is not a WhatsApp user (' . $phone . ')';
                error_log('Green API sendFileByUrl skipped: ' . $this->lastError);
                return false;
            }
            if ($fileName === '') { $fileName = basename(parse_url($urlFile, PHP_URL_PATH) ?: 'file'); }

            $payload = [
                'chatId'   => $phone . '@c.us',
                'urlFile'  => $urlFile,
                'fileName' => $fileName,
            ];
            if ($caption !== '') { $payload['caption'] = mb_substr((string) $caption, 0, 1024); }

            $instanceId = $this->config['instance_id'];
            $token      = $this->config['token'];
            // API host (alive) — token is a path segment; NEVER log this URL.
            $url = $this->baseUrl . "/waInstance{$instanceId}/sendFileByUrl/{$token}";

            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($payload),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
                CURLOPT_CONNECTTIMEOUT => 10,   // fail fast if the API host is unreachable
                CURLOPT_TIMEOUT => 40,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($curlError) {
                error_log("Green API sendFileByUrl CURL error (HTTP {$httpCode})");
                $this->lastError = 'CURL Error: ' . $curlError;
                return false;
            }
            $responseData = json_decode((string) $response, true);
            if ($httpCode === 200 && isset($responseData['idMessage'])) { return true; }
            $this->lastError = "HTTP {$httpCode}: " . $this->getErrorMessage($httpCode, $responseData);
            error_log('Green API sendFileByUrl failed: ' . $this->lastError);
            return false;
        } catch (Exception $e) {
            $this->lastError = $e->getMessage();
            error_log('Green API sendFileByUrl Error: ' . $e->getMessage());
            return false;
        }
    }

    public function send($to, $to_name, $message, $subject = null, $from_name = null) {
        try {
            // Validate required configuration
            if (empty($this->config['instance_id']) || empty($this->config['token'])) {
                throw new Exception('Green API configuration incomplete. Instance ID and Token are required.');
            }

            // Clean phone number
            $phone = $this->cleanPhoneNumber($to);
            $chatId = $phone . '@c.us';

            // Pre-flight: WhatsApp SILENTLY DROPS messages to numbers that aren't
            // registered WhatsApp accounts — Green API still returns an idMessage, so
            // the send looks "successful" while nothing is delivered (verified live:
            // a placeholder number like 2348023456789 returns existsWhatsapp=false but
            // sendMessage returns success). That is the classic "email arrives, WhatsApp
            // silent" symptom. Fail CLOSED with a distinct, loggable reason so a bad/
            // mistyped number surfaces in logs_notification instead of a false success.
            // Opt-out via config['skip_whatsapp_check']=true (saves one API call) if an
            // operator only ever sends to pre-validated numbers.
            if (empty($this->config['skip_whatsapp_check'])) {
                $exists = $this->checkWhatsapp($phone);
                if ($exists === false) {
                    $this->lastError = 'recipient is not a WhatsApp user (' . $phone . ')';
                    error_log('Green API send skipped: ' . $this->lastError);
                    return false;
                }
                // $exists === null => check itself failed (network/etc); don't block the
                // send on an inconclusive check — fall through and attempt delivery.
            }

            // Prepare message data
            $messageData = [
                'chatId' => $chatId,
                'message' => $message
            ];

            // Send message via Green API
            $result = $this->sendWhatsAppMessage($messageData);

            if ($result['success']) {
                return true;
            } else {
                throw new Exception($result['message']);
            }

        } catch (Exception $e) {
            $this->lastError = $e->getMessage();
            error_log("Green API Error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Check whether a phone number is a registered WhatsApp account, via Green API's
     * checkWhatsapp endpoint:
     *   POST {apiHost}/waInstance{id}/checkWhatsapp/{token}  body: {"phoneNumber": <int>}
     *   -> {"existsWhatsapp": true|false}
     * (https://green-api.com/en/docs/api/service/CheckWhatsapp/)
     *
     * Returns:
     *   true  -> number IS on WhatsApp (safe to send)
     *   false -> number is NOT on WhatsApp (a send would be silently dropped)
     *   null  -> the check itself was inconclusive (network/HTTP/parse error) — the
     *            caller should NOT treat this as "not on WhatsApp".
     *
     * @param string $phone digits-only international number (already cleaned)
     * @return bool|null
     */
    public function checkWhatsapp($phone) {
        $digits = preg_replace('/[^\d]/', '', (string) $phone);
        if ($digits === '' || empty($this->config['instance_id']) || empty($this->config['token'])) {
            return null;
        }
        // Token is a URL path segment (Green API design) — NEVER log this URL.
        $url = $this->baseUrl . '/waInstance' . $this->config['instance_id']
             . '/checkWhatsapp/' . $this->config['token'];
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['phoneNumber' => (int) $digits]),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError || $httpCode !== 200) {
            error_log('Green API checkWhatsapp inconclusive (HTTP ' . $httpCode . ')');
            return null; // inconclusive — do not block the send
        }
        $data = json_decode((string) $response, true);
        if (!is_array($data) || !array_key_exists('existsWhatsapp', $data)) {
            return null;
        }
        return (bool) $data['existsWhatsapp'];
    }

    /**
     * Send a FILE (e.g. the ticket PDF) to a WhatsApp chat via Green API's
     * sendFileByUpload (multipart upload — no public URL needed). Verified against
     * https://green-api.com/en/docs/api/sending/SendFileByUpload/ :
     *   POST {mediaHost}/waInstance{id}/sendFileByUpload/{token}  (multipart/form-data)
     *   fields: chatId, file, fileName, caption(<=1024). Max 100MB. Returns idMessage.
     * Green API recommends the media.green-api.com host for uploads; an explicit
     * config['media_url'] overrides. Returns true on success, false otherwise.
     *
     * @param string $to       recipient phone (any format; cleaned here)
     * @param string $filePath absolute path to a readable local file
     * @param string $fileName file name shown to the recipient (must include ext)
     * @param string $caption  optional caption (<=1024 chars)
     */
    public function sendFile($to, $filePath, $fileName = '', $caption = '') {
        try {
            if (empty($this->config['instance_id']) || empty($this->config['token'])) {
                throw new Exception('Green API configuration incomplete. Instance ID and Token are required.');
            }
            if (!is_string($filePath) || $filePath === '' || !is_file($filePath) || !is_readable($filePath)) {
                throw new Exception('File not found or not readable for WhatsApp upload.');
            }
            // 100MB cap per Green API docs — guard before uploading.
            $size = @filesize($filePath);
            if ($size !== false && $size > 100 * 1024 * 1024) {
                throw new Exception('File exceeds the 100MB WhatsApp upload limit.');
            }

            $phone  = $this->cleanPhoneNumber($to);
            // Silent-drop guard (same as send()/sendFileByUrl): don't upload a document
            // to a confirmed non-WhatsApp number and report it 'sent'.
            if (empty($this->config['skip_whatsapp_check']) && $this->checkWhatsapp($phone) === false) {
                $this->lastError = 'recipient is not a WhatsApp user (' . $phone . ')';
                error_log('Green API sendFile skipped: ' . $this->lastError);
                return false;
            }
            $chatId = $phone . '@c.us';
            if ($fileName === '') { $fileName = basename($filePath); }

            $instanceId = $this->config['instance_id'];
            $token      = $this->config['token'];

            // Media host for uploads. Order: explicit config['media_url'] (the value
            // from the Green API console, the only guaranteed-correct host for an
            // instance) -> the instance-specific host -> the generic host. The media
            // host that actually serves a given instance varies, so an operator can
            // set media_url explicitly; we derive a sensible default otherwise.
            $mediaHost = trim((string) ($this->config['media_url'] ?? ''));
            if ($mediaHost !== '' && preg_match('#^https://[a-z0-9.\-]+$#i', rtrim($mediaHost, '/'))) {
                $mediaHost = rtrim($mediaHost, '/');
            } else {
                $mediaHost = 'https://media.green-api.com';
            }
            // Token is a URL path segment (Green API design) — NEVER log this URL.
            $url = $mediaHost . "/waInstance{$instanceId}/sendFileByUpload/{$token}";

            // Resolve a sane MIME so the recipient's client previews the document.
            $mime = 'application/octet-stream';
            if (function_exists('finfo_open')) {
                $fi = finfo_open(FILEINFO_MIME_TYPE);
                if ($fi) { $detected = finfo_file($fi, $filePath); finfo_close($fi); if (is_string($detected) && $detected !== '') { $mime = $detected; } }
            } elseif (strtolower((string) pathinfo($fileName, PATHINFO_EXTENSION)) === 'pdf') {
                $mime = 'application/pdf';
            }

            $postFields = [
                'chatId'   => $chatId,
                'fileName' => $fileName,
                'file'     => new \CURLFile($filePath, $mime, $fileName),
            ];
            if ($caption !== '') { $postFields['caption'] = mb_substr((string) $caption, 0, 1024); }

            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $postFields,   // array => multipart/form-data
                // The media upload host (media.green-api.com) is frequently DOWN
                // (504/500/NXDOMAIN in prod). A 120s total meant a dead host could
                // block the caller for 2 minutes before we fall back to text — and on
                // a synchronous notify path that stalls the page. Fail FAST: a 10s
                // connect timeout drops a dead host almost immediately, and a 45s total
                // still allows a genuinely-slow-but-alive upload to finish.
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 45,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($curlError) {
                error_log("Green API sendFile CURL error (HTTP {$httpCode})");
                $this->lastError = 'CURL Error: ' . $curlError;
                return false;
            }

            $responseData = json_decode((string) $response, true);
            if ($httpCode === 200 && isset($responseData['idMessage'])) {
                return true;
            }
            $this->lastError = "HTTP {$httpCode}: " . $this->getErrorMessage($httpCode, $responseData);
            error_log('Green API sendFile failed: ' . $this->lastError);
            return false;

        } catch (Exception $e) {
            $this->lastError = $e->getMessage();
            error_log('Green API sendFile Error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Send an INTERACTIVE reply-buttons message via Green API (BETA per Green API
     * docs — "may work unstably"). Verified against
     * https://green-api.com/en/docs/api/sending/SendInteractiveButtonsReply/ :
     *   POST {apiHost}/waInstance{id}/sendInteractiveButtonsReply/{token}
     *   body: { chatId, body, buttons:[{buttonId,buttonText}], header?, footer? }
     *   MAX 3 buttons, buttonText <= 25 chars. Returns idMessage.
     * The caller is responsible for keeping choices <= 3 (Green API has NO working
     * list method — SendListMessage is archived/403). Returns true on success.
     *
     * @param string $to      recipient phone
     * @param string $body    message text
     * @param array  $buttons [ ['buttonId'=>string,'buttonText'=>string], ... ] (<=3)
     * @param string $header  optional title
     * @param string $footer  optional footer
     */
    public function sendInteractiveButtons($to, $body, array $buttons, $header = '', $footer = '') {
        try {
            if (empty($this->config['instance_id']) || empty($this->config['token'])) {
                throw new Exception('Green API configuration incomplete.');
            }
            $buttons = array_values(array_filter($buttons, static function ($b) {
                return is_array($b) && trim((string) ($b['buttonText'] ?? '')) !== '';
            }));
            if ($buttons === []) { return false; }
            // Green API hard cap: max 3 buttons, 25-char text, unique ids.
            $buttons = array_slice($buttons, 0, 3);
            foreach ($buttons as $i => &$b) {
                $b = [
                    'buttonId'   => (string) ($b['buttonId'] ?? ('b' . ($i + 1))),
                    'buttonText' => mb_substr(trim((string) $b['buttonText']), 0, 25),
                ];
            }
            unset($b);

            $phone  = $this->cleanPhoneNumber($to);
            $payload = [
                'chatId'  => $phone . '@c.us',
                'body'    => (string) $body,
                'buttons' => $buttons,
            ];
            if (trim((string) $header) !== '') { $payload['header'] = (string) $header; }
            if (trim((string) $footer) !== '') { $payload['footer'] = (string) $footer; }

            $instanceId = $this->config['instance_id'];
            $token      = $this->config['token'];
            // Token is a URL path segment — NEVER log this URL.
            $url = $this->baseUrl . "/waInstance{$instanceId}/sendInteractiveButtonsReply/{$token}";

            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($payload),
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
                CURLOPT_TIMEOUT => 30,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($curlError) {
                error_log("Green API sendInteractive CURL error (HTTP {$httpCode})");
                $this->lastError = 'CURL Error: ' . $curlError;
                return false;
            }
            $responseData = json_decode((string) $response, true);
            if ($httpCode === 200 && isset($responseData['idMessage'])) { return true; }
            $this->lastError = "HTTP {$httpCode}: " . $this->getErrorMessage($httpCode, $responseData);
            error_log('Green API sendInteractive failed: ' . $this->lastError);
            return false;

        } catch (Exception $e) {
            $this->lastError = $e->getMessage();
            error_log('Green API sendInteractive Error: ' . $e->getMessage());
            return false;
        }
    }

    private function sendWhatsAppMessage($messageData) {
        $instanceId = $this->config['instance_id'];
        $token = $this->config['token'];
        
        // Green API requires the token as a URL path segment (their REST design),
        // so it CANNOT move to a header. Therefore we must NEVER log this URL — it
        // contains the secret token. Log only a redacted form if needed.
        $url = $this->baseUrl . "/waInstance{$instanceId}/sendMessage/{$token}";

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($messageData),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json'
            ],
            CURLOPT_CONNECTTIMEOUT => 10,   // fail fast on a dead API host (don't hang the notify path)
            CURLOPT_TIMEOUT => 30,
            // SECURITY: verify TLS certs (was false — exposed token + message to MITM).
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        if ($curlError) {
            error_log("Green API CURL error (HTTP {$httpCode})");
        }


        if ($curlError) {
            return [
                'success' => false,
                'message' => 'CURL Error: ' . $curlError
            ];
        }

        $responseData = json_decode($response, true);

        if ($httpCode === 200) {
            if (isset($responseData['idMessage'])) {
                return [
                    'success' => true,
                    'message' => 'WhatsApp message sent successfully',
                    'message_id' => $responseData['idMessage']
                ];
            } else {
                return [
                    'success' => false,
                    'message' => 'Unexpected response format: ' . $response
                ];
            }
        } else {
            $errorMessage = $this->getErrorMessage($httpCode, $responseData);
            return [
                'success' => false,
                'message' => "HTTP {$httpCode}: " . $errorMessage
            ];
        }
    }

    /**
     * Normalise a phone to the digits Green API's chatId needs: FULL international
     * format, country code included, NO '+' and NO leading zero.
     *
     * The previous version only did `ltrim($x,'0')` and NEVER applied a country
     * code — so a national number like 08031234567 became 8031234567 (no country
     * code) and Green API rejected it with "400 Invalid phone number format".
     * Callers pass a mix of shapes (E.164 "+2348031234567", bare international
     * "2348031234567", or national "08031234567"), so this must handle all three:
     *   - already international (starts with a known/long country code) → keep.
     *   - national (leading 0, or too short to be international) → drop the 0 and
     *     prepend the default country code.
     * Default country code: the platform base market (Nigeria, 234) — the rest of
     * the codebase defaults to NG when a country is unknown. An admin-set default
     * can override it via the provider config ('default_country_code').
     */
    private function cleanPhoneNumber($phone) {
        $raw = trim((string) $phone);
        $hadPlus = (strpos($raw, '+') === 0);
        $digits = preg_replace('/[^\d]/', '', $raw);
        if ($digits === '') { return ''; }

        // Default country code (digits only). Config override → else NG (234).
        $defaultCc = preg_replace('/[^\d]/', '', (string) ($this->config['default_country_code'] ?? ''));
        if ($defaultCc === '') { $defaultCc = '234'; }

        // 1) A '+' prefix means the caller gave E.164 — it already includes the
        //    country code. Just strip the '+' (and any stray leading zero).
        if ($hadPlus) {
            return ltrim($digits, '0') === '' ? $digits : ltrim($digits, '0');
        }

        // 2) Leading zero = national trunk prefix → strip it and prepend the
        //    default country code (e.g. 08031234567 → 8031234567 → 2348031234567).
        if (strpos($digits, '0') === 0) {
            $national = ltrim($digits, '0');
            return $national === '' ? $digits : ($defaultCc . $national);
        }

        // 3) No '+' and no leading zero. Two sub-cases:
        //    (a) already starts with the default country code and is a plausible
        //        full international length → treat as already-international, keep.
        //    (b) otherwise it's a national number typed without the 0 → prepend CC.
        if ($defaultCc !== '' && strpos($digits, $defaultCc) === 0 && strlen($digits) >= (strlen($defaultCc) + 7)) {
            return $digits;
        }
        // A number already long enough to be international with SOME country code
        // (>= 11 digits) is kept as-is to avoid double-prefixing a foreign number.
        if (strlen($digits) >= 11) {
            return $digits;
        }
        // Short, CC-less national number → prepend the default country code.
        return $defaultCc . $digits;
    }

    private function getErrorMessage($httpCode, $responseData) {
        $commonErrors = [
            400 => 'Bad Request - Invalid parameters. Check phone number format.',
            401 => 'Unauthorized - Invalid token or instance ID',
            403 => 'Forbidden - Access denied',
            404 => 'Not Found - Instance not found',
            429 => 'Too Many Requests - Rate limit exceeded',
            500 => 'Internal Server Error - Green API server error'
        ];

        if (isset($commonErrors[$httpCode])) {
            return $commonErrors[$httpCode];
        }

        if (isset($responseData['message'])) {
            return $responseData['message'];
        }

        if (isset($responseData['error'])) {
            return $responseData['error'];
        }

        return 'Unknown error occurred. Response: ' . json_encode($responseData);
    }

    public function testConnection() {
        try {
            if (empty($this->config['instance_id']) || empty($this->config['token'])) {
                throw new Exception('Instance ID and Token are required for testing connection');
            }

            $instanceId = $this->config['instance_id'];
            $token = $this->config['token'];
            
            // Token is a URL path segment (Green API design) — never log this URL.
            $url = $this->baseUrl . "/waInstance{$instanceId}/getSettings/{$token}";

            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 10,
                // SECURITY: verify TLS certs (was false).
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);


            if ($curlError) {
                throw new Exception('CURL Error: ' . $curlError);
            }

            if ($httpCode === 200) {
                $responseData = json_decode($response, true);
                return [
                    'success' => true,
                    'message' => 'Green API connection successful. Instance is ready.'
                ];
            } else {
                $errorMessage = $this->getErrorMessage($httpCode, json_decode($response, true));
                throw new Exception("HTTP {$httpCode}: " . $errorMessage);
            }

        } catch (Exception $e) {
            error_log("Green API Connection Test Failed: " . $e->getMessage());
            return [
                'success' => false,
                'message' => 'Green API connection failed: ' . $e->getMessage()
            ];
        }
    }

    public function getLastError() {
        return $this->lastError;
    }
}

return 'GreenapiProvider';
?>