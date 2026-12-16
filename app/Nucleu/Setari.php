<?php

declare(strict_types=1);

namespace Cazo\Nucleu;

use Cazo\Baza\Baza;

defined('CAZO') or exit;

/**
 * Setările nesecrete (tabelul `setari`), ca JSON, cu o memorie pe durata cererii.
 *
 * La un site cu mai multe chei EasyCheck, setările fiecărei proprietăți (rezumatul cheii, starea licenței, anunțurile,
 * rotirea, paritatea) au sufixul `@<scop>`; scopul gol (prima proprietate, ca la un site cu o singură cheie) lasă numele
 * neschimbate. `pentru($scop)` dă o vedere cu sufixul pus; restul setărilor rămân comune.
 */
final class Setari
{
    /** Setările care aparțin unei proprietăți (cheia EasyCheck), nu site-ului întreg. */
    public const PE_PROPRIETATE = ['ec.cheie', 'ec.licenta', 'ec.whsec_rotit_la', 'ec.anunturi', 'ec.anunt_proba', 'ec.rotire', 'paritate.stare', 'ec.site', 'ec.instalare', 'ec.comenzi'];

    private ?array $cache = null;

    /** @var array<string,Setari> */
    private array $vederi = [];

    public function __construct(private Baza $baza, private Ceas $ceas, private string $scop = '', private ?Setari $parinte = null)
    {
    }

    /** Vederea setărilor unei proprietăți (scopul gol: cea fără sufix). */
    public function pentru(string $scop): self
    {
        $radacina = $this->parinte ?? $this;
        if ($scop === $this->scop) {
            return $this;
        }
        return $radacina->vederi[$scop] ??= new self($radacina->baza, $radacina->ceas, $scop, $radacina);
    }

    public function scop(): string
    {
        return $this->scop;
    }

    /** Numele din tabel: sufixul scopului doar la setările proprietății. */
    private function nume(string $cheie): string
    {
        return $this->scop !== '' && in_array($cheie, self::PE_PROPRIETATE, true) ? $cheie . '@' . $this->scop : $cheie;
    }

    public function get(string $cheie, mixed $implicit = null): mixed
    {
        $this->cache ??= $this->incarca();
        $n = $this->nume($cheie);
        return array_key_exists($n, $this->cache) ? $this->cache[$n] : $implicit;
    }

    /** Valoarea citită acum din bază (o scrie alt proces, de exemplu anunțul primit în timpul unei așteptări). */
    public function proaspat(string $cheie, mixed $implicit = null): mixed
    {
        $n = $this->nume($cheie);
        $v = $this->baza->valoare('SELECT valoare FROM {setari} WHERE cheie = ?', [$n]);
        $d = $v === null ? $implicit : json_decode((string) $v, true);
        if ($this->cache !== null && $v !== null) {
            $this->cache[$n] = $d;
        }
        return $d;
    }

    public function pune(string $cheie, mixed $valoare, ?int $utilizator = null): void
    {
        $n = $this->nume($cheie);
        if ($cheie === '' || strlen($n) > 191) {
            throw new \InvalidArgumentException('Cheie de setare invalidă.');
        }
        $this->baza->upsert('setari', [
            'cheie' => $n,
            'valoare' => json_encode($valoare, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'actualizat_la' => $this->ceas->moment(),
            'actualizat_de' => $utilizator,
        ], ['cheie'], ['valoare', 'actualizat_la', 'actualizat_de']);
        if ($this->cache !== null) {
            $this->cache[$n] = $valoare;
        }
        // Vederile fiecărei proprietăți își recitesc memoria la următoarea citire (o scriere într-una nu strică alta,
        // dar cheile comune se pot scrie dintr-o vedere și citi din alta).
        if (!in_array($cheie, self::PE_PROPRIETATE, true)) {
            $radacina = $this->parinte ?? $this;
            foreach (array_merge([$radacina], array_values($radacina->vederi)) as $v) {
                if ($v !== $this && $v->cache !== null) {
                    $v->cache[$n] = $valoare;
                }
            }
        }
    }

    private function incarca(): array
    {
        $r = [];
        foreach ($this->baza->toate('SELECT cheie, valoare FROM {setari}') as $rand) {
            $r[$rand['cheie']] = json_decode((string) $rand['valoare'], true);
        }
        return $r;
    }
}
