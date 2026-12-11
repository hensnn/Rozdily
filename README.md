# Bystrozrak – najdi rozdíly

Webová hra „najdi rozdíly“ pro rodinu a přátele, laděná pro dotykový displej. Obrazy maluje umělá inteligence (Gemini)
a sama v nich ukryje rozdíly, takže řešení nezná ani ten, kdo obraz objednal, a může soutěžit s ostatními.

- **Hra:** dva obrazy vedle sebe, ťuknutí na kterýkoli z nich. Stopky, počet nalezených, plané poplachy, nápověda, pauza se zakrytím obrazů, kapitulace.
- **Účty:** jméno a heslo, účty zakládá správce. Přihlášení drží dlouhodobě a prohlížeč si heslo zapamatuje.
- **Žebříčky:** u každého obrazu pořadí podle výsledného času (čistý čas + tresty), k tomu Síň slávy s medailemi.
- **Tvorba obrazů:** námět (i vlastní text), provedení (barevné i černobílé), počet rozdílů 3–12, obtížnost.
- **Nastavení:** tresty, limit, nápovědy, tolerance dotyku, pravidla žebříčku a další se mění ve Správě → Pravidla.

PHP 8.2+ (php-fpm) + SQLite + GD, vanilla JavaScript. Žádný framework, žádný build, žádné CDN, žádné závislosti.

## Jak vznikají rozdíly

1. Gemini namaluje jeden obraz 1024 × 1024.
2. Obraz se rozdělí na mřížku 4 × 4. Pro každý rozdíl se vybere jedno pole a model dostane jeho výřez s pokynem
   udělat právě jednu změnu (přebarvit, odebrat, přidat, zaměnit, změnit tvar).
3. Aplikace porovná původní a upravený výřez a zpět do obrazu vlepí **jen místa, která se opravdu změnila**.
   Zbytek obrazu zůstane shodný a aplikace přesně ví, kde rozdíl leží.
4. Když model nic nezmění nebo překreslí celý výřez, pokus se zahodí a zkusí se znovu, případně jiné pole.

Tvorba běží po krocích, které pohání prohlížeč objednatele (jeden krok = jedno volání Gemini), takže není potřeba
žádný démon ani cron. Jeden obraz s deseti rozdíly znamená zhruba 11–15 volání obrázkového modelu.

Polohy rozdílů zůstávají na serveru; do prohlížeče se dostanou až po nalezení nebo po skončení hry.

## Tvorba bokem (export zadání, import obrazů)

Obrazy nemusí vznikat přes API. Na stránce **Nový obraz → Dodám obrazy sám**:

1. **Zobrazit zadání pro malíře** vypíše dvě zadání ke zkopírování: první pro vytvoření obrazu, druhé pro jeho úpravu
   (posílá se spolu s prvním obrazem jako přílohou). Dají se vložit do libovolného nástroje na obrázky.
2. Oba výsledné obrazy se nahrají zpět. Aplikace je porovná, najde rozdíly (nejvýše 12 největších, aspoň 3)
   a do druhého obrazu převezme jen je; zbytek zůstane shodný s prvním. API klíč k tomu není potřeba.
3. Nahraje-li se jen první obraz, rozdíly do něj ukryje malíř přes API jako u běžné objednávky.

Kdo dodá oba obrazy, viděl je předem. Když se obrazy liší skoro všude (model překreslil celý obraz),
import je odmítne a úpravu je potřeba vygenerovat znovu.

## Struktura

```
public/            webroot: index.html, api.php (jediný vstup API), img.php (obrazy jen pro přihlášené), assets/
src/               třídy (autoload podle názvu souboru)
  Auth  Settings  Secrets  Gemini  Img  Maker (tvorba obrazu)  Puzzle (galerie, žebříčky)  Play (průběh hry)  Db  Http
data/              SQLite, obrazy, šifrovaný API klíč – mimo web, není v Gitu
deploy/install.sh  instalace a aktualizace na serveru s Caddy
tests/             run.php (integrační zkouška), fake_gemini.php (náhražka Gemini)
```

Nové nastavení stačí přidat do `Settings::defs()`; stránka Správa → Pravidla se vykreslí sama.
Změna schématu databáze = nová verze v `Db::migrate()`.

## Místní vývoj a zkoušky

```bash
php -d extension=gd -S 127.0.0.1:8091 tests/fake_gemini.php     # náhražka Gemini (bez klíče a bez útraty)
php -d extension=gd -S 127.0.0.1:8090 -t public                 # aplikace
```

Do `config.php` (vzor `config.example.php`) dejte `'gemini_base_url' => 'http://127.0.0.1:8091'`.
Potřebná rozšíření PHP: `curl, gd, mbstring, openssl, pdo_sqlite`.

```bash
php -d extension=gd tests/run.php --url=http://127.0.0.1:8090   # proti ČISTÉ instalaci (smazaná složka data/)
```

Zkouška projde celý život aplikace (účty, klíč, tvorbu obrazu, hru, žebříčky) a ověří i to, že se oba obrazy
liší jen v zapsaných místech.

## Nasazení (Debian + Caddy, HTTPS přes reverzní proxy)

V konzoli serveru jako root:

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/hensnn/Rozdily/main/deploy/install.sh)
```

Skript doinstaluje PHP rozšíření, naklonuje repozitář do `/var/www/rozdily`, přidá do Caddyfile vlastní blok
(výchozí port 88, se zálohou a kontrolou) a ověří, že aplikace odpovídá. **Stejný příkaz slouží k aktualizaci.**

Potom:

1. Otevřít aplikaci a hned založit účet správce.
2. Správa → Gemini: vložit API klíč, stisknout **Otestovat klíč** a případně vybrat nabídnutý model pro obrázky.
3. Správa → Hráči: přijmout další členy.
4. V reverzní proxy nasměrovat doménu na `http://IP-serveru:88` se zapnutým HTTPS.

Záloha = celá složka `data/`. API klíč je v ní uložen zašifrovaně (`data/secrets/`), klíč k němu leží vedle;
chrání tedy před náhodným přečtením, ne před tím, kdo získá celý disk.

## Neověřeno

Tvorba obrazů je vyzkoušena proti náhražce, ne proti živému Gemini. Na živém modelu může být potřeba doladit
název modelu (Správa → Gemini → Otestovat klíč) a citlivost porovnání (Správa → Pravidla → Tvorba obrazů).
Záznam každé tvorby je ve Správě → Obrazy.
