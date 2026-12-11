<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

/**
 * Obrázky jen pro přihlášené: /img.php?p=ID&s=t (náhled) | a | b (dvojice obrazů).
 * Velké obrazy dostane hráč až ve chvíli, kdy má u obrazu založenou hru.
 */
$u = Auth::user();
$id = (int)($_GET['p'] ?? 0);
$s = (string)($_GET['s'] ?? '');
if (!$u || !in_array($s, ['a', 'b', 't'], true)
    || !Db::val("SELECT 1 FROM puzzles WHERE id=? AND status='ready'", [$id])
    || ($s !== 't' && !Db::val('SELECT 1 FROM attempts WHERE puzzle_id=? AND user_id=?', [$id, $u['id']]))) {
    http_response_code(404);
    exit;
}
$f = Maker::dir($id) . "/$s.jpg";
if (!is_file($f)) {
    http_response_code(404);
    exit;
}
header('Content-Type: image/jpeg');
header('Content-Length: ' . filesize($f));
header('Cache-Control: private, max-age=31536000, immutable');
readfile($f);
