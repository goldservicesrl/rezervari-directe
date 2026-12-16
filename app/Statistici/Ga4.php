<?php

declare(strict_types=1);

namespace Cazo\Statistici;

use Cazo\Nucleu\Aplicatie;
use Cazo\Nucleu\Cerere;

defined('CAZO') or exit;

/**
 * Google Analytics 4 (16.12.2026): măsurare opțională, oprită implicit, cu ID-ul de măsurare scris de gazdă
 * în „Google și limbi” (setarea `ga4.id`). Un singur loc pentru toate temele:
 *
 *  - bannerul și scriptul `ga4.js` se pun de nucleu, în zona nucleului (Randare::zone), doar cât ID-ul e setat;
 *  - nimic nu pleacă spre Google fără acordul vizitatorului: cookie-ul `pg_ga` (1 acceptat, 0 refuzat), scris de
 *    banner; scriptul Google se încarcă abia după „Accept”, iar Consent Mode v2 pornește pe „denied”. Un singur acord
 *    acoperă statisticile și măsurarea reclamelor Google, fără personalizarea reclamelor;
 *  - conversia `purchase` pleacă doar la o rezervare plătită cu cardul și confirmată de EasyCheck (starea `confirmata`,
 *    `fel` = card, id-ul rezervării EasyCheck pe comandă), o singură dată: `revendica()` marchează pe server, atomic,
 *    coloana `ga4_trimisa_la`; reîncărcarea paginii nu mai primește nimic. Cererile cash, transferurile și plățile
 *    nefinalizate nu au niciodată conversie. Conversia pleacă doar dacă prima vizită cu acord e în 7 zile de la confirmare
 *    (ultima tranziție în `confirmata` din `comenzi_jurnal`). Google Ads preia conversia din GA4 (import), fără legătură directă.
 */
final class Ga4
{
    public const SETARE = 'ga4.id';
    public const COOKIE = 'pg_ga';
    /** ID-ul de măsurare: „G-” și 6-16 litere mari sau cifre (cele reale au 10). */
    public const FORMAT = '~^G-[A-Z0-9]{6,16}$~';
    /** Conversia pleacă doar dacă prima vizită cu acord pe pagina comenzii e în cel mult 7 zile de la confirmare. */
    public const FEREASTRA = 7 * 86400;

    public function __construct(private Aplicatie $app)
    {
    }

    public static function valid(string $id): bool
    {
        return preg_match(self::FORMAT, $id) === 1;
    }

    /** ID-ul pornit al site-ului, sau null când măsurarea e oprită (sau valoarea din bază nu are forma corectă). */
    public function id(): ?string
    {
        try {
            $id = $this->app->setari()->get(self::SETARE);
        } catch (\Throwable) {
            return null;
        }
        return is_string($id) && self::valid($id) ? $id : null;
    }

    public function activ(): bool
    {
        return $this->id() !== null;
    }

    /** Vizitatorul a spus „Accept” (cookie-ul scris de banner). */
    public static function acord(Cerere $c): bool
    {
        return $c->cookie(self::COOKIE) === '1';
    }

    /**
     * Comanda poate cere conversia: măsurarea e pornită, plata cu cardul e confirmată de EasyCheck și conversia nu a plecat încă.
     * Doar pentru afișare (pagina pune marcajul pentru script); decizia rămâne la `revendica()`.
     * @param array<string,mixed> $cm
     */
    public function poateCere(array $cm): bool
    {
        return $this->activ() && self::eligibila($cm) && ($cm['ga4_trimisa_la'] ?? null) === null && $this->inFereastra((int) $cm['id']);
    }

    /** Confirmarea (ultima tranziție în `confirmata`, din jurnalul comenzii) e mai nouă de 7 zile. */
    private function inFereastra(int $id): bool
    {
        $la = $this->app->baza()->valoare("SELECT MAX(la) FROM {comenzi_jurnal} WHERE comanda_id = ? AND in_stare = 'confirmata'", [$id]);
        return is_string($la) && $la !== '' && $this->app->ceas()->acum() - \Cazo\Nucleu\Ceas::dinMoment($la) <= self::FEREASTRA;
    }

    /** @param array<string,mixed> $cm */
    private static function eligibila(array $cm): bool
    {
        return ($cm['fel'] ?? '') === 'card' && ($cm['stare'] ?? '') === 'confirmata'
            && is_string($cm['ec_rezervare'] ?? null) && preg_match('~^rez_[0-9A-Za-z]{1,64}$~', $cm['ec_rezervare']) === 1;
    }

    /**
     * Revendică trimiterea conversiei: UPDATE atomic (`ga4_trimisa_la IS NULL`), deci doar prima cerere primește datele.
     * Fără ID, fără acord sau cu o comandă care nu e card confirmat, nu se marchează nimic.
     * @param array<string,mixed> $cm
     * @return array{transaction_id:string, value:float, currency:string}|null
     */
    public function revendica(array $cm, Cerere $c): ?array
    {
        if (!$this->activ() || !self::acord($c) || !self::eligibila($cm) || !$this->inFereastra((int) $cm['id'])) {
            return null;
        }
        $n = $this->app->baza()->executa(
            "UPDATE {comenzi} SET ga4_trimisa_la = ? WHERE id = ? AND fel = 'card' AND stare = 'confirmata' AND ec_rezervare IS NOT NULL AND ga4_trimisa_la IS NULL",
            [$this->app->ceas()->moment(), (int) $cm['id']]
        )->rowCount();
        if ($n !== 1) {
            return null;
        }
        return [
            'transaction_id' => (string) $cm['ec_rezervare'],
            'value' => round(((int) $cm['total']) / 100, 2),
            // Comenzile se trimit la EasyCheck în RON (Rezervare\Comenzi: `moneda`).
            'currency' => 'RON',
        ];
    }
}
