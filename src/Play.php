<?php
declare(strict_types=1);

/**
 * Průběh hry. Čas i zásahy počítá server; polohy nenalezených rozdílů se do prohlížeče
 * nedostanou, dokud je hráč nenajde (nebo hru neukončí).
 */
final class Play
{
    private static function elapsed(array $a): int
    {
        return (int)$a['elapsed_ms'] + ($a['running_since'] !== null ? max(0, now_ms() - (int)$a['running_since']) : 0);
    }

    private static function load(int $uid, int $aid): array
    {
        $a = Db::row('SELECT * FROM attempts WHERE id=? AND user_id=?', [$aid, $uid]);
        if (!$a) {
            throw new InvalidArgumentException('Hra nenalezena.');
        }
        return $a;
    }

    /** Založí nový pokus (stopky zatím stojí), nebo vrátí rozehraný. */
    public static function start(array $u, int $pid): array
    {
        $p = Puzzle::ready($pid);
        $a = Db::tx(function () use ($u, $pid) {
            $a = Db::row("SELECT * FROM attempts WHERE puzzle_id=? AND user_id=? AND status='active'", [$pid, $u['id']]);
            if ($a) {
                return $a;
            }
            $no = (int)Db::val('SELECT COALESCE(MAX(attempt_no),0) FROM attempts WHERE puzzle_id=? AND user_id=?', [$pid, $u['id']]) + 1;
            Db::run("INSERT INTO attempts(puzzle_id,user_id,attempt_no,status,started_at) VALUES(?,?,?,'active',?)", [$pid, $u['id'], $no, now_ms()]);
            return Db::row('SELECT * FROM attempts WHERE id=?', [Db::lastId()]);
        });
        return self::view(self::checkLimit($a), $p);
    }

    public static function state(array $u, int $aid): array
    {
        $a = self::checkLimit(self::load($u['id'], $aid));
        return self::view($a, Puzzle::ready((int)$a['puzzle_id']));
    }

    public static function setRunning(array $u, int $aid, bool $run): array
    {
        $a = Db::tx(function () use ($u, $aid, $run) {
            $a = self::load($u['id'], $aid);
            if ($a['status'] !== 'active') {
                return $a;
            }
            if ($run && $a['running_since'] === null) {
                Db::run('UPDATE attempts SET running_since=? WHERE id=?', [now_ms(), $aid]);
            } elseif (!$run && $a['running_since'] !== null && Settings::get('allow_pause')) {
                Db::run('UPDATE attempts SET elapsed_ms=?, running_since=NULL WHERE id=?', [self::elapsed($a), $aid]);
            }
            return self::load($u['id'], $aid);
        });
        return self::view(self::checkLimit($a), Puzzle::ready((int)$a['puzzle_id']));
    }

    private static function finish(array $a, string $status, array $found): array
    {
        $el = self::elapsed($a);
        $limit = (int)Settings::get('time_limit_min') * 60000;
        if ($status === 'timeout') {
            $el = $limit;
        }
        $total = $status === 'done'
            ? $el + (int)$a['wrong'] * (int)Settings::get('wrong_penalty_s') * 1000 + (int)$a['hints'] * (int)Settings::get('hint_penalty_s') * 1000
            : null;
        Db::run('UPDATE attempts SET status=?, elapsed_ms=?, running_since=NULL, found_json=?, total_ms=?, finished_at=? WHERE id=?',
            [$status, $el, json_encode((object)$found), $total, now_ms(), $a['id']]);
        return Db::row('SELECT * FROM attempts WHERE id=?', [$a['id']]);
    }

    /** Vypršel-li časový limit, hru ukončí. */
    private static function checkLimit(array $a): array
    {
        $limit = (int)Settings::get('time_limit_min') * 60000;
        if ($a['status'] === 'active' && $limit > 0 && self::elapsed($a) >= $limit) {
            return Db::tx(fn() => self::finish($a, 'timeout', json_decode($a['found_json'], true) ?: []));
        }
        return $a;
    }

    /** Dotyk na obraz. $x, $y jsou podíly šířky a výšky (0–1). */
    public static function tap(array $u, int $aid, float $x, float $y): array
    {
        if (!($x >= 0 && $x <= 1 && $y >= 0 && $y <= 1)) {
            throw new InvalidArgumentException('Dotyk mimo obraz.');
        }
        $hit = null;
        $a = Db::tx(function () use ($u, $aid, $x, $y, &$hit) {
            $a = self::checkLimit(self::load($u['id'], $aid));
            if ($a['status'] !== 'active') {
                return $a;
            }
            if ($a['running_since'] === null) {
                throw new InvalidArgumentException('Hra je pozastavena.');
            }
            $p = Puzzle::ready((int)$a['puzzle_id']);
            $diffs = json_decode($p['diffs_json'], true);
            $found = json_decode($a['found_json'], true) ?: [];
            $tol = (int)Settings::get('tap_tolerance') / 100;
            $bestD = INF;
            foreach ($diffs as $i => $d) {
                if (isset($found[$i])) {
                    continue;
                }
                $cx = $d['x'] + $d['w'] / 2;
                $cy = $d['y'] + $d['h'] / 2;
                $hw = max($d['w'] / 2 + $tol, 0.04);
                $hh = max($d['h'] / 2 + $tol, 0.04);
                if (abs($x - $cx) <= $hw && abs($y - $cy) <= $hh) {
                    $dist = hypot($x - $cx, $y - $cy);
                    if ($dist < $bestD) {
                        $bestD = $dist;
                        $hit = $i;
                    }
                }
            }
            if ($hit === null) {
                Db::run('UPDATE attempts SET wrong=wrong+1 WHERE id=?', [$aid]);
                return self::load($u['id'], $aid);
            }
            $found[$hit] = 'tap';
            if (count($found) >= count($diffs)) {
                return self::finish($a, 'done', $found);
            }
            Db::run('UPDATE attempts SET found_json=? WHERE id=?', [json_encode((object)$found), $aid]);
            return self::load($u['id'], $aid);
        });
        return self::view($a, Puzzle::ready((int)$a['puzzle_id'])) + ['hit' => $hit !== null, 'hit_index' => $hit];
    }

    public static function hint(array $u, int $aid): array
    {
        $shown = null;
        $a = Db::tx(function () use ($u, $aid, &$shown) {
            $a = self::checkLimit(self::load($u['id'], $aid));
            if ($a['status'] !== 'active') {
                return $a;
            }
            if (!Settings::get('hint_enabled')) {
                throw new InvalidArgumentException('Nápověda je vypnutá.');
            }
            $max = (int)Settings::get('max_hints');
            if ($max > 0 && (int)$a['hints'] >= $max) {
                throw new InvalidArgumentException('Nápovědy pro tuto hru jsou vyčerpány.');
            }
            if ($a['running_since'] === null) {
                throw new InvalidArgumentException('Hra je pozastavena.');
            }
            $p = Puzzle::ready((int)$a['puzzle_id']);
            $diffs = json_decode($p['diffs_json'], true);
            $found = json_decode($a['found_json'], true) ?: [];
            $left = array_values(array_diff(array_keys($diffs), array_keys($found)));
            if (!$left) {
                return $a;
            }
            $shown = $left[random_int(0, count($left) - 1)];
            $found[$shown] = 'hint';
            Db::run('UPDATE attempts SET hints=hints+1, found_json=? WHERE id=?', [json_encode((object)$found), $aid]);
            $a = self::load($u['id'], $aid);
            return count($found) >= count($diffs) ? self::finish($a, 'done', $found) : $a;
        });
        return self::view($a, Puzzle::ready((int)$a['puzzle_id'])) + ['hit_index' => $shown];
    }

    public static function giveUp(array $u, int $aid): array
    {
        $a = Db::tx(function () use ($u, $aid) {
            $a = self::load($u['id'], $aid);
            if ($a['status'] !== 'active') {
                return $a;
            }
            if (!Settings::get('giveup_enabled')) {
                throw new InvalidArgumentException('Kapitulace není povolena.');
            }
            return self::finish($a, 'gaveup', json_decode($a['found_json'], true) ?: []);
        });
        return self::view($a, Puzzle::ready((int)$a['puzzle_id']));
    }

    /** Stav hry pro prohlížeč. */
    private static function view(array $a, array $p): array
    {
        $diffs = json_decode($p['diffs_json'], true);
        $found = json_decode($a['found_json'], true) ?: [];
        $f = [];
        $missed = [];
        foreach ($diffs as $i => $d) {
            if (isset($found[$i])) {
                $f[] = ['i' => $i, 'how' => $found[$i]] + $d;
            } elseif ($a['status'] !== 'active') {
                $missed[] = ['i' => $i] + $d;
            }
        }
        $out = [
            'attempt_id' => (int)$a['id'], 'puzzle_id' => (int)$a['puzzle_id'], 'attempt_no' => (int)$a['attempt_no'],
            'title' => $p['title'], 'v' => Puzzle::ver($p),
            'status' => $a['status'], 'running' => $a['status'] === 'active' && $a['running_since'] !== null,
            'fresh' => $a['status'] === 'active' && $a['running_since'] === null && (int)$a['elapsed_ms'] === 0 && !$found && !(int)$a['wrong'],
            'elapsed_ms' => self::elapsed($a), 'wrong' => (int)$a['wrong'], 'hints' => (int)$a['hints'],
            'total' => count($diffs), 'found' => $f, 'missed' => $missed,
            'total_ms' => $a['total_ms'] !== null ? (int)$a['total_ms'] : null,
        ];
        if ($a['status'] !== 'active') {
            $mode = (string)Settings::get('leaderboard_mode');
            $out['counts'] = $mode === 'best' || (int)$a['attempt_no'] === 1;
            $out['rank'] = null;
            foreach (Puzzle::detail(['id' => (int)$a['user_id'], 'is_admin' => false], (int)$a['puzzle_id'])['board'] as $r) {
                if ($r['user_id'] === (int)$a['user_id']) {
                    $out['rank'] = $r['rank'];
                    $out['board_total_ms'] = $r['total_ms'];
                }
            }
        }
        return $out;
    }
}
