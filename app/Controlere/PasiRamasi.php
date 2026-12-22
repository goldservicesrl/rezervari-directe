<?php

declare(strict_types=1);

namespace Cazo\Controlere;

use Cazo\Legal\BlocLegal;
use Cazo\Nucleu\Aplicatie;
use Cazo\Nucleu\Cerere;
use Cazo\Nucleu\Raspuns;

defined('CAZO') or exit;

/**
 * „Pașii rămași” de pe Acasă (UX-11, auditul 22.12.2026): o casetă cu bife pentru ce face un site complet (pozele, punctul de pe
 * hartă, calendarele Booking.com și Airbnb, datele legale, plățile). Se vede doar proprietarului și dispare singură când toți
 * pașii sunt gata, deci nu rămâne încă un rând de citit după lansare. Nimic nu se blochează: publicarea doar avertizează
 * (`Publicare::paginaSite`), iar pasul calendarelor poate fi lăsat deoparte de gazda care închiriază doar pe site.
 *
 * Fără cheie EasyCheck, toți cei cinci pași; cu cheia, pasul hărții și al calendarelor lipsesc (punctul și calendarele vin din
 * EasyCheck), iar pozele se iau din ce are site-ul (EasyCheck și încărcările din panou).
 */
final class PasiRamasi
{
    /** Pașii care pot fi lăsați deoparte cu „Lăsați deoparte” (ceilalți țin de lege sau de vânzare). */
    public const OPTIONALI = ['calendare'];

    /** Pașii care nu țin de publicare (cei legali și plățile au deja pagina lor de publicare cu asumare). */
    public const DE_PUBLICARE = ['poze', 'harta', 'calendare'];

    /**
     * Pașii, în ordinea de pe ecran. Fiecare: cheia, dacă e gata, dacă gazda l-a lăsat deoparte, adresa unde se face și, la datele
     * legale, câmpurile lipsă.
     * @return list<array{cheie:string, gata:bool, deoparte:bool, url:string, campuri:list<string>}>
     */
    public static function lista(Aplicatie $app): array
    {
        $local = $app->modLocal();
        $deoparte = array_values(array_filter((array) ($app->setari()->get('pasi.deoparte') ?? []), 'is_string'));
        $pasi = [['cheie' => 'poze', 'gata' => self::arePoze($app), 'url' => $app->url()->cale('/admin/continut') . '#poze', 'campuri' => []]];
        if ($local) {
            $coord = $app->localDepozit()->proprietate()['coordonate'] ?? null;
            $pasi[] = ['cheie' => 'harta', 'gata' => is_array($coord), 'url' => $app->url()->cale('/admin/proprietate'), 'campuri' => []];
            $pasi[] = ['cheie' => 'calendare', 'gata' => $app->localIcal()->surse() !== [], 'url' => $app->url()->cale('/admin/calendar'), 'campuri' => []];
        }
        $legale = (new BlocLegal($app, $app->traducator('ro'), 'ro'))->lipsa();
        $pasi[] = ['cheie' => 'legale', 'gata' => $legale === [], 'url' => $app->url()->cale('/admin/legal'), 'campuri' => $legale];
        $pasi[] = ['cheie' => 'plati', 'gata' => !in_array('metode', $app->configurareLipsa(), true), 'url' => $app->url()->cale('/admin/metode-plata'), 'campuri' => []];
        return array_map(static fn (array $p): array => $p + ['deoparte' => !$p['gata'] && in_array($p['cheie'], self::OPTIONALI, true) && in_array($p['cheie'], $deoparte, true)], $pasi);
    }

    /** Pașii încă de făcut (fără cei lăsați deoparte). @return list<array{cheie:string, gata:bool, deoparte:bool, url:string, campuri:list<string>}> */
    public static function ramasi(Aplicatie $app): array
    {
        return array_values(array_filter(self::lista($app), static fn (array $p): bool => !$p['gata'] && !$p['deoparte']));
    }

    /** Site-ul are poze: ale proprietății (din EasyCheck sau încărcate) sau ale unei camere. */
    private static function arePoze(Aplicatie $app): bool
    {
        $m = $app->modelVedere('ro');
        if (($m->proprietate()['poze'] ?? []) !== []) {
            return true;
        }
        foreach ($m->camere() as $cam) {
            if (($cam['poze'] ?? []) !== []) {
                return true;
            }
        }
        return false;
    }

    /** Blocul „Pașii rămași” de pe Acasă (AdminCompus, cu captarea datelor). Doar proprietarul. */
    public static function bloc(Aplicatie $app, Cerere $c, array $p, string $limba): Raspuns
    {
        $s = AdminPanou::sesiune($app, $c, 'proprietar');
        if ($s === null) {
            return AdminPanou::inapoi($app);
        }
        [$u, $jeton] = $s;
        $t = $app->traducator((string) $u['limba_panou'], 'admin');
        $r = Raspuns::html('');
        $d = AdminPanou::date($app, $c, $r, $u, $jeton, 'acasa');
        $lista = self::lista($app);
        $etichete = static fn (string $k): string => $t->t('admin.legal.camp.' . $k);
        foreach ($lista as &$x) {
            $x['campuri_text'] = implode(', ', array_map($etichete, $x['campuri']));
            $x['optional'] = in_array($x['cheie'], self::OPTIONALI, true);
        }
        unset($x);
        $vizibile = array_values(array_filter($lista, static fn (array $x): bool => !$x['deoparte']));
        $d += ['pasi' => $vizibile, 'pasi_de_facut' => count(array_filter($vizibile, static fn (array $x): bool => !$x['gata'])), 'pasi_total' => count($vizibile),
            'pasi_gata' => count(array_filter($vizibile, static fn (array $x): bool => $x['gata'])), 'url' => ['deoparte' => $app->url()->cale('/admin/pasi/deoparte')]];
        return AdminPanou::pagina($app, $u, 'acasa-pasi', $d, $r);
    }

    /** POST /admin/pasi/deoparte (câmpul `cheie`): gazda lasă deoparte un pas opțional . Doar proprietarul. */
    public static function deoparte(Aplicatie $app, Cerere $c, array $p, string $limba): Raspuns
    {
        $s = AdminPanou::sesiune($app, $c, 'proprietar');
        if ($s === null) {
            return AdminPanou::inapoi($app);
        }
        $cheie = (string) ($c->camp('cheie') ?? '');
        if (!in_array($cheie, self::OPTIONALI, true)) {
            return AdminPanou::inapoi($app, '/admin/');
        }
        $v = $app->setari()->proaspat('pasi.deoparte');
        $v = array_values(array_unique([...array_filter(is_array($v) ? $v : [], 'is_string'), $cheie]));
        $app->setari()->pune('pasi.deoparte', $v, (int) $s[0]['id']);
        $app->auditDetalii(['pas' => $cheie]);
        return AdminPanou::inapoi($app, '/admin/', ['mesaj' => 'pasi_deoparte']);
    }
}
