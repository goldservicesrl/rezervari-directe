<?php

declare(strict_types=1);

namespace Cazo\Controlere;

use Cazo\Nucleu\Aplicatie;
use Cazo\Nucleu\Cerere;
use Cazo\Nucleu\Erori;
use Cazo\Nucleu\Raspuns;
use Cazo\Plati\EroareStripe;
use Cazo\Plati\TaxaOnline;
use Cazo\Securitate\Ip;

defined('CAZO') or exit;

/**
 * Plata taxei locale cerută de EasyCheck după fișa de check-in (15.12.2026, Plati\TaxaOnline):
 *
 *   GET /taxa/{jeton}              verifică jetonul la EasyCheck și trimite oaspetele (303) la pagina de plată Stripe a gazdei; când
 *                                  taxa e plătită, expirată sau indisponibilă, arată starea. Cererea de plată nu cere cont: jetonul
 *                                  semnat de EasyCheck e dovada, iar suma vine de la EasyCheck, nu din adresă.
 *   GET /taxa/{jeton}/intoarcere   întoarcerea din Checkout: citește sesiunea din Stripe (parametrul `s` doar ghidează), confirmă și
 *                                  raportează la EasyCheck, apoi arată „plătită”.
 * Pagina nu se indexează.
 */
final class Taxa
{
    /** Cererile pe minut de pe aceeași rețea (/24): un oaspete deschide linkul de câteva ori, un bot nu mai ciocănește (16.12.2026: 5, nu 20). */
    public const LIMITA_MINUT = 5;

    public static function deschide(Aplicatie $app, Cerere $c, array $p, string $limba): Raspuns
    {
        $jeton = (string) $p['jeton_taxa'];
        $t = $app->traducator($limba);
        if (!TaxaOnline::jetonValid($jeton)) {
            return Erori::pagina($t, 404, $app->url()->cale('/', $limba));
        }
        if (!$app->limitator()->incearca('taxa:ip:' . Ip::trunchiaza($c->ip), self::LIMITA_MINUT, 60)) {
            return Erori::pagina($t, 429, $app->url()->cale('/', $limba));
        }
        $taxa = $app->taxaOnline();
        if (!$taxa->disponibila()) {
            return self::pagina($app, $c, $limba, $jeton, 'indisponibila', []);
        }
        $v = $taxa->verifica($jeton);
        if ($v['stare'] === 'platita') {
            return self::pagina($app, $c, $limba, $jeton, 'platita', $v['date']);
        }
        if ($v['stare'] !== 'de_platit') {
            return self::pagina($app, $c, $limba, $jeton, $v['stare'] === 'eroare' ? 'eroare' : 'expirata', []);
        }
        // O plată deja făcută pe acest site, încă neraportată la EasyCheck: se arată „plătită”, nu a doua sesiune.
        $x = $taxa->rand($jeton);
        if ($x !== null && $x['stare'] === 'platita') {
            return self::pagina($app, $c, $limba, $jeton, 'platita', $v['date']);
        }
        try {
            $s = $taxa->sesiune($jeton, $v['date'], $limba, $app->url()->absolut('/taxa/' . $jeton . '/intoarcere', $limba) . '?s={CHECKOUT_SESSION_ID}',
                $app->url()->absolut('/taxa/' . $jeton, $limba));
        } catch (EroareStripe $e) {
            $app->jurnal()->avertisment('Sesiunea de plată a taxei locale', ['eroare' => mb_substr($e->getMessage(), 0, 200)]);
            return self::pagina($app, $c, $limba, $jeton, 'eroare', []);
        }
        if ($s['platita']) {
            // Sesiunea veche s-a plătit între timp: nu se deschide alta, plata se raportează la EasyCheck.
            $app->dupaRaspuns(static fn () => $app->taxaOnline()->sarcina());
            return self::pagina($app, $c, $limba, $jeton, 'platita', $v['date']);
        }
        if ($s['ocupat']) {
            return self::pagina($app, $c, $limba, $jeton, 'eroare', []);
        }
        return Raspuns::redirectare($s['url'], 303)->antet('Cache-Control', 'no-store');
    }

    public static function intoarcere(Aplicatie $app, Cerere $c, array $p, string $limba): Raspuns
    {
        $jeton = (string) $p['jeton_taxa'];
        if (!TaxaOnline::jetonValid($jeton)) {
            return Erori::pagina($app->traducator($limba), 404, $app->url()->cale('/', $limba));
        }
        if (!$app->limitator()->incearca('taxa:ip:' . Ip::trunchiaza($c->ip), self::LIMITA_MINUT, 60)) {
            return Erori::pagina($app->traducator($limba), 429, $app->url()->cale('/', $limba));
        }
        $s = (string) ($c->query['s'] ?? '');
        $r = $app->taxaOnline()->confirma($jeton, $s !== '' ? $s : null);
        if ($r === 'platita') {
            $app->dupaRaspuns(static fn () => $app->taxaOnline()->sarcina());
            return self::pagina($app, $c, $limba, $jeton, 'platita', []);
        }
        return self::pagina($app, $c, $limba, $jeton, $r === 'necunoscuta' ? 'expirata' : 'neplatita', []);
    }

    /** @param array<string,mixed> $date */
    private static function pagina(Aplicatie $app, Cerere $c, string $limba, string $jeton, string $stare, array $date): Raspuns
    {
        $t = $app->traducator($limba);
        $nume = (string) ($app->modelVedere($limba)->proprietate()['nume'] ?? '');
        $html = Prezentare::nucleu($app, $limba, 'taxa', ['stare' => $stare, 'nume' => $nume, 'suma' => is_int($date['suma'] ?? null) ? $date['suma'] / 100 : null,
            'reia' => $app->url()->cale('/taxa/' . $jeton, $limba), 'acasa' => $app->url()->cale('/', $limba)]);
        $alternative = [];
        foreach ($app->config()->limbi() as $l) {
            $alternative[$l] = $app->url()->absolut('/taxa/' . $jeton, $l);
        }
        return Prezentare::paginaRezervare($app, $c, $limba, $t->t('taxa.titlu') . ($nume !== '' ? ' | ' . $nume : ''), $html, $alternative, null, 200, [],
            ['Cache-Control' => 'no-store']);
    }
}
