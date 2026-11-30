<?php

namespace App\lib\ai;

/**
 * Visa PHOTO BACKGROUND-REMOVAL / COMPOSITE service (Tier 3).
 *
 * Takes the customer's head-shot, sends the raw bytes to the SELF-HOSTED rembg sidecar
 * (localhost — the face photo never leaves our infrastructure), gets back a transparent-
 * background PNG cutout, then composites it onto a plain WHITE background and crops/sizes
 * to the passport spec (413x531 px = 35x45mm @300DPI) with GD. Returns the finished JPEG.
 *
 * Privacy-max path (see docs/VISA-AI-PHOTO-TOOL-TIER3-PROVIDER-RESEARCH): no third party,
 * no per-image fee, no data egress. Gated on settings.ai_configuration.photo_bg_enabled +
 * a configured photo_bg_url; graceful when the sidecar is down/off.
 *
 * Advisory only — the output is a convenience; the customer can still upload/crop manually
 * and nothing here claims embassy acceptance.
 */
class aiPhotoGenerateService
{
    private $db;

    /** Output passport spec: 35x45mm @ 300DPI. */
    public const OUT_W = 413;
    public const OUT_H = 531;

    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Remove the background from an uploaded photo and composite a compliant white-bg
     * version. Returns the finished image bytes + mime, or a clean error.
     *
     * @return array{status:bool, message:string, image?:string, mime?:string, error_code?:string}
     */
    public function generate(array $file, string $bookingHash): array
    {
        $settings = function_exists('passportAiSettings') ? passportAiSettings($this->db) : [];
        if (empty($settings['photo_bg_enabled']) || trim((string) ($settings['photo_bg_url'] ?? '')) === '') {
            return $this->fail('AI_DISABLED', 'Automatic background fix is not available right now.');
        }
        $sidecarUrl = (string) $settings['photo_bg_url'];
        $token      = (string) ($settings['photo_bg_token'] ?? '');
        $timeout    = (int) ($settings['timeout'] ?? 30);

        if ($bookingHash === '' || !preg_match('/^[a-f0-9]{16}$/', $bookingHash)) {
            return $this->fail('AI_INVALID_BOOKING', 'Invalid booking session.');
        }
        if (!$this->db->get('logs_bookings', ['hash'], ['hash' => $bookingHash])) {
            return $this->fail('AI_INVALID_BOOKING', 'Booking session not found.');
        }
        if (!$this->checkRateLimit($bookingHash)) {
            return $this->fail('AI_RATE_LIMITED', 'Too many photo requests. Please wait a few minutes and try again.');
        }

        $v = $this->validateImage($file);
        if ($v['status'] !== true) { return $v; }
        $binary = @file_get_contents($v['tmp_path']);
        if ($binary === false || $binary === '') {
            return $this->fail('AI_CORRUPT_IMAGE', 'The photo could not be read. Please try another image.');
        }

        if (!function_exists('imagecreatefromstring') || !function_exists('imagecreatefrompng')) {
            return $this->fail('AI_PROVIDER_UNAVAILABLE', 'Image processing is unavailable on the server.');
        }

        // 1) Call the local rembg sidecar → transparent-bg PNG cutout.
        $cutoutPng = $this->callSidecar($sidecarUrl, $token, $binary, $v['mime'], $timeout);
        if ($cutoutPng === null) {
            return $this->fail('AI_PROVIDER_UNAVAILABLE', 'The background service is temporarily unavailable. You can still crop and use your photo as is.');
        }

        // 2) Composite onto white + crop/size to the passport spec.
        $finalJpeg = $this->composeWhite($cutoutPng);
        if ($finalJpeg === null) {
            return $this->fail('AI_EXTRACTION_FAILED', 'We could not process this photo. Please try a clearer image.');
        }

        error_log('[ai] photo_bg_generated ' . json_encode(['booking' => substr($bookingHash, 0, 6) . '…']));
        return ['status' => true, 'message' => 'Background made compliant.', 'image' => $finalJpeg, 'mime' => 'image/jpeg'];
    }

    /** POST the raw image bytes to the sidecar; return the PNG cutout bytes or null. */
    private function callSidecar(string $url, string $token, string $binary, string $mime, int $timeout): ?string
    {
        if (!function_exists('curl_init')) { return null; }
        $headers = ['Content-Type: ' . $mime];
        if ($token !== '') { $headers[] = 'X-Rembg-Token: ' . $token; }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => max(10, $timeout),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $binary,
        ]);
        $raw  = curl_exec($ch);
        $errno = curl_errno($ch);
        $code  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ctype = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);

        if ($errno !== 0 || $code !== 200 || !is_string($raw) || $raw === '') {
            error_log('[ai] rembg sidecar error http=' . $code . ' errno=' . $errno);
            return null;
        }
        // Expect a PNG back (image/png). Sniff the PNG magic bytes defensively.
        if (strpos($ctype, 'image/png') === false && substr($raw, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            error_log('[ai] rembg sidecar returned non-PNG (ctype=' . $ctype . ')');
            return null;
        }
        return $raw;
    }

    /**
     * Composite a transparent-bg PNG cutout onto a white background, resized to COVER the
     * passport frame (so the head fills it) and center-cropped to OUT_W x OUT_H. Returns
     * JPEG bytes or null.
     */
    private function composeWhite(string $cutoutPng): ?string
    {
        $src = @imagecreatefromstring($cutoutPng);
        if ($src === false) { return null; }
        $sw = imagesx($src);
        $sh = imagesy($src);
        if ($sw < 1 || $sh < 1) { imagedestroy($src); return null; }

        // Target canvas, filled white.
        $dst = imagecreatetruecolor(self::OUT_W, self::OUT_H);
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefilledrectangle($dst, 0, 0, self::OUT_W, self::OUT_H, $white);
        // Blend the cutout's alpha over white (so semi-transparent edges go to white).
        imagealphablending($dst, true);

        // COVER scale: fill the frame, preserve aspect, center-crop the overflow.
        $scale = max(self::OUT_W / $sw, self::OUT_H / $sh);
        $nw = (int) round($sw * $scale);
        $nh = (int) round($sh * $scale);
        $dx = (int) round((self::OUT_W - $nw) / 2);
        $dy = (int) round((self::OUT_H - $nh) / 2);
        imagecopyresampled($dst, $src, $dx, $dy, 0, 0, $nw, $nh, $sw, $sh);

        ob_start();
        $ok = imagejpeg($dst, null, 92);
        $out = ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);
        return ($ok && is_string($out) && $out !== '') ? $out : null;
    }

    private function validateImage(array $file): array
    {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return $this->fail('AI_UPLOAD_FAILED', 'No photo was uploaded.');
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            return $this->fail('AI_UPLOAD_FAILED', 'Invalid upload.');
        }
        if ((int) ($file['size'] ?? 0) <= 0 || (int) $file['size'] > 10 * 1024 * 1024) {
            return $this->fail('AI_FILE_TOO_LARGE', 'Photo is too large. Maximum size is 10 MB.');
        }
        $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        $map = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        if (!isset($map[$ext])) {
            return $this->fail('AI_INVALID_FILE_TYPE', 'Unsupported file type. Please upload a JPG, PNG, or WEBP photo.');
        }
        $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : false;
        $mime = $finfo ? (string) finfo_file($finfo, $tmp) : '';
        if ($finfo) { finfo_close($finfo); }
        if ($mime === '' || $map[$ext] !== $mime) {
            return $this->fail('AI_INVALID_FILE_TYPE', 'The file content does not match a supported image type.');
        }
        $info = @getimagesize($tmp);
        if ($info === false || (int) ($info[0] ?? 0) < 150 || (int) ($info[1] ?? 0) < 150) {
            return $this->fail('AI_LOW_RESOLUTION', 'The photo is too small. Please use a larger, clearer image.');
        }
        return ['status' => true, 'tmp_path' => $tmp, 'mime' => $mime];
    }

    private function checkRateLimit(string $bookingHash): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
        $now = time();
        $window = 900;
        $max = 10;
        if (!isset($_SESSION['ai_photogen_rate']) || !is_array($_SESSION['ai_photogen_rate'])) {
            $_SESSION['ai_photogen_rate'] = [];
        }
        $entry = $_SESSION['ai_photogen_rate'][$bookingHash] ?? ['start' => $now, 'count' => 0];
        if (($now - (int) $entry['start']) > $window) { $entry = ['start' => $now, 'count' => 0]; }
        if ((int) $entry['count'] >= $max) {
            $_SESSION['ai_photogen_rate'][$bookingHash] = $entry;
            return false;
        }
        $entry['count'] = (int) $entry['count'] + 1;
        $_SESSION['ai_photogen_rate'][$bookingHash] = $entry;
        return true;
    }

    private function fail(string $code, string $message): array
    {
        return ['status' => false, 'message' => $message, 'error_code' => $code];
    }
}
