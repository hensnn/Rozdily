<?php
declare(strict_types=1);

/**
 * Náhražka Gemini pro zkoušení bez klíče a bez útraty.
 *   php -d extension=gd -S 127.0.0.1:8091 tests/fake_gemini.php
 * a v config.php:  'gemini_base_url' => 'http://127.0.0.1:8091'
 *
 * Základní obraz = náhodné barevné tvary. Úprava výřezu = přimalovaná elipsa u středu;
 * odpověď je JPEG (tedy nikdy pixelově shodná s předlohou, jako u skutečného modelu).
 * Každé páté volání úpravy vrátí předlohu beze změny (zkouška opakování).
 */
header('Content-Type: application/json');
$uri = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode(['models' => [
        ['name' => 'models/gemini-2.5-flash-image', 'supportedGenerationMethods' => ['generateContent']],
        ['name' => 'models/fake-image-pro', 'supportedGenerationMethods' => ['generateContent']],
        ['name' => 'models/gemini-text', 'supportedGenerationMethods' => ['generateContent']],
    ]]);
    return;
}
if (($_SERVER['HTTP_X_GOOG_API_KEY'] ?? '') === 'spatny-klic-spatny-klic') {
    http_response_code(400);
    echo json_encode(['error' => ['message' => 'API key not valid.']]);
    return;
}

$in = json_decode((string)file_get_contents('php://input'), true);
$png = null;
foreach ($in['contents'][0]['parts'] ?? [] as $p) {
    if (isset($p['inlineData']['data'])) {
        $png = base64_decode($p['inlineData']['data']);
    }
}
$rc = fn() => imagecolorallocate($GLOBALS['im'], random_int(20, 235), random_int(20, 235), random_int(20, 235));

if ($png === null) {
    $im = imagecreatetruecolor(1024, 1024);
    for ($y = 0; $y < 1024; $y++) {
        imageline($im, 0, $y, 1023, $y, imagecolorallocate($im, 235 - intdiv($y, 16), 225, 200 + intdiv($y, 24)));
    }
    for ($i = 0; $i < 170; $i++) {
        $x = random_int(0, 1023); $y = random_int(0, 1023); $s = random_int(18, 70);
        match (random_int(0, 2)) {
            0 => imagefilledellipse($im, $x, $y, $s, $s, $rc()),
            1 => imagefilledrectangle($im, $x, $y, $x + $s, $y + intdiv($s * 2, 3), $rc()),
            2 => imagefilledpolygon($im, [$x, $y - $s / 2, $x + $s / 2, $y + $s / 2, $x - $s / 2, $y + $s / 2], $rc()),
        };
    }
    ob_start();
    imagepng($im);
    $out = ob_get_clean();
    $mime = 'image/png';
} else {
    $im = imagecreatefromstring($png);
    $n = (int)@file_get_contents(sys_get_temp_dir() . '/fake_gemini_n') + 1;
    file_put_contents(sys_get_temp_dir() . '/fake_gemini_n', (string)$n);
    if ($n % 5 !== 0) {
        $w = imagesx($im);
        $r = (int)($w * 0.16);
        $cx = intdiv($w, 2) + random_int(-$r, $r);
        $cy = intdiv($w, 2) + random_int(-$r, $r);
        imagefilledellipse($im, $cx, $cy, $r, (int)($r * 0.8), imagecolorallocate($im, 250, 20, 160));
        imagefilledellipse($im, $cx, $cy, intdiv($r, 3), intdiv($r, 3), imagecolorallocate($im, 20, 20, 20));
    }
    ob_start();
    imagejpeg($im, null, 88);
    $out = ob_get_clean();
    $mime = 'image/jpeg';
}
echo json_encode(['candidates' => [['content' => ['parts' => [
    ['text' => 'ok'],
    ['inlineData' => ['mimeType' => $mime, 'data' => base64_encode($out)]],
]], 'finishReason' => 'STOP']]]);
