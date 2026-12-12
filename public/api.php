<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

/**
 * Jediný vstup API: /api.php?a=akce. Čtení GET, změny POST s JSON tělem.
 * Změny vyžadují hlavičku X-RZ (spolu s cookie SameSite=Lax chrání před podvrženými požadavky).
 */
Http::run(function () {
    $a = (string)($_GET['a'] ?? '');
    $in = Http::input();
    $post = Http::isPost();
    $int = fn(string $k) => (int)($in[$k] ?? $_GET[$k] ?? 0);

    $readOnly = ['boot', 'puzzles', 'puzzle', 'overall', 'state', 'gen_mine', 'users', 'settings', 'key_status', 'admin_puzzles'];
    if (in_array($a, $readOnly, true) === $post) {
        Http::fail(405, 'method', 'Nesprávný způsob volání.');
    }
    if ($post && ($_SERVER['HTTP_X_RZ'] ?? '') !== '1') {
        Http::fail(403, 'csrf', 'Požadavek odmítnut.');
    }

    $boot = function (): array {
        $u = Auth::user();
        return [
            'setup' => Auth::needsSetup(),
            'user' => $u,
            'cfg' => $u ? Settings::client() : null,
            'opts' => $u ? Maker::options() : null,
            'has_key' => $u ? Gemini::keyStatus()['set'] : null,
        ];
    };

    // ---- bez přihlášení
    switch ($a) {
        case 'boot':
            return $boot();
        case 'setup':
            Auth::setup((string)($in['name'] ?? ''), (string)($in['password'] ?? ''));
            return $boot();
        case 'login':
            Auth::login((string)($in['name'] ?? ''), (string)($in['password'] ?? ''));
            return $boot();
        case 'logout':
            Auth::logout();
            return ['ok' => true];
    }

    $u = Auth::need();

    // ---- hráč
    switch ($a) {
        case 'puzzles':
            return ['puzzles' => Puzzle::list($u), 'made_today' => Maker::madeToday($u['id'])];
        case 'puzzle':
            return Puzzle::detail($u, $int('id'));
        case 'overall':
            return Puzzle::overall();
        case 'puzzle_delete':
            Puzzle::delete($u, $int('id'));
            return ['ok' => true];

        case 'start':
            return Play::start($u, $int('puzzle'));
        case 'state':
            return Play::state($u, $int('attempt'));
        case 'resume':
            return Play::setRunning($u, $int('attempt'), true);
        case 'pause':
            return Play::setRunning($u, $int('attempt'), false);
        case 'tap':
            return Play::tap($u, $int('attempt'), (float)($in['x'] ?? -1), (float)($in['y'] ?? -1));
        case 'hint':
            return Play::hint($u, $int('attempt'));
        case 'giveup':
            return Play::giveUp($u, $int('attempt'));

        case 'gen_mine':
            return ['jobs' => Maker::mine($u), 'made_today' => Maker::madeToday($u['id'])];
        case 'gen_create':
            return ['id' => Maker::create($u, $in)];
        case 'gen_prompts':
            Maker::mayOrder($u);
            return Maker::prompts($in);
        case 'gen_import':
            return Maker::import($u, $in);
        case 'gen_step':
            return Maker::step($u, $int('id'));

        case 'password':
            Auth::changeOwnPassword($u, (string)($in['old'] ?? ''), (string)($in['new'] ?? ''));
            return ['ok' => true];
    }

    Auth::needAdmin();

    // ---- správce
    switch ($a) {
        case 'users':
            return ['users' => Auth::listUsers()];
        case 'user_add':
            Auth::addUser((string)($in['name'] ?? ''), (string)($in['password'] ?? ''), !empty($in['is_admin']));
            return ['users' => Auth::listUsers()];
        case 'user_update':
            Auth::updateUser($int('id'), $in);
            return ['users' => Auth::listUsers()];
        case 'user_delete':
            Auth::deleteUser($int('id'));
            return ['users' => Auth::listUsers()];

        case 'settings':
            return ['settings' => Settings::forAdmin()];
        case 'settings_save':
            Settings::save((array)($in['values'] ?? []));
            return ['settings' => Settings::forAdmin(), 'cfg' => Settings::client()];

        case 'key_status':
            return Gemini::keyStatus() + ['model' => Settings::get('gemini_image_model')];
        case 'key_save':
            $k = trim((string)($in['key'] ?? ''));
            if (strlen($k) < 20 || strlen($k) > 200 || preg_match('/\s/', $k)) {
                throw new InvalidArgumentException('Tohle nevypadá jako API klíč.');
            }
            Secrets::set('gemini_api_key', $k);
            return Gemini::keyStatus();
        case 'key_delete':
            Secrets::delete('gemini_api_key');
            return Gemini::keyStatus();
        case 'key_test':
            return Gemini::test();

        case 'puzzle_update':
            Puzzle::update($int('id'), $in);
            return Puzzle::detail($u, $int('id'));
        case 'admin_puzzles':
            return ['puzzles' => Puzzle::adminList()];
    }

    Http::fail(404, 'unknown', 'Neznámá akce.');
});
