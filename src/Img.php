<?php
declare(strict_types=1);

/**
 * Práce s obrázky (GD): výřezy, porovnání původního a upraveného výřezu, vlepení změny zpět.
 *
 * Princip: model dostane výřez a vrátí ho s jednou změnou. Protože nikdy nevrátí zbytek výřezu
 * pixelově stejný, zpět do obrazu se vlepí JEN místa, která se skutečně změnila (měkká maska).
 * Zbytek obrazu tak zůstane shodný a aplikace přesně ví, kde rozdíl leží.
 */
final class Img
{
    public static function fromBytes(string $bytes): GdImage
    {
        $im = @imagecreatefromstring($bytes);
        if (!$im) {
            throw new GeminiError('Vrácená data nejsou čitelný obrázek.');
        }
        return self::resize($im, imagesx($im), imagesy($im));   // sjednotí na truecolor bez průhlednosti
    }

    public static function load(string $file): GdImage
    {
        $b = @file_get_contents($file);
        if ($b === false) {
            throw new RuntimeException("Chybí soubor $file");
        }
        return self::fromBytes($b);
    }

    public static function resize(GdImage $im, int $w, int $h): GdImage
    {
        $out = imagecreatetruecolor($w, $h);
        imagefill($out, 0, 0, 0xFFFFFF);
        imagecopyresampled($out, $im, 0, 0, 0, 0, $w, $h, imagesx($im), imagesy($im));
        return $out;
    }

    /** Čtverec $size × $size (ořez na střed). */
    public static function square(GdImage $im, int $size): GdImage
    {
        $w = imagesx($im);
        $h = imagesy($im);
        $s = min($w, $h);
        $out = imagecreatetruecolor($size, $size);
        imagecopyresampled($out, $im, 0, 0, intdiv($w - $s, 2), intdiv($h - $s, 2), $size, $size, $s, $s);
        return $out;
    }

    public static function crop(GdImage $im, int $x, int $y, int $w, int $h): GdImage
    {
        $out = imagecreatetruecolor($w, $h);
        imagecopy($out, $im, 0, 0, $x, $y, $w, $h);
        return $out;
    }

    public static function png(GdImage $im): string
    {
        ob_start();
        imagepng($im, null, 2);
        return (string)ob_get_clean();
    }

    /**
     * Najde změnu mezi původním a upraveným výřezem (oba $C × $C).
     * $win = [x, y, w, h] okno ve výřezu, kde smí změna ležet.
     * Vrací ['ok'=>true, 'bbox'=>[x,y,w,h] ve výřezu, 'mask'=>GdImage $C × $C, 'frac'=>podíl okna]
     * nebo ['ok'=>false, 'reason'=>'none|small|repaint'].
     */
    public static function diffMask(GdImage $orig, GdImage $edit, array $win, float $minFrac, int $threshold): array
    {
        $C = imagesx($orig);
        $H = intdiv($C, 2);               // porovnává se v polovičním rozlišení – odolnější vůči šumu a posunu o pixel
        $so = self::resize($orig, $H, $H);
        $se = self::resize($edit, $H, $H);
        [$wx, $wy, $ww, $wh] = [intdiv($win[0], 2), intdiv($win[1], 2), intdiv($win[2], 2), intdiv($win[3], 2)];

        $bin = [];
        $changedAll = 0;
        for ($y = 0; $y < $H; $y++) {
            for ($x = 0; $x < $H; $x++) {
                $a = imagecolorat($so, $x, $y);
                $b = imagecolorat($se, $x, $y);
                $d = max(abs((($a >> 16) & 255) - (($b >> 16) & 255)), abs((($a >> 8) & 255) - (($b >> 8) & 255)), abs(($a & 255) - ($b & 255)));
                if ($d > $threshold) {
                    $changedAll++;
                    if ($x >= $wx && $x < $wx + $ww && $y >= $wy && $y < $wy + $wh) {
                        $bin[$y * $H + $x] = 1;
                    }
                }
            }
        }
        if ($changedAll > 0.5 * $H * $H) {
            return ['ok' => false, 'reason' => 'repaint'];   // model překreslil celý výřez
        }

        // Většinový filtr 3×3: odstraní osamělé body a tenké linky vzniklé posunem o pixel.
        $f = [];
        foreach ($bin as $i => $_) {
            $x = $i % $H;
            $y = intdiv($i, $H);
            $n = 0;
            for ($dy = -1; $dy <= 1; $dy++) {
                for ($dx = -1; $dx <= 1; $dx++) {
                    $n += isset($bin[($y + $dy) * $H + $x + $dx]) ? 1 : 0;
                }
            }
            if ($n >= 5) {
                $f[$i] = 1;
            }
        }
        if (!$f) {
            return ['ok' => false, 'reason' => 'none'];
        }

        // Souvislé oblasti
        $comps = [];
        $seen = [];
        foreach ($f as $start => $_) {
            if (isset($seen[$start])) {
                continue;
            }
            $stack = [$start];
            $seen[$start] = 1;
            $px = [];
            $x0 = $y0 = PHP_INT_MAX;
            $x1 = $y1 = -1;
            while ($stack) {
                $i = array_pop($stack);
                $px[] = $i;
                $x = $i % $H;
                $y = intdiv($i, $H);
                $x0 = min($x0, $x); $x1 = max($x1, $x); $y0 = min($y0, $y); $y1 = max($y1, $y);
                foreach ([$i - 1, $i + 1, $i - $H, $i + $H] as $j) {
                    if (isset($f[$j]) && !isset($seen[$j]) && abs(($j % $H) - $x) <= 1) {
                        $seen[$j] = 1;
                        $stack[] = $j;
                    }
                }
            }
            $comps[] = ['px' => $px, 'n' => count($px), 'box' => [$x0, $y0, $x1, $y1]];
        }
        usort($comps, fn($a, $b) => $b['n'] <=> $a['n']);
        $main = $comps[0];
        $area = $ww * $wh;
        if ($main['n'] < $minFrac * $area) {
            return ['ok' => false, 'reason' => 'small'];
        }
        // K hlavní oblasti se přidají úlomky v jejím těsném okolí (jeden předmět se často rozpadne na kusy).
        [$bx0, $by0, $bx1, $by1] = $main['box'];
        $sel = $main['px'];
        foreach (array_slice($comps, 1) as $c) {
            [$cx0, $cy0, $cx1, $cy1] = $c['box'];
            if ($c['n'] >= 6 && $cx0 <= $bx1 + 10 && $cx1 >= $bx0 - 10 && $cy0 <= $by1 + 10 && $cy1 >= $by0 - 10) {
                $sel = array_merge($sel, $c['px']);
                $bx0 = min($bx0, $cx0); $by0 = min($by0, $cy0); $bx1 = max($bx1, $cx1); $by1 = max($by1, $cy1);
            }
        }
        if (count($sel) > 0.6 * $area) {
            return ['ok' => false, 'reason' => 'repaint'];
        }

        // Měkká maska: vybrané body rozšířené o 3 px, rozostřené, zvětšené na plný výřez.
        $m = imagecreatetruecolor($H, $H);
        foreach ($sel as $i) {
            $x = $i % $H;
            $y = intdiv($i, $H);
            imagefilledrectangle($m, $x - 3, $y - 3, $x + 3, $y + 3, 0xFFFFFF);
        }
        imagefilter($m, IMG_FILTER_GAUSSIAN_BLUR);
        imagefilter($m, IMG_FILTER_GAUSSIAN_BLUR);
        $mask = self::resize($m, $C, $C);

        return [
            'ok'   => true,
            'bbox' => [$bx0 * 2, $by0 * 2, ($bx1 - $bx0 + 1) * 2, ($by1 - $by0 + 1) * 2],
            'mask' => $mask,
            'frac' => count($sel) / $area,
        ];
    }

    /**
     * Najde rozdíly mezi dvěma celými obrazy stejné velikosti (import dvojice vytvořené bokem).
     * $want = kolik rozdílů v obrazech má být: vrátí se nejvýše tolik nejvýraznějších oblastí, zbytek je šum.
     * $hard = hledat i při nižším prahu, dokud se jich nenajde $want (jen na výslovné přání správce).
     * Vrací ['ok'=>true, 'regions'=>[[x,y,w,h], …], 'mask'=>GdImage, 'dropped'=>počet vynechaných]
     * nebo ['ok'=>false, 'reason'=>'none|repaint'].
     */
    public static function diffRegions(GdImage $a, GdImage $b, int $threshold, int $want, bool $hard = false): array
    {
        $S = imagesx($a);
        $H = intdiv($S, 2);
        $sa = self::resize($a, $H, $H);
        $sb = self::resize($b, $H, $H);
        // Jemné rozostření potlačí zrno a posuny o bod, které vzniknou, když model obraz překreslí celý.
        imagefilter($sa, IMG_FILTER_GAUSSIAN_BLUR);
        imagefilter($sb, IMG_FILTER_GAUSSIAN_BLUR);
        $steps = $hard ? [1.0, 0.75, 0.55] : [1.0];
        $floor = max(10, (int)round($threshold * min($steps)));
        $dmap = [];
        for ($y = 0; $y < $H; $y++) {
            for ($x = 0; $x < $H; $x++) {
                $p = imagecolorat($sa, $x, $y);
                $q = imagecolorat($sb, $x, $y);
                $d = max(abs((($p >> 16) & 255) - (($q >> 16) & 255)), abs((($p >> 8) & 255) - (($q >> 8) & 255)), abs(($p & 255) - ($q & 255)));
                if ($d > $floor) {
                    $dmap[$y * $H + $x] = $d;
                }
            }
        }
        $best = null;
        foreach ($steps as $k) {
            $r = self::regionsAt($dmap, $H, max(10, (int)round($threshold * $k)));
            if ($best === null || ($r['ok'] && (!$best['ok'] || count($r['good']) > count($best['good'])))) {
                $best = $r;
            }
            if ($best['ok'] && count($best['good']) >= $want) {
                break;
            }
        }
        if (!$best['ok']) {
            return $best;
        }
        $keep = array_slice($best['good'], 0, $want);
        $m = imagecreatetruecolor($H, $H);
        $regions = [];
        foreach ($keep as $c) {
            foreach ($c['px'] as $i) {
                $x = $i % $H;
                $y = intdiv($i, $H);
                imagefilledrectangle($m, $x - 3, $y - 3, $x + 3, $y + 3, 0xFFFFFF);
            }
            [$x0, $y0, $x1, $y1] = $c['box'];
            $regions[] = [$x0 * 2, $y0 * 2, ($x1 - $x0 + 1) * 2, ($y1 - $y0 + 1) * 2];
        }
        imagefilter($m, IMG_FILTER_GAUSSIAN_BLUR);
        imagefilter($m, IMG_FILTER_GAUSSIAN_BLUR);
        return ['ok' => true, 'regions' => $regions, 'mask' => self::resize($m, $S, $S), 'dropped' => $best['total'] - count($keep)];
    }

    /**
     * Souvislé oblasti změn při daném prahu, seřazené od nejvýraznější.
     * $dmap = [index bodu => velikost rozdílu] v mřížce $H × $H.
     */
    private static function regionsAt(array $dmap, int $H, int $threshold): array
    {
        $bin = array_filter($dmap, fn($d) => $d > $threshold);
        if (count($bin) > 0.35 * $H * $H) {
            return ['ok' => false, 'reason' => 'repaint'];
        }
        $f = [];
        foreach ($bin as $i => $_) {
            $n = 0;
            foreach ([-$H - 1, -$H, -$H + 1, -1, 0, 1, $H - 1, $H, $H + 1] as $d) {
                $n += isset($bin[$i + $d]) ? 1 : 0;
            }
            if ($n >= 5) {
                $f[$i] = 1;
            }
        }
        $comps = [];
        $seen = [];
        foreach ($f as $start => $_) {
            if (isset($seen[$start])) {
                continue;
            }
            $stack = [$start];
            $seen[$start] = 1;
            $px = [];
            $sum = 0;
            $x0 = $y0 = PHP_INT_MAX;
            $x1 = $y1 = -1;
            while ($stack) {
                $i = array_pop($stack);
                $px[] = $i;
                $sum += $bin[$i];
                $x = $i % $H;
                $y = intdiv($i, $H);
                $x0 = min($x0, $x); $x1 = max($x1, $x); $y0 = min($y0, $y); $y1 = max($y1, $y);
                foreach ([$i - 1, $i + 1, $i - $H, $i + $H] as $j) {
                    if (isset($f[$j]) && !isset($seen[$j]) && abs(($j % $H) - $x) <= 1) {
                        $seen[$j] = 1;
                        $stack[] = $j;
                    }
                }
            }
            if (count($px) >= 10) {
                $comps[] = ['px' => $px, 'sum' => $sum, 'box' => [$x0, $y0, $x1, $y1]];
            }
        }
        if (!$comps) {
            return ['ok' => false, 'reason' => 'none'];
        }
        usort($comps, fn($p, $q) => $q['sum'] <=> $p['sum']);
        $comps = array_slice($comps, 0, 300);
        // Úlomky ležící těsně u sebe patří k jedné změně.
        $gap = 8;
        do {
            $merged = false;
            for ($i = 0; $i < count($comps) && !$merged; $i++) {
                for ($j = $i + 1; $j < count($comps); $j++) {
                    [$ax0, $ay0, $ax1, $ay1] = $comps[$i]['box'];
                    [$bx0, $by0, $bx1, $by1] = $comps[$j]['box'];
                    if ($bx0 <= $ax1 + $gap && $bx1 >= $ax0 - $gap && $by0 <= $ay1 + $gap && $by1 >= $ay0 - $gap) {
                        $comps[$i] = ['px' => array_merge($comps[$i]['px'], $comps[$j]['px']), 'sum' => $comps[$i]['sum'] + $comps[$j]['sum'],
                            'box' => [min($ax0, $bx0), min($ay0, $by0), max($ax1, $bx1), max($ay1, $by1)]];
                        array_splice($comps, $j, 1);
                        $merged = true;
                        break;
                    }
                }
            }
        } while ($merged);
        // Pořadí podle výraznosti (plocha × síla změny): skutečná změna je sytá, šum slabý.
        usort($comps, fn($p, $q) => $q['sum'] <=> $p['sum']);
        // Platí jen zřetelné a zároveň rozumně malé změny (obří plocha = překreslené pozadí).
        $good = array_values(array_filter($comps, fn($c) => count($c['px']) >= 50
            && max($c['box'][2] - $c['box'][0], $c['box'][3] - $c['box'][1]) <= 0.45 * $H));
        if (!$good) {
            return ['ok' => false, 'reason' => 'none'];
        }
        return ['ok' => true, 'good' => $good, 'total' => count($comps)];
    }

    /** Vlepí $edit do $dst na pozici ($dx,$dy) podle masky (bílá = nový obsah). */
    public static function blend(GdImage $dst, int $dx, int $dy, GdImage $edit, GdImage $mask, array $bbox): void
    {
        $C = imagesx($edit);
        $x0 = max(0, $bbox[0] - 16);
        $y0 = max(0, $bbox[1] - 16);
        $x1 = min($C - 1, $bbox[0] + $bbox[2] + 16);
        $y1 = min($C - 1, $bbox[1] + $bbox[3] + 16);
        for ($y = $y0; $y <= $y1; $y++) {
            for ($x = $x0; $x <= $x1; $x++) {
                $a = imagecolorat($mask, $x, $y) & 255;
                if ($a < 8) {
                    continue;
                }
                $e = imagecolorat($edit, $x, $y);
                if ($a < 248) {
                    $o = imagecolorat($dst, $dx + $x, $dy + $y);
                    $k = $a / 255;
                    $r = (int)((($e >> 16) & 255) * $k + (($o >> 16) & 255) * (1 - $k));
                    $g = (int)((($e >> 8) & 255) * $k + (($o >> 8) & 255) * (1 - $k));
                    $b = (int)(($e & 255) * $k + ($o & 255) * (1 - $k));
                    $e = ($r << 16) | ($g << 8) | $b;
                }
                imagesetpixel($dst, $dx + $x, $dy + $y, $e & 0xFFFFFF);
            }
        }
    }
}
