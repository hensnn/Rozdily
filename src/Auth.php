<?php
declare(strict_types=1);

/**
 * Účty a přihlášení. Účty zakládá správce; první návštěvník si založí účet správce.
 * Přihlášení drží dlouhodobá cookie (prohlížeč si navíc heslo zapamatuje sám).
 */
final class Auth
{
    private const COOKIE = 'rz_s';
    private const DAYS = 400;
    private const MIN_PASS = 10;   // platí pro nová a měněná hesla; stejné číslo je v app.js (MIN_PASS)
    private static ?array $user = null;

    public static function needsSetup(): bool
    {
        return (int)Db::val('SELECT COUNT(*) FROM users') === 0;
    }

    public static function user(): ?array
    {
        if (self::$user !== null) {
            return self::$user;
        }
        $t = (string)($_COOKIE[self::COOKIE] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $t)) {
            return null;
        }
        $h = hash('sha256', $t);
        $u = Db::row('SELECT u.id, u.name, u.is_admin, s.last_seen FROM sessions s JOIN users u ON u.id=s.user_id
                      WHERE s.token_hash=? AND u.disabled=0', [$h]);
        if (!$u) {
            return null;
        }
        if (time() - (int)$u['last_seen'] > 3600) {
            Db::run('UPDATE sessions SET last_seen=? WHERE token_hash=?', [time(), $h]);
        }
        return self::$user = ['id' => (int)$u['id'], 'name' => (string)$u['name'], 'is_admin' => (bool)$u['is_admin']];
    }

    public static function need(): array
    {
        $u = self::user();
        if (!$u) {
            Http::fail(401, 'login', 'Přihlaste se, prosím.');
        }
        return $u;
    }

    public static function needAdmin(): array
    {
        $u = self::need();
        if (!$u['is_admin']) {
            Http::fail(403, 'forbidden', 'Tohle smí jen správce.');
        }
        return $u;
    }

    public static function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    private static function cookie(string $value, int $expires): void
    {
        setcookie(self::COOKIE, $value, [
            'expires' => $expires, 'path' => '/', 'httponly' => true,
            'samesite' => 'Lax', 'secure' => self::isHttps(),
        ]);
    }

    private static function open(int $userId): void
    {
        $t = bin2hex(random_bytes(32));
        Db::run('INSERT INTO sessions(token_hash,user_id,created_at,last_seen) VALUES(?,?,?,?)', [hash('sha256', $t), $userId, time(), time()]);
        Db::run('DELETE FROM sessions WHERE last_seen < ?', [time() - self::DAYS * 86400]);
        self::cookie($t, time() + self::DAYS * 86400);
        self::$user = null;
        $_COOKIE[self::COOKIE] = $t;
    }

    public static function cleanName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if (mb_strlen($name) < 1 || mb_strlen($name) > 24 || preg_match('/[<>\x00-\x1f]/u', $name)) {
            throw new InvalidArgumentException('Jméno musí mít 1 až 24 znaků.');
        }
        return $name;
    }

    private static function checkPass(string $p): void
    {
        if (mb_strlen($p) < self::MIN_PASS || strlen($p) > 200) {
            throw new InvalidArgumentException('Heslo musí mít aspoň ' . self::MIN_PASS . ' znaků.');
        }
    }

    public static function setup(string $name, string $pass): void
    {
        $name = self::cleanName($name);
        self::checkPass($pass);
        $id = Db::tx(function () use ($name, $pass) {
            if (!self::needsSetup()) {
                throw new InvalidArgumentException('Správce už existuje. Přihlaste se.');
            }
            Db::run('INSERT INTO users(name,pass_hash,is_admin,created_at) VALUES(?,?,1,?)', [$name, password_hash($pass, PASSWORD_DEFAULT), time()]);
            return Db::lastId();
        });
        self::open($id);
    }

    private static function clientIp(): string
    {
        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $xff = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        $private = $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        if ($xff !== '' && $private) {
            $parts = array_map('trim', explode(',', $xff));
            $c = (string)end($parts);
            if (filter_var($c, FILTER_VALIDATE_IP)) {
                $ip = $c;
            }
        }
        return $ip;
    }

    private static function tooMany(string $k, int $max): bool
    {
        return (int)Db::val('SELECT COUNT(*) FROM fails WHERE k=? AND ts>?', [$k, time() - 900]) >= $max;
    }

    public static function login(string $name, string $pass): void
    {
        $name = trim($name);
        $kIp = 'ip:' . self::clientIp();
        $kU = 'u:' . mb_strtolower($name);
        if (self::tooMany($kU, 8) || self::tooMany($kIp, 40)) {
            throw new InvalidArgumentException('Příliš mnoho pokusů. Zkuste to za čtvrt hodiny.');
        }
        $u = Db::row('SELECT id, pass_hash, disabled FROM users WHERE name=?', [$name]);
        if (!$u || $u['disabled'] || !password_verify($pass, (string)$u['pass_hash'])) {
            Db::run('INSERT INTO fails(k,ts) VALUES(?,?),(?,?)', [$kU, time(), $kIp, time()]);
            Db::run('DELETE FROM fails WHERE ts<?', [time() - 3600]);
            usleep(700000);
            throw new InvalidArgumentException('Jméno nebo heslo nesouhlasí.');
        }
        Db::run('DELETE FROM fails WHERE k=?', [$kU]);
        self::open((int)$u['id']);
    }

    public static function logout(): void
    {
        $t = (string)($_COOKIE[self::COOKIE] ?? '');
        if ($t !== '') {
            Db::run('DELETE FROM sessions WHERE token_hash=?', [hash('sha256', $t)]);
        }
        self::cookie('', time() - 3600);
        self::$user = null;
    }

    public static function changeOwnPassword(array $u, string $old, string $new): void
    {
        self::checkPass($new);
        $h = (string)Db::val('SELECT pass_hash FROM users WHERE id=?', [$u['id']]);
        if (!password_verify($old, $h)) {
            usleep(700000);
            throw new InvalidArgumentException('Stávající heslo nesouhlasí.');
        }
        Db::run('UPDATE users SET pass_hash=? WHERE id=?', [password_hash($new, PASSWORD_DEFAULT), $u['id']]);
    }

    /* ------------------------------------------------------------------ správa účtů (jen správce) */

    public static function listUsers(): array
    {
        $rows = Db::all('SELECT u.id, u.name, u.is_admin, u.disabled, u.created_at,
                           (SELECT COUNT(*) FROM attempts a WHERE a.user_id=u.id AND a.status!=\'active\') AS games,
                           (SELECT MAX(last_seen) FROM sessions s WHERE s.user_id=u.id) AS last_seen
                         FROM users u ORDER BY u.name COLLATE NOCASE');
        return array_map(fn($r) => [
            'id' => (int)$r['id'], 'name' => $r['name'], 'is_admin' => (bool)$r['is_admin'], 'disabled' => (bool)$r['disabled'],
            'games' => (int)$r['games'], 'last_seen' => $r['last_seen'] !== null ? (int)$r['last_seen'] : null,
        ], $rows);
    }

    public static function addUser(string $name, string $pass, bool $admin): void
    {
        $name = self::cleanName($name);
        self::checkPass($pass);
        if (Db::val('SELECT 1 FROM users WHERE name=?', [$name])) {
            throw new InvalidArgumentException('Hráč s tímto jménem už existuje.');
        }
        Db::run('INSERT INTO users(name,pass_hash,is_admin,created_at) VALUES(?,?,?,?)', [$name, password_hash($pass, PASSWORD_DEFAULT), $admin ? 1 : 0, time()]);
    }

    private static function lastAdminGuard(int $id): void
    {
        $others = (int)Db::val('SELECT COUNT(*) FROM users WHERE is_admin=1 AND disabled=0 AND id!=?', [$id]);
        if ($others === 0) {
            throw new InvalidArgumentException('Musí zůstat aspoň jeden činný správce.');
        }
    }

    public static function updateUser(int $id, array $in): void
    {
        $u = Db::row('SELECT * FROM users WHERE id=?', [$id]);
        if (!$u) {
            throw new InvalidArgumentException('Hráč nenalezen.');
        }
        if (isset($in['password']) && $in['password'] !== '') {
            self::checkPass((string)$in['password']);
            Db::run('UPDATE users SET pass_hash=? WHERE id=?', [password_hash((string)$in['password'], PASSWORD_DEFAULT), $id]);
            Db::run('DELETE FROM sessions WHERE user_id=?', [$id]);
            Db::run('DELETE FROM fails WHERE k=?', ['u:' . mb_strtolower((string)$u['name'])]);
        }
        if (isset($in['name']) && trim((string)$in['name']) !== $u['name']) {
            $n = self::cleanName((string)$in['name']);
            if (Db::val('SELECT 1 FROM users WHERE name=? AND id!=?', [$n, $id])) {
                throw new InvalidArgumentException('Hráč s tímto jménem už existuje.');
            }
            Db::run('UPDATE users SET name=? WHERE id=?', [$n, $id]);
        }
        if (array_key_exists('is_admin', $in)) {
            if (!$in['is_admin']) {
                self::lastAdminGuard($id);
            }
            Db::run('UPDATE users SET is_admin=? WHERE id=?', [$in['is_admin'] ? 1 : 0, $id]);
        }
        if (array_key_exists('disabled', $in)) {
            if ($in['disabled']) {
                self::lastAdminGuard($id);
                Db::run('DELETE FROM sessions WHERE user_id=?', [$id]);
            }
            Db::run('UPDATE users SET disabled=? WHERE id=?', [$in['disabled'] ? 1 : 0, $id]);
        }
    }

    /** Smazání hráče včetně jeho výsledků (obrazy, které vytvořil, zůstanou). */
    public static function deleteUser(int $id): void
    {
        self::lastAdminGuard($id);
        Db::run('DELETE FROM users WHERE id=?', [$id]);
    }
}
