<?php
declare(strict_types=1);

/**
 * Integrační zkouška celé aplikace proti ČISTÉ vývojové instalaci (prázdná složka data/)
 * s náhražkou Gemini (tests/fake_gemini.php):
 *   php -d extension=gd tests/run.php --url=http://127.0.0.1:8090
 */
$o = getopt('', ['url:']);
$URL = rtrim($o['url'] ?? 'http://127.0.0.1:8090', '/');
$ROOT = dirname(__DIR__);
$okN = 0;
$badN = 0;

function ok(string $what, bool $cond): void
{
    global $okN, $badN;
    $cond ? $okN++ : $badN++;
    echo ($cond ? '  ok   ' : '  CHYBA ') . $what . "\n";
}

final class Client
{
    private string $jar;
    public int $code = 0;

    public function __construct(private string $url)
    {
        $this->jar = tempnam(sys_get_temp_dir(), 'rz');
    }

    public function req(string $a, ?array $body = null, array $q = [], bool $hdr = true)
    {
        $ch = curl_init($this->url . '/api.php?' . http_build_query(['a' => $a] + $q));
        $h = $hdr ? ['X-RZ: 1'] : [];
        $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_TIMEOUT => 120];
        if ($body !== null) {
            $opt[CURLOPT_POST] = true;
            $opt[CURLOPT_POSTFIELDS] = json_encode((object)$body);
            $h[] = 'Content-Type: application/json';
        }
        $opt[CURLOPT_HTTPHEADER] = $h;
        curl_setopt_array($ch, $opt);
        $r = curl_exec($ch);
        $this->code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return json_decode((string)$r, true);
    }

    public function img(int $p, string $s): int
    {
        $ch = curl_init($this->url . "/img.php?p=$p&s=$s");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $this->jar]);
        curl_exec($ch);
        return (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    }
}

$adm = new Client($URL);
$dad = new Client($URL);
$anon = new Client($URL);

echo "Účty\n";
$b = $adm->req('boot');
ok('čistá instalace čeká na založení správce', ($b['setup'] ?? null) === true);
$b = $adm->req('setup', ['name' => 'Správce', 'password' => 'tajne-heslo-1']);
ok('založení správce a přihlášení', ($b['user']['is_admin'] ?? false) === true && $b['setup'] === false);
$anon->req('setup', ['name' => 'Vetřelec', 'password' => 'tajne-heslo-1']);
ok('druhé založení správce odmítnuto', $anon->code === 422);
$anon->req('puzzles');
ok('bez přihlášení 401', $anon->code === 401);
$adm->req('user_add', ['name' => 'Táta', 'password' => 'tatovo-heslo'], [], false);
ok('změna bez hlavičky X-RZ odmítnuta', $adm->code === 403);
$adm->req('user_add', ['name' => 'Táta', 'password' => 'devetznak']);
ok('krátké heslo (9 znaků) odmítnuto', $adm->code === 422);
$r = $adm->req('user_add', ['name' => 'Táta', 'password' => 'tatovo-heslo']);
ok('správce přidal hráče', count($r['users'] ?? []) === 2);
$dad->req('login', ['name' => 'táta', 'password' => 'spatne']);
ok('špatné heslo odmítnuto', $dad->code === 422);
$b = $dad->req('login', ['name' => 'táta', 'password' => 'tatovo-heslo']);
ok('přihlášení hráče (jméno bez ohledu na velikost písmen)', ($b['user']['name'] ?? '') === 'Táta' && $b['user']['is_admin'] === false);
$dad->req('users');
ok('hráč nesmí do správy', $dad->code === 403);

echo "Gemini klíč\n";
$dad->req('gen_create', ['theme' => 'technika', 'style' => 'ilustrace', 'difficulty' => 'stredni', 'count' => 6]);
ok('bez klíče nelze objednat', $dad->code === 422);
$r = $adm->req('key_save', ['key' => str_repeat('k', 30)]);
ok('klíč uložen, ven jde jen konec', ($r['set'] ?? false) && $r['hint'] === 'kkkk');
ok('klíč není na disku čitelně', !str_contains((string)file_get_contents("$ROOT/data/secrets/secrets.enc"), 'kkkkkkkk'));
$r = $adm->req('key_test', []);
ok('test klíče vypíše obrázkové modely', in_array('gemini-2.5-flash-image', $r['image_models'] ?? [], true) && !in_array('gemini-text', $r['image_models'], true));

echo "Tvorba obrazu\n";
$r = $dad->req('gen_create', ['theme' => 'vlastni', 'style' => 'ilustrace', 'difficulty' => 'stredni', 'count' => 6]);
ok('vlastní zadání bez textu odmítnuto', $dad->code === 422);
$r = $dad->req('gen_create', ['theme' => 'technika', 'style' => 'ilustrace', 'difficulty' => 'stredni', 'count' => 6, 'theme_text' => 'parní stroj']);
$pid = (int)($r['id'] ?? 0);
ok('objednávka přijata', $pid > 0);
$adm2 = $adm->req('puzzles');
ok('rozpracovaný obraz v galerii není', count($adm2['puzzles']) === 0);
$st = null;
for ($i = 0; $i < 40; $i++) {
    $st = $dad->req('gen_step', ['id' => $pid]);
    if (($st['status'] ?? '') !== 'generating') {
        break;
    }
}
ok("tvorba doběhla (stav {$st['status']}, rozdílů {$st['found']}/{$st['want']}, volání {$st['calls']})", $st['status'] === 'ready' && $st['found'] === 6);

$pdo = new PDO("sqlite:$ROOT/data/rozdily.sqlite");
$diffs = json_decode((string)$pdo->query("SELECT diffs_json FROM puzzles WHERE id=$pid")->fetchColumn(), true);
$dir = "$ROOT/data/puzzles/$pid";
ok('soubory obrazu existují, pracovní jsou uklizené', is_file("$dir/a.jpg") && is_file("$dir/b.jpg") && is_file("$dir/t.jpg") && !is_file("$dir/work.png"));
$A = imagecreatefromjpeg("$dir/a.jpg");
$B = imagecreatefromjpeg("$dir/b.jpg");
$inside = array_fill(0, count($diffs), 0);
$outside = 0;
for ($y = 0; $y < 1024; $y += 2) {
    for ($x = 0; $x < 1024; $x += 2) {
        $a = imagecolorat($A, $x, $y);
        $c = imagecolorat($B, $x, $y);
        $d = max(abs((($a >> 16) & 255) - (($c >> 16) & 255)), abs((($a >> 8) & 255) - (($c >> 8) & 255)), abs(($a & 255) - ($c & 255)));
        if ($d <= 40) {
            continue;
        }
        $hit = false;
        foreach ($diffs as $i => $q) {
            if ($x >= ($q['x'] - 0.02) * 1024 && $x <= ($q['x'] + $q['w'] + 0.02) * 1024 && $y >= ($q['y'] - 0.02) * 1024 && $y <= ($q['y'] + $q['h'] + 0.02) * 1024) {
                $inside[$i]++;
                $hit = true;
            }
        }
        $outside += $hit ? 0 : 1;
    }
}
ok('každý zapsaný rozdíl je v obraze opravdu vidět', min($inside) > 20);
ok("mimo zapsané rozdíly jsou obrazy shodné (odlišných bodů: $outside)", $outside === 0);

echo "Hra\n";
ok('náhled obrazu pro přihlášené', $adm->img($pid, 't') === 200 && $anon->img($pid, 't') === 404);
ok('velký obraz až po založení hry', $adm->img($pid, 'b') === 404);
$g = $adm->req('start', ['puzzle' => $pid]);
$aid = (int)$g['attempt_id'];
ok('hra založena, stopky stojí, nic neprozrazeno', $g['fresh'] && !$g['running'] && $g['total'] === 6 && !$g['found'] && !$g['missed']);
ok('velký obraz po založení hry', $adm->img($pid, 'b') === 200);
$adm->req('tap', ['attempt' => $aid, 'x' => 0.5, 'y' => 0.5]);
ok('dotyk při stojících stopkách odmítnut', $adm->code === 422);
$g = $adm->req('resume', ['attempt' => $aid]);
ok('stopky běží', $g['running'] === true);

// bod daleko od všech rozdílů
$far = null;
for ($y = 0.03; $y < 1 && !$far; $y += 0.05) {
    for ($x = 0.03; $x < 1 && !$far; $x += 0.05) {
        $min = 9;
        foreach ($diffs as $q) {
            $min = min($min, max(abs($x - $q['x'] - $q['w'] / 2) - $q['w'] / 2, abs($y - $q['y'] - $q['h'] / 2) - $q['h'] / 2));
        }
        if ($min > 0.09) {
            $far = [$x, $y];
        }
    }
}
$g = $adm->req('tap', ['attempt' => $aid, 'x' => $far[0], 'y' => $far[1]]);
ok('planý poplach se počítá', $g['hit'] === false && $g['wrong'] === 1 && count($g['found']) === 0);
$g = $adm->req('pause', ['attempt' => $aid]);
$e1 = $g['elapsed_ms'];
usleep(400000);
$g = $adm->req('state', null, ['attempt' => $aid]);
ok('při pauze čas stojí', !$g['running'] && $g['elapsed_ms'] === $e1);
$adm->req('resume', ['attempt' => $aid]);
foreach ($diffs as $i => $q) {
    // dotyk těsně vedle okraje rozdílu – tolerance ho musí uznat
    $g = $adm->req('tap', ['attempt' => $aid, 'x' => min(1, $q['x'] + $q['w'] + 0.015), 'y' => $q['y'] + $q['h'] / 2]);
    if ($i === 0) {
        ok('zásah (i těsně vedle) vrátí polohu rozdílu', $g['hit'] === true && count($g['found']) === 1 && isset($g['found'][0]['w']));
        $g2 = $adm->req('tap', ['attempt' => $aid, 'x' => $q['x'] + $q['w'] / 2, 'y' => $q['y'] + $q['h'] / 2]);
        ok('opakovaný dotyk na nalezený rozdíl je planý poplach', $g2['hit'] === false && $g2['wrong'] === 2);
    }
}
ok('po posledním rozdílu je dohráno', $g['status'] === 'done' && count($g['found']) === 6);
ok('výsledný čas = čistý čas + 2 × 5 s', $g['total_ms'] === $g['elapsed_ms'] + 10000);
ok('první hráč je první', $g['rank'] === 1 && $g['counts'] === true);

$h = $dad->req('start', ['puzzle' => $pid]);
$did = (int)$h['attempt_id'];
$dad->req('resume', ['attempt' => $did]);
$h = $dad->req('hint', ['attempt' => $did]);
ok('nápověda ukáže jeden rozdíl', count($h['found']) === 1 && $h['found'][0]['how'] === 'hint' && $h['hints'] === 1);
$h = $dad->req('giveup', ['attempt' => $did]);
ok('kapitulace ukáže zbytek a nemá výsledný čas', $h['status'] === 'gaveup' && count($h['missed']) === 5 && $h['total_ms'] === null);
$adm->req('tap', ['attempt' => $did, 'x' => 0.5, 'y' => 0.5]);
ok('do cizí hry nelze sahat', $adm->code === 422);

echo "Žebříčky\n";
$d = $dad->req('puzzle', null, ['id' => $pid]);
ok('žebříček obrazu: správce 1., táta bez pořadí', $d['board'][0]['user'] === 'Správce' && $d['board'][0]['rank'] === 1 && $d['board'][1]['rank'] === null);
$g = $adm->req('start', ['puzzle' => $pid]);
$adm->req('resume', ['attempt' => $g['attempt_id']]);
$g = $adm->req('giveup', ['attempt' => $g['attempt_id']]);
ok('druhý pokus je cvičný', $g['attempt_no'] === 2 && $g['counts'] === false);
$d = $adm->req('puzzle', null, ['id' => $pid]);
ok('cvičný pokus žebříček nezměnil', $d['board'][0]['rank'] === 1 && $d['board'][0]['status'] === 'done');
$ov = $adm->req('overall');
ok('síň slávy: správce má zlatou', $ov['rows'][0]['user'] === 'Správce' && $ov['rows'][0]['gold'] === 1 && $ov['rows'][1]['gaveup'] === 1);
$l = $dad->req('puzzles');
ok('galerie ukazuje obraz a můj stav', count($l['puzzles']) === 1 && $l['puzzles'][0]['mine']['status'] === 'gaveup' && $l['puzzles'][0]['best']['user'] === 'Správce');

echo "Tvorba bokem (export zadání, import obrazů)\n";
$order = ['theme' => 'knihovna', 'style' => 'perokresba', 'difficulty' => 'stredni', 'count' => 5, 'theme_text' => 'sova na globusu'];
$r = $dad->req('gen_prompts', $order);
ok('export zadání: obraz i úprava', str_contains($r['base'] ?? '', 'sova na globusu') && str_contains($r['edit'] ?? '', 'exactly 5 changes')
    && !str_contains($r['edit'], 'colour of an object'));
$mk = function (array $spots = [], bool $other = false): string {
    mt_srand($other ? 99 : 7);
    $im = imagecreatetruecolor(900, 900);
    imagefill($im, 0, 0, 0xEEE6D0);
    for ($i = 0; $i < 120; $i++) {
        imagefilledellipse($im, mt_rand(0, 899), mt_rand(0, 899), mt_rand(20, 60), mt_rand(20, 60), mt_rand(0, 0xFFFFFF));
    }
    foreach ($spots as [$x, $y]) {
        imagefilledellipse($im, $x, $y, 60, 46, 0xF01496);
    }
    imagesetpixel($im, 450, 450, 0x000000);   // osamělý bod – nesmí se počítat
    ob_start();
    $spots ? imagejpeg($im, null, 92) : imagepng($im);
    return 'data:image/' . ($spots ? 'jpeg' : 'png') . ';base64,' . base64_encode((string)ob_get_clean());
};
$spots = [[120, 130], [700, 150], [450, 620], [150, 760], [780, 780]];
$dad->req('gen_import', $order + ['image_a' => $mk(), 'image_b' => $mk()]);
ok('dva stejné obrazy odmítnuty', $dad->code === 422);
$dad->req('gen_import', $order + ['image_a' => $mk(), 'image_b' => $mk([], true)]);
ok('dva nesouvisející obrazy odmítnuty', $dad->code === 422);
$r = $dad->req('gen_import', $order + ['image_a' => $mk(), 'image_b' => $mk($spots)]);
$iid = (int)($r['id'] ?? 0);
ok('import dvojice: obraz je hned hotový s 5 rozdíly', ($r['status'] ?? '') === 'ready' && $r['found'] === 5);
$idiffs = json_decode((string)$pdo->query("SELECT diffs_json FROM puzzles WHERE id=$iid")->fetchColumn(), true) ?: [];
$covered = 0;
foreach ($spots as [$x, $y]) {
    foreach ($idiffs as $q) {
        $covered += ($x / 900 >= $q['x'] && $x / 900 <= $q['x'] + $q['w'] && $y / 900 >= $q['y'] && $y / 900 <= $q['y'] + $q['h']) ? 1 : 0;
    }
}
ok('nalezené rozdíly leží tam, kde byly vloženy', $covered === 5);
$g = $dad->req('start', ['puzzle' => $iid]);
$dad->req('resume', ['attempt' => $g['attempt_id']]);
$g = $dad->req('tap', ['attempt' => $g['attempt_id'], 'x' => 700 / 900, 'y' => 150 / 900]);
ok('importovaný obraz se dá hrát', ($g['hit'] ?? false) === true);

echo "Počet rozdílů při importu a úpravy správce\n";
$r = $adm->req('gen_import', ['count' => 3] + $order + ['image_a' => $mk(), 'image_b' => $mk($spots)]);
$cid = (int)($r['id'] ?? 0);
ok('import bere objednaný počet jako strop (3 z 5 změn)', ($r['found'] ?? 0) === 3 && $r['want'] === 3);
$dad->req('puzzle_update', ['id' => $cid, 'title' => 'Pokus']);
ok('hráč obraz upravit nesmí', $dad->code === 403);
$g = $dad->req('start', ['puzzle' => $cid]);
$d = $adm->req('puzzle_update', ['id' => $cid, 'title' => '  Sova   moudrá ', 'theme_text' => 'nový popis', 'count' => 3]);
ok('správce změnil název a popis, hry zůstaly', ($d['puzzle']['title'] ?? '') === 'Sova moudrá' && $d['puzzle']['theme_text'] === 'nový popis'
    && $d['puzzle']['count'] === 3 && $d['games'] === 1 && $d['can_raise'] === true);
$v0 = $d['puzzle']['v'];
$d = $adm->req('puzzle_update', ['id' => $cid, 'count' => 5]);
$cdiffs = json_decode((string)$pdo->query("SELECT diffs_json FROM puzzles WHERE id=$cid")->fetchColumn(), true) ?: [];
$covered = 0;
foreach ($spots as [$x, $y]) {
    foreach ($cdiffs as $q) {
        $covered += ($x / 900 >= $q['x'] && $x / 900 <= $q['x'] + $q['w'] && $y / 900 >= $q['y'] && $y / 900 <= $q['y'] + $q['h']) ? 1 : 0;
    }
}
ok('správce zvýšil počet na 5: rozdíly nalezeny znovu, staré hry smazány, verze obrazu změněna',
    ($d['puzzle']['count'] ?? 0) === 5 && $covered === 5 && $d['games'] === 0 && $d['puzzle']['v'] !== $v0 && $d['puzzle']['title'] === 'Sova moudrá');
$g = $adm->req('start', ['puzzle' => $cid]);
ok('hra po úpravě hledá 5 rozdílů', ($g['total'] ?? 0) === 5);
$adm->req('puzzle_update', ['id' => $cid, 'count' => 9]);
ok('víc rozdílů, než v obrazech je, nejde nastavit', $adm->code === 422
    && (int)$pdo->query("SELECT diff_count FROM puzzles WHERE id=$cid")->fetchColumn() === 5);
$adm->req('puzzle_update', ['id' => $pid, 'count' => 7]);
ok('u obrazu od malíře nelze počet zvýšit', $adm->code === 422);
$d = $adm->req('puzzle_update', ['id' => $pid, 'count' => 4]);
$pd = json_decode((string)$pdo->query("SELECT diffs_json FROM puzzles WHERE id=$pid")->fetchColumn(), true) ?: [];
$A = imagecreatefromjpeg("$dir/a.jpg");
$B = imagecreatefromjpeg("$dir/b.jpg");
$inside = array_fill(0, count($pd), 0);
$outside = 0;
for ($y = 0; $y < 1024; $y += 2) {
    for ($x = 0; $x < 1024; $x += 2) {
        $a = imagecolorat($A, $x, $y);
        $c = imagecolorat($B, $x, $y);
        if (max(abs((($a >> 16) & 255) - (($c >> 16) & 255)), abs((($a >> 8) & 255) - (($c >> 8) & 255)), abs(($a & 255) - ($c & 255))) <= 40) {
            continue;
        }
        $hit = false;
        foreach ($pd as $i => $q) {
            if ($x >= ($q['x'] - 0.02) * 1024 && $x <= ($q['x'] + $q['w'] + 0.02) * 1024 && $y >= ($q['y'] - 0.02) * 1024 && $y <= ($q['y'] + $q['h'] + 0.02) * 1024) {
                $inside[$i]++;
                $hit = true;
            }
        }
        $outside += $hit ? 0 : 1;
    }
}
ok("snížení na 4: zbylé rozdíly v obraze jsou, odebrané zmizely (odlišných bodů mimo: $outside)",
    ($d['puzzle']['count'] ?? 0) === 4 && count($pd) === 4 && min($inside) > 20 && $outside === 0 && count($d['board']) === 0);
$adm->req('puzzle_delete', ['id' => $cid]);

$r = $dad->req('gen_import', $order + ['image_a' => $mk()]);
ok('import jen prvního obrazu: rozdíly dodělá malíř', ($r['status'] ?? '') === 'generating');
$jid = (int)$r['id'];
for ($i = 0; $i < 30; $i++) {
    $st = $dad->req('gen_step', ['id' => $jid]);
    if (($st['status'] ?? '') !== 'generating') {
        break;
    }
}
ok("malíř ukryl rozdíly do dodaného obrazu ({$st['found']}/{$st['want']})", $st['status'] === 'ready' && $st['found'] === 5);
$dad->req('puzzle_delete', ['id' => $iid]);
$dad->req('puzzle_delete', ['id' => $jid]);

echo "Nastavení\n";
$r = $adm->req('settings_save', ['values' => ['wrong_penalty_s' => 999, 'leaderboard_mode' => 'nesmysl', 'gen_daily_limit' => 1]]);
ok('hodnoty se omezí na povolený rozsah', $r['cfg']['wrong_penalty_s'] === 60 && $r['cfg']['leaderboard_mode'] === 'first');
$dad->req('gen_create', ['theme' => 'zvirata', 'style' => 'akvarel', 'difficulty' => 'lehka', 'count' => 3]);
ok('denní limit hráče platí', $dad->code === 422);
$adm->req('settings_save', ['values' => ['wrong_penalty_s' => 5, 'gen_daily_limit' => 5]]);
$dad->req('puzzle_delete', ['id' => $pid]);
ok('objednatel smí svůj obraz sundat', $dad->code === 200 && !is_dir($dir));

echo "\nV pořádku: $okN, chyb: $badN\n";
exit($badN ? 1 : 0);
