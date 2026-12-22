<?php

declare(strict_types=1);

namespace Cazo\Plati;

use Cazo\EasyCheck\Client;
use Cazo\EasyCheck\EroareApi;
use Cazo\EasyCheck\EroareTransport;
use Cazo\Joburi\Coada;
use Cazo\Nucleu\Aplicatie;
use Cazo\Nucleu\Ceas;

defined('CAZO') or exit;

/**
 * Taxa locală plătită online după fișa de check-in (15.12.2026):
 * EasyCheck calculează suma și semnează linkul `/taxa/{jeton}` (jeton hexazecimal de 64 de caractere, fără date personale); acest site
 *  1. verifică jetonul la EasyCheck (`GET /taxa/{jeton}`: de_platit, platita, expirat, indisponibil) și află suma de acolo;
 *  2. creează sesiunea Checkout cu cheia Stripe a gazdei (această instalare): `mode=payment`, RON, captură IMEDIATĂ (nu reținere ca la
 *     rezervări), numele „Taxa de promovare turistică”, referința fără date personale în `metadata.taxa` și `client_reference_id`;
 *  3. după plată (întoarcerea oaspetelui sau anunțul Stripe) citește sesiunea din Stripe (anunțul e doar un semnal), verifică suma
 *     și referința și o raportează la EasyCheck (`POST /taxa/{jeton}/plata`, `incasare_confirmata`), cu reluări din cron (`ec:taxa`).
 * EasyCheck nu primește nicio cheie Stripe și nu vorbește cu Stripe: banii intră direct în contul gazdei. Sesiunea deschisă a unui link
 * se refolosește (idempotență pe jeton); una nouă o expiră explicit pe cea veche, iar plata unei sesiuni vechi (id-ul din întoarcere sau din
 * eveniment, cu referința și suma) se recunoaște oricând (`taxa_sesiuni`). Rambursările și contestările plăților de taxă (`charge.refunded`,
 * `charge.dispute.*`) se citesc din Stripe și se raportează la EasyCheck prin aceeași coadă cu reluări (`taxa_raportari`), la fel și a doua
 * plată pe același link. Nicio dată personală în Stripe: numele produsului și referința, atât.
 */
final class TaxaOnline
{
    public const JOB = 'ec:taxa';
    /** Expirarea sesiunii Checkout (minimul Stripe), ca la rezervări. */
    public const EXPIRARE = 1800;
    /** Cât se reia raportul spre EasyCheck (zile): ca rapoartele plăților rezervărilor. */
    public const VIATA = 7 * 86400;
    /** Cât ține minte răspunsul „nu se poate plăti” al unui link (secunde): boții nu consumă bugetul cheii API. */
    public const MEMORIE = 300;
    /** Verificările spre EasyCheck pe minut, pe tot site-ul (fără cele din memorie). */
    public const LIMITA_GLOBALA = 120;

    /** Ultima confirmare n-a putut citi sesiunea din Stripe (eroare trecătoare): anunțul se reia din cron, plata nu se pierde. */
    private bool $eroareCitire = false;

    public function __construct(private Aplicatie $app)
    {
    }

    /** PURĂ: jetonul are forma semnată de EasyCheck (64 de caractere hexazecimale)? */
    public static function jetonValid(string $j): bool
    {
        return preg_match('/^[0-9a-f]{64}\z/', $j) === 1;
    }

    /** PURĂ: referința sejurului (aceeași formulă ca în EasyCheck, `taxaon_referinta`): fără nimic personal. */
    public static function referinta(string $jeton): string
    {
        return 'tx_' . substr(hash('sha256', $jeton), 0, 24);
    }

    /** Plata cu cardul merge pe acest site: cheia Stripe salvată, fără motive de oprire, cheie EasyCheck în afara modului local. */
    public function disponibila(): bool
    {
        try {
            return !$this->app->modLocal() && $this->app->cheieEc() !== null && $this->app->stripe()->configurat() && $this->app->modPlata()->vreaCard()
                && $this->app->modPlata()->motive() === [];
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Starea linkului, de la EasyCheck: ['stare' => de_platit | platita | expirat | indisponibil | eroare, 'date' => corpul].
     * „eroare”: EasyCheck n-a răspuns (rețea, 5xx, pauză): oaspetele reîncearcă. Un răspuns definitiv „nu se poate plăti” (jeton străin,
     * expirat, funcție oprită) se ține minte MEMORIE secunde: boții care ciocănesc jetoane nu mai consumă bugetul cheii API, iar toate
     * verificările spre EasyCheck au și un plafon comun pe minut.
     * @return array{stare:string, date:array}
     */
    public function verifica(string $jeton): array
    {
        $lim = $this->app->limitator();
        $mem = 'taxa:ind:' . substr(hash('sha256', $jeton), 0, 32);
        if ($lim->numar($mem, self::MEMORIE) > 0) {
            return ['stare' => 'indisponibil', 'date' => []];
        }
        if (!$lim->incearca('taxa:ec:global', self::LIMITA_GLOBALA, 60)) {
            return ['stare' => 'eroare', 'date' => []];
        }
        $r = $this->citesteEc($jeton);
        if ($r['stare'] === 'indisponibil' || $r['stare'] === 'expirat') {
            $lim->inregistreaza($mem, self::MEMORIE);
        }
        return $r;
    }

    /** @return array{stare:string, date:array} */
    private function citesteEc(string $jeton): array
    {
        try {
            $r = $this->app->ecClient()->citeste('/taxa/' . $jeton);
        } catch (EroareApi $e) {
            // 404: jeton străin, altă cheie sau funcție oprită; orice altă eroare definitivă la fel: linkul nu se poate folosi.
            return ['stare' => $e->raspuns->status >= 500 || $e->raspuns->status === 429 ? 'eroare' : 'indisponibil', 'date' => []];
        } catch (EroareTransport) {
            return ['stare' => 'eroare', 'date' => []];
        }
        $j = $r->json() ?? [];
        $stare = in_array($j['stare'] ?? null, ['de_platit', 'platita', 'expirat', 'indisponibil'], true) ? (string) $j['stare'] : 'indisponibil';
        if ($stare === 'de_platit' && (!is_int($j['suma'] ?? null) || $j['suma'] <= 0 || ($j['moneda'] ?? 'RON') !== 'RON'
                || ($j['referinta'] ?? null) !== self::referinta($jeton))) {
            return ['stare' => 'indisponibil', 'date' => []];
        }
        return ['stare' => $stare, 'date' => $j];
    }

    /** Rândul linkului din baza site-ului (după referință), sau null. */
    public function rand(string $jeton): ?array
    {
        return $this->app->baza()->rand('SELECT * FROM {taxa_plati} WHERE ref = ?', [self::referinta($jeton)]);
    }

    /**
     * Rândul linkului, creat la prima deschidere fără cursă: INSERT-ul care pică pe cheia unică (altă cerere a fost mai rapidă) se ignoră, apoi
     * rândul se citește. Sesiunea nouă pleacă doar din rândul citit.
     */
    private function asigura(string $jeton, int $suma): array
    {
        $ref = self::referinta($jeton);
        $acum = $this->app->ceas()->moment();
        try {
            $this->app->baza()->insereaza('taxa_plati', ['ref' => $ref, 'jeton' => $jeton, 'suma' => $suma, 'stare' => 'sesiune', 'incercare' => 0, 'creat_la' => $acum, 'actualizat_la' => $acum]);
        } catch (\PDOException $e) {
            if (!$this->app->baza()->esteDuplicat($e)) {
                throw $e;
            }
        }
        return $this->app->baza()->rand('SELECT * FROM {taxa_plati} WHERE ref = ?', [$ref]) ?? throw new \RuntimeException('Rândul taxei lipsește.');
    }

    /**
     * Sesiunea de plată a linkului: cea deschisă și neexpirată se refolosește; altfel una nouă (cu o încercare mai mult în cheia de
     * idempotență), iar cea veche se expiră explicit la Stripe (o singură sesiune deschisă pe link). Dacă sesiunea veche s-a plătit între
     * timp, nu se mai deschide alta: ['platita' => true]. Serializat pe link (zăvor), ca două cereri simultane să nu creeze două sesiuni.
     * $date = răspunsul verificat al EasyCheck. Aruncă EroareStripe la o eroare de la Stripe.
     * @return array{url:string, platita:bool, ocupat:bool}
     */
    public function sesiune(string $jeton, array $date, string $limba, string $succes, string $renuntare): array
    {
        $ref = self::referinta($jeton);
        $r = $this->app->zavor()->cuZavor('taxa-sesiune:' . $ref, 30, fn (): array => $this->sesiuneSub($jeton, $date, $limba, $succes, $renuntare));
        return $r[0] === true ? $r[1] : ['url' => '', 'platita' => false, 'ocupat' => true];
    }

    /** @return array{url:string, platita:bool, ocupat:bool} */
    private function sesiuneSub(string $jeton, array $date, string $limba, string $succes, string $renuntare): array
    {
        $b = $this->app->baza();
        $suma = (int) $date['suma'];
        $x = $this->asigura($jeton, $suma);
        $ref = (string) $x['ref'];
        if ($x['stare'] === 'platita') {
            return ['url' => '', 'platita' => true, 'ocupat' => false];
        }
        if ($x['stare'] === 'sesiune' && (int) $x['suma'] === $suma && is_string($x['url']) && $x['expira_la'] !== null
            && Ceas::dinMoment((string) $x['expira_la']) > $this->app->ceas()->acum() + 120) {
            return ['url' => (string) $x['url'], 'platita' => false, 'ocupat' => false];
        }
        // Sesiunea veche se închide înainte de una nouă: expirată la Stripe sau, dacă s-a plătit între timp, plata se recunoaște.
        if (is_string($x['stripe_sesiune']) && $x['stripe_sesiune'] !== '') {
            $c = $this->inchide($x, (string) $x['stripe_sesiune']);
            if ($c === 'platita') {
                return ['url' => '', 'platita' => true, 'ocupat' => false];
            }
            if ($c === 'eroare') {
                throw new EroareStripe('Sesiunea veche nu a putut fi închisă.', 'inchidere');
            }
        }
        $acum = $this->app->ceas()->moment();
        $b->executa("UPDATE {taxa_plati} SET suma = ?, stare = 'sesiune', incercare = incercare + 1, actualizat_la = ? WHERE ref = ?", [$suma, $acum, $ref]);
        $incercare = (int) $b->valoare('SELECT incercare FROM {taxa_plati} WHERE ref = ?', [$ref]);
        $nume = 'Taxa de promovare turistică' . (is_string($date['proprietate'] ?? null) && $date['proprietate'] !== '' ? ' - ' . $date['proprietate'] : '')
            . (is_string($date['sosire'] ?? null) && is_string($date['plecare'] ?? null) ? ', ' . $date['sosire'] . ' - ' . $date['plecare'] : '');
        $expira = $this->app->ceas()->acum() + self::EXPIRARE + 60;
        $param = [
            'mode' => 'payment',
            'currency' => 'ron',
            'line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'ron', 'unit_amount' => $suma, 'product_data' => ['name' => mb_substr($nume, 0, 250)]]]],
            // Captură imediată: fără `capture_method` (implicit automat), spre deosebire de rezervări.
            'payment_intent_data' => ['description' => mb_substr($nume, 0, 250), 'metadata' => ['taxa' => $ref]],
            'metadata' => ['taxa' => $ref],
            'client_reference_id' => $ref,
            'locale' => $limba === 'en' ? 'en' : 'ro',
            'submit_type' => 'pay',
            'expires_at' => $expira,
            'success_url' => $succes,
            'cancel_url' => $renuntare,
        ];
        $idem = 'tax-' . $ref . '-' . $incercare;
        $s = null;
        for ($i = 0; $i < 2; $i++) {
            try {
                $s = $this->app->stripe()->client()->post('/v1/checkout/sessions', $param, $idem);
                break;
            } catch (EroareStripe $e) {
                if (!$e->tranzitorie() || $i === 1) {
                    $b->executa("UPDATE {taxa_plati} SET stare = 'esuata', actualizat_la = ? WHERE ref = ?", [$this->app->ceas()->moment(), $ref]);
                    throw $e;
                }
            }
        }
        if (!is_string($s['id'] ?? null) || !is_string($s['url'] ?? null) || !str_starts_with($s['url'], 'https://')) {
            $b->executa("UPDATE {taxa_plati} SET stare = 'esuata', actualizat_la = ? WHERE ref = ?", [$this->app->ceas()->moment(), $ref]);
            throw new EroareStripe('Sesiunea Checkout are o formă neașteptată.', 'forma');
        }
        $moment = $this->app->ceas()->moment();
        $b->executa('UPDATE {taxa_plati} SET stripe_sesiune = ?, url = ?, expira_la = ?, actualizat_la = ? WHERE ref = ?',
            [$s['id'], mb_substr($s['url'], 0, 500), Ceas::formateaza((int) ($s['expires_at'] ?? $expira)), $moment, $ref]);
        try {
            $b->insereaza('taxa_sesiuni', ['ref' => $ref, 'sesiune' => $s['id'], 'suma' => $suma, 'stare' => 'deschisa', 'creat_la' => $moment, 'actualizat_la' => $moment]);
        } catch (\PDOException $e) {
            if (!$b->esteDuplicat($e)) {
                throw $e;
            }
        }
        return ['url' => $s['url'], 'platita' => false, 'ocupat' => false];
    }

    /**
     * Închide sesiunea veche $sesiune a rândului $x înainte de una nouă: o expiră la Stripe (`POST /v1/checkout/sessions/{id}/expire`); dacă
     * Stripe spune că nu mai e deschisă, o citește (poate s-a plătit). Întoarce `expirata`, `platita` sau `eroare` (nu se știe în ce stare e).
     */
    private function inchide(array $x, string $sesiune): string
    {
        $client = $this->app->stripe()->client();
        try {
            $client->post('/v1/checkout/sessions/' . $sesiune . '/expire', [], 'exp-' . $sesiune);
            $this->marcheazaSesiune((string) $x['ref'], $sesiune, 'expirata');
            return 'expirata';
        } catch (EroareStripe) {
            // nu mai e deschisă (plătită sau expirată) sau Stripe n-a răspuns: se citește mai jos
        }
        $c = $this->citesteSesiune($x, $sesiune);
        return match ($c) {
            'platita' => 'platita',
            'expirata' => 'expirata',
            default => 'eroare',
        };
    }

    private function marcheazaSesiune(string $ref, string $sesiune, string $stare, ?string $pi = null): void
    {
        $b = $this->app->baza();
        $acum = $this->app->ceas()->moment();
        try {
            $b->insereaza('taxa_sesiuni', ['ref' => $ref, 'sesiune' => $sesiune, 'suma' => (int) ($b->valoare('SELECT suma FROM {taxa_plati} WHERE ref = ?', [$ref]) ?? 0),
                'stare' => $stare, 'stripe_pi' => $pi, 'creat_la' => $acum, 'actualizat_la' => $acum]);
        } catch (\PDOException $e) {
            if (!$b->esteDuplicat($e)) {
                throw $e;
            }
            $b->executa('UPDATE {taxa_sesiuni} SET stare = ?, stripe_pi = COALESCE(?, stripe_pi), actualizat_la = ? WHERE sesiune = ?', [$stare, $pi, $acum, $sesiune]);
        }
        if ($stare === 'expirata') {
            $b->executa("UPDATE {taxa_plati} SET stare = 'expirata', actualizat_la = ? WHERE ref = ? AND stripe_sesiune = ? AND stare = 'sesiune'", [$acum, $ref, $sesiune]);
        }
    }

    /** Sesiunea e a acestui link? Cele din `taxa_sesiuni` și cea curentă din rând (rândurile dinaintea migrării 0102). */
    private function sesiuneCunoscuta(array $x, string $sesiune): bool
    {
        return (is_string($x['stripe_sesiune']) && hash_equals((string) $x['stripe_sesiune'], $sesiune))
            || $this->app->baza()->valoare('SELECT 1 FROM {taxa_sesiuni} WHERE sesiune = ? AND ref = ?', [$sesiune, $x['ref']]) !== null;
    }

    /**
     * Citește din Stripe sesiunea $sesiune a rândului $x și hotărăște: `platita` (plata verificată: referința, plata făcută și suma, pusă
     * în rând sau raportată ca a doua plată), `expirata`, `deschisa` sau `eroare` (Stripe n-a răspuns) / `straina` (nu e a acestui link).
     */
    private function citesteSesiune(array $x, string $sesiune): string
    {
        $b = $this->app->baza();
        $cunoscut = $b->rand('SELECT stare, stripe_pi FROM {taxa_sesiuni} WHERE sesiune = ?', [$sesiune]);
        if ($cunoscut !== null && $cunoscut['stare'] === 'platita') {
            return 'platita';   // deja confirmată și raportată: nu se mai întreabă Stripe
        }
        try {
            $s = $this->app->stripe()->client()->get('/v1/checkout/sessions/' . $sesiune, ['expand' => ['payment_intent']]);
        } catch (EroareStripe $e) {
            if ($e->tranzitorie()) {
                $this->eroareCitire = true;
                return 'eroare';
            }
            return 'straina';
        }
        if (($s['id'] ?? null) !== $sesiune) {
            return 'straina';
        }
        $pi = is_array($s['payment_intent'] ?? null) ? $s['payment_intent'] : [];
        $potrivit = ($s['client_reference_id'] ?? null) === $x['ref'] && ($s['metadata']['taxa'] ?? null) === $x['ref'];
        if (!$potrivit) {
            return 'straina';
        }
        if (($s['status'] ?? '') === 'complete' && ($s['payment_status'] ?? '') === 'paid' && ($pi['status'] ?? '') === 'succeeded'
            && (int) ($pi['amount_received'] ?? 0) === (int) $x['suma'] && is_string($pi['id'] ?? null)) {
            $this->inregistreazaPlata($x, $sesiune, (string) $pi['id']);
            return 'platita';
        }
        if (($s['status'] ?? '') === 'expired') {
            $this->marcheazaSesiune((string) $x['ref'], $sesiune, 'expirata');
            return 'expirata';
        }
        return 'deschisa';
    }

    /**
     * Plata verificată a sesiunii $sesiune (PaymentIntent $pi): prima plată a linkului pune rândul pe `platita` și pornește raportul din
     * `taxa_plati`; o a doua plată (altă sesiune plătită) se raportează la EasyCheck ca încasare nouă, pentru alerta de restituire.
     */
    private function inregistreazaPlata(array $x, string $sesiune, string $pi): void
    {
        $b = $this->app->baza();
        $acum = $this->app->ceas()->moment();
        $this->marcheazaSesiune((string) $x['ref'], $sesiune, 'platita', $pi);
        $u = $b->executa("UPDATE {taxa_plati} SET stare = 'platita', stripe_pi = ?, platit_la = ?, raport = 'de_trimis', raport_urmatoarea = ?, actualizat_la = ?
            WHERE ref = ? AND stare <> 'platita'", [$pi, $acum, $acum, $acum, $x['ref']]);
        if ($u->rowCount() > 0) {
            $this->raporteaza((string) $x['ref']);
            return;
        }
        $prima = $b->valoare('SELECT stripe_pi FROM {taxa_plati} WHERE ref = ?', [$x['ref']]);
        if ($prima !== $pi) {
            $r = $this->pune((string) $x['ref'], 'incasare_confirmata', $pi, (int) $x['suma'], null, 'inc-' . substr(hash('sha256', $pi), 0, 40));
            if ($r) {
                $this->raporteazaRaportari();
            }
        }
    }

    /**
     * Confirmă plata din Stripe. Cu $sesiune (întoarcerea oaspetelui sau anunțul Stripe: id-ul din eveniment) se verifică ACEA sesiune,
     * dacă e una a linkului; fără, toate sesiunile deschise ale linkului. Verificarea cere referința, plata făcută și suma. Întoarce
     * `platita` (linkul e plătit, prin oricare sesiune), `neplatita` (încă deschisă sau eșuată) sau `necunoscuta`.
     */
    public function confirma(string $jeton, ?string $sesiune = null): string
    {
        $this->eroareCitire = false;
        $x = $this->rand($jeton);
        if ($x === null || ($sesiune !== null && !$this->sesiuneCunoscuta($x, $sesiune))) {
            return 'necunoscuta';
        }
        if ($sesiune === null && $x['stare'] === 'platita') {
            return 'platita';
        }
        $de = $sesiune !== null ? [$sesiune] : array_map(static fn (array $r): string => (string) $r['sesiune'],
            $this->app->baza()->toate("SELECT sesiune FROM {taxa_sesiuni} WHERE ref = ? AND stare = 'deschisa' ORDER BY id DESC LIMIT 5", [$x['ref']]));
        if ($sesiune === null && is_string($x['stripe_sesiune']) && !in_array($x['stripe_sesiune'], $de, true)) {
            $de[] = (string) $x['stripe_sesiune'];
        }
        foreach ($de as $sid) {
            $this->citesteSesiune($x, $sid);
        }
        $x = $this->rand($jeton);
        return $x !== null && $x['stare'] === 'platita' ? 'platita' : 'neplatita';
    }

    /** Anunțul Stripe e al taxei locale? Sesiunea ei (`metadata.taxa`) sau o rambursare ori contestare a unei plăți de taxă (după PaymentIntent). */
    public function esteAnuntTaxa(array $e): bool
    {
        $o = (array) ($e['data']['object'] ?? []);
        if (is_string($o['metadata']['taxa'] ?? null) || ($o['taxa'] ?? false) === true) {
            return true;
        }
        $tip = (string) ($e['type'] ?? '');
        $pi = self::piDin($o);
        return str_starts_with($tip, 'charge.') && $pi !== null && $this->refDupaPi($pi) !== null;
    }

    private static function piDin(array $o): ?string
    {
        $pi = $o['payment_intent'] ?? null;
        $pi = is_array($pi) ? ($pi['id'] ?? null) : $pi;
        return is_string($pi) && preg_match('~^pi_[A-Za-z0-9_]{1,200}$~', $pi) ? $pi : null;
    }

    /** Referința linkului unei plăți (după PaymentIntent), din prima plată sau dintr-o a doua. */
    private function refDupaPi(string $pi): ?string
    {
        $b = $this->app->baza();
        $r = $b->valoare('SELECT ref FROM {taxa_plati} WHERE stripe_pi = ?', [$pi]) ?? $b->valoare('SELECT ref FROM {taxa_sesiuni} WHERE stripe_pi = ?', [$pi]);
        return is_string($r) ? $r : null;
    }

    /**
     * Anunțul Stripe al unei taxe: sesiune (`checkout.session.*`: se verifică sesiunea din eveniment, cu referința și suma), rambursare
     * (`charge.refunded`, `charge.refund.updated`) sau contestare (`charge.dispute.*`): doar semnal, starea se citește din Stripe. Întoarce
     * false când anunțul trebuie reluat (zăvorul ocupat sau Stripe n-a răspuns).
     */
    public function dinAnunt(array $e): bool
    {
        $tip = (string) ($e['type'] ?? '');
        $o = (array) ($e['data']['object'] ?? []);
        if (str_starts_with($tip, 'charge.')) {
            return $this->dinAnuntBani($e, $tip, $o);
        }
        $ref = $o['metadata']['taxa'] ?? null;
        if (!is_string($ref) || !preg_match('~^tx_[0-9a-f]{24}\z~', $ref) || !str_starts_with($tip, 'checkout.session.')) {
            return true;
        }
        $x = $this->app->baza()->rand('SELECT * FROM {taxa_plati} WHERE ref = ?', [$ref]);
        $sesiune = $o['id'] ?? null;
        if ($x === null || !is_string($sesiune) || !str_starts_with($sesiune, 'cs_')) {
            return true;
        }
        $r = $this->app->zavor()->cuZavor('taxa:' . $ref, 60, fn (): bool => $this->confirma((string) $x['jeton'], $sesiune) === 'platita' || !$this->eroareCitire);
        return $r[0] === true && $r[1] === true;
    }

    /**
     * Rambursarea sau contestarea unei plăți de taxă: citește plata din Stripe (PaymentIntent cu încărcarea) sau contestarea, verifică
     * suma plății și pune un raport spre EasyCheck (cu reluări). Fără raport nou când nu s-a schimbat nimic față de ultimul trimis.
     */
    private function dinAnuntBani(array $e, string $tip, array $o): bool
    {
        $pi = self::piDin($o);
        $ref = $pi !== null ? $this->refDupaPi($pi) : null;
        if ($pi === null || $ref === null) {
            return true;
        }
        $evt = is_string($e['id'] ?? null) ? $e['id'] : hash('sha256', $tip . $pi . json_encode($o));
        $r = $this->app->zavor()->cuZavor('taxa:' . $ref, 60, function () use ($tip, $o, $pi, $ref, $evt): bool {
            $x = $this->app->baza()->rand('SELECT * FROM {taxa_plati} WHERE ref = ?', [$ref]);
            if ($x === null) {
                return true;
            }
            if (str_starts_with($tip, 'charge.dispute.')) {
                return $this->contestare($x, $pi, $o, $evt);
            }
            return $this->rambursare($x, $pi, $evt);
        });
        if ($r[0] === true && $r[1] === true) {
            $this->raporteazaRaportari();
        }
        return $r[0] === true && $r[1] === true;
    }

    /** Rambursarea plății $pi: totalul rambursat din încărcarea citită la Stripe. false = Stripe n-a răspuns, anunțul se reia. */
    private function rambursare(array $x, string $pi, string $evt): bool
    {
        try {
            $p = $this->app->stripe()->client()->get('/v1/payment_intents/' . $pi, ['expand' => ['latest_charge']]);
        } catch (EroareStripe $e) {
            return !$e->tranzitorie();
        }
        $c = is_array($p['latest_charge'] ?? null) ? $p['latest_charge'] : [];
        $suma = (int) ($p['amount_received'] ?? 0);
        $ramb = $c['amount_refunded'] ?? null;
        if (($p['id'] ?? null) !== $pi || !is_int($ramb) || $ramb < 0 || $suma <= 0 || $ramb > $suma) {
            return true;
        }
        $ultima = $this->app->baza()->valoare("SELECT suma FROM {taxa_raportari} WHERE ref = ? AND tip = 'rambursare' AND pi = ? ORDER BY id DESC LIMIT 1", [$x['ref'], $pi]);
        if (($ultima === null ? 0 : (int) $ultima) === $ramb) {
            return true;   // nimic nou față de ultimul raport
        }
        $this->pune((string) $x['ref'], 'rambursare', $pi, $ramb, null, 'rb-' . substr(hash('sha256', $evt . $pi), 0, 40));
        return true;
    }

    /** Contestarea plății $pi, din Stripe (fără permisiunea de citire, din obiectul semnat al anunțului). */
    private function contestare(array $x, string $pi, array $o, string $evt): bool
    {
        $id = is_string($o['id'] ?? null) && preg_match('~^(dp|du)_[A-Za-z0-9_]{1,60}$~', $o['id']) ? $o['id'] : null;
        if ($id === null) {
            return true;
        }
        $d = $o;
        try {
            $d = $this->app->stripe()->client()->get('/v1/disputes/' . $id);
        } catch (EroareStripe $e) {
            if ($e->tranzitorie()) {
                return false;
            }
        }
        $stare = Contestari::stareEc((string) ($d['status'] ?? ''));
        $suma = is_int($d['amount'] ?? null) ? min($d['amount'], (int) $x['suma']) : 0;
        if ($stare === null || $suma <= 0) {
            return true;   // întrebările băncii (`warning_*`) nu rețin nimic
        }
        $ultima = $this->app->baza()->valoare("SELECT contestare FROM {taxa_raportari} WHERE ref = ? AND tip = 'contestare' AND pi = ? ORDER BY id DESC LIMIT 1", [$x['ref'], $pi]);
        if ($ultima === $stare) {
            return true;
        }
        $this->pune((string) $x['ref'], 'contestare', $pi, $suma, $stare, 'ct-' . substr(hash('sha256', $evt . $id), 0, 40));
        return true;
    }

    /** Pune un raport în coadă; fără rând nou când cheia există (anunț reluat). Întoarce true la un rând nou. */
    private function pune(string $ref, string $tip, string $pi, int $suma, ?string $contestare, string $cheie): bool
    {
        $acum = $this->app->ceas()->moment();
        try {
            $this->app->baza()->insereaza('taxa_raportari', ['ref' => $ref, 'tip' => $tip, 'pi' => $pi, 'suma' => $suma, 'contestare' => $contestare, 'la' => $acum, 'cheie' => $cheie,
                'raport' => 'de_trimis', 'raport_urmatoarea' => $acum, 'creat_la' => $acum, 'actualizat_la' => $acum]);
        } catch (\PDOException $e) {
            if ($this->app->baza()->esteDuplicat($e)) {
                return false;
            }
            throw $e;
        }
        return true;
    }

    // ---- raportul spre EasyCheck ----

    /** Corpul raportului unei plăți (octet cu octet la fiecare reluare): fără date personale. */
    public static function corp(array $x): string
    {
        return Client::json(['tip' => 'incasare_confirmata', 'ref' => (string) $x['stripe_pi'], 'suma' => (int) $x['suma'], 'moneda' => 'RON',
            'la' => gmdate('Y-m-d\TH:i:s\Z', Ceas::dinMoment((string) $x['platit_la']))]);
    }

    /** Raportul unei plăți, acum; ce nu pleacă rămâne în coadă pentru cron. Nu aruncă. */
    public function raporteaza(string $ref): void
    {
        try {
            $x = $this->app->baza()->rand("SELECT * FROM {taxa_plati} WHERE ref = ? AND raport = 'de_trimis'", [$ref]);
            if ($x !== null) {
                $this->trimite($x);
            }
        } catch (\Throwable $e) {
            $this->app->jurnal()->avertisment('Raportul taxei locale spre EasyCheck', ['eroare' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }

    /** @return string trimis, amanat, oprit */
    private function trimite(array $x): string
    {
        $b = $this->app->baza();
        $n = (int) $x['raport_incercari'] + 1;
        $b->executa('UPDATE {taxa_plati} SET raport_incercari = ?, raport_urmatoarea = ?, actualizat_la = ? WHERE id = ?',
            [$n, $this->app->ceas()->moment(120), $this->app->ceas()->moment(), (int) $x['id']]);
        try {
            $this->app->ecClient()->scrie('POST', '/taxa/' . $x['jeton'] . '/plata', self::corp($x), 'tx-' . substr((string) $x['ref'], 3));
        } catch (EroareApi $e) {
            $cod = $e->cod ?? 'http_' . $e->raspuns->status;
            if ($e->comportament === 'reincearca' || $e->comportament === 'licenta' || $e->raspuns->status >= 500 || $e->raspuns->status === 429
                || ($cod === 'idempotency_conflict' && (($e->detalii()['in_lucru'] ?? false) === true))) {
                return $this->amana($x, $n, $cod);
            }
            return $this->opreste($x, $cod);
        } catch (EroareTransport $e) {
            return $this->amana($x, $n, $e->felul);
        }
        $b->executa("UPDATE {taxa_plati} SET raport = 'trimis', raport_cod = NULL, raport_urmatoarea = NULL, actualizat_la = ? WHERE id = ?", [$this->app->ceas()->moment(), (int) $x['id']]);
        return 'trimis';
    }

    private function amana(array $x, int $n, string $cod): string
    {
        if ($this->app->ceas()->acum() - Ceas::dinMoment((string) $x['platit_la']) >= self::VIATA) {
            return $this->opreste($x, $cod);
        }
        $pauza = Coada::REINCERCARI[$n - 1] ?? 6 * 3600;
        $this->app->baza()->executa('UPDATE {taxa_plati} SET raport_urmatoarea = ?, raport_cod = ?, actualizat_la = ? WHERE id = ?',
            [$this->app->ceas()->moment($pauza), mb_substr($cod, 0, 64), $this->app->ceas()->moment(), (int) $x['id']]);
        return 'amanat';
    }

    private function opreste(array $x, string $cod): string
    {
        $this->app->baza()->executa("UPDATE {taxa_plati} SET raport = 'oprit', raport_cod = ?, raport_urmatoarea = NULL, actualizat_la = ? WHERE id = ?",
            [mb_substr($cod, 0, 64), $this->app->ceas()->moment(), (int) $x['id']]);
        $this->app->jurnal()->avertisment('Plata taxei locale n-a ajuns la EasyCheck', ['ref' => $x['ref'], 'cod' => $cod]);
        return 'oprit';
    }

    // ---- raportările rambursărilor, contestărilor și ale celei de-a doua plăți ----

    /** Raportările scadente din `taxa_raportari`, acum; ce nu pleacă rămâne în coadă pentru cron. Nu aruncă. */
    public function raporteazaRaportari(int $cate = 10): void
    {
        try {
            foreach ($this->app->baza()->toate("SELECT * FROM {taxa_raportari} WHERE raport = 'de_trimis' AND raport_urmatoarea <= ? ORDER BY id LIMIT " . $cate,
                [$this->app->ceas()->moment()]) as $x) {
                $this->trimiteRaportare($x);
            }
        } catch (\Throwable $e) {
            $this->app->jurnal()->avertisment('Raportul taxei locale spre EasyCheck', ['eroare' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }

    /** Corpul unei raportări (octet cu octet la fiecare reluare): fără date personale. */
    public static function corpRaportare(array $x): string
    {
        $c = ['tip' => (string) $x['tip'], 'ref' => (string) $x['pi'], 'suma' => (int) $x['suma'], 'moneda' => 'RON', 'la' => gmdate('Y-m-d\TH:i:s\Z', Ceas::dinMoment((string) $x['la']))];
        if ($x['tip'] === 'contestare') {
            $c['stare_contestare'] = (string) $x['contestare'];
        }
        return Client::json($c);
    }

    /** Încasarea plății $pi a ajuns la EasyCheck? Rambursarea și contestarea ei așteaptă (EasyCheck le primește doar pe o plată cunoscută). `trimis`, `oprit` sau `asteapta`. */
    private function stareIncasare(string $ref, string $pi): string
    {
        $b = $this->app->baza();
        $prima = $b->rand('SELECT stripe_pi, raport FROM {taxa_plati} WHERE ref = ?', [$ref]);
        $raport = $prima !== null && $prima['stripe_pi'] === $pi ? (string) $prima['raport']
            : (string) ($b->valoare("SELECT raport FROM {taxa_raportari} WHERE ref = ? AND tip = 'incasare_confirmata' AND pi = ?", [$ref, $pi]) ?? 'de_trimis');
        return match ($raport) {
            'trimis' => 'trimis',
            'oprit' => 'oprit',
            default => 'asteapta',
        };
    }

    /** @return string trimis, amanat, oprit */
    private function trimiteRaportare(array $x): string
    {
        $b = $this->app->baza();
        $jeton = (string) ($b->valoare('SELECT jeton FROM {taxa_plati} WHERE ref = ?', [$x['ref']]) ?? '');
        if ($jeton === '') {
            return $this->opresteRaportare($x, 'fara_link');
        }
        if ($x['tip'] !== 'incasare_confirmata') {
            $i = $this->stareIncasare((string) $x['ref'], (string) $x['pi']);
            if ($i === 'oprit') {
                return $this->opresteRaportare($x, 'incasare_oprita');
            }
            if ($i === 'asteapta') {
                $b->executa('UPDATE {taxa_raportari} SET raport_urmatoarea = ?, actualizat_la = ? WHERE id = ?', [$this->app->ceas()->moment(60), $this->app->ceas()->moment(), (int) $x['id']]);
                return 'amanat';   // încasarea întâi: nu se numără ca încercare
            }
        }
        $n = (int) $x['raport_incercari'] + 1;
        $b->executa('UPDATE {taxa_raportari} SET raport_incercari = ?, raport_urmatoarea = ?, actualizat_la = ? WHERE id = ?',
            [$n, $this->app->ceas()->moment(120), $this->app->ceas()->moment(), (int) $x['id']]);
        try {
            $this->app->ecClient()->scrie('POST', '/taxa/' . $jeton . '/plata', self::corpRaportare($x), (string) $x['cheie']);
        } catch (EroareApi $e) {
            $cod = $e->cod ?? 'http_' . $e->raspuns->status;
            if ($e->comportament === 'reincearca' || $e->comportament === 'licenta' || $e->raspuns->status >= 500 || $e->raspuns->status === 429
                || ($cod === 'idempotency_conflict' && (($e->detalii()['in_lucru'] ?? false) === true))) {
                return $this->amanaRaportare($x, $n, $cod);
            }
            return $this->opresteRaportare($x, $cod);
        } catch (EroareTransport $e) {
            return $this->amanaRaportare($x, $n, $e->felul);
        }
        $b->executa("UPDATE {taxa_raportari} SET raport = 'trimis', raport_cod = NULL, raport_urmatoarea = NULL, actualizat_la = ? WHERE id = ?", [$this->app->ceas()->moment(), (int) $x['id']]);
        return 'trimis';
    }

    private function amanaRaportare(array $x, int $n, string $cod): string
    {
        if ($this->app->ceas()->acum() - Ceas::dinMoment((string) $x['creat_la']) >= self::VIATA) {
            return $this->opresteRaportare($x, $cod);
        }
        $pauza = Coada::REINCERCARI[$n - 1] ?? 6 * 3600;
        $this->app->baza()->executa('UPDATE {taxa_raportari} SET raport_urmatoarea = ?, raport_cod = ?, actualizat_la = ? WHERE id = ?',
            [$this->app->ceas()->moment($pauza), mb_substr($cod, 0, 64), $this->app->ceas()->moment(), (int) $x['id']]);
        return 'amanat';
    }

    private function opresteRaportare(array $x, string $cod): string
    {
        $this->app->baza()->executa("UPDATE {taxa_raportari} SET raport = 'oprit', raport_cod = ?, raport_urmatoarea = NULL, actualizat_la = ? WHERE id = ?",
            [mb_substr($cod, 0, 64), $this->app->ceas()->moment(), (int) $x['id']]);
        $this->app->jurnal()->avertisment('Raportul taxei locale n-a ajuns la EasyCheck', ['ref' => $x['ref'], 'tip' => $x['tip'], 'cod' => $cod]);
        return 'oprit';
    }

    /** Sarcina cronului (`ec:taxa`): rapoartele scadente (încasările, apoi rambursările și contestările), cel mult 20 pe rulare. Întoarce rezumatul pentru panou. */
    public function sarcina(): string
    {
        if ($this->app->modLocal() || $this->app->cheieEc() === null) {
            return 'oprită: fără cheie EasyCheck';
        }
        $r = ['trimis' => 0, 'amanat' => 0, 'oprit' => 0];
        $randuri = $this->app->baza()->toate("SELECT * FROM {taxa_plati} WHERE raport = 'de_trimis' AND raport_urmatoarea <= ? ORDER BY raport_urmatoarea, id LIMIT 20",
            [$this->app->ceas()->moment()]);
        foreach ($randuri as $x) {
            if (!$this->app->ecBuget()->permiteScriereNecritica()) {
                break;
            }
            $r[$this->trimite($x)]++;
        }
        $deja = array_sum($r);
        foreach ($this->app->baza()->toate("SELECT * FROM {taxa_raportari} WHERE raport = 'de_trimis' AND raport_urmatoarea <= ? ORDER BY id LIMIT " . max(1, 20 - $deja),
            [$this->app->ceas()->moment()]) as $x) {
            if (!$this->app->ecBuget()->permiteScriereNecritica()) {
                break;
            }
            $r[$this->trimiteRaportare($x)]++;
        }
        return 'trimise: ' . $r['trimis'] . ', amânate: ' . $r['amanat'] . ', oprite: ' . $r['oprit'];
    }
}
