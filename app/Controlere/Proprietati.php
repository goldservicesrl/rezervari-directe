<?php

declare(strict_types=1);

namespace Cazo\Controlere;

use Cazo\Nucleu\Aplicatie;
use Cazo\Nucleu\Cai;
use Cazo\Nucleu\Cerere;
use Cazo\Nucleu\Erori;
use Cazo\Nucleu\Raspuns;
use Cazo\Pret\Sejur;
use Cazo\Securitate\Ip;
use Cazo\Teme\Componente;
use Cazo\Teme\Functii;

defined('CAZO') or exit;

/**
 * Paginile unui site cu mai multe chei EasyCheck: lista proprietăților pe pagina de început, lista pe oraș la
 * `/<oraș>/` și pagina fiecărei proprietăți la `/<oraș>/<proprietate>`. Lista și lista pe oraș sunt conținut al nucleului,
 * în layoutul temei (ca „Camerele libere”), deci merg la toate temele; pagina unei proprietăți e șablonul „acasă” al temei,
 * randat cu proprietatea ei (`cazo.proprietate`, camerele, pozele, prețurile ei). Un site cu o singură cheie nu are aceste
 * pagini: adresele lor trimit la pagina de început.
 */
final class Proprietati
{
    /** Orașul din adresă când proprietatea n-are oraș (adresa din EasyCheck lipsește și gazda n-a scris unul). */
    public const FARA_ORAS = 'cazare';

    /** Site-ul are cel puțin două proprietăți: paginile de listă și de proprietate există. */
    public static function multe(Aplicatie $app): bool
    {
        return $app->proprietati()->numar() >= 2;
    }

    /** Adresa paginii unei proprietăți, în limba dată. */
    public static function url(Aplicatie $app, array $proprietate, string $limba): string
    {
        return $app->url()->cale(Cai::cale('proprietate', $limba, ['oras' => $proprietate['oras_slug'] !== '' ? $proprietate['oras_slug'] : self::FARA_ORAS, 'slug' => $proprietate['slug']]), $limba);
    }

    /** Pagina de început a unui site cu mai multe proprietăți: lista lor, cu filtrul pe oraș și căutarea comună. */
    public static function lista(Aplicatie $app, Cerere $c, string $limba, ?array $oras = null): Raspuns
    {
        $t = $app->traducator($limba);
        $slug = $oras['slug'] ?? null;
        $model = $app->modelVedere($limba);
        $componente = new Componente($app, $model, $t, $limba, null, Ip::trunchiaza($c->ip));
        $formular = $componente->formular(Cai::cale('disponibil', $limba));
        $carduri = self::carduri($app, $limba, $slug);
        // Pe lista site-ului, numele din antet e al firmei, nu al primei proprietăți (după carduri, care spun numele fiecărei proprietăți).
        $model->numeSite = self::numeFirma($app, $model->nume());
        $app->numeListare = $model->numeSite;
        $date = [
            'titlu' => $oras !== null ? $t->t('proprietati.titlu_oras', ['oras' => $oras['nume']]) : $t->t('proprietati.titlu'),
            'orase' => self::filtru($app, $limba, $slug),
            'carduri' => $carduri,
            'formular' => $formular,
            'orase_select' => self::selectOrase($app, $limba, $slug),
            'adulti_optiuni' => $componente->optiuniOaspeti()['adulti'],
            'copii_optiuni' => $componente->optiuniOaspeti()['copii'],
            'cerere' => null,
            'acasa' => $app->url()->cale('/', $limba),
            'oras' => $oras['nume'] ?? null,
            'doar_formular' => false,
        ];
        // O temă „mai-multe” își poate desena singură lista (templates/proprietati.json, iar pentru oraș templates/oras.json):
        // nucleul îi dă atunci doar formularul de căutare (cazo.continut()), orașul paginii și disponibilitatea la datele căutate.
        $sablon = self::sablonTema($app, $oras !== null);
        $model2 = [];
        if ($sablon !== null) {
            $date['doar_formular'] = true;
            $q = $c->query !== [] ? Sejur::cautare($c->query) : null;
            $model2 = ['oras' => $oras !== null ? ['nume' => $oras['nume'], 'slug' => $oras['slug'], 'url' => self::urlOras($app, (string) $oras['slug'], $limba)] : null,
                'carduri' => self::carduri($app, $limba, $slug, $q !== null ? ['sosire' => $q['sosire'], 'plecare' => $q['plecare']] : null, true)] + self::disponibile($app, $c, $limba, $slug);
        }
        $html = Prezentare::nucleu($app, $limba, 'proprietati-lista', $date);
        $nume = $model->numeSite;
        return Prezentare::randeaza($app, $c, $limba, [
            'pagina' => 'proprietati',
            'sablon' => $sablon,
            'model' => $model2,
            'titlu' => $oras !== null ? $t->t('proprietati.titlu_oras', ['oras' => $oras['nume']]) . ' | ' . $nume : $nume,
            'descriere' => $t->t($oras !== null ? 'proprietati.descriere_oras' : 'proprietati.descriere', ['oras' => $oras['nume'] ?? '']),
            'continut' => $html,
        ], $oras !== null ? 'oras' : 'acasa', $oras !== null ? ['slug' => $oras['slug']] : [], null, 'acasa');
    }

    /** Șablonul propriu al temei pentru lista de pe pagina de început sau pentru lista unui oraș; null: lista nucleului. */
    private static function sablonTema(Aplicatie $app, bool $oras): ?string
    {
        $tema = $app->temaActiva();
        foreach ($oras ? ['oras', 'proprietati'] : ['proprietati'] as $nume) {
            if ($tema->sablon($nume) !== null) {
                return $nume;
            }
        }
        return null;
    }

    /**
     * Proprietățile libere la datele din adresă (sosire și plecare), pentru temele cu listă proprie: `disponibile` (proprietatea,
     * orașul, adresa, poza, oaspeții și totalul celui mai ieftin sejur), `rezumat` („20 - 23 decembrie 2026 · 3 nopți · 2 oaspeți”)
     * și `cautat`. Fără date în adresă, listele sunt goale: nimic nu se afirmă despre disponibilitate.
     * @return array{disponibile:list<array>, rezumat:string, cautat:bool}
     */
    private static function disponibile(Aplicatie $app, Cerere $c, string $limba, ?string $orasSlug): array
    {
        $gol = ['disponibile' => [], 'rezumat' => '', 'cautat' => false];
        $q = Sejur::cautare($c->query);
        if ($q === null || !$app->ecLicenta()->stare()['valida']) {
            return $gol;
        }
        $t = $app->traducator($limba);
        $ip24 = Ip::trunchiaza($c->ip);
        $rez = $gol;
        $rez['cautat'] = true;
        foreach ($app->proprietati()->toate() as $r) {
            if ($orasSlug !== null && $r['oras_slug'] !== $orasSlug) {
                continue;
            }
            $parte = $app->inProprietate((string) $r['scop'], static function () use ($app, $limba, $t, $q, $ip24): ?array {
                $m = $app->modelVedere($limba);
                $comp = new Componente($app, $m, $t, $limba, null, $ip24);
                return $comp->mesajPreaLung($q['sosire'], $q['plecare']) !== null ? null : Prezentare::cauta($app, $comp, $m->camere(), $q, $limba, $ip24);
            });
            if ($parte === null) {
                continue;
            }
            $rez['rezumat'] = $rez['rezumat'] !== '' ? $rez['rezumat'] : (string) $parte['rezumat'];
            $total = null;
            $oaspeti = 0;
            foreach ($parte['rezultate'] as $card) {
                foreach ($card['planuri'] as $plan) {
                    if (($plan['stare'] ?? '') === 'ok' && ($total === null || $plan['total'] < $total['total'])) {
                        $total = $plan;
                        $oaspeti = max($oaspeti, (int) ($card['camera']['oaspeti_max'] ?? 0));
                    }
                }
            }
            if ($total === null) {
                continue;
            }
            $rez['disponibile'][] = ['id' => (string) $r['id'], 'nume' => (string) $r['nume'], 'oras' => (string) $r['oras'], 'url' => self::url($app, $r, $limba),
                'poza' => $app->inProprietate((string) $r['scop'], static fn (): ?array => Prezentare::pozaMica($app, $app->modelVedere($limba)->proprietate()['poze'][0] ?? null)),
                'oaspeti' => $oaspeti > 0 ? $t->plural('unitate.oaspeti', $oaspeti) : '', 'total' => $total['total_text']];
        }
        return $rez;
    }

    /** `/<oraș>/`: proprietățile orașului. Orașul necunoscut: 404; la o singură proprietate, pagina de început. */
    public static function oras(Aplicatie $app, Cerere $c, array $p, string $limba): Raspuns
    {
        $oras = $app->proprietati()->dupaOras((string) $p['oras']);
        if ($oras === null) {
            return Erori::pagina($app->traducator($limba), 404, $app->url()->cale('/', $limba));
        }
        if (!self::multe($app)) {
            return Raspuns::redirectare($app->url()->cale('/', $limba), 301);
        }
        return self::lista($app, $c, $limba, $oras);
    }

    /** `/<oraș>/<proprietate>`: pagina proprie a proprietății, în designul temei. */
    public static function proprietate(Aplicatie $app, Cerere $c, array $p, string $limba): Raspuns
    {
        $r = $app->proprietati()->dupaSlug((string) $p['slug']);
        if ($r === null) {
            return Erori::pagina($app->traducator($limba), 404, $app->url()->cale('/', $limba));
        }
        if (!self::multe($app)) {
            return Raspuns::redirectare($app->url()->cale('/', $limba), 301);
        }
        $oras = $r['oras_slug'] !== '' ? $r['oras_slug'] : self::FARA_ORAS;
        if ($p['oras'] !== $oras) {
            return Raspuns::redirectare(self::url($app, $r, $limba), 301);
        }
        $app->seteazaScop((string) $r['scop']);
        $titlu = Prezentare::seoCalculat($app, 'acasa', $limba);
        return Prezentare::randeaza($app, $c, $limba, [
            'pagina' => 'acasa',
            'sablon' => 'acasa',
            // Orașul proprietății, pentru drumul înapoi spre lista lui (`pagina.oras`).
            'model' => ['oras' => $r['oras_slug'] !== '' ? ['nume' => (string) $r['oras'], 'slug' => (string) $r['oras_slug'], 'url' => self::urlOras($app, (string) $r['oras_slug'], $limba)] : null],
            'titlu' => $titlu['titlu'] . ($r['oras'] !== '' ? ' | ' . $r['oras'] : ''),
            'descriere' => $titlu['descriere'],
        ], 'proprietate', ['oras' => $oras, 'slug' => (string) $r['slug']], null, 'acasa');
    }

    /**
     * Cardurile proprietăților (cele ale unui oraș, dacă e dat): numele, orașul, poza, numărul de unități, prețul „de la”,
     * anularea și avansul proprii (planurile diferă între proprietăți) și adresa paginii.
     * Cu $disponibilitate, fiecare card are și calendarul pe două săptămâni (`disponibilitate`), din nopțile libere ale
     * camerelor lui; $perioada ({sosire, plecare}) marchează zilele sejurului din adresă. Fără ele, cardul rămâne ieftin de
     * calculat (cardurile se construiesc pe orice pagină a unui site cu mai multe chei).
     * @param array{sosire:string, plecare:string}|null $perioada
     * @return list<array>
     */
    public static function carduri(Aplicatie $app, string $limba, ?string $orasSlug = null, ?array $perioada = null, bool $disponibilitate = false): array
    {
        $t = $app->traducator($limba);
        $rez = [];
        foreach ($app->proprietati()->toate() as $r) {
            if ($orasSlug !== null && $r['oras_slug'] !== $orasSlug) {
                continue;
            }
            $rez[] = $app->inProprietate((string) $r['scop'], static function () use ($app, $limba, $r, $t, $perioada, $disponibilitate): array {
                $m = $app->modelVedere($limba);
                $prop = $m->proprietate();
                $camere = $m->camere();
                $deLa = null;
                foreach ($camere as $cam) {
                    if (is_array($cam['pret_de_la'] ?? null) && ($deLa === null || $cam['pret_de_la']['suma'] < $deLa['suma'])) {
                        $deLa = $cam['pret_de_la'];
                    }
                }
                $avans = null;
                foreach ($app->pretNoapte()->planuri() as $plan) {
                    $a = (int) ($plan['avans_procent'] ?? 0);
                    if (!$plan['ascuns'] && $a > 0 && ($avans === null || $a < $avans)) {
                        $avans = $a;
                    }
                }
                $zile = $prop['anulare_zile'];
                $oaspeti = 0;
                foreach ($camere as $cam) {
                    $oaspeti = max($oaspeti, (int) ($cam['oaspeti_max'] ?? 0));
                }
                return [
                    'id' => (string) $r['id'],
                    'nume' => (string) $r['nume'] !== '' ? (string) $r['nume'] : $prop['nume'],
                    'oras' => (string) $r['oras'],
                    'oras_slug' => (string) $r['oras_slug'],
                    'url' => self::url($app, $r, $limba),
                    'poza' => Prezentare::pozaMica($app, $prop['poze'][0] ?? ($camere[0]['poza_principala'] ?? null)),
                    // Poza în forma din model (pentru img(): derivate responsive), pentru temele cu carduri mari.
                    'poza_mare' => $prop['poze'][0] ?? ($camere[0]['poza_principala'] ?? null),
                    'unitati' => $t->plural('proprietati.unitati', count($camere)),
                    'pret_de_la' => $deLa['text'] ?? null,
                    'pret_suma' => $deLa['suma'] ?? null,
                    'anulare' => $zile !== null && $zile > 0 ? $t->plural('proprietati.anulare_zile', $zile) : null,
                    'avans' => $avans !== null ? $t->t('proprietati.avans', ['procent' => (string) $avans]) : null,
                    'descriere' => Functii::scurtat(implode(' ', $prop['descriere_paragrafe']), 140),
                    // Capacitatea cea mai mare și calendarul pe două săptămâni (null când nu s-a cerut sau datele lipsesc).
                    'oaspeti_max' => $oaspeti > 0 ? $oaspeti : null,
                    'disponibilitate' => $disponibilitate ? self::disponibilitate($app, $camere, $perioada) : null,
                ];
            });
        }
        return $rez;
    }

    /**
     * Calendarul unui card: două săptămâni întregi, de luni, începând cu săptămâna de azi. O zi e `libera` când cel puțin
     * o cameră are noaptea liberă și preț (aceeași regulă ca în calendarul camerei), `ocupata` altfel, `trecuta` înainte de azi
     * și `aleasa` în perioada din adresă (noaptea de sosire până la noaptea dinaintea plecării). Fără licență validă, null.
     * @param list<array> $camere camerele proprietății (modelul de vizualizare)
     * @param array{sosire:string, plecare:string}|null $perioada
     * @return list<array{zi:string, numar:int, stare:string}>|null
     */
    public static function disponibilitate(Aplicatie $app, array $camere, ?array $perioada = null): ?array
    {
        if ($camere === [] || !$app->ecLicenta()->stare()['valida']) {
            return null;
        }
        $azi = $app->azi();
        $t = strtotime($azi . ' 00:00:00 UTC');
        $luni = $t - ((int) gmdate('N', $t) - 1) * 86400;
        $libere = [];
        foreach ($camere as $cam) {
            foreach ($app->pretNoapte()->calendar((string) $cam['id'], gmdate('Y-m-d', $luni), gmdate('Y-m-d', $luni + 13 * 86400), 2, $azi) as $z) {
                if ($z['stare'] === 'libera') {
                    $libere[$z['zi']] = true;
                }
            }
        }
        $zile = [];
        for ($i = 0; $i < 14; $i++) {
            $zi = gmdate('Y-m-d', $luni + $i * 86400);
            $stare = match (true) {
                $zi < $azi => 'trecuta',
                $perioada !== null && $zi >= $perioada['sosire'] && $zi < $perioada['plecare'] => 'aleasa',
                isset($libere[$zi]) => 'libera',
                default => 'ocupata',
            };
            $zile[] = ['zi' => $zi, 'numar' => (int) gmdate('j', $luni + $i * 86400), 'stare' => $stare];
        }
        return $zile;
    }

    /** Adresa listei unui oraș, în limba dată. */
    private static function urlOras(Aplicatie $app, string $slug, string $limba): string
    {
        return $app->url()->cale(Cai::cale('oras', $limba, ['slug' => $slug]), $limba);
    }

    /**
     * Orașele proprietăților pentru teme (`orase`): numele, slugul, adresa listei orașului și câte proprietăți are.
     * @return list<array{nume:string, slug:string, url:string, numar:int}>
     */
    public static function orase(Aplicatie $app, string $limba): array
    {
        $rez = [];
        foreach ($app->proprietati()->orase() as $o) {
            $rez[] = ['nume' => $o['nume'], 'slug' => $o['slug'], 'url' => $app->url()->cale(Cai::cale('oras', $limba, ['slug' => $o['slug']]), $limba), 'numar' => count($o['proprietati'])];
        }
        return $rez;
    }

    /**
     * Filtrul pe oraș: „Toate orașele” și câte un link pe oraș, cu cel ales marcat; null când proprietățile sunt într-un
     * singur oraș (nu e nimic de ales).
     * @return list<array{nume:string, url:string, activ:bool, numar:int}>|null
     */
    public static function filtru(Aplicatie $app, string $limba, ?string $ales): ?array
    {
        $orase = $app->proprietati()->orase();
        if (count($orase) < 2) {
            return null;
        }
        $t = $app->traducator($limba);
        $f = [['nume' => $t->t('proprietati.toate_orasele'), 'url' => $app->url()->cale('/', $limba), 'activ' => $ales === null, 'numar' => $app->proprietati()->numar()]];
        foreach ($orase as $o) {
            $f[] = ['nume' => $o['nume'], 'url' => $app->url()->cale(Cai::cale('oras', $limba, ['slug' => $o['slug']]), $limba), 'activ' => $ales === $o['slug'], 'numar' => count($o['proprietati'])];
        }
        return $f;
    }

    /**
     * Căutarea pe toate proprietățile (peste mai multe chei): camerele libere ale fiecărei proprietăți, cu totalul ei și
     * politica ei de anulare, grupate cu numele și orașul proprietății. Filtrul pe oraș (`oras`) sau pe proprietate (`p`,
     * slugul, de pe pagina proprietății) restrânge proprietățile căutate.
     */
    public static function cautare(Aplicatie $app, Cerere $c, string $limba): Raspuns
    {
        $t = $app->traducator($limba);
        $q = Sejur::cautare($c->query);
        $ip24 = Ip::trunchiaza($c->ip);
        $oras = is_string($c->query['oras'] ?? null) && preg_match('~^' . Cai::SLUG . '$~', $c->query['oras']) ? $c->query['oras'] : null;
        $slugP = is_string($c->query['p'] ?? null) && preg_match('~^' . Cai::SLUG . '$~', $c->query['p']) ? $c->query['p'] : null;
        $baza = $app->modelVedere($limba);
        $comp = new Componente($app, $baza, $t, $limba, null, $ip24);
        $formular = $comp->formular(Cai::cale('disponibil', $limba));
        if ($slugP !== null) {
            $formular['ascunse'][] = ['nume' => 'p', 'valoare' => $slugP];
        }
        $date = ['formular' => $formular, 'orase_select' => self::selectOrase($app, $limba, $oras), 'cerere' => $q, 'rezultate' => [], 'ocupate' => [],
            'adulti_optiuni' => $comp->optiuniOaspeti()['adulti'], 'copii_optiuni' => $comp->optiuniOaspeti()['copii'], 'cautat' => $c->query !== [], 'vecine' => [],
            'activa' => false, 'oprite' => $app->rezervariOprite(), 'contact' => $baza->proprietate()['contact'], 'prea_lung' => null];
        $rezumat = null;
        $deAles = false;
        foreach ($app->proprietati()->toate() as $r) {
            if (($oras !== null && $r['oras_slug'] !== $oras) || ($slugP !== null && $r['slug'] !== $slugP)) {
                continue;
            }
            $parte = $app->inProprietate((string) $r['scop'], static function () use ($app, $limba, $t, $q, $ip24, $r): ?array {
                if (!$app->ecLicenta()->stare()['valida']) {
                    return null;
                }
                $m = $app->modelVedere($limba);
                $comp = new Componente($app, $m, $t, $limba, null, $ip24);
                $lung = $q !== null ? $comp->mesajPreaLung($q['sosire'], $q['plecare']) : null;
                if ($lung !== null) {
                    return ['prea_lung' => $lung];
                }
                return $q !== null ? Prezentare::cauta($app, $comp, $m->camere(), $q, $limba, $ip24) : [];
            });
            if ($parte === null) {
                continue;
            }
            $date['activa'] = true;
            $date['prea_lung'] ??= $parte['prea_lung'] ?? null;
            $eticheta = ['nume' => (string) $r['nume'], 'oras' => (string) $r['oras'], 'url' => self::url($app, $r, $limba)];
            foreach ($parte['rezultate'] ?? [] as $card) {
                $date['rezultate'][] = ['proprietate' => $eticheta] + $card;
            }
            foreach ($parte['ocupate'] ?? [] as $o) {
                $date['ocupate'][] = $o + ['proprietate' => $eticheta['nume']];
            }
            foreach ($parte['vecine'] ?? [] as $v) {
                $date['vecine'][$v['url']] = $v;
            }
            $rezumat ??= $parte['rezumat'] ?? null;
            $deAles = $deAles || ($parte['de_ales'] ?? false);
            $date['sejur_text'] ??= $parte['sejur_text'] ?? null;
        }
        $date['vecine'] = array_values($date['vecine']);
        if ($date['rezultate'] !== []) {
            $date['vecine'] = [];
        }
        if ($rezumat !== null) {
            $date['rezumat'] = $rezumat;
        }
        $date['sejur_text'] ??= '';
        $date['de_ales'] = $deAles || count($date['rezultate']) > 1;
        if ($date['prea_lung'] !== null) {
            $date['rezultate'] = [];
        }
        $baza->numeSite = self::numeFirma($app, $baza->nume());
        $app->numeListare = $baza->numeSite;
        $html = Prezentare::nucleu($app, $limba, 'cautare', $date);
        return Prezentare::randeaza($app, $c, $limba, [
            'pagina' => 'cautare',
            'sablon' => null,
            'titlu' => $t->t('cautare.titlu') . ' | ' . $baza->numeSite,
            'continut' => $html,
            'noindex' => true,
        ], 'disponibil', [], null, 'disponibil');
    }

    /**
     * Alegerea orașului din formularele de căutare (fără JavaScript): „Toate orașele” și câte un oraș; null când proprietățile
     * sunt într-un singur oraș.
     * @return list<array{slug:string, nume:string, ales:bool}>|null
     */
    public static function selectOrase(Aplicatie $app, string $limba, ?string $ales): ?array
    {
        $orase = $app->proprietati()->orase();
        if (count($orase) < 2) {
            return null;
        }
        $s = [['slug' => '', 'nume' => $app->traducator($limba)->t('proprietati.toate_orasele'), 'ales' => $ales === null]];
        foreach ($orase as $o) {
            $s[] = ['slug' => $o['slug'], 'nume' => $o['nume'], 'ales' => $ales === $o['slug']];
        }
        return $s;
    }

    /** Numele firmei gazdei (din datele operatorului ale primei proprietăți); altfel $implicit. */
    private static function numeFirma(Aplicatie $app, string $implicit): string
    {
        $d = trim((string) ($app->ecOglinda()->corp('proprietate')['operator']['denumire'] ?? ''));
        return $d !== '' ? $d : $implicit;
    }
}
