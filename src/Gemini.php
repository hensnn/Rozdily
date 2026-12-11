<?php
declare(strict_types=1);

/**
 * Volání Gemini API (obrázky). Klíč zůstává na serveru a posílá se v hlavičce, ne v URL.
 */
final class Gemini
{
    public static function apiKey(): string
    {
        $k = Secrets::get('gemini_api_key');
        return $k !== '' ? $k : (string)cfg('gemini_api_key', '');
    }

    public static function keyStatus(): array
    {
        $s = Secrets::status('gemini_api_key');
        return ['set' => $s['set'] || (string)cfg('gemini_api_key', '') !== '', 'hint' => $s['hint'], 'saved_at' => $s['saved_at']];
    }

    private static function call(string $method, string $path, ?array $payload, int $timeout): array
    {
        $key = self::apiKey();
        if ($key === '') {
            throw new GeminiError('Není nastaven Gemini API klíč (Správa → Gemini).', true);
        }
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Chybí PHP rozšíření curl (balíček php-curl).');
        }
        $base = rtrim((string)cfg('gemini_base_url', 'https://generativelanguage.googleapis.com'), '/');
        $ch = curl_init($base . $path);
        $opts = [
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'x-goog-api-key: ' . $key],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => $timeout,
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if ((string)cfg('curl_cainfo', '') !== '') {
            $opts[CURLOPT_CAINFO] = (string)cfg('curl_cainfo');
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);

        if ($body === false) {
            error_log('Gemini curl: ' . $err);
            throw new GeminiError('Nepodařilo se spojit s Gemini (' . $err . ').');
        }
        $data = json_decode((string)$body, true);
        if ($code >= 400) {
            $msg = is_array($data) ? (string)($data['error']['message'] ?? '') : '';
            error_log("Gemini HTTP $code: " . mb_substr($msg !== '' ? $msg : (string)$body, 0, 500));
            throw self::httpError($code, $msg);
        }
        if (!is_array($data)) {
            throw new GeminiError('Gemini vrátil neplatnou odpověď.');
        }
        return $data;
    }

    private static function httpError(int $code, string $msg): GeminiError
    {
        $short = mb_substr($msg, 0, 300);
        if ($code === 400 && stripos($msg, 'API key') !== false) {
            return new GeminiError('Gemini odmítl API klíč jako neplatný. Zkontrolujte ho ve Správě → Gemini.', true);
        }
        return match (true) {
            $code === 400 => new GeminiError('Gemini požadavek odmítl: ' . $short, true),
            $code === 401 || $code === 403 => new GeminiError('Gemini odmítl přístup (klíč nemá oprávnění nebo není zapnutá platba). ' . $short, true),
            $code === 404 => new GeminiError('Model nebyl nalezen. Zkontrolujte název modelu ve Správě → Pravidla → Tvorba obrazů. ' . $short, true),
            $code === 429 => new GeminiError('Překročen limit požadavků nebo kvóta Gemini. Zkuste to za chvíli.'),
            $code >= 500  => new GeminiError("Služba Gemini je dočasně nedostupná (HTTP $code)."),
            default       => new GeminiError("Gemini vrátil chybu (HTTP $code): $short", true),
        };
    }

    /** Ověří klíč a vypíše modely, které umějí obrázky. */
    public static function test(): array
    {
        $r = self::call('GET', '/v1beta/models?pageSize=200', null, 20);
        $image = [];
        foreach ($r['models'] ?? [] as $m) {
            $name = preg_replace('~^models/~', '', (string)($m['name'] ?? ''));
            $methods = (array)($m['supportedGenerationMethods'] ?? []);
            if (stripos($name, 'image') !== false && (!$methods || in_array('generateContent', $methods, true))) {
                $image[] = $name;
            }
        }
        sort($image);
        $current = (string)Settings::get('gemini_image_model');
        return ['ok' => true, 'image_models' => $image, 'current' => $current, 'current_found' => in_array($current, $image, true)];
    }

    /**
     * Vygeneruje obrázek z textu, nebo upraví přiložený PNG. Vrací binární data obrázku.
     */
    public static function image(string $prompt, ?string $inputPng = null): string
    {
        $model = (string)Settings::get('gemini_image_model');
        $parts = [['text' => $prompt]];
        if ($inputPng !== null) {
            $parts[] = ['inlineData' => ['mimeType' => 'image/png', 'data' => base64_encode($inputPng)]];
        }
        $payload = [
            'contents' => [['role' => 'user', 'parts' => $parts]],
            'generationConfig' => ['responseModalities' => ['TEXT', 'IMAGE'], 'imageConfig' => ['aspectRatio' => '1:1']],
        ];
        $path = '/v1beta/models/' . rawurlencode($model) . ':generateContent';
        try {
            $resp = self::call('POST', $path, $payload, 50);
        } catch (GeminiError $e) {
            // Starší modely neznají imageConfig – zkusit bez něj.
            if (!preg_match('/image_?config|aspect_?ratio/i', $e->getMessage())) {
                throw $e;
            }
            unset($payload['generationConfig']['imageConfig']);
            $resp = self::call('POST', $path, $payload, 50);
        }
        if (!empty($resp['promptFeedback']['blockReason'])) {
            throw new GeminiError('Gemini zadání zablokoval (' . $resp['promptFeedback']['blockReason'] . '). Zkuste jiné téma.', true);
        }
        $cand = $resp['candidates'][0] ?? [];
        foreach ($cand['content']['parts'] ?? [] as $part) {
            $d = $part['inlineData']['data'] ?? $part['inline_data']['data'] ?? null;
            if (is_string($d) && $d !== '') {
                $bin = base64_decode($d, true);
                if ($bin !== false && $bin !== '') {
                    return $bin;
                }
            }
        }
        $reason = (string)($cand['finishReason'] ?? '');
        throw new GeminiError('Gemini nevrátil obrázek' . ($reason !== '' ? " (důvod: $reason)" : '') . '.');
    }
}
