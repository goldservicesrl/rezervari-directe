<?php

declare(strict_types=1);

namespace Cazo\Local;

use Cazo\Nucleu\Aplicatie;

defined('CAZO') or exit;

/**
 * Grila ocupării pe o lună, pentru Rezervări și plăți › Calendarul, fără cheie EasyCheck (testul local din 02.12.2026):
 * un rând pe unitatea fiecărei camere, o coloană pe noapte, benzile după sursă.
 *
 *  - `site`: rezervarea de pe site care ține nopțile, pe unitatea repartizată;
 *  - `asteapta`: transferul încă neplătit (ține nopțile) și cererea cu plata la sosire, încă fără răspuns (nu le ține;
 *    stă pe prima unitate liberă, ca gazda s-o vadă);
 *  - `platforma`: nopțile citite din calendarele iCal, puse pe unitățile rămase libere;
 *  - `inchis`: zilele închise din panou, pe celulele rămase libere.
 *
 * Doar citire: repartizarea pe unități se face la scriere (Aplicatie::localDupaScriere).
 */
final class Grila
{
    public const FELURI = ['site', 'asteapta', 'platforma', 'inchis'];

    public function __construct(private Aplicatie $app)
    {
    }

    /** Luna cerută (AAAA-LL), altfel luna de azi; în afara a 12 luni înapoi și 24 înainte, tot luna de azi. */
    public function luna(?string $ceruta): string
    {
        $azi = substr($this->app->azi(), 0, 7);
        if ($ceruta === null || !preg_match('~^(\d{4})-(0[1-9]|1[0-2])$~', $ceruta)) {
            return $azi;
        }
        $dif = self::index($ceruta) - self::index($azi);
        return $dif < -12 || $dif > 24 ? $azi : $ceruta;
    }

    /** Luna dinainte sau de după (AAAA-LL). */
    public static function muta(string $luna, int $cu): string
    {
        $i = self::index($luna) + $cu;
        return sprintf('%04d-%02d', intdiv($i, 12), $i % 12 + 1);
    }

    /**
     * Grila lunii: zilele, camerele cu unitățile lor și benzile fiecărei unități, plus totalurile.
     * @return array{luna:string, de:string, pana:string, zile:list<array{zi:string, nr:int, zs:int, weekend:bool, azi:bool}>,
     *     camere:list<array{id:string, titlu:string, unitati:list<array{nr:int, benzi:list<array>}>}>, ocupate:int, total:int}
     */
    public function grila(string $luna): array
    {
        $de = $luna . '-01';
        $pana = gmdate('Y-m-d', strtotime($de . ' 00:00:00 UTC') + 32 * 86400);
        $pana = substr($pana, 0, 7) . '-01';
        $zile = Depozit::zile($de, $pana);
        $azi = $this->app->azi();
        $d = $this->app->localDepozit();
        $camere = $d->camere();
        // Celulele ocupate: [camera][unitate][zi] => banda.
        $ocupat = [];
        $benzi = [];
        $adauga = function (string $cam, int $u, array $b) use (&$ocupat, &$benzi): void {
            foreach (Depozit::zile($b['de'], $b['pana']) as $zi) {
                $ocupat[$cam][$u][$zi] = true;
            }
            $benzi[$cam][$u][] = $b;
        };
        $libera = static function (string $cam, int $u, string $s, string $p) use (&$ocupat): bool {
            foreach (Depozit::zile($s, $p) as $zi) {
                if (isset($ocupat[$cam][$u][$zi])) {
                    return false;
                }
            }
            return true;
        };
        $unitati = array_column(array_map(static fn (array $c): array => [$c['id'], max(1, (int) $c['unitati'])], $camere), 1, 0);

        // 1. Rezervările de pe site, pe unitățile lor (cele care țin nopțile).
        $acum = gmdate('Y-m-d\TH:i:s\Z', $this->app->ceas()->acum());
        $sql = 'SELECT u.camera, u.unitate, u.sosire, u.plecare, r.ref_site, r.stare, r.plata_asteptata FROM {local_unitati} u'
            . ' JOIN {local_rezervari} r ON r.id = u.rezervare WHERE u.plecare > ? AND u.sosire < ? ORDER BY u.sosire, u.camera, u.unitate';
        $rezervari = [];
        foreach ($this->app->baza()->toate($sql, [$de, $pana]) as $x) {
            if (!Depozit::tineNoptile($x, $acum) || !isset($unitati[(string) $x['camera']])) {
                continue;
            }
            $rezervari[] = $x;
        }
        $oaspeti = $this->oaspeti(array_values(array_filter(array_map(static fn (array $x): string => (string) ($x['ref_site'] ?? ''), $rezervari))));
        foreach ($rezervari as $x) {
            $ref = (string) ($x['ref_site'] ?? '');
            $adauga((string) $x['camera'], (int) $x['unitate'], ['fel' => $x['stare'] === 'in_asteptarea_platii' ? 'asteapta' : 'site', 'ref' => $ref,
                'oaspete' => $oaspeti[$ref] ?? '', 'sosire' => (string) $x['sosire'], 'plecare' => (string) $x['plecare'],
                'de' => max($de, (string) $x['sosire']), 'pana' => min($pana, (string) $x['plecare']), 'motiv' => $x['stare'] === 'in_asteptarea_platii' ? 'transfer' : null]);
        }

        // 2. Nopțile din calendarele iCal: pe fiecare sursă, straturi (prima unitate ocupată, a doua...), apoi șiruri de nopți.
        $surse = array_column($this->app->baza()->toate('SELECT id, nume FROM {local_ical_surse}'), 'nume', 'id');
        $larg = [gmdate('Y-m-d', strtotime($de . ' 00:00:00 UTC') - 62 * 86400), gmdate('Y-m-d', strtotime($pana . ' 00:00:00 UTC') + 62 * 86400)];
        $nopti = [];
        foreach ($this->app->baza()->toate('SELECT sursa_id, camera, zi, numar FROM {local_ical_nopti} WHERE zi >= ? AND zi < ? ORDER BY zi', $larg) as $x) {
            $nopti[(int) $x['sursa_id']][(string) $x['camera']][(string) $x['zi']] = max(1, (int) $x['numar']);
        }
        foreach ($nopti as $sid => $peCamera) {
            foreach ($peCamera as $cam => $peZi) {
                if (!isset($unitati[$cam])) {
                    continue;
                }
                foreach (self::siruri($peZi) as [$s, $p]) {
                    if ($p <= $de || $s >= $pana) {
                        continue;
                    }
                    $this->pune($cam, $unitati[$cam], ['fel' => 'platforma', 'sursa' => (string) ($surse[$sid] ?? ''), 'sosire' => $s, 'plecare' => $p,
                        'de' => max($de, $s), 'pana' => min($pana, $p)], $libera, $adauga);
                }
            }
        }

        // 3. Zilele închise, pe celulele rămase libere ale fiecărei unități.
        $inchise = $d->inchise($de, $pana);
        foreach ($unitati as $cam => $n) {
            $zileInchise = ($inchise['*'] ?? []) + ($inchise[$cam] ?? []);
            for ($u = 1; $u <= $n; $u++) {
                $libere = array_filter($zileInchise, static fn ($v, string $zi): bool => !isset($ocupat[$cam][$u][$zi]), ARRAY_FILTER_USE_BOTH);
                foreach (self::siruri(array_fill_keys(array_keys($libere), 1)) as [$s, $p]) {
                    $adauga($cam, $u, ['fel' => 'inchis', 'sosire' => $s, 'plecare' => $p, 'de' => $s, 'pana' => $p]);
                }
            }
        }

        // 4. Cererile cu plata la sosire, încă fără răspuns: pe prima unitate liberă a camerei (nu țin nopțile).
        foreach ($this->app->baza()->toate("SELECT ref_site, sosire, plecare, camere FROM {local_cereri} WHERE stare = 'in_asteptare' AND expira_la > ? AND plecare > ? AND sosire < ? ORDER BY sosire", [$this->app->ceas()->moment(), $de, $pana]) as $x) {
            $ref = (string) ($x['ref_site'] ?? '');
            $nume = $this->oaspeti([$ref])[$ref] ?? '';
            foreach ((array) json_decode((string) $x['camere'], true) as $intrare) {
                $cam = (string) ($intrare['camera'] ?? '');
                if (!isset($unitati[$cam])) {
                    continue;
                }
                $s = max($de, (string) $x['sosire']);
                $p = min($pana, (string) $x['plecare']);
                for ($u = 1; $u <= $unitati[$cam]; $u++) {
                    if ($libera($cam, $u, $s, $p)) {
                        $adauga($cam, $u, ['fel' => 'asteapta', 'motiv' => 'cerere', 'ref' => $ref, 'oaspete' => $nume, 'sosire' => (string) $x['sosire'],
                            'plecare' => (string) $x['plecare'], 'de' => $s, 'pana' => $p]);
                        break;
                    }
                }
            }
        }

        $ocupate = 0;
        $rez = [];
        foreach ($camere as $c) {
            $rand = ['id' => $c['id'], 'titlu' => $c['titlu'], 'unitati' => []];
            for ($u = 1; $u <= $unitati[$c['id']]; $u++) {
                $lista = $benzi[$c['id']][$u] ?? [];
                usort($lista, static fn (array $a, array $b): int => strcmp($a['de'], $b['de']));
                foreach ($lista as $b) {
                    // Zilele închise și cererile fără răspuns (care nu țin nopțile) rămân în afara numărătorii.
                    $ocupate += $b['fel'] === 'inchis' || ($b['motiv'] ?? null) === 'cerere' ? 0 : count(Depozit::zile($b['de'], $b['pana']));
                }
                $rand['unitati'][] = ['nr' => $u, 'benzi' => $lista];
            }
            $rez[] = $rand;
        }
        $total = array_sum($unitati) * count($zile);
        return ['luna' => $luna, 'de' => $de, 'pana' => $pana, 'camere' => $rez, 'ocupate' => $ocupate, 'total' => $total,
            'zile' => array_map(static function (string $zi) use ($azi): array {
                $zs = (int) gmdate('w', strtotime($zi . ' 00:00:00 UTC'));
                return ['zi' => $zi, 'nr' => (int) substr($zi, 8, 2), 'zs' => $zs, 'weekend' => $zs === 5 || $zs === 6, 'azi' => $zi === $azi];
            }, $zile)];
    }

    /** O bandă iCal pe o unitate liberă toată perioada; altfel, bucăți pe unitățile libere, noapte cu noapte. */
    private function pune(string $cam, int $n, array $b, \Closure $libera, \Closure $adauga): void
    {
        for ($u = 1; $u <= $n; $u++) {
            if ($libera($cam, $u, $b['de'], $b['pana'])) {
                $adauga($cam, $u, $b);
                return;
            }
        }
        $bucata = null;
        foreach (Depozit::zile($b['de'], $b['pana']) as $zi) {
            $urm = gmdate('Y-m-d', strtotime($zi . ' 00:00:00 UTC') + 86400);
            $ales = null;
            if ($bucata !== null && $libera($cam, $bucata['u'], $zi, $urm)) {
                $ales = $bucata['u'];
            } else {
                for ($u = 1; $u <= $n && $ales === null; $u++) {
                    $ales = $libera($cam, $u, $zi, $urm) ? $u : null;
                }
            }
            if ($bucata !== null && ($ales !== $bucata['u'])) {
                $adauga($cam, $bucata['u'], array_merge($b, ['de' => $bucata['de'], 'pana' => $zi]));
                $bucata = null;
            }
            if ($ales !== null && $bucata === null) {
                $bucata = ['u' => $ales, 'de' => $zi];
            }
        }
        if ($bucata !== null) {
            $adauga($cam, $bucata['u'], array_merge($b, ['de' => $bucata['de'], 'pana' => $b['pana']]));
        }
    }

    /**
     * Șirurile de nopți consecutive, pe straturi: cu 2 unități ocupate într-o noapte, noaptea intră în două șiruri.
     * @param array<string, int> $peZi
     * @return list<array{0:string, 1:string}> [prima noapte, ziua de după ultima]
     */
    public static function siruri(array $peZi): array
    {
        ksort($peZi);
        $max = $peZi === [] ? 0 : max($peZi);
        $r = [];
        for ($k = 1; $k <= $max; $k++) {
            $start = null;
            $prev = null;
            foreach ($peZi as $zi => $n) {
                $zi = (string) $zi;
                $continua = $prev !== null && $zi === gmdate('Y-m-d', strtotime($prev . ' 00:00:00 UTC') + 86400);
                if ($n >= $k) {
                    if ($start === null || !$continua) {
                        if ($start !== null) {
                            $r[] = [$start, gmdate('Y-m-d', strtotime($prev . ' 00:00:00 UTC') + 86400)];
                        }
                        $start = $zi;
                    }
                    $prev = $zi;
                } elseif ($start !== null) {
                    $r[] = [$start, gmdate('Y-m-d', strtotime($prev . ' 00:00:00 UTC') + 86400)];
                    $start = null;
                    $prev = null;
                }
            }
            if ($start !== null) {
                $r[] = [$start, gmdate('Y-m-d', strtotime($prev . ' 00:00:00 UTC') + 86400)];
            }
        }
        usort($r, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));
        return $r;
    }

    /** Numele oaspeților, după codul rezervării; gol la datele anonimizate. @param list<string> $refuri @return array<string, string> */
    private function oaspeti(array $refuri): array
    {
        $refuri = array_values(array_unique(array_filter($refuri)));
        if ($refuri === []) {
            return [];
        }
        $r = [];
        foreach (\Cazo\Baza\Baza::pachete($refuri) as $pachet) {
            $semne = implode(', ', array_fill(0, count($pachet), '?'));
            foreach ($this->app->baza()->toate('SELECT * FROM {comenzi} WHERE ref IN (' . $semne . ')', $pachet) as $cm) {
                try {
                    $r[(string) $cm['ref']] = $cm['anonimizat_la'] !== null ? '' : (string) ($this->app->comenzi()->oaspete($cm)['nume'] ?? '');
                } catch (\Throwable) {
                    $r[(string) $cm['ref']] = '';
                }
            }
        }
        return $r;
    }

    private static function index(string $luna): int
    {
        return (int) substr($luna, 0, 4) * 12 + (int) substr($luna, 5, 2) - 1;
    }
}
