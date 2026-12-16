<?php

declare(strict_types=1);

// Setul demo comun al temelor „mai-multe” (Colecția, Metropola, Cartier, Galeria): aceeași firmă („Demo Turism SRL”, din EasyCheck-ul
// demo), aceleași șase proprietăți în trei orașe (Brașov, București, Sibiu, câte două), aceleași nume, descrieri, prețuri și nopți
// ocupate; doar fotografiile diferă de la o temă la alta (teste/e2e/poze-demo/<tema>-*.webp|jpg). Îl folosește
// teste/e2e/capturi_teme_mai_multe.php (capturile, captura.webp și copiile statice pentru cazo.ro).

use Cazo\EasyCheck\Poze;
use Cazo\EasyCheck\RaspunsEc;
use Cazo\Nucleu\Aplicatie;
use Cazo\Nucleu\Cerere;

defined('CAZO') or exit;

final class DemoMaiMulte
{
    /**
     * Cele șase proprietăți. „litera” dă identificatorii (proprietate prop_<16 litere>, camere cam_<14 litere>01/02); „f” e factorul
     * prețurilor față de EasyCheck-ul demo; „poze” sunt fotografiile temei (oras1-3 întâi la prima proprietate din oraș, p1-p6 la rest);
     * „ocupat” e tiparul nopților ocupate din săptămâna curentă și următoarea (o = ocupat, x = liber, începând de luni).
     *
     * @var list<array<string,mixed>>
     */
    public const PROPRIETATI = [
        ['cheie' => 'Fals0001', 'litera' => 'a', 'nume' => 'Pensiunea Demo', 'oras' => 'Brașov', 'f' => 1.0, 'ocupat' => 'ooooxxoxxoooxx',
            'ro' => 'Pensiune cu camere duble și apartamente, la zece minute de centrul vechi, cu mic dejun la cerere.',
            'en' => 'A guesthouse with double rooms and apartments, ten minutes from the old town, with breakfast on request.',
            'poze' => ['oras1', 'p1', 'p2', 'p3', 'p5', 'p6']],
        ['cheie' => 'Fals0002', 'litera' => 'b', 'nume' => 'Vila Tâmpa', 'oras' => 'Brașov', 'f' => 1.2, 'ocupat' => 'xxooxxxxxxooxx',
            'ro' => 'Vilă cu patru camere, pe strada care urcă spre Tâmpa, cu terasă și parcare.',
            'en' => 'A villa with four rooms on the street that climbs towards Tâmpa, with a terrace and parking.',
            'poze' => ['p4', 'p1', 'p3', 'p6']],
        ['cheie' => 'Fals0003', 'litera' => 'c', 'nume' => 'Vila Mare', 'oras' => 'București', 'f' => 1.5, 'ocupat' => 'xxxxxxooxxxxxx',
            'ro' => 'Vilă interbelică lângă parcul Cișmigiu, cu șase camere și grădină interioară.',
            'en' => 'An interwar villa next to the Cișmigiu park, with six rooms and an inner garden.',
            'poze' => ['oras2', 'p1', 'p2', 'p3', 'p6']],
        ['cheie' => 'Fals0004', 'litera' => 'd', 'nume' => 'Rezidența Parc', 'oras' => 'București', 'f' => 1.1, 'ocupat' => 'ooxxxxxxxxooxo',
            'ro' => 'Clădire cu opt unități, la cinci minute de metrou, cu bucătărie în fiecare unitate.',
            'en' => 'A building with eight units, five minutes from the metro, with a kitchen in every unit.',
            'poze' => ['p2', 'p3', 'p5', 'p6']],
        ['cheie' => 'Fals0005', 'litera' => 'e', 'nume' => 'Pensiunea Cetate', 'oras' => 'Sibiu', 'f' => 0.9, 'ocupat' => 'xxxxooooxxxxxx',
            'ro' => 'Pensiune în orașul de jos, cu camere pe două niveluri, curte interioară și parcare.',
            'en' => 'A guesthouse in the lower town, with rooms on two floors, an inner courtyard and parking.',
            'poze' => ['oras3', 'p1', 'p2', 'p4', 'p6']],
        ['cheie' => 'Fals0006', 'litera' => 'f', 'nume' => 'Vila Turnului', 'oras' => 'Sibiu', 'f' => 1.3, 'ocupat' => 'xxooxxxxxxxxoo',
            'ro' => 'Vilă lângă Turnul Sfatului, cu trei camere la etaj și bucătărie comună.',
            'en' => 'A villa near the Council Tower, with three rooms upstairs and a shared kitchen.',
            'poze' => ['p5', 'p2', 'p3', 'p6']],
    ];

    /** Textele proprietății demo din EasyCheck-ul de test, înlocuite cu descrierea fiecărei proprietăți. */
    private const DESCRIERE_RO = 'Pensiune de probă la poalele Tâmpei, cu camere luminoase și mic dejun la cerere.';
    private const DESCRIERE_EN = 'A test guesthouse at the foot of Tâmpa, with bright rooms and breakfast on request.';

    public static function cheia(int $i): string
    {
        return 'ec_test_' . self::PROPRIETATI[$i]['cheie'] . '_abcdefghijklmnopqrstuvwxyzABCDEF';
    }

    public static function idProprietate(int $i): string
    {
        return $i === 0 ? MaiMulteChei::PROP_A : 'prop_' . str_repeat((string) self::PROPRIETATI[$i]['litera'], 16);
    }

    /** Fotografia demo a temei (JPEG sau WebP din poze-demo), ca JPEG: octeții și dimensiunile. @return array{0:string,1:int,2:int} */
    public static function fotografie(string $radacina, string $tema, string $nume): array
    {
        foreach (['jpg', 'webp'] as $ext) {
            $f = "$radacina/teste/e2e/poze-demo/$tema-$nume.$ext";
            if (!is_file($f)) {
                continue;
            }
            if ($ext === 'jpg') {
                $b = (string) file_get_contents($f);
                [$w, $h] = getimagesizefromstring($b);
                return [$b, $w, $h];
            }
            $i = imagecreatefromwebp($f);
            ob_start();
            imagejpeg($i, null, 88);
            return [(string) ob_get_clean(), imagesx($i), imagesy($i)];
        }
        throw new \RuntimeException("Lipsește fotografia demo: poze-demo/$tema-$nume");
    }

    /**
     * Site-ul demo comun, cu fotografiile temei, tema activă și oglinda EasyCheck gata.
     *
     * @return array{0:Aplicatie, 1:list<string>} aplicația și „scopul” fiecărei proprietăți (în ordinea din PROPRIETATI)
     */
    public static function aplicatie(Mediu $m, string $radacina, string $tema): array
    {
        foreach (self::PROPRIETATI as $i => $p) {
            $harta = ['Pensiunea Demo' => $p['nume'], 'Brașov' => $p['oras'], self::DESCRIERE_RO => $p['ro'], self::DESCRIERE_EN => $p['en']];
            if ($i > 0) {
                $c = (string) $p['litera'];
                $harta += [DemoPrezentare::DUBLA => 'cam_' . str_repeat($c, 14) . '01', DemoPrezentare::APARTAMENT => 'cam_' . str_repeat($c, 14) . '02',
                    MaiMulteChei::PROP_A => self::idProprietate($i)];
            }
            MaiMulteChei::$extra[(string) $p['cheie']] = $harta;
        }
        $app = MaiMulteChei::aplicatie($m, false, $ec, $posta, $t, false);
        // Prețurile diferă de la o proprietate la alta, după factor.
        $baza = $t->implicit;
        $t->implicit = static function (string $metoda, string $url, array $antete = [], ?string $corp = null) use ($baza): RaspunsEc {
            $r = $baza($metoda, $url, $antete, $corp);
            $prefix = explode('_', (string) preg_replace('~^Bearer ~', '', (string) ($antete['Authorization'] ?? '')))[2] ?? null;
            foreach (self::PROPRIETATI as $p) {
                if ($p['cheie'] === $prefix && $p['f'] !== 1.0) {
                    $nou = (string) preg_replace_callback('~"(pret|suma)":(\d+)~', static fn (array $x): string => '"' . $x[1] . '":' . (int) (round((int) $x[2] * $p['f'] / 1000) * 1000), $r->corp);
                    return new RaspunsEc($r->status, $r->antete, $nou);
                }
            }
            return $r;
        };
        $app->setari()->pune('site.publicat', true);
        $app->setari()->pune('plati.metode', 'cash');
        // Prima proprietate a fost sincronizată înainte de înlocuiri: se sincronizează din nou, cu descrierea demo.
        $app->ecSincronizare();
        $app->inProprietate('', static function () use ($app): void {
            $app->ecConectare()->sincronizeazaTot($app->ecSincronizare(), 30.0);
        });
        $scopuri = [''];
        foreach (self::PROPRIETATI as $i => $p) {
            if ($i === 0) {
                continue;
            }
            $app->ecChei()->leaga(self::cheia($i), null, true);
            $app->ecSincronizare();
            $scopuri[$i] = (string) $app->proprietati()->dupaId(self::idProprietate($i))['scop'];
            $app->inProprietate($scopuri[$i], static function () use ($app): void {
                $app->ecConectare()->sincronizeazaTot($app->ecSincronizare(), 30.0);
            });
        }
        foreach (self::PROPRIETATI as $i => $p) {
            self::poze($app, $radacina, $tema, $scopuri[$i], $i, $p['poze']);
            self::nopti($app, $scopuri[$i], (string) $p['ocupat']);
        }
        $app->ecOglinda()->schimbaContinutul();
        // Fotografia mare de pe prima pagină, la temele care o au ca setare (Colecția): ca o încarcă gazda în panou, la Aspect.
        if (str_contains((string) @file_get_contents("$radacina/teme/$tema/settings.schema.json"), 'poza_erou')) {
            $dir = $app->config()->calePublic() . '/_s/img';
            @mkdir($dir, 0755, true);
            [$b] = self::fotografie($radacina, $tema, 'erou');
            $nume = substr(hash('sha256', $b), 0, 24) . '.jpg';
            file_put_contents("$dir/$nume", $b);
            $app->baza()->insereaza('teme_setari', ['tema' => $tema, 'valori' => json_encode(['poza_erou' => "/_s/img/$nume"]), 'compozitie' => '{}', 'versiune' => 1]);
        }
        $app->setari()->pune('tema.activa', $tema);
        $app->setari()->pune('tema.versiune', (int) $app->setari()->get('tema.versiune', 0) + 1);
        $app->uitaTemaActiva();
        $app->ecOglinda()->schimbaContinutul();
        return [$app, $scopuri];
    }

    /** Fotografiile unei proprietăți (prima e poza principală), puse în oglinda ei și prelucrate. @param list<string> $nume */
    private static function poze(Aplicatie $app, string $radacina, string $tema, string $scop, int $n, array $nume): void
    {
        $poze = [];
        $lista = [];
        foreach ($nume as $k => $f) {
            [$octeti, $w, $h] = self::fotografie($radacina, $tema, $f);
            $url = "https://easycheck.ro/p/$n-$k.jpg";
            $poze[$url] = $octeti;
            $lista[] = ['url' => $url, 'sha256' => hash('sha256', $octeti), 'latime' => $w, 'inaltime' => $h, 'pozitie' => $k + 1];
        }
        $lista = DemoPrezentare::poze($lista);
        $app->inProprietate($scop, static function () use ($app, $lista, $poze, $scop): void {
            foreach (['proprietate', 'camere'] as $resursa) {
                $c = $app->ecOglinda()->corp($resursa);
                if ($resursa === 'proprietate') {
                    $c['poze'] = $lista;
                } else {
                    foreach ($c['camere'] as &$x) {
                        $x['poze'] = $lista;
                    }
                    unset($x);
                }
                $app->baza()->executa('UPDATE {ec_resurse} SET corp = ? WHERE resursa = ? AND proprietate = ?', [json_encode($c, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $resursa, $scop]);
            }
            $pz = new Poze($app->baza(), $app->ceas(), $app->privat(), $app->config()->calePublic(), ['easycheck.ro'], false, static fn (string $url): string => $poze[$url] ?? '');
            $pz->dinOglinda($app->ecOglinda()->corp('proprietate'), $app->ecOglinda()->corp('camere'));
            $pz->prelucreaza(40);
        });
    }

    /** Nopțile ocupate ale ambelor camere (aceleași zile), după tipar, începând de luni din săptămâna curentă. */
    private static function nopti(Aplicatie $app, string $scop, string $tipar): void
    {
        $app->inProprietate($scop, static function () use ($app, $tipar): void {
            $azi = strtotime($app->azi() . ' 00:00:00 UTC');
            $luni = $azi - ((int) gmdate('N', $azi) - 1) * 86400;
            foreach ($app->modelVedere('ro')->camere() as $cam) {
                foreach (str_split($tipar) as $k => $c) {
                    if ($c === 'o') {
                        $app->baza()->executa('UPDATE {nopti} SET libere = 0 WHERE camera = ? AND zi = ?', [$cam['id'], gmdate('Y-m-d', $luni + $k * 86400)]);
                    }
                }
            }
        });
    }

    /**
     * Ca într-o cerere nouă: modelul temelor nu rămâne de la pagina de dinainte (lista site-ului îi pune numele firmei, iar pagina
     * unei proprietăți trebuie să aibă numele proprietății). În producție fiecare cerere pornește de la zero.
     */
    public static function cerereNoua(Aplicatie $app): void
    {
        $i = new \ReflectionProperty($app, 'instante');
        $v = $i->getValue($app);
        foreach (array_keys($v) as $k) {
            if (str_contains((string) $k, 'modelVedere')) {
                unset($v[$k]);
            }
        }
        $i->setValue($app, $v);
    }

    /** Paginile fotografiate (nume => adresă), în limba dată. @param list<string> $scopuri */
    public static function cai(Aplicatie $app, array $scopuri, string $limba = 'ro'): array
    {
        $q = static fn (int $de, int $nopti): string => http_build_query(['sosire' => zi_peste($de), 'plecare' => zi_peste($de + $nopti), 'adulti' => 2, 'copii' => 0]);
        $p1 = $app->proprietati()->dupaId(self::idProprietate(0));
        $cale = [
            'acasa' => '/',
            'acasa-perioada' => '/?' . $q(6, 3),
            'oras' => '/brasov',
            'proprietate' => '/brasov/' . $p1['slug'],
            'camera' => $app->inProprietate($scopuri[0], static fn () => $app->modelVedere('ro')->camere()[0]['url']),
            'cautare' => '/disponibil?' . $q(20, 3) . '&oras=brasov',
        ];
        return $limba === 'en' ? array_map(static fn (string $c): string => '/en' . $c, $cale) : $cale;
    }

    /** Fișierele unei pagini (foi de stil, scripturi, fonturi, poze) din aplicație, copiate în $site sub aceleași adrese. @param array<string,bool> $luate */
    public static function fisiere(Aplicatie $app, string $html, string $site, array &$luate): void
    {
        preg_match_all('~(?:href|src|data-[a-z-]+)="(/(?:_[a-z]+|media)/[^"?#]+)~', $html, $a);
        preg_match_all('~srcset="([^"]+)"~', $html, $s);
        $adrese = $a[1];
        foreach ($s[1] as $set) {
            foreach (explode(',', $set) as $x) {
                $u = strtok(trim($x), ' ');
                if (is_string($u) && preg_match('~^/(?:_[a-z]+|media)/~', $u)) {
                    $adrese[] = $u;
                }
            }
        }
        while ($adrese !== []) {
            $u = (string) array_pop($adrese);
            if (isset($luate[$u])) {
                continue;
            }
            $luate[$u] = true;
            $corp = @file_get_contents($app->config()->calePublic() . $u);
            if (!is_string($corp)) {
                $r = $app->trateaza(Cerere::creeaza('GET', $u));
                $corp = $r->status === 200 ? $r->corp : false;
            }
            if (!is_string($corp)) {
                continue;
            }
            $dest = $site . $u;
            if (!is_dir(dirname($dest))) {
                mkdir(dirname($dest), 0755, true);
            }
            file_put_contents($dest, $corp);
            if (str_ends_with($u, '.css')) {
                preg_match_all('~url\(\s*["\']?([^"\')]+)~', $corp, $f);
                foreach ($f[1] as $x) {
                    if (str_starts_with($x, 'data:') || preg_match('~^[a-z]+://~', $x)) {
                        continue;
                    }
                    $x = (string) strtok($x, '?#');
                    $adrese[] = str_starts_with($x, '/') ? $x : dirname($u) . '/' . $x;
                }
            }
        }
    }

    /**
     * Copia statică navigabilă a site-ului în $dest (ca wget din capturi_teme.php --oglinda): pagina de început, paginile de oraș și de
     * proprietate (și camerele), în ambele limbi, cu legăturile făcute relative; ce nu se copiază (căutări, formulare, panou) primește
     * adresa http://127.0.0.1:1/..., pe care construieste.php o duce la începutul demo-ului. Întoarce numărul de pagini HTML.
     */
    public static function oglinda(Aplicatie $app, string $dest): int
    {
        @mkdir($dest, 0775, true);
        $gazda = 'http://127.0.0.1:1';
        $baza = rtrim($app->config()->origine(), '/');
        $o = new Oaspete($app);
        $pagini = [];
        $coada = ['/', '/en/'];
        $vazute = [];
        $luate = [];
        $nepagina = '~^/(?:admin|instalare|api|cron|media|_[a-z]+|disponibil|rezervare|comanda|plata|sitemap|robots)~';
        while ($coada !== []) {
            $c = (string) array_shift($coada);
            if (isset($vazute[$c])) {
                continue;
            }
            $vazute[$c] = true;
            self::cerereNoua($app);
            $r = $o->get($c);
            if ($r->status !== 200 || !str_contains((string) $r->valoareAntet('Content-Type'), 'text/html')) {
                continue;
            }
            $html = $r->corp;
            $pagini[$c] = $html;
            self::fisiere($app, $html, $dest, $luate);
            preg_match_all('~href="((?:' . preg_quote($baza, '~') . ')?/[^"?#]*)"~', $html, $h);
            foreach ($h[1] as $href) {
                $href = html_entity_decode((string) preg_replace('~^' . preg_quote($baza, '~') . '~', '', $href), ENT_QUOTES | ENT_HTML5);
                if (preg_match($nepagina, $href) !== 1 && !isset($vazute[$href])) {
                    $coada[] = $href;
                }
            }
        }
        $fisier = static function (string $c): string {
            $c = '/' . trim($c, '/');
            return $c === '/' ? 'index.html' : (str_ends_with($c, '/en') ? 'en/index.html' : ltrim($c, '/') . '.html');
        };
        $fisiere = [];
        foreach ($pagini as $c => $_) {
            $fisiere[rtrim((string) $c, '/') === '' ? '/' : rtrim((string) $c, '/')] = $fisier((string) $c);
        }
        foreach ($pagini as $c => $html) {
            $aici = $fisier((string) $c);
            $adanc = substr_count($aici, '/');
            $rel = static fn (string $t): string => str_repeat('../', $adanc) . $t;
            $leaga = static function (string $url) use ($baza, $gazda, $fisiere, $rel): string {
                $u = html_entity_decode($url, ENT_QUOTES | ENT_HTML5);
                if ($baza !== '' && str_starts_with($u, $baza)) {
                    $u = substr($u, strlen($baza)) ?: '/';
                }
                if ($u === '' || $u[0] !== '/' || str_starts_with($u, '//')) {
                    return $url;
                }
                [$cale, $rest] = array_pad(explode('#', $u, 2), 2, null);
                $ancora = $rest !== null ? '#' . $rest : '';
                if (preg_match('~^/(?:media|_[a-z]+)/~', $cale) === 1) {
                    return $rel(ltrim($cale, '/')) . $ancora;
                }
                $k = rtrim($cale, '/') === '' ? '/' : rtrim($cale, '/');
                if (!str_contains($cale, '?') && isset($fisiere[$k])) {
                    return $rel($fisiere[$k]) . $ancora;
                }
                return $gazda . $u;
            };
            $html = (string) preg_replace_callback('~\b(href|src|action|poster|content|data-[a-z-]+)="([^"]*)"~', static function (array $m) use ($leaga, $baza): string {
                if ($m[1] === 'content' && !str_starts_with($m[2], $baza . '/') && $m[2] !== $baza && ($m[2] === '' || $m[2][0] !== '/')) {
                    return $m[0];
                }
                return $m[1] . '="' . $leaga($m[2]) . '"';
            }, $html);
            $html = (string) preg_replace_callback('~\bsrcset="([^"]*)"~', static function (array $m) use ($leaga): string {
                $parti = array_map(static function (string $p) use ($leaga): string {
                    $p = trim($p);
                    $sp = strpos($p, ' ');
                    return $sp === false ? $leaga($p) : $leaga(substr($p, 0, $sp)) . substr($p, $sp);
                }, explode(',', $m[1]));
                return 'srcset="' . implode(', ', $parti) . '"';
            }, $html);
            // Adresele absolute rămase ale site-ului (canonical, og:url) se duc la gazda de înlocuit de construieste.php.
            $html = str_replace($baza . '/', $gazda . '/', $html);
            $d = $dest . '/' . $aici;
            @mkdir(dirname($d), 0775, true);
            file_put_contents($d, $html);
        }
        return count($pagini);
    }
}
