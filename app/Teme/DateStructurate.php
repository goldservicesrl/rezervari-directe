<?php

declare(strict_types=1);

namespace Cazo\Teme;

use Cazo\I18n\Format;
use Cazo\I18n\Traducator;
use Cazo\Legal\BlocLegal;
use Cazo\Nucleu\Aplicatie;

defined('CAZO') or exit;

/**
 * Datele structurate ale site-ului (schema.org, JSON-LD), puse de cazo.head() pe pagina de început, pe lista camerelor
 * și pe pagina camerei: proprietatea ca unitate de cazare (tipul după felul proprietății), cu adresa clădirii de pe
 * hartă, coordonatele, contactul publicat, orele, regulile, spațiile comune, clasificarea, anunțurile de pe platforme
 * și camerele cu ocuparea, paturile și suprafața, plus prețul „de la” al fiecăreia ca ofertă. Doar datele pe care site-ul le arată deja: un câmp
 * fără valoare lipsește. Datele operatorului (domiciliul sau sediul, codul fiscal, registrul) rămân afară, la orice
 * formă de organizare; adresa este a proprietății, aceeași ca pe hartă și pe pagina de prezentare.
 *
 * Notele de pe platforme rămân afară: regulile motoarelor de căutare cer ca o notă marcată pe pagină să vină din
 * recenziile lăsate pe site, nu preluată de pe alt site.
 *
 * Blocul e un script de date (`application/ld+json`): browserul nu-l execută, deci CSP-ul paginii rămâne neschimbat.
 * JSON-ul se scrie cu `<`, `>` și `&` ca secvențe \u, deci niciun text al gazdei nu poate închide eticheta.
 */
final class DateStructurate
{
    /** Paginile cu bloc: pagina de început, lista camerelor, pagina camerei. */
    public const PAGINI = ['acasa', 'camere', 'camera'];
    public const POZE_PROPRIETATE = 10;
    public const POZE_CAMERA = 5;
    public const DESCRIERE_MAX = 5000;
    public const LINKURI_MAX = 10;
    public const MONEDA = 'RON';

    public const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    public function __construct(private Aplicatie $app, private ModelVedere $model, private Traducator $t, private string $limba)
    {
    }

    /**
     * Tipul schema.org al proprietății, după felul ales de gazdă: hotelurile, motelurile și hostelurile cu tipul lor;
     * pensiunile și camerele de închiriat în aceeași clădire ca BedAndBreakfast; locuințele închiriate întregi
     * (apartamentul, garsoniera, casa, vila, cabana) ca VacationRental; restul, LodgingBusiness.
     */
    public static function tipProprietate(string $tip): string
    {
        return match ($tip) {
            'hotel', 'hotel_apartament' => 'Hotel',
            'motel' => 'Motel',
            'hostel' => 'Hostel',
            'pensiune', 'pensiune_agroturistica', 'casa_oaspeti', 'camere', 'camera', 'vila_camere', 'cabana_camere' => 'BedAndBreakfast',
            'apartament', 'garsoniera', 'studio', 'casa', 'vila', 'cabana' => 'VacationRental',
            default => 'LodgingBusiness',
        };
    }

    /** Tipul unei camere: HotelRoom în structurile cu camere, Apartment sau House la închirierea întreagă, altfel Accommodation. */
    public static function tipCamera(string $tip): string
    {
        return match (self::tipProprietate($tip)) {
            'Hotel', 'Motel', 'Hostel', 'BedAndBreakfast' => 'HotelRoom',
            'VacationRental' => in_array($tip, ['apartament', 'garsoniera', 'studio'], true) ? 'Apartment' : 'House',
            default => 'Accommodation',
        };
    }

    /**
     * Blocul paginii, ca text JSON gata de pus în <script type="application/ld+json">, sau null pe celelalte pagini.
     * @param ?array $camera camera paginii (modelul temelor), pe pagina camerei
     */
    public function json(string $pagina, ?array $camera = null): ?string
    {
        $d = $this->date($pagina, $camera);
        return $d === null ? null : self::codeaza($d);
    }

    public static function codeaza(array $d): string
    {
        return json_encode($d, self::JSON);
    }

    /** @return ?array{'@context':string, '@graph':list<array>} */
    public function date(string $pagina, ?array $camera = null): ?array
    {
        if (!in_array($pagina, self::PAGINI, true) || ($pagina === 'camera' && $camera === null)) {
            return null;
        }
        $p = $this->model->proprietate();
        $tip = (string) $p['tip'];
        $id = rtrim($this->app->config()->origine(), '/') . '/#proprietate';
        $loc = ['@type' => self::tipProprietate($tip), '@id' => $id, 'name' => $p['nume'], 'url' => $this->app->url()->absolut('/', $this->limba)];
        $descriere = trim(implode("\n", array_filter([$p['descriere_titlu'], ...$p['descriere_paragrafe']], static fn ($x): bool => $x !== '')));
        if ($descriere !== '') {
            $loc['description'] = mb_substr($descriere, 0, self::DESCRIERE_MAX);
        }
        $poze = $this->imagini($p['poze'], self::POZE_PROPRIETATE);
        if ($poze !== []) {
            $loc['image'] = $poze;
        }
        if (($adresa = self::adresa($p['adresa'])) !== null) {
            $loc['address'] = $adresa;
        }
        if (is_array($p['coordonate'])) {
            $loc['geo'] = ['@type' => 'GeoCoordinates', 'latitude' => $p['coordonate']['lat'], 'longitude' => $p['coordonate']['lng']];
        }
        if (trim($p['contact']['telefon']) !== '') {
            $loc['telephone'] = trim($p['contact']['telefon']);
        }
        if (trim($p['contact']['email']) !== '') {
            $loc['email'] = trim($p['contact']['email']);
        }
        $camere = $this->model->camere();
        $preturi = array_values(array_filter(array_map(static fn (array $c): ?int => $c['pret_de_la']['suma'] ?? null, $camere), 'is_int'));
        if ($preturi !== []) {
            $loc['priceRange'] = $this->t->t('camera.pret_de_la', ['suma' => Format::baniOaspete(min($preturi), $this->limba)]);
            $loc['currenciesAccepted'] = self::MONEDA;
        }
        if (($ora = self::ora($p['ore']['checkin_de_la'])) !== null) {
            $loc['checkinTime'] = $ora;
        }
        if (($ora = self::ora($p['ore']['plecare_pana_la'])) !== null) {
            $loc['checkoutTime'] = $ora;
        }
        if ($camere !== [] && $loc['@type'] !== 'VacationRental') {
            $loc['numberOfRooms'] = array_sum(array_map(static fn (array $c): int => max(1, (int) $c['unitati']), $camere));
        }
        $dotari = [];
        foreach ($p['spatii_comune'] as $s) {
            if (trim((string) $s['eticheta']) !== '') {
                $dotari[] = self::dotare((string) $s['eticheta']);
            }
        }
        if ($dotari !== []) {
            $loc['amenityFeature'] = $dotari;
        }
        if (is_bool($p['reguli_casa']['animale'] ?? null)) {
            $loc['petsAllowed'] = $p['reguli_casa']['animale'];
        }
        if (is_bool($p['reguli_casa']['fumat'] ?? null)) {
            $loc['smokingAllowed'] = $p['reguli_casa']['fumat'];
        }
        $loc['availableLanguage'] = array_values($this->app->config()->limbi());
        $loc += $this->clasificare();
        if (($linkuri = $this->linkuri()) !== []) {
            $loc['sameAs'] = $linkuri;
        }
        if ($camere !== []) {
            $loc['containsPlace'] = array_map(fn (array $c): array => $this->camera($c, $tip, false), $camere);
            // Prețul „de la” al fiecărei camere, ca ofertă a proprietății (schema.org pune `offers` doar pe produse și
            // servicii; o unitate de cazare primește oferta prin `makesOffer`, cu camera în `itemOffered`).
            $oferte = array_values(array_filter(array_map(fn (array $c): ?array => $this->oferta($c), $camere)));
            if ($oferte !== []) {
                $loc['makesOffer'] = $oferte;
            }
        }
        $graf = [$loc];
        if ($pagina === 'camera') {
            $graf[] = $this->camera($camera, $tip, true) + ['containedInPlace' => ['@id' => $id]];
        }
        return ['@context' => 'https://schema.org', '@graph' => $graf];
    }

    /** O cameră: pe scurt în lista proprietății, întreagă (descrierea, pozele, dotările) pe pagina ei. */
    private function camera(array $c, string $tip, bool $intreaga): array
    {
        $url = $this->absolut((string) $c['url']);
        $r = ['@type' => self::tipCamera($tip), '@id' => $url . '#camera', 'name' => $c['titlu'], 'url' => $url];
        if ($intreaga && trim((string) $c['descriere']) !== '') {
            $r['description'] = mb_substr(trim((string) $c['descriere']), 0, self::DESCRIERE_MAX);
        }
        $poze = $this->imagini($c['poze'], $intreaga ? self::POZE_CAMERA : 1);
        if ($poze !== []) {
            $r['image'] = $intreaga ? $poze : $poze[0];
        }
        if (is_int($c['oaspeti_max']) && $c['oaspeti_max'] > 0) {
            $r['occupancy'] = ['@type' => 'QuantitativeValue', 'maxValue' => $c['oaspeti_max'], 'unitCode' => 'C62'];
        }
        $paturi = [];
        foreach ($c['paturi'] as $pat) {
            $nume = trim((string) preg_replace('~^\d+ × ~u', '', (string) $pat['eticheta']));
            if ($nume !== '') {
                $paturi[] = ['@type' => 'BedDetails', 'numberOfBeds' => (int) $pat['numar'], 'typeOfBed' => $nume];
            }
        }
        if ($paturi !== []) {
            $r['bed'] = $paturi;
        }
        if (is_int($c['suprafata_mp']) && $c['suprafata_mp'] > 0) {
            $r['floorSize'] = ['@type' => 'QuantitativeValue', 'value' => $c['suprafata_mp'], 'unitCode' => 'MTK'];
        }
        if ($intreaga) {
            $dotari = [];
            foreach (array_slice($c['dotari'], 0, 50) as $d) {
                if (trim((string) $d) !== '') {
                    $dotari[] = self::dotare(trim((string) $d));
                }
            }
            if ($dotari !== []) {
                $r['amenityFeature'] = $dotari;
            }
        }
        return $r;
    }

    /** Oferta camerei: prețul „de la” pe noapte (minPrice, pe o zi), cu camera în itemOffered; null fără preț. */
    private function oferta(array $c): ?array
    {
        if (!is_array($c['pret_de_la'])) {
            return null;
        }
        $url = $this->absolut((string) $c['url']);
        $pret = self::pret((int) $c['pret_de_la']['suma']);
        return ['@type' => 'Offer', 'itemOffered' => ['@id' => $url . '#camera'], 'url' => $url, 'price' => $pret, 'priceCurrency' => self::MONEDA,
            'description' => (string) $c['pret_de_la']['text'],
            'priceSpecification' => ['@type' => 'UnitPriceSpecification', 'minPrice' => $pret, 'priceCurrency' => self::MONEDA,
                'referenceQuantity' => ['@type' => 'QuantitativeValue', 'value' => 1, 'unitCode' => 'DAY']]];
    }

    private function absolut(string $url): string
    {
        return str_starts_with($url, '/') ? rtrim($this->app->config()->origine(), '/') . $url : $url;
    }

    /** Adresele absolute ale pozelor (varianta JPEG cea mai mare, până la 1440 px), cele derivate deja. @return list<string> */
    private function imagini(array $poze, int $max): array
    {
        $r = [];
        foreach ($poze as $p) {
            if (count($r) >= $max) {
                break;
            }
            $d = is_string($p['sha'] ?? null) ? $this->app->ecPoze()->pentruTema($p['sha']) : null;
            if (is_array($d) && isset($d['surse']['jpg']) && $d['surse']['jpg'] !== []) {
                $j = $d['surse']['jpg'];
                $r[] = rtrim($this->app->config()->origine(), '/') . ($j[1440] ?? end($j));
            }
        }
        return array_values(array_unique($r));
    }

    /** Adresa clădirii, ca pe hartă (fără scară, etaj și apartament), sau null fără stradă și localitate. */
    private static function adresa(array $a): ?array
    {
        if (trim($a['strada']) === '' && trim($a['localitate']) === '') {
            return null;
        }
        return array_filter(['@type' => 'PostalAddress', 'streetAddress' => trim($a['strada']), 'addressLocality' => trim($a['localitate']),
            'addressRegion' => trim($a['judet']), 'addressCountry' => 'RO'], static fn (string $x): bool => $x !== '');
    }

    /** „14:00” → „14:00:00”, sau null. */
    private static function ora(string $o): ?string
    {
        return preg_match('~^([01]\d|2[0-3]):[0-5]\d$~', $o) ? $o . ':00' : null;
    }

    private static function dotare(string $nume): array
    {
        return ['@type' => 'LocationFeatureSpecification', 'name' => $nume, 'value' => true];
    }

    /** Suma în lei, ca număr: 25000 de bani → 250, 25050 → 250.5. */
    private static function pret(int $bani): int|float
    {
        return $bani % 100 === 0 ? intdiv($bani, 100) : round($bani / 100, 2);
    }

    /**
     * Clasificarea, aceleași rânduri ca în blocul legal: fiecare document ca Certification (rândul și numărul), iar
     * stelele certificatului pentru toată proprietatea ca starRating (florile pensiunilor agroturistice rămân în rând).
     */
    private function clasificare(): array
    {
        $legal = new BlocLegal($this->app, $this->t, $this->limba);
        $randuri = $legal->clasificari();
        if ($randuri === []) {
            return [];
        }
        $documente = $legal->documente();
        $r = ['hasCertification' => []];
        foreach ($randuri as $i => $text) {
            $c = ['@type' => 'Certification', 'name' => $text];
            $numar = isset($documente[$i]) ? trim((string) $documente[$i]['numar']) : ($documente === [] ? (string) $legal->operator()['certificat_clasificare'] : '');
            if ($numar !== '') {
                $c['certificationIdentification'] = $numar;
            }
            $r['hasCertification'][] = $c;
        }
        foreach ($documente as $d) {
            $tip = is_string($d['tip_structura'] ?? null) ? $d['tip_structura'] : '';
            if ($d['fel'] === 'certificat' && is_int($d['categorie'] ?? null) && $d['categorie'] >= 1 && $d['categorie'] <= 5
                && ($d['camere'] ?? []) === [] && !BlocLegal::agroturistic($tip)) {
                $r['starRating'] = ['@type' => 'Rating', 'ratingValue' => $d['categorie']];
                break;
            }
        }
        return $r;
    }

    /** Anunțurile publice ale proprietății pe platforme (sameAs), doar adrese https valide. @return list<string> */
    private function linkuri(): array
    {
        $r = [];
        foreach ((array) ($this->app->ecOglinda()->corp('proprietate')['linkuri_platforme'] ?? []) as $l) {
            $u = is_array($l) && is_string($l['url'] ?? null) ? trim($l['url']) : '';
            if ($u !== '' && strlen($u) <= 500 && str_starts_with(strtolower($u), 'https://') && filter_var($u, FILTER_VALIDATE_URL) !== false
                && !preg_match('~[\x00-\x20"<>\\\\]~', $u)) {
                $r[] = $u;
            }
        }
        return array_slice(array_values(array_unique($r)), 0, self::LINKURI_MAX);
    }
}
