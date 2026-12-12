<?php
declare(strict_types=1);

/** Galerie obrazů, žebříčky, mazání. */
final class Puzzle
{
    public static function ready(int $id): array
    {
        $p = Db::row("SELECT * FROM puzzles WHERE id=? AND status='ready'", [$id]);
        if (!$p) {
            throw new InvalidArgumentException('Obraz nenalezen.');
        }
        return $p;
    }

    private static function card(array $p): array
    {
        return [
            'id' => (int)$p['id'], 'title' => $p['title'], 'created_at' => (int)$p['created_at'],
            'creator' => $p['creator'] ?? null,
            'theme' => $p['theme'], 'theme_label' => Maker::THEMES[$p['theme']][0] ?? $p['theme'],
            'theme_text' => $p['theme_text'],
            'style_label' => Maker::STYLES[$p['style']][0] ?? $p['style'],
            'mono' => Maker::STYLES[$p['style']][2] ?? false,
            'level_label' => Maker::LEVELS[$p['difficulty']][0] ?? $p['difficulty'],
            'count' => (int)$p['diff_count'], 'v' => self::ver($p),
        ];
    }

    /** Značka verze obrazů: po změně rozdílů se změní, aby prohlížeč nesáhl po starém druhém obrazu. */
    public static function ver(array $p): string
    {
        return substr(md5((string)$p['diffs_json']), 0, 8);
    }

    /**
     * Pořadí hráčů u jednoho obrazu z řádků pokusů (dokončených i vzdaných).
     * Režim first: platí pokus č. 1; best: nejlepší dokončený pokus.
     */
    public static function rank(array $attempts, string $mode): array
    {
        $by = [];
        foreach ($attempts as $a) {
            if ($a['status'] === 'active') {
                continue;
            }
            $uid = (int)$a['user_id'];
            $by[$uid]['all'][] = $a;
        }
        $rows = [];
        foreach ($by as $uid => $g) {
            usort($g['all'], fn($x, $y) => $x['attempt_no'] <=> $y['attempt_no']);
            $pick = null;
            if ($mode === 'best') {
                foreach ($g['all'] as $a) {
                    if ($a['status'] === 'done' && ($pick === null || $a['total_ms'] < $pick['total_ms'])) {
                        $pick = $a;
                    }
                }
            }
            $pick ??= $g['all'][0];
            $rows[] = [
                'user_id' => $uid, 'user' => $pick['user'], 'status' => $pick['status'],
                'total_ms' => $pick['total_ms'] !== null ? (int)$pick['total_ms'] : null,
                'elapsed_ms' => (int)$pick['elapsed_ms'], 'wrong' => (int)$pick['wrong'], 'hints' => (int)$pick['hints'],
                'attempts' => count($g['all']), 'rank' => null,
            ];
        }
        usort($rows, function ($a, $b) {
            $da = $a['status'] === 'done' ? 0 : 1;
            $db = $b['status'] === 'done' ? 0 : 1;
            return $da <=> $db ?: ($a['total_ms'] <=> $b['total_ms']) ?: strcasecmp($a['user'], $b['user']);
        });
        $rank = 0;
        $prev = null;
        foreach ($rows as $i => &$r) {
            if ($r['status'] !== 'done') {
                continue;
            }
            if ($r['total_ms'] !== $prev) {
                $rank = $i + 1;
                $prev = $r['total_ms'];
            }
            $r['rank'] = $rank;
        }
        return $rows;
    }

    private static function attemptsOf(?int $puzzleId = null): array
    {
        $sql = "SELECT a.*, u.name AS user FROM attempts a JOIN users u ON u.id=a.user_id JOIN puzzles p ON p.id=a.puzzle_id WHERE p.status='ready'";
        return $puzzleId === null ? Db::all($sql) : Db::all($sql . ' AND a.puzzle_id=?', [$puzzleId]);
    }

    public static function list(array $u): array
    {
        $mode = (string)Settings::get('leaderboard_mode');
        $byPuzzle = [];
        foreach (self::attemptsOf() as $a) {
            $byPuzzle[(int)$a['puzzle_id']][] = $a;
        }
        $out = [];
        foreach (Db::all("SELECT p.*, u.name AS creator FROM puzzles p LEFT JOIN users u ON u.id=p.created_by WHERE p.status='ready' ORDER BY p.id DESC") as $p) {
            $c = self::card($p);
            $att = $byPuzzle[$c['id']] ?? [];
            $rows = self::rank($att, $mode);
            $c['players'] = count($rows);
            $c['best'] = null;
            foreach ($rows as $r) {
                if ($r['rank'] === 1) {
                    $c['best'] = ['user' => $r['user'], 'total_ms' => $r['total_ms']];
                    break;
                }
            }
            $c['mine'] = null;
            foreach ($rows as $r) {
                if ($r['user_id'] === $u['id']) {
                    $c['mine'] = ['status' => $r['status'], 'total_ms' => $r['total_ms'], 'rank' => $r['rank']];
                }
            }
            $c['active'] = false;
            foreach ($att as $a) {
                if ((int)$a['user_id'] === $u['id'] && $a['status'] === 'active') {
                    $c['active'] = true;
                }
            }
            $out[] = $c;
        }
        return $out;
    }

    public static function detail(array $u, int $id): array
    {
        $p = Db::row("SELECT p.*, u.name AS creator FROM puzzles p LEFT JOIN users u ON u.id=p.created_by WHERE p.id=? AND p.status='ready'", [$id]);
        if (!$p) {
            throw new InvalidArgumentException('Obraz nenalezen.');
        }
        $att = self::attemptsOf($id);
        $mine = array_values(array_filter($att, fn($a) => (int)$a['user_id'] === $u['id']));
        $active = null;
        foreach ($mine as $a) {
            if ($a['status'] === 'active') {
                $active = ['elapsed_ms' => (int)$a['elapsed_ms'], 'found' => count(json_decode($a['found_json'], true) ?: [])];
            }
        }
        return [
            'puzzle' => self::card($p),
            'board' => self::rank($att, (string)Settings::get('leaderboard_mode')),
            'my_attempts' => count(array_filter($mine, fn($a) => $a['status'] !== 'active')),
            'active' => $active,
            'can_delete' => $u['is_admin'] || (int)$p['created_by'] === $u['id'],
            'can_edit' => (bool)$u['is_admin'],
            'can_raise' => is_file(Maker::dir($id) . '/src.jpg'),
            'games' => count($att),
        ];
    }

    /** Síň slávy: medaile napříč všemi obrazy. */
    public static function overall(): array
    {
        $mode = (string)Settings::get('leaderboard_mode');
        $byPuzzle = [];
        foreach (self::attemptsOf() as $a) {
            $byPuzzle[(int)$a['puzzle_id']][] = $a;
        }
        $t = [];
        foreach ($byPuzzle as $att) {
            foreach (self::rank($att, $mode) as $r) {
                $e = &$t[$r['user_id']];
                $e ??= ['user' => $r['user'], 'gold' => 0, 'silver' => 0, 'bronze' => 0, 'done' => 0, 'gaveup' => 0, 'wrong' => 0, 'time_ms' => 0];
                if ($r['status'] === 'done') {
                    $e['done']++;
                    $e['wrong'] += $r['wrong'];
                    $e['time_ms'] += $r['total_ms'];
                    if ($r['rank'] === 1) { $e['gold']++; }
                    if ($r['rank'] === 2) { $e['silver']++; }
                    if ($r['rank'] === 3) { $e['bronze']++; }
                } else {
                    $e['gaveup']++;
                }
                unset($e);
            }
        }
        $rows = array_values($t);
        foreach ($rows as &$r) {
            $r['avg_ms'] = $r['done'] ? (int)round($r['time_ms'] / $r['done']) : null;
            $r['avg_wrong'] = $r['done'] ? round($r['wrong'] / $r['done'], 1) : null;
        }
        unset($r);
        usort($rows, fn($a, $b) => [$b['gold'], $b['silver'], $b['bronze'], $b['done']] <=> [$a['gold'], $a['silver'], $a['bronze'], $a['done']]
            ?: strcasecmp($a['user'], $b['user']));
        return ['rows' => $rows, 'puzzles' => (int)Db::val("SELECT COUNT(*) FROM puzzles WHERE status='ready'"), 'mode' => $mode];
    }

    /**
     * Správce upravuje název, popis a počet rozdílů. Změna počtu přepíše druhý obraz
     * a smaže dosavadní hry obrazu (jejich nálezy by novým rozdílům neodpovídaly).
     */
    public static function update(int $id, array $in): void
    {
        $p = self::ready($id);
        $clean = fn(string $k, int $max) => mb_substr(trim(preg_replace('/\s+/u', ' ', (string)($in[$k] ?? $p[$k])) ?? ''), 0, $max);
        $title = $clean('title', 60);
        if ($title === '') {
            throw new InvalidArgumentException('Obraz musí mít název.');
        }
        $n = (int)($in['count'] ?? $p['diff_count']);
        $diffs = $n === (int)$p['diff_count'] ? null : Maker::recount($p, $n);
        Db::run('UPDATE puzzles SET title=?, theme_text=? WHERE id=?', [$title, $clean('theme_text', 200), $id]);
        if ($diffs === null) {
            return;
        }
        $gen = json_decode((string)$p['gen_json'], true) ?: [];
        $gen['log'][] = 'správce změnil počet rozdílů z ' . (int)$p['diff_count'] . ' na ' . count($diffs);
        $gen['diffs'] = $diffs;
        Db::tx(function () use ($id, $diffs, $gen) {
            Db::run('DELETE FROM attempts WHERE puzzle_id=?', [$id]);
            Db::run('UPDATE puzzles SET diff_count=?, diffs_json=?, gen_json=? WHERE id=?',
                [count($diffs), json_encode($diffs), json_encode($gen, JSON_UNESCAPED_UNICODE), $id]);
        });
    }

    public static function delete(array $u, int $id): void
    {
        $p = Db::row('SELECT id, created_by FROM puzzles WHERE id=?', [$id]);
        if (!$p) {
            return;
        }
        if (!$u['is_admin'] && (int)$p['created_by'] !== $u['id']) {
            throw new InvalidArgumentException('Obraz smí odstranit jen jeho objednatel nebo správce.');
        }
        Db::run('DELETE FROM puzzles WHERE id=?', [$id]);
        $dir = Maker::dir($id);
        foreach (glob($dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }

    /** Přehled všech obrazů pro správce (včetně rozpracovaných a nepovedených). */
    public static function adminList(): array
    {
        return array_map(fn($p) => [
            'id' => (int)$p['id'], 'title' => $p['title'], 'status' => $p['status'], 'creator' => $p['creator'],
            'created_at' => (int)$p['created_at'], 'count' => (int)$p['diff_count'], 'want' => (int)$p['want_count'],
            'calls' => (int)$p['api_calls'], 'error' => $p['error'],
            'log' => json_decode($p['gen_json'], true)['log'] ?? [],
        ], Db::all('SELECT p.*, u.name AS creator FROM puzzles p LEFT JOIN users u ON u.id=p.created_by ORDER BY p.id DESC LIMIT 200'));
    }
}
