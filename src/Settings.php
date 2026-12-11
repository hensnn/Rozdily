<?php
declare(strict_types=1);

/**
 * Všechna nastavení na jednom místě. Správa se z definic vykreslí sama:
 * nové nastavení stačí přidat do defs() a použít přes Settings::get().
 */
final class Settings
{
    private static ?array $cache = null;

    public static function defs(): array
    {
        return [
            // ---- Hra
            'wrong_penalty_s' => ['group' => 'Hra', 'type' => 'int', 'min' => 0, 'max' => 60, 'default' => 5,
                'label' => 'Trest za planý poplach (s)', 'help' => 'Kolik sekund se přičte za každý dotyk mimo rozdíl. 0 = jen se počítá.'],
            'time_limit_min' => ['group' => 'Hra', 'type' => 'int', 'min' => 0, 'max' => 60, 'default' => 0,
                'label' => 'Časový limit (min)', 'help' => '0 = bez limitu.'],
            'allow_pause' => ['group' => 'Hra', 'type' => 'bool', 'default' => true,
                'label' => 'Povolit pauzu', 'help' => 'Při pauze se obrazy zakryjí a stopky stojí. Hra se pozastaví i sama, když hráč odejde z okna.'],
            'sounds' => ['group' => 'Hra', 'type' => 'bool', 'default' => true,
                'label' => 'Zvuky', 'help' => 'Krátké tóny při nálezu a omylu. Každý hráč si je může ztlumit.'],
            // ---- Nápověda
            'hint_enabled' => ['group' => 'Nápověda a kapitulace', 'type' => 'bool', 'default' => true,
                'label' => 'Povolit nápovědu', 'help' => 'Nápověda ukáže jeden dosud nenalezený rozdíl.'],
            'hint_penalty_s' => ['group' => 'Nápověda a kapitulace', 'type' => 'int', 'min' => 0, 'max' => 300, 'default' => 30,
                'label' => 'Trest za nápovědu (s)', 'help' => ''],
            'max_hints' => ['group' => 'Nápověda a kapitulace', 'type' => 'int', 'min' => 0, 'max' => 12, 'default' => 3,
                'label' => 'Nejvýše nápověd na hru', 'help' => '0 = bez omezení.'],
            'giveup_enabled' => ['group' => 'Nápověda a kapitulace', 'type' => 'bool', 'default' => true,
                'label' => 'Povolit kapitulaci', 'help' => 'Hráč může hru vzdát a nechat si ukázat zbylé rozdíly. Do žebříčku se taková hra nepočítá.'],
            // ---- Dotyk
            'tap_tolerance' => ['group' => 'Dotyk', 'type' => 'int', 'min' => 0, 'max' => 10, 'default' => 3,
                'label' => 'Tolerance dotyku (% šířky obrazu)', 'help' => 'O kolik smí prst minout okraj rozdílu. Vyšší číslo = shovívavější hra.'],
            'miss_cooldown_ms' => ['group' => 'Dotyk', 'type' => 'int', 'min' => 0, 'max' => 3000, 'step' => 100, 'default' => 600,
                'label' => 'Pauza po omylu (ms)', 'help' => 'Po planém poplachu obraz na okamžik nereaguje. Chrání před dvojitým dotykem.'],
            // ---- Žebříček
            'leaderboard_mode' => ['group' => 'Žebříček', 'type' => 'select', 'default' => 'first',
                'options' => ['first' => 'Počítá se první pokus', 'best' => 'Počítá se nejlepší pokus'],
                'label' => 'Který pokus platí', 'help' => 'U prvního pokusu jsou další hry téhož obrazu jen cvičné.'],
            // ---- Tvorba obrazů
            'gen_who' => ['group' => 'Tvorba obrazů', 'type' => 'select', 'default' => 'all',
                'options' => ['all' => 'Všichni hráči', 'admin' => 'Jen správce'],
                'label' => 'Kdo smí objednávat nové obrazy', 'help' => ''],
            'gen_daily_limit' => ['group' => 'Tvorba obrazů', 'type' => 'int', 'min' => 0, 'max' => 50, 'default' => 5,
                'label' => 'Denní limit obrazů na hráče', 'help' => '0 = bez omezení. Každý obraz stojí několik volání Gemini.'],
            'default_count' => ['group' => 'Tvorba obrazů', 'type' => 'int', 'min' => 3, 'max' => 12, 'default' => 10,
                'label' => 'Výchozí počet rozdílů', 'help' => ''],
            'gemini_image_model' => ['group' => 'Tvorba obrazů', 'type' => 'text', 'default' => 'gemini-2.5-flash-image',
                'label' => 'Model Gemini pro obrázky', 'help' => 'Dostupné modely vypíše tlačítko „Otestovat klíč“ na kartě Gemini.'],
            'diff_threshold' => ['group' => 'Tvorba obrazů', 'type' => 'int', 'min' => 15, 'max' => 90, 'default' => 36,
                'label' => 'Citlivost porovnání (pokročilé)', 'help' => 'Jak velká změna barvy se bere jako rozdíl. Nižší číslo zachytí jemnější změny, ale i šum.'],
        ];
    }

    /** Klíče, které smí znát prohlížeč každého hráče. */
    private const CLIENT = ['wrong_penalty_s', 'time_limit_min', 'allow_pause', 'sounds', 'hint_enabled', 'hint_penalty_s',
        'max_hints', 'giveup_enabled', 'miss_cooldown_ms', 'leaderboard_mode', 'gen_who', 'gen_daily_limit', 'default_count'];

    public static function all(): array
    {
        if (self::$cache === null) {
            $stored = [];
            foreach (Db::all('SELECT key, value FROM settings') as $r) {
                $stored[$r['key']] = json_decode($r['value'], true);
            }
            $out = [];
            foreach (self::defs() as $k => $d) {
                $out[$k] = array_key_exists($k, $stored) ? self::clean($d, $stored[$k]) : $d['default'];
            }
            self::$cache = $out;
        }
        return self::$cache;
    }

    public static function get(string $key)
    {
        return self::all()[$key];
    }

    public static function client(): array
    {
        return array_intersect_key(self::all(), array_flip(self::CLIENT));
    }

    private static function clean(array $d, $v)
    {
        switch ($d['type']) {
            case 'int':
                return is_numeric($v) ? max($d['min'], min($d['max'], (int)$v)) : $d['default'];
            case 'bool':
                return (bool)$v;
            case 'select':
                return is_string($v) && isset($d['options'][$v]) ? $v : $d['default'];
            default:
                $s = trim((string)$v);
                return $s !== '' && preg_match('/^[A-Za-z0-9._\-\/]{1,80}$/', $s) ? $s : $d['default'];
        }
    }

    public static function save(array $in): void
    {
        $defs = self::defs();
        Db::tx(function () use ($in, $defs) {
            foreach ($in as $k => $v) {
                if (isset($defs[$k])) {
                    Db::run('INSERT INTO settings(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value',
                        [$k, json_encode(self::clean($defs[$k], $v))]);
                }
            }
        });
        self::$cache = null;
    }

    /** Definice + hodnoty pro správu. */
    public static function forAdmin(): array
    {
        $vals = self::all();
        $out = [];
        foreach (self::defs() as $k => $d) {
            $out[] = ['key' => $k, 'value' => $vals[$k]] + $d;
        }
        return $out;
    }
}
