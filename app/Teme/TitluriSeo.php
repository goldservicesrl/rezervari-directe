<?php

declare(strict_types=1);

namespace Cazo\Teme;

use Cazo\I18n\Traducator;

defined('CAZO') or exit;

/**
 * Titlurile și descrierile calculate ale site-ului (SEO-01, SEO-02, SEO-09): „{Nume} | {Tip} în {Localitate}” pentru pagina
 * de început, „{Cameră} | {Tip} în {Localitate}” pentru pagina camerei, începutul descrierii cu tipul și localitatea și textul
 * alternativ al pozelor („{Categorie} – {Tip} {Nume}, {Localitate}”). Tipul și localitatea vin din modelul proprietății.
 * Fără localitate sau fără tip, formula se scurtează curat; textul scris de gazdă la „Google și limbi” rămâne al ei
 * (Prezentare::seo).
 */
final class TitluriSeo
{
    /** Tipurile proprietății (cele ale gazdei locale și ale EasyCheck) care au o etichetă în catalog (`seo.tip.<tip>`). */
    public const TIPURI = ['pensiune', 'pensiune_agroturistica', 'casa_oaspeti', 'camere', 'camera', 'vila_camere', 'cabana_camere', 'apartament', 'garsoniera',
        'studio', 'casa', 'vila', 'cabana', 'hotel', 'hotel_apartament', 'motel', 'hostel'];

    /** Lungimea de la care titlul calculat se scurtează la „{Nume} | {Localitate}” (afișarea Google taie în jur de 60 de caractere). */
    public const TITLU_MAXIM = 70;

    /**
     * Eticheta tipului în limba paginii, sau „Cazare” când proprietatea are deja tipul în nume („Pensiunea Casa Verde”,
     * „Hotel Aurora”): titlul nu repetă cuvântul.
     */
    public static function tip(Traducator $t, string $tip, string $nume = ''): string
    {
        $cazare = $t->t('seo.cazare');
        if (!in_array($tip, self::TIPURI, true)) {
            return $cazare;
        }
        $eticheta = $t->t('seo.tip.' . $tip);
        return self::areTipul($nume, $eticheta) ? $cazare : $eticheta;
    }

    /** Numele conține deja tipul (începutul etichetei, fără diacritice și fără majuscule: „Pensiunea Casa Verde”). */
    private static function areTipul(string $nume, string $eticheta): bool
    {
        $plat = static fn (string $x): string => strtr(mb_strtolower($x), ['ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ț' => 't']);
        $radacina = $plat(mb_substr($eticheta, 0, max(4, mb_strlen($eticheta) - 2)));
        return $nume !== '' && $radacina !== '' && str_contains($plat($nume), $radacina);
    }

    /**
     * „Tip în Localitate” (de exemplu „Pensiune în Brașov”); fără localitate doar tipul; null când tipul și localitatea lipsesc.
     * @param array{tip:string, adresa:array{localitate:string}, nume:string} $prop proprietatea din modelul temelor
     */
    public static function locatie(Traducator $t, array $prop): ?string
    {
        $loc = trim((string) ($prop['adresa']['localitate'] ?? ''));
        $tip = self::tip($t, (string) ($prop['tip'] ?? ''), (string) ($prop['nume'] ?? ''));
        return $loc !== '' ? $t->t('seo.tip_localitate', ['tip' => $tip, 'localitate' => $loc]) : ($prop['tip'] !== '' ? $tip : null);
    }

    /** Titlul paginii de început: „{Nume} | {Tip} în {Localitate}”. */
    public static function acasa(Traducator $t, array $prop): string
    {
        $nume = trim((string) $prop['nume']);
        $locatie = self::locatie($t, $prop);
        return self::compune($nume, $locatie, trim((string) ($prop['adresa']['localitate'] ?? '')));
    }

    /**
     * Titlul paginii camerei: „{Cameră} | {Tip} în {Localitate}”. Când camera poartă numele proprietății (o singură unitate),
     * titlul ar fi al paginii de început: primește „prețuri și zile libere” ca să rămână al ei.
     */
    public static function camera(Traducator $t, array $prop, string $camera): string
    {
        $camera = trim($camera);
        $nume = trim((string) $prop['nume']);
        if (self::acelasiNume($camera, $nume)) {
            $camera = $t->t('seo.camera.titlu_nume_identic', ['nume' => $camera]);
        }
        return self::compune($camera, self::locatie($t, $prop), trim((string) ($prop['adresa']['localitate'] ?? '')));
    }

    /** Descrierea implicită a paginii camerei fără text propriu. */
    public static function descriereCamera(Traducator $t, array $prop, string $camera): string
    {
        return self::acelasiNume($camera, (string) $prop['nume'])
            ? $t->t('pagina.camera.descriere_nume_identic', ['camera' => $camera])
            : $t->t('pagina.camera.descriere', ['camera' => $camera, 'nume' => (string) $prop['nume']]);
    }

    /**
     * Descrierea implicită a paginii de început: începe cu tipul și localitatea („Pensiune în Brașov.”), apoi textul gazdei.
     * Textul întreg se taie apoi la sfârșit de propoziție sau de cuvânt (Functii::scurtatText).
     */
    public static function descriereAcasa(Traducator $t, array $prop, int $lungime = 160): string
    {
        $text = trim(($prop['descriere_titlu'] !== '' ? rtrim($prop['descriere_titlu'], '.!? ') . '. ' : '') . implode(' ', $prop['descriere_paragrafe']));
        $locatie = self::locatie($t, $prop);
        $inceput = $locatie !== null ? $locatie . '.' : '';
        return Functii::scurtatText(trim($inceput . ' ' . $text), $lungime);
    }

    /**
     * Textul alternativ al unei poze (SEO-09): „{Categorie} – {Tip} {Nume}, {Localitate}” (de exemplu „Dormitor – Pensiune
     * Casa Verde, Brașov”); $camera (cu alt nume decât proprietatea) se pune înaintea ei. Fără categorie, doar „{Tip} {Nume}, {Localitate}”; fără localitate, „{Categorie} – {Tip} {Nume}”.
     */
    public static function alt(Traducator $t, array $prop, string $categorie, int $n = 0, string $camera = ''): string
    {
        $nume = trim((string) $prop['nume']);
        $tip = (string) ($prop['tip'] ?? '') !== '' && in_array($prop['tip'], self::TIPURI, true) ? $t->t('seo.tip.' . $prop['tip']) : '';
        // Numele care conține deja tipul („Pensiunea Casa Verde”) rămâne singur.
        if ($tip !== '' && self::areTipul($nume, $tip)) {
            $tip = '';
        }
        $loc = trim((string) ($prop['adresa']['localitate'] ?? ''));
        $unitate = trim($tip . ' ' . $nume);
        // La o cameră cu alt nume decât proprietatea, numele camerei vine înaintea proprietății.
        $camera = trim($camera);
        if ($camera !== '' && mb_strtolower($camera) !== mb_strtolower($nume)) {
            $unitate = $camera . ', ' . $unitate;
        }
        $cap = $loc !== '' ? $t->t('seo.alt.cu_localitate', ['unitate' => $unitate, 'localitate' => $loc]) : $unitate;
        $alt = $categorie !== '' ? $t->t('seo.alt.cu_categorie', ['categorie' => $categorie, 'rest' => $cap]) : $cap;
        return $n > 0 && $categorie === '' ? $t->t('seo.alt.cu_numar', ['alt' => $alt, 'n' => (string) $n]) : $alt;
    }

    private static function compune(string $nume, ?string $locatie, string $localitate): string
    {
        if ($nume === '') {
            return $locatie ?? '';
        }
        if ($locatie === null) {
            return $nume;
        }
        $titlu = $nume . ' | ' . $locatie;
        // Prea lung pentru rezultatul din căutare: numele și localitatea.
        if (mb_strlen($titlu) > self::TITLU_MAXIM && $localitate !== '') {
            return $nume . ' | ' . $localitate;
        }
        return $titlu;
    }

    private static function acelasiNume(string $a, string $b): bool
    {
        return $b !== '' && mb_strtolower(trim($a)) === mb_strtolower(trim($b));
    }
}
