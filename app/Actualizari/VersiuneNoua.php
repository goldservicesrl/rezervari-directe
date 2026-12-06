<?php

declare(strict_types=1);

namespace Cazo\Actualizari;

use Cazo\DateExterne\Http;
use Cazo\Nucleu\Ceas;
use Cazo\Nucleu\Setari;

defined('CAZO') or exit;

/**
 * Anunțul versiunii noi (completat): softul nu se actualizează singur și nu verifică semnături; gazda descarcă
 * versiunea oficială și o urcă după ghidul gazdei. Site-ul întreabă o dată pe zi cazo.ro de ultima versiune, ține
 * răspunsul în setări, îl arată în panou (Acasă și Setări › Întreținere) și trimite proprietarilor un e-mail, o singură
 * dată pentru fiecare versiune nouă. Anunțul e mereu pornit.
 *
 * Ce pleacă spre cazo.ro (06.12.2026): implicit adresa site-ului (doar domeniul), versiunea instalată și alegerea
 * proprietarului despre apariția site-ului pe cazo.ro, prin `https://cazo.ro/versiune.php?site=…&v=…&lista=0|1`, ca
 * proiectul să știe pe ce site-uri rulează Cazo și ce versiune au. Nicio dată despre oaspeți sau rezervări. Cu trimiterea
 * oprită din Setări › Întreținere, cererea e cea veche, spre `https://cazo.ro/versiune.json`, fără parametri și cu
 * User-Agent-ul generic al programului.
 *
 * Forma fișierului (o scrie bin/lansare.php lângă arhivă, docs/public/dezvoltare.md):
 *   {"versiune": "0.1.1", "data": "2026-12-10", "note": "…" sau {"ro": "…", "en": "…"},
 *    "descarcare": "https://github.com/goldservicesrl/rezervari-directe/releases/tag/v0.1.1", "securitate": false}
 * `versiune` (MAJOR.MINOR.PATCH), `data` (AAAA-LL-ZZ) și `descarcare` (release-urile depozitului oficial sau
 * https://cazo.ro/descarcare/) sunt
 * obligatorii; `note` (cel mult 2000 de caractere) și `securitate` sunt opționale.
 *
 * Tolerant la eșec: un răspuns lipsă, un cod HTTP de eroare sau un corp neașteptat păstrează ultima versiune văzută și
 * notează doar momentul eșecului; nimic nu se descarcă și nimic nu se instalează.
 */
final class VersiuneNoua
{
    public const SURSA = 'https://cazo.ro/versiune.json';
    /** Aceeași versiune, cu adresa site-ului (06.12.2026). */
    public const SURSA_SITE = 'https://cazo.ro/versiune.php';
    /** Trimite adresa site-ului la verificare (implicit da). */
    public const SETARE_TRIMITE = 'actualizari.trimite_adresa';
    /** Site-ul poate apărea pe cazo.ro, în lista site-urilor care folosesc Cazo (implicit nu). */
    public const SETARE_LISTA = 'actualizari.lista_cazo';
    public const SETARE = 'actualizari.cazo';
    /** Ultima versiune pentru care a plecat e-mailul către proprietari. */
    public const SETARE_ANUNTATA = 'actualizari.anuntata';

    private const VERSIUNE = '~^\d{1,4}\.\d{1,3}\.\d{1,3}$~';
    private const NOTE_MAX = 2000;

    /**
     * @param \Closure(bool): Http $http clientul cererii; argumentul spune dacă User-Agent-ul poate purta adresa site-ului
     * @param ?\Closure(array): void $anunta trimite e-mailul proprietarilor pentru versiunea dată (Aplicatie::alertaGazda)
     * @param string $site originea site-ului (adresa canonică), din care se trimite doar domeniul
     */
    public function __construct(private Setari $setari, private Ceas $ceas, private \Closure $http, private string $proiect, private ?string $sursa,
        private ?\Closure $anunta = null, private string $site = '')
    {
    }

    /** Trimite adresa site-ului la verificarea versiunii? Implicit da. */
    public function trimiteAdresa(): bool
    {
        return $this->setari->get(self::SETARE_TRIMITE, true) !== false;
    }

    /** Site-ul poate apărea pe cazo.ro, în lista site-urilor Cazo? Implicit nu. */
    public function inLista(): bool
    {
        return $this->setari->get(self::SETARE_LISTA, false) === true;
    }

    /** Salvează cele două alegeri ale proprietarului. */
    public function alege(bool $trimite, bool $lista): void
    {
        $this->setari->pune(self::SETARE_TRIMITE, $trimite);
        $this->setari->pune(self::SETARE_LISTA, $lista);
    }

    /** Domeniul site-ului, din origine: litere mici, fără schemă, port sau cale; '' pentru o adresă nepotrivită. */
    public static function domeniu(string $origine): string
    {
        $g = strtolower((string) (parse_url(trim($origine), PHP_URL_HOST) ?? ''));
        return strlen($g) <= 253 && preg_match('~^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$~', $g) === 1 ? $g : '';
    }

    /**
     * Adresa cererii zilnice: cu trimiterea pornită și un domeniu bun, versiune.php cu domeniul, versiunea și alegerea
     * listei (în mediul de test, sursa din config.php cu aceiași parametri); altfel sursa simplă.
     */
    public function adresa(string $instalata): ?string
    {
        if ($this->sursa === null) {
            return null;
        }
        $dom = self::domeniu($this->site);
        if (!$this->trimiteAdresa() || $dom === '' || !preg_match(self::VERSIUNE, $instalata)) {
            return $this->sursa;
        }
        $baza = $this->sursa === self::SURSA ? self::SURSA_SITE : $this->sursa;
        return $baza . (str_contains($baza, '?') ? '&' : '?') . http_build_query(['site' => $dom, 'v' => $instalata, 'lista' => $this->inLista() ? 1 : 0]);
    }

    /** Pagina versiunilor de pe GitHub. */
    public function paginaVersiuni(): string
    {
        return $this->proiect . '/releases';
    }

    /**
     * Sarcina zilnică a cronului: citește fișierul versiunii, ține minte răspunsul și, la o versiune mai nouă decât
     * $instalata încă neanunțată, trimite e-mailul. Întoarce un rând pentru jurnalul sarcinilor.
     */
    public function verifica(string $instalata): string
    {
        $adresa = $this->adresa($instalata);
        if ($adresa === null) {
            return 'fără sursă';
        }
        $vechi = $this->stare();
        $acum = $this->ceas->moment();
        try {
            $r = ($this->http)($adresa !== $this->sursa)->get($adresa, ['Accept' => 'application/json'], 10.0);
        } catch (\Throwable) {
            $this->setari->pune(self::SETARE, ['eroare_la' => $acum] + $vechi);
            return 'cazo.ro nu a răspuns';
        }
        $v = $r['status'] === 200 ? self::citeste($r['corp'], $this->proiect) : null;
        if ($v === null) {
            $this->setari->pune(self::SETARE, ['eroare_la' => $acum] + $vechi);
            return 'răspuns neașteptat (' . $r['status'] . ')';
        }
        $this->setari->pune(self::SETARE, $v + ['verificat_la' => $acum, 'eroare_la' => null]);
        $noua = $this->noua($instalata);
        if ($noua !== null && $this->setari->get(self::SETARE_ANUNTATA) !== $noua['versiune'] && $this->anunta !== null) {
            // Întâi semnul, apoi e-mailul: o eroare la punerea în coadă nu trimite de două ori.
            $this->setari->pune(self::SETARE_ANUNTATA, $noua['versiune']);
            ($this->anunta)($noua);
            return 'versiune nouă: ' . $noua['versiune'] . ' (anunțată)';
        }
        return 'ultima versiune: ' . $v['versiune'];
    }

    /**
     * Corpul fișierului versiunii, validat, sau null.
     * @return ?array{versiune:string, data:string, note:array{ro:string, en:string}, descarcare:string, securitate:bool}
     */
    public static function citeste(string $corp, string $proiect = \Cazo\Nucleu\Aplicatie::ADRESA_PROIECT): ?array
    {
        $j = strlen($corp) <= 65536 ? json_decode($corp, true) : null;
        if (!is_array($j) || !is_string($j['versiune'] ?? null) || !preg_match(self::VERSIUNE, $j['versiune'])
            || !is_string($j['data'] ?? null) || !preg_match('~^\d{4}-\d{2}-\d{2}$~', $j['data'])
            || !is_string($j['descarcare'] ?? null) || !self::adresaBuna($j['descarcare'], $proiect)) {
            return null;
        }
        $note = $j['note'] ?? '';
        $text = static fn (mixed $x): string => is_string($x) ? mb_substr(trim((string) preg_replace('~[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]~u', '', $x)), 0, self::NOTE_MAX) : '';
        $note = is_array($note) ? ['ro' => $text($note['ro'] ?? ''), 'en' => $text($note['en'] ?? '')] : ['ro' => $text($note), 'en' => $text($note)];
        return ['versiune' => $j['versiune'], 'data' => $j['data'], 'note' => $note, 'descarcare' => $j['descarcare'], 'securitate' => ($j['securitate'] ?? false) === true];
    }

    /**
     * Legătura de descărcare: https, fără spații sau ghilimele, doar spre release-urile depozitului oficial
     * ($proiect . '/releases/') sau spre pagina de descărcare de pe cazo.ro. Un fișier versiune.json modificat
     * (cazo.ro compromis) nu poate trimite gazdele spre alt cont GitHub sau alt domeniu (auditul de securitate.2026).
     */
    private static function adresaBuna(string $u, string $proiect): bool
    {
        if (strlen($u) > 500 || preg_match('~[\s"\'<>\\\\]|\.\.~', $u)) {
            return false;
        }
        return str_starts_with($u, rtrim($proiect, '/') . '/releases/')
            || preg_match('~^https://cazo\.ro/(descarcare|en/download)/~', $u) === 1;
    }

    /** @return array{versiune:?string, data:?string, note:array{ro:string, en:string}, descarcare:?string, securitate:bool, verificat_la:?string, eroare_la:?string} */
    public function stare(): array
    {
        $s = $this->setari->get(self::SETARE);
        $s = is_array($s) ? $s : [];
        $text = static fn (mixed $v): ?string => is_string($v) && $v !== '' ? $v : null;
        $versiune = $text($s['versiune'] ?? null);
        $note = is_array($s['note'] ?? null) ? $s['note'] : [];
        return [
            'versiune' => $versiune !== null && preg_match(self::VERSIUNE, $versiune) ? $versiune : null,
            'data' => $text($s['data'] ?? null),
            'note' => ['ro' => (string) ($note['ro'] ?? ''), 'en' => (string) ($note['en'] ?? '')],
            'descarcare' => $text($s['descarcare'] ?? null),
            'securitate' => ($s['securitate'] ?? false) === true,
            'verificat_la' => $text($s['verificat_la'] ?? null),
            'eroare_la' => $text($s['eroare_la'] ?? null),
        ];
    }

    /**
     * Versiunea mai nouă decât cea instalată, sau null.
     * @return ?array{versiune:string, data:string, note:array{ro:string, en:string}, url:string, securitate:bool}
     */
    public function noua(string $instalata): ?array
    {
        $s = $this->stare();
        if ($s['versiune'] === null || !preg_match('~^\d+\.\d+\.\d+~', $instalata) || version_compare($s['versiune'], $instalata, '<=')) {
            return null;
        }
        return ['versiune' => $s['versiune'], 'data' => (string) $s['data'], 'note' => $s['note'], 'url' => $s['descarcare'] ?? $this->paginaVersiuni(),
            'securitate' => $s['securitate']];
    }
}
