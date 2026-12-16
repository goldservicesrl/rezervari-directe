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
 * se refolosește (idempotență pe jeton). Nicio dată personală în Stripe: numele produsului și referința, atât.
 */
final class TaxaOnline
{
    public const JOB = 'ec:taxa';
    /** Expirarea sesiunii Checkout (minimul Stripe), ca la rezervări. */
    public const EXPIRARE = 1800;
    /** Cât se reia raportul spre EasyCheck (zile): ca rapoartele plăților rezervărilor. */
    public const VIATA = 7 * 86400;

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
     * „eroare”: EasyCheck n-a răspuns (rețea, 5xx, pauză): oaspetele reîncearcă.
     * @return array{stare:string, date:array}
     */
    public function verifica(string $jeton): array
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
     * Sesiunea de plată a linkului: cea deschisă și neexpirată se refolosește; altfel una nouă (cu o încercare mai mult în cheia de
     * idempotență). $date = răspunsul verificat al EasyCheck. Aruncă EroareStripe la o eroare de la Stripe.
     * @return array{url:string}
     */
    public function sesiune(string $jeton, array $date, string $limba, string $succes, string $renuntare): array
    {
        $b = $this->app->baza();
        $ref = self::referinta($jeton);
        $suma = (int) $date['suma'];
        $x = $this->rand($jeton);
        $acum = $this->app->ceas()->moment();
        if ($x !== null && $x['stare'] === 'sesiune' && (int) $x['suma'] === $suma && is_string($x['url']) && $x['expira_la'] !== null
            && Ceas::dinMoment((string) $x['expira_la']) > $this->app->ceas()->acum() + 120) {
            return ['url' => (string) $x['url']];
        }
        $incercare = $x === null ? 1 : (int) $x['incercare'] + 1;
        if ($x === null) {
            $b->insereaza('taxa_plati', ['ref' => $ref, 'jeton' => $jeton, 'suma' => $suma, 'stare' => 'sesiune', 'incercare' => 1, 'creat_la' => $acum, 'actualizat_la' => $acum]);
        } else {
            $b->executa("UPDATE {taxa_plati} SET suma = ?, stare = 'sesiune', incercare = ?, actualizat_la = ? WHERE ref = ?", [$suma, $incercare, $acum, $ref]);
        }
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
        $b->executa('UPDATE {taxa_plati} SET stripe_sesiune = ?, url = ?, expira_la = ?, actualizat_la = ? WHERE ref = ?',
            [$s['id'], mb_substr($s['url'], 0, 500), Ceas::formateaza((int) ($s['expires_at'] ?? $expira)), $this->app->ceas()->moment(), $ref]);
        return ['url' => $s['url']];
    }

    /**
     * Confirmă plata din Stripe (sesiunea salvată pe rând; `$sesiune` din adresă e doar o ghidare și trebuie să fie aceeași): citește
     * sesiunea cu PaymentIntent-ul, verifică referința, plata făcută și suma; la reușită pune rândul pe `platita` și pornește
     * raportul spre EasyCheck. Întoarce `platita`, `neplatita` (încă deschisă sau eșuată) sau `necunoscuta`.
     */
    public function confirma(string $jeton, ?string $sesiune = null): string
    {
        $x = $this->rand($jeton);
        if ($x === null || !is_string($x['stripe_sesiune']) || ($sesiune !== null && !hash_equals((string) $x['stripe_sesiune'], $sesiune))) {
            return 'necunoscuta';
        }
        if ($x['stare'] === 'platita') {
            return 'platita';
        }
        try {
            $s = $this->app->stripe()->client()->get('/v1/checkout/sessions/' . $x['stripe_sesiune'], ['expand' => ['payment_intent']]);
        } catch (EroareStripe) {
            return 'neplatita';
        }
        $pi = is_array($s['payment_intent'] ?? null) ? $s['payment_intent'] : [];
        $potrivit = ($s['client_reference_id'] ?? null) === $x['ref'] && ($s['metadata']['taxa'] ?? null) === $x['ref'];
        if ($potrivit && ($s['status'] ?? '') === 'complete' && ($s['payment_status'] ?? '') === 'paid' && ($pi['status'] ?? '') === 'succeeded'
            && (int) ($pi['amount_received'] ?? 0) === (int) $x['suma'] && is_string($pi['id'] ?? null)) {
            $acum = $this->app->ceas()->moment();
            $u = $this->app->baza()->executa("UPDATE {taxa_plati} SET stare = 'platita', stripe_pi = ?, platit_la = ?, raport = 'de_trimis', raport_urmatoarea = ?, actualizat_la = ?
                WHERE ref = ? AND stare <> 'platita'", [$pi['id'], $acum, $acum, $acum, $x['ref']]);
            if ($u->rowCount() > 0) {
                $this->raporteaza((string) $x['ref']);
            }
            return 'platita';
        }
        if (($s['status'] ?? '') === 'expired') {
            $this->app->baza()->executa("UPDATE {taxa_plati} SET stare = 'expirata', actualizat_la = ? WHERE ref = ? AND stare = 'sesiune'", [$this->app->ceas()->moment(), $x['ref']]);
        }
        return 'neplatita';
    }

    /**
     * Anunțul Stripe al unei sesiuni de taxă (`metadata.taxa`): doar semnal, plata se citește din Stripe. Întoarce false când anunțul
     * trebuie reluat (zăvorul ocupat sau Stripe n-a răspuns).
     */
    public function dinAnunt(array $e): bool
    {
        $tip = (string) ($e['type'] ?? '');
        $o = (array) ($e['data']['object'] ?? []);
        $ref = $o['metadata']['taxa'] ?? null;
        if (!is_string($ref) || !preg_match('~^tx_[0-9a-f]{24}\z~', $ref) || !str_starts_with($tip, 'checkout.session.')) {
            return true;
        }
        $x = $this->app->baza()->rand('SELECT * FROM {taxa_plati} WHERE ref = ?', [$ref]);
        if ($x === null) {
            return true;
        }
        $r = $this->app->zavor()->cuZavor('taxa:' . $ref, 60, fn (): string => $this->confirma((string) $x['jeton'], null));
        return $r[0] === true;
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

    /** Sarcina cronului (`ec:taxa`): rapoartele scadente, cel mult 20 pe rulare. Întoarce rezumatul pentru panou. */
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
        return 'trimise: ' . $r['trimis'] . ', amânate: ' . $r['amanat'] . ', oprite: ' . $r['oprit'];
    }
}
