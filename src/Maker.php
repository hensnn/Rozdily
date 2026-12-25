<?php
declare(strict_types=1);

/**
 * Tvorba obrazu s rozdíly. Běží po krocích, které pohání prohlížeč objednatele (api gen_step):
 * každý krok = jedno volání Gemini (základní obraz, nebo pokus o jeden rozdíl). Žádný démon ani cron.
 *
 * Obraz 1024 × 1024 je rozdělen na mřížku 4 × 4. Pro každý rozdíl se vybere jedno pole,
 * model upraví výřez pole (s okrajem pro souvislosti) a změna se vlepí zpět (viz Img).
 */
final class Maker
{
    public const SIZE = 1024;
    private const GRID = 4;
    private const MARGIN = 32;
    public const MIN_COUNT = 3;
    public const MAX_COUNT = 12;

    public const THEMES = [
        'zvirata'  => ['Zvířata', 'animals in a lively, gently humorous situation'],
        'priroda'  => ['Příroda', 'a landscape or nature scene with many plants, rocks, water and small creatures'],
        'mesto'    => ['Město', 'a busy town square or street with shops, people and vehicles'],
        'kuchyne'  => ['Kuchyně a jídlo', 'a well-stocked kitchen or a laid table with many dishes, utensils and foods'],
        'doprava'  => ['Doprava', 'vehicles such as trains, cars, ships or aircraft at a station, harbour or airfield'],
        'technika' => ['Technika', 'a workshop, laboratory or machine room full of tools, instruments, gears and gadgets'],
        'knihovna' => ['Knihovna a studovna', 'a scholar\'s study or an old library with books, globes, maps, instruments and curiosities'],
        'filmy'    => ['Filmové scény', 'a scene in the spirit of a classic film genre (western, film noir, adventure, science fiction or historical epic) with original unnamed characters; not a still from any real film and no real actors'],
        'pohadky'  => ['Pohádky', 'a classic Central European fairy-tale scene with a castle, a forest and fairy-tale characters'],
        'vlastni'  => ['Vlastní zadání', ''],
    ];

    /** [popisek, anglický popis stylu, černobílý?] */
    public const STYLES = [
        'ilustrace'  => ['Barevná ilustrace', 'a clean, richly detailed colour illustration in the style of a classic picture book, with clear outlines and well separated colours', false],
        'akvarel'    => ['Akvarel', 'a detailed watercolour painting with clearly readable shapes', false],
        'foto'       => ['Fotografie', 'a realistic, sharp colour photograph with many distinct objects', false],
        'perokresba' => ['Černobílá perokresba', 'a detailed black-and-white pen-and-ink drawing with hatching, like a nineteenth-century book engraving, strictly monochrome', true],
        'cbfoto'     => ['Černobílá fotografie', 'a realistic, sharp black-and-white photograph with many distinct objects, strictly monochrome', true],
        'omalovanka' => ['Omalovánka', 'black line art on a white background like a colouring-book page, clean bold outlines, no shading, strictly black and white', true],
    ];

    /** [popisek, popis velikosti změny pro model, nejmenší podíl pole] */
    public const LEVELS = [
        'lehka'   => ['Lehká', 'large and obvious, covering roughly a quarter of the fragment', 0.03],
        'stredni' => ['Střední', 'clearly visible and medium-sized, covering roughly a tenth of the fragment', 0.012],
        'tezka'   => ['Těžká', 'small and subtle, yet unambiguous when the two versions are compared side by side', 0.004],
    ];

    private const OPS = [
        'change the colour of one object to a clearly different colour',
        'remove one object and fill the gap with matching background',
        'add one new small object that fits the scene',
        'replace one object with a different object of similar size',
        'change the shape or the pattern of one object (for example stripes instead of plain, or a different outline)',
    ];

    public static function options(): array
    {
        $pick = fn(array $a) => array_map(fn($k, $v) => ['key' => $k, 'label' => $v[0]], array_keys($a), $a);
        return ['themes' => $pick(self::THEMES), 'styles' => $pick(self::STYLES), 'levels' => $pick(self::LEVELS),
                'min_count' => self::MIN_COUNT, 'max_count' => self::MAX_COUNT];
    }

    public static function dir(int $id): string
    {
        return Db::dataDir() . '/puzzles/' . $id;
    }

    public static function madeToday(int $userId): int
    {
        return (int)Db::val("SELECT COUNT(*) FROM puzzles WHERE created_by=? AND status!='failed' AND created_at>=?", [$userId, strtotime('today')]);
    }

    public static function mayOrder(array $u): void
    {
        if (Settings::get('gen_who') === 'admin' && !$u['is_admin']) {
            throw new InvalidArgumentException('Nové obrazy smí objednávat jen správce.');
        }
    }

    public static function mayCreate(array $u): void
    {
        self::mayOrder($u);
        $limit = (int)Settings::get('gen_daily_limit');
        if ($limit > 0 && !$u['is_admin'] && self::madeToday($u['id']) >= $limit) {
            throw new InvalidArgumentException("Dnešní příděl obrazů ($limit) je vyčerpán. Zítra je také den.");
        }
        if (Gemini::apiKey() === '') {
            throw new InvalidArgumentException('Malíř nemá čím malovat: správce ještě nezadal Gemini API klíč.');
        }
    }

    /** Ověřené zadání obrazu z formuláře. */
    private static function params(array $in): array
    {
        $theme = (string)($in['theme'] ?? '');
        $style = (string)($in['style'] ?? '');
        $level = (string)($in['difficulty'] ?? '');
        if (!isset(self::THEMES[$theme], self::STYLES[$style], self::LEVELS[$level])) {
            throw new InvalidArgumentException('Neplatné zadání obrazu.');
        }
        $text = mb_substr(trim(preg_replace('/\s+/u', ' ', (string)($in['theme_text'] ?? '')) ?? ''), 0, 200);
        if ($theme === 'vlastni' && $text === '') {
            throw new InvalidArgumentException('U vlastního zadání napište, co má na obraze být.');
        }
        $count = max(self::MIN_COUNT, min(self::MAX_COUNT, (int)($in['count'] ?? Settings::get('default_count'))));
        return ['theme' => $theme, 'theme_text' => $text, 'style' => $style, 'difficulty' => $level, 'count' => $count];
    }

    private static function insert(array $u, array $p, string $stage): int
    {
        $cells = range(0, self::GRID * self::GRID - 1);
        shuffle($cells);
        $gen = ['stage' => $stage, 'cells' => $cells, 'pos' => 0, 'tries' => 0, 'base_tries' => 0, 'diffs' => [], 'log' => []];
        Db::run('INSERT INTO puzzles(created_by,created_at,status,theme,theme_text,style,difficulty,want_count,gen_json) VALUES(?,?,?,?,?,?,?,?,?)',
            [$u['id'], time(), 'generating', $p['theme'], $p['theme_text'], $p['style'], $p['difficulty'], $p['count'], json_encode($gen)]);
        $id = Db::lastId();
        Db::run('UPDATE puzzles SET title=? WHERE id=?', [self::THEMES[$p['theme']][0] . ' č. ' . $id, $id]);
        return $id;
    }

    public static function create(array $u, array $in): int
    {
        self::mayCreate($u);
        return self::insert($u, self::params($in), 'base');
    }

    /* ------------------------------------------------------------------ tvorba bokem: export zadání a import obrazů */

    /** Zadání pro ruční tvorbu v jiném nástroji (např. v aplikaci Gemini). */
    public static function prompts(array $in): array
    {
        $p = self::params($in);
        $mono = self::STYLES[$p['style']][2];
        return [
            'base' => self::basePrompt($p),
            'edit' => 'Here is a picture for a spot-the-difference puzzle. Return the same picture with exactly ' . $p['count']
                . ' changes, each in a different part of the image and well apart from the others. Use a mix of: '
                . ($mono ? '' : 'changing the colour of an object, ')
                . 'removing an object, adding a small new object, replacing an object with a different one, changing the shape or pattern of an object.'
                . ' Each change must be ' . self::LEVELS[$p['difficulty']][1] . ' (read "fragment" as one sixteenth of the picture) and must look natural.'
                . ' Keep everything else exactly identical: the same style, colours, lines, lighting, composition, size and framing.'
                . ' Do not crop, zoom, shift or redraw the rest of the picture and do not add any text or marks. Do not list or describe the changes.',
        ];
    }

    private static function upload(array $in, string $key): ?GdImage
    {
        $s = (string)($in[$key] ?? '');
        if ($s === '') {
            return null;
        }
        if (!preg_match('~^data:image/(png|jpeg|webp);base64,~', $s, $m)) {
            throw new InvalidArgumentException('Obraz musí být soubor PNG, JPEG nebo WebP.');
        }
        $bin = base64_decode(substr($s, strlen($m[0])), true);
        if ($bin === false || strlen($bin) < 1000 || strlen($bin) > 6_000_000) {
            throw new InvalidArgumentException('Obraz se nepodařilo přečíst nebo je příliš velký.');
        }
        $im = @imagecreatefromstring($bin);
        if (!$im || imagesx($im) < 400 || imagesy($im) < 400) {
            throw new InvalidArgumentException('Obraz se nepodařilo přečíst nebo je menší než 400 × 400 bodů.');
        }
        return $im;
    }

    /**
     * Import obrazů vytvořených bokem.
     *  - první i druhý obraz: rozdíly se najdou porovnáním, Gemini klíč není potřeba, obraz je hned hotový;
     *  - jen první obraz: rozdíly do něj ukryje malíř přes API (vrací rozpracovanou objednávku).
     */
    public static function import(array $u, array $in): array
    {
        self::mayOrder($u);
        $p = self::params($in);
        $a = self::upload($in, 'image_a');
        $b = self::upload($in, 'image_b');
        if (!$a) {
            throw new InvalidArgumentException('Chybí první obraz.');
        }
        if (!$b) {
            self::mayCreate($u);
            $id = self::insert($u, $p, 'diffs');
            $dir = self::dir($id);
            mkdir($dir, 0770, true);
            file_put_contents("$dir/base.png", Img::png(Img::square($a, self::SIZE)));
            copy("$dir/base.png", "$dir/work.png");
            return ['id' => $id, 'status' => 'generating'];
        }
        if (abs(imagesx($a) / imagesy($a) - imagesx($b) / imagesy($b)) > 0.02) {
            throw new InvalidArgumentException('Obrazy mají různý poměr stran. Druhý obraz musí být úpravou prvního.');
        }
        @set_time_limit(120);
        $S = self::SIZE;
        $a = Img::square($a, $S);
        $b = Img::square($b, $S);
        $r = Img::diffRegions($a, $b, (int)Settings::get('diff_threshold'), $p['count']);
        if (!$r['ok']) {
            throw new InvalidArgumentException($r['reason'] === 'repaint'
                ? 'Obrazy se liší skoro všude. Druhý obraz musí být úpravou prvního se zachovaným zbytkem; zkuste úpravu vygenerovat znovu.'
                : 'Mezi obrazy jsem nenašel žádný zřetelný rozdíl.');
        }
        if (count($r['regions']) < self::MIN_COUNT) {
            throw new InvalidArgumentException('Našel jsem jen ' . count($r['regions']) . ' zřetelné rozdíly, potřeba jsou aspoň ' . self::MIN_COUNT . '. Zkuste úpravu vygenerovat znovu.');
        }
        // Do druhého obrazu se převezmou jen nalezené rozdíly; všude jinde zůstane shodný s prvním.
        $work = Img::crop($a, 0, 0, $S, $S);
        $diffs = [];
        foreach ($r['regions'] as $box) {
            Img::blend($work, 0, 0, $b, $r['mask'], $box);
            $diffs[] = ['x' => round($box[0] / $S, 4), 'y' => round($box[1] / $S, 4), 'w' => round($box[2] / $S, 4), 'h' => round($box[3] / $S, 4)];
        }
        $id = self::insert($u, ['count' => count($diffs)] + $p, 'import');
        $dir = self::dir($id);
        mkdir($dir, 0770, true);
        file_put_contents("$dir/base.png", Img::png($a));
        file_put_contents("$dir/work.png", Img::png($work));
        imagejpeg($b, "$dir/src.jpg", 92);   // předloha druhého obrazu: správce podle ní může počet rozdílů přepočítat
        self::finalize($dir);
        $log = ['import dvojice obrazů: objednáno ' . $p['count'] . ', nalezeno ' . count($diffs) . ' rozdílů' . ($r['dropped'] ? ", dalších {$r['dropped']} drobných či nadbytečných změn vynecháno" : '')];
        Db::run("UPDATE puzzles SET status='ready', diff_count=?, diffs_json=?, gen_json=? WHERE id=?",
            [count($diffs), json_encode($diffs), json_encode(['stage' => 'import', 'diffs' => $diffs, 'log' => $log], JSON_UNESCAPED_UNICODE), $id]);
        return ['id' => $id, 'status' => 'ready', 'found' => count($diffs), 'want' => $p['count'], 'dropped' => $r['dropped'],
                'title' => (string)Db::val('SELECT title FROM puzzles WHERE id=?', [$id])];
    }

    /**
     * Správce mění počet rozdílů hotového obrazu. Vrací nové rozdíly a přepíše druhý obraz.
     *  - importovaná dvojice s uloženou předlohou: rozdíly se najdou znovu, tentokrát přesně $n nejvýraznějších
     *    (hledá se i při nižším prahu citlivosti);
     *  - ostatní obrazy: počet lze jen snížit, nejmenší rozdíly se z druhého obrazu odstraní.
     */
    public static function recount(array $p, int $n): array
    {
        if ($n < 1 || $n > self::MAX_COUNT) {
            throw new InvalidArgumentException('Počet rozdílů musí být 1 až ' . self::MAX_COUNT . '.');
        }
        @set_time_limit(120);
        $S = self::SIZE;
        $dir = self::dir((int)$p['id']);
        $a = Img::load("$dir/a.jpg");
        $old = json_decode((string)$p['diffs_json'], true) ?: [];
        $work = Img::crop($a, 0, 0, $S, $S);
        $diffs = [];
        if (is_file("$dir/src.jpg")) {
            $src = Img::load("$dir/src.jpg");
            $r = Img::diffRegions($a, $src, (int)Settings::get('diff_threshold'), $n, true);
            $found = $r['ok'] ? count($r['regions']) : 0;
            if ($found < $n) {
                throw new InvalidArgumentException("V obrazech se mi podařilo najít nejvýše $found rozdílů.");
            }
            foreach ($r['regions'] as $box) {
                Img::blend($work, 0, 0, $src, $r['mask'], $box);
                $diffs[] = ['x' => round($box[0] / $S, 4), 'y' => round($box[1] / $S, 4), 'w' => round($box[2] / $S, 4), 'h' => round($box[3] / $S, 4)];
            }
        } else {
            if ($n >= count($old)) {
                throw new InvalidArgumentException('U tohoto obrazu lze počet rozdílů jen snížit (nejvýše na ' . (count($old) - 1) . ').');
            }
            usort($old, fn($x, $y) => $y['w'] * $y['h'] <=> $x['w'] * $x['h']);
            $diffs = array_slice($old, 0, $n);
            $b = Img::load("$dir/b.jpg");
            foreach ($diffs as $d) {
                $x0 = max(0, (int)floor($d['x'] * $S) - 12);
                $y0 = max(0, (int)floor($d['y'] * $S) - 12);
                $x1 = min($S, (int)ceil(($d['x'] + $d['w']) * $S) + 12);
                $y1 = min($S, (int)ceil(($d['y'] + $d['h']) * $S) + 12);
                imagecopy($work, $b, $x0, $y0, $x0, $y0, $x1 - $x0, $y1 - $y0);
            }
        }
        // Oba obrazy se uloží znovu ze stejných bodů. Kdyby se uložil jen druhý, lišil by se od prvního
        // i mimo rozdíly: první obraz už jednou kompresí JPEG prošel a druhé uložení ho nepatrně změní.
        imagejpeg($work, "$dir/b.jpg", 90);
        imagejpeg($a, "$dir/a.jpg", 90);
        return $diffs;
    }

    /** Rozpracované a právě nepovedené objednávky hráče. */
    public static function mine(array $u): array
    {
        $rows = Db::all("SELECT id, title, status, want_count, gen_json, error FROM puzzles WHERE created_by=? AND status='generating' ORDER BY id DESC", [$u['id']]);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'title' => $r['title'], 'want' => (int)$r['want_count'],
            'found' => count(json_decode($r['gen_json'], true)['diffs'] ?? [])], $rows);
    }

    private static function basePrompt(array $p): string
    {
        $subject = self::THEMES[$p['theme']][1];
        $extra = $p['theme_text'] !== '' ? ' The author\'s wish (may be written in Czech): "' . $p['theme_text'] . '".' : '';
        if ($subject === '') {
            $subject = 'see the author\'s wish below';
        }
        return 'Create ' . self::STYLES[$p['style']][1] . '. Subject: ' . $subject . '.' . $extra
            . ' Invent an original, charming scene with gentle humour. The picture must be packed with many small, clearly separated,'
            . ' distinct objects and details spread evenly across the whole frame including the corners, because it will be used for a'
            . ' spot-the-difference puzzle. Square format, the scene fills the whole image, no border or frame,'
            . ' and no text, letters, numbers, captions, watermarks or signatures anywhere.';
    }

    private static function editPrompt(array $p): string
    {
        $ops = self::OPS;
        if (self::STYLES[$p['style']][2]) {
            array_shift($ops);   // v černobílém obraze se barva nemění
        }
        $op = $ops[random_int(0, count($ops) - 1)];
        return 'This image is a fragment cut from a larger picture for a spot-the-difference puzzle. Return the same image with exactly ONE change: '
            . $op . '. The change must be ' . self::LEVELS[$p['difficulty']][1] . ', located near the centre of the fragment, and must look natural in the scene.'
            . ' Keep everything else exactly identical: the same style, colours, lines, lighting, position and framing.'
            . ' Do not crop, zoom, shift or rotate the image and do not add borders or text.';
    }

    /**
     * Jeden krok tvorby. Vrací stav pro ukazatel průběhu.
     */
    public static function step(array $u, int $id): array
    {
        @set_time_limit(120);
        $p = Db::tx(function () use ($u, $id) {
            $p = Db::row('SELECT * FROM puzzles WHERE id=?', [$id]);
            if (!$p || ((int)$p['created_by'] !== $u['id'] && !$u['is_admin'])) {
                throw new InvalidArgumentException('Objednávka nenalezena.');
            }
            if ($p['status'] !== 'generating') {
                return $p;
            }
            if ((int)$p['lock_until'] > time()) {
                $p['_busy'] = true;
                return $p;
            }
            Db::run('UPDATE puzzles SET lock_until=? WHERE id=?', [time() + 90, $id]);
            return $p;
        });
        if ($p['status'] !== 'generating' || !empty($p['_busy'])) {
            return self::progress($p, !empty($p['_busy']));
        }
        $p['id'] = (int)$p['id'];
        $gen = json_decode($p['gen_json'], true);
        $want = (int)$p['want_count'];
        $calls = (int)$p['api_calls'];
        $budget = 1 + $want * 2 + 4;
        $dir = self::dir($p['id']);
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        $status = 'generating';
        $error = '';

        try {
            if ($gen['stage'] === 'base') {
                $calls++;
                try {
                    $im = Img::square(Img::fromBytes(Gemini::image(self::basePrompt($p))), self::SIZE);
                    file_put_contents("$dir/base.png", Img::png($im));
                    copy("$dir/base.png", "$dir/work.png");
                    $gen['stage'] = 'diffs';
                } catch (GeminiError $e) {
                    $gen['log'][] = 'základ: ' . $e->getMessage();
                    if ($e->fatal || ++$gen['base_tries'] >= 3) {
                        throw new GeminiError($e->getMessage(), true);
                    }
                }
            } elseif (count($gen['diffs']) >= $want || $gen['pos'] >= count($gen['cells']) || $calls >= $budget) {
                $minOk = max(self::MIN_COUNT, (int)ceil($want * 0.6));
                if (count($gen['diffs']) < $minOk) {
                    throw new GeminiError('Malíři se nepodařilo ukrýt dost rozdílů (' . count($gen['diffs']) . " z $want). Zkuste jiný styl nebo lehčí obtížnost.", true);
                }
                self::finalize($dir);
                $status = 'ready';
            } else {
                $calls++;
                self::tryDiff($p, $gen, $dir);
            }
        } catch (GeminiError $e) {
            $status = 'failed';
            $error = $e->getMessage();
        } catch (Throwable $e) {
            error_log((string)$e);
            $status = 'failed';
            $error = 'Tvorba obrazu selhala (chyba serveru, podrobnosti v logu).';
        }
        if ($status === 'failed') {
            foreach (['base.png', 'work.png', 'a.jpg', 'b.jpg', 't.jpg'] as $f) {
                @unlink("$dir/$f");
            }
            @rmdir($dir);
        }
        $gen['log'] = array_slice($gen['log'], -40);
        Db::run('UPDATE puzzles SET status=?, error=?, gen_json=?, api_calls=?, lock_until=0, diff_count=?, diffs_json=? WHERE id=?',
            [$status, $error, json_encode($gen, JSON_UNESCAPED_UNICODE), $calls, count($gen['diffs']),
             $status === 'ready' ? json_encode($gen['diffs']) : '[]', $p['id']]);
        $p = Db::row('SELECT * FROM puzzles WHERE id=?', [$p['id']]);
        return self::progress($p, false);
    }

    private static function tryDiff(array $p, array &$gen, string $dir): void
    {
        $cell = $gen['cells'][$gen['pos']];
        $cs = intdiv(self::SIZE, self::GRID);
        $C = $cs + 2 * self::MARGIN;
        $cellX = ($cell % self::GRID) * $cs;
        $cellY = intdiv($cell, self::GRID) * $cs;
        $cx = max(0, min(self::SIZE - $C, $cellX - self::MARGIN));
        $cy = max(0, min(self::SIZE - $C, $cellY - self::MARGIN));
        $win = [$cellX - $cx, $cellY - $cy, $cs, $cs];

        $work = Img::load("$dir/work.png");
        $orig = Img::crop($work, $cx, $cy, $C, $C);
        $fail = function (string $why) use (&$gen, $cell) {
            $gen['log'][] = "pole $cell: $why";
            if (++$gen['tries'] >= 2) {
                $gen['pos']++;
                $gen['tries'] = 0;
            }
        };
        try {
            // Model dostane výřez zvětšený na dvojnásobek (víc detailu), odpověď se zmenší zpět.
            $bytes = Gemini::image(self::editPrompt($p),Img::png(Img::resize($orig, $C * 2, $C * 2)));
            $edit = Img::resize(Img::fromBytes($bytes), $C, $C);
        } catch (GeminiError $e) {
            if ($e->fatal) {
                throw $e;
            }
            $fail($e->getMessage());
            return;
        }
        $r = Img::diffMask($orig, $edit, $win, self::LEVELS[$p['difficulty']][2], (int)Settings::get('diff_threshold'));
        if (!$r['ok']) {
            $fail(['none' => 'žádná změna', 'small' => 'změna příliš malá', 'repaint' => 'překreslen celý výřez'][$r['reason']]);
            return;
        }
        Img::blend($work, $cx, $cy, $edit, $r['mask'], $r['bbox']);
        file_put_contents("$dir/work.png", Img::png($work));
        $S = self::SIZE;
        $gen['diffs'][] = [
            'x' => round(($cx + $r['bbox'][0]) / $S, 4), 'y' => round(($cy + $r['bbox'][1]) / $S, 4),
            'w' => round($r['bbox'][2] / $S, 4), 'h' => round($r['bbox'][3] / $S, 4),
        ];
        $gen['log'][] = "pole $cell: rozdíl ukryt (" . round($r['frac'] * 100, 1) . ' % pole)';
        $gen['pos']++;
        $gen['tries'] = 0;
    }

    private static function finalize(string $dir): void
    {
        $a = Img::load("$dir/base.png");
        $b = Img::load("$dir/work.png");
        imagejpeg($a, "$dir/a.jpg", 90);
        imagejpeg($b, "$dir/b.jpg", 90);
        imagejpeg(Img::resize($a, 360, 360), "$dir/t.jpg", 82);
        @unlink("$dir/base.png");
        @unlink("$dir/work.png");
    }

    private static function progress(array $p, bool $busy): array
    {
        $gen = json_decode((string)$p['gen_json'], true) ?: [];
        return [
            'id' => (int)$p['id'], 'status' => $p['status'], 'busy' => $busy, 'title' => $p['title'],
            'stage' => $gen['stage'] ?? '', 'found' => count($gen['diffs'] ?? []), 'want' => (int)$p['want_count'],
            'calls' => (int)$p['api_calls'], 'error' => (string)$p['error'],
        ];
    }
}
