<?php

declare(strict_types=1);

namespace Cazo\Pret;

defined('CAZO') or exit;

/**
 * Sejurul cerut de oaspete (adresa paginii, /_api/pret, deeplinkul de rezervare), validat: sosirea, plecarea și lista
 * `camere` (1-10 elemente, fiecare o unitate cu oaspeții ei), ca în API-ul EasyCheck, și un singur plan pentru toată
 * rezervarea: un `camere[i][plan]` din adresă devine planul rezervării doar când lipsește `plan`.
 * Forma scurtă (camera, adulti, copii, plan) se transformă în lista cu un element.
 *
 * Vârstele copiilor (EasyCheck 7.550.384, prețul copiilor pe vârstă al gazdei): opționale pe fiecare cameră, `varste` = lista
 * vârstelor (0-17 ani), exact câți copii are camera; în adresă `camere[i][varste]=5,8` sau `varste=5,8`. Pleacă la EasyCheck
 * ca `copii_varste` (GET /total, POST /rezervari, POST /cereri); un EasyCheck mai vechi le ignoră.
 *
 * Codul promoțional (doar la „Prețul din EasyCheck”): opțional, scris de oaspete; pleacă în `cod` la GET /total,
 * POST /rezervari și POST /cereri. EasyCheck îl primește cu litere mari sau mici; cheia totalurilor îl ține cu litere mari.
 */
final class Sejur
{
    public const NOPTI_MAX = 90;
    public const CAMERE_MAX = 10;
    public const OASPETI_MAX = 16;
    public const VARSTA_MAX = 17;
    public const COD_MAX = 40;
    private const CAMERA = '~^cam_[0-9a-f]{16}$~';
    private const PLAN = '~^plan_(std|[0-9a-f]{16})$~';

    /** @param list<array{camera:string, adulti:int, copii:int, plan:?string, varste:?list<int>}> $camere */
    private function __construct(
        public readonly string $sosire,
        public readonly string $plecare,
        public readonly array $camere,
        public readonly ?string $plan,
        public readonly ?string $cod = null,
    ) {
    }

    /** Codul promoțional curățat (fără spații la capete și fără caractere de control, cel mult COD_MAX); gol = fără cod. */
    public static function codCuratat(mixed $cod): ?string
    {
        if (!is_string($cod)) {
            return null;
        }
        $c = mb_substr(trim((string) preg_replace('~[\x00-\x1F\x7F]~u', '', $cod)), 0, self::COD_MAX);
        return $c === '' ? null : $c;
    }

    /** @param list<array{camera:string, adulti:int, copii:int, plan?:?string}> $camere */
    public static function din(string $sosire, string $plecare, array $camere, ?string $plan = null, ?string $cod = null): self
    {
        if (!self::zi($sosire) || !self::zi($plecare) || $plecare <= $sosire) {
            throw new \InvalidArgumentException('Datele sejurului sunt greșite.');
        }
        if (self::nopti($sosire, $plecare) > self::NOPTI_MAX) {
            throw new \InvalidArgumentException('Sejurul e prea lung.');
        }
        if ($plan !== null && !preg_match(self::PLAN, $plan)) {
            throw new \InvalidArgumentException('Plan greșit.');
        }
        if ($camere === [] || count($camere) > self::CAMERE_MAX || !array_is_list($camere)) {
            throw new \InvalidArgumentException('Lista camerelor e greșită.');
        }
        $lista = [];
        foreach ($camere as $c) {
            $cam = $c['camera'] ?? null;
            $a = $c['adulti'] ?? null;
            $k = $c['copii'] ?? 0;
            $p = $c['plan'] ?? null;
            if (!is_string($cam) || !preg_match(self::CAMERA, $cam) || !is_int($a) || !is_int($k) || $a < 1 || $k < 0 || $a + $k > self::OASPETI_MAX
                || ($p !== null && (!is_string($p) || !preg_match(self::PLAN, $p)))) {
                throw new \InvalidArgumentException('O cameră din listă e greșită.');
            }
            // Un singur plan pe rezervare: planul cerut sau, în lipsa lui, planul primei camere care are unul;
            // planurile pe cameră rămân deoparte (EasyCheck răspunde 422 plan_diferit la planuri diferite).
            $varste = $c['varste'] ?? null;
            if ($varste !== null && !self::varsteBune($varste, $k)) {
                throw new \InvalidArgumentException('Vârstele copiilor sunt greșite.');
            }
            $plan ??= $p;
            $lista[] = ['camera' => $cam, 'adulti' => $a, 'copii' => $k, 'plan' => null, 'varste' => $varste];
        }
        return new self($sosire, $plecare, $lista, $plan, self::codCuratat($cod));
    }

    /**
     * Din parametrii adresei: sosire, plecare, plan și camere[i][camera|adulti|copii|plan], sau camera, adulti, copii.
     * Întoarce null când datele lipsesc sau sunt greșite (pagina arată atunci formularul gol).
     */
    public static function dinQuery(array $q, ?string $cameraImplicita = null): ?self
    {
        $int = static fn (mixed $v, int $implicit): ?int => $v === null || $v === '' ? $implicit : (is_string($v) && preg_match('~^\d{1,2}$~', $v) ? (int) $v : null);
        $sir = static fn (mixed $v): ?string => is_string($v) && $v !== '' ? $v : null;
        $camere = [];
        if (isset($q['camere']) && is_array($q['camere'])) {
            foreach (array_slice($q['camere'], 0, self::CAMERE_MAX + 1, true) as $c) {
                if (!is_array($c)) {
                    return null;
                }
                $camere[] = ['camera' => $sir($c['camera'] ?? null) ?? $cameraImplicita, 'adulti' => $int($c['adulti'] ?? null, 2), 'copii' => $int($c['copii'] ?? null, 0), 'plan' => $sir($c['plan'] ?? null),
                    'varste' => self::varsteDin($c['varste'] ?? $c['copii_varste'] ?? null)];
            }
        } else {
            $camere[] = ['camera' => $sir($q['camera'] ?? null) ?? $cameraImplicita, 'adulti' => $int($q['adulti'] ?? null, 2), 'copii' => $int($q['copii'] ?? null, 0), 'plan' => null,
                'varste' => self::varsteDin($q['varste'] ?? null)];
        }
        try {
            return self::din((string) ($q['sosire'] ?? ''), (string) ($q['plecare'] ?? ''), $camere, $sir($q['plan'] ?? null), self::codCuratat($q['cod'] ?? null));
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** Doar datele și oaspeții (căutarea pe toate camerele): sosire, plecare, adulti, copii. */
    public static function cautare(array $q): ?array
    {
        $sosire = (string) ($q['sosire'] ?? '');
        $plecare = (string) ($q['plecare'] ?? '');
        $a = $q['adulti'] ?? '2';
        $k = $q['copii'] ?? '0';
        if (!self::zi($sosire) || !self::zi($plecare) || $plecare <= $sosire || self::nopti($sosire, $plecare) > self::NOPTI_MAX
            || !is_string($a) || !is_string($k) || !preg_match('~^\d{1,2}$~', $a) || !preg_match('~^\d{1,2}$~', $k)) {
            return null;
        }
        $a = (int) $a;
        $k = (int) $k;
        if ($a < 1 || $a + $k > self::OASPETI_MAX) {
            return null;
        }
        return ['sosire' => $sosire, 'plecare' => $plecare, 'adulti' => $a, 'copii' => $k];
    }

    /** Lista vârstelor e bună: întregi 0-17, exact $copii. */
    public static function varsteBune(mixed $v, int $copii): bool
    {
        if (!is_array($v) || !array_is_list($v) || count($v) !== $copii) {
            return false;
        }
        foreach ($v as $x) {
            if (!is_int($x) || $x < 0 || $x > self::VARSTA_MAX) {
                return false;
            }
        }
        return true;
    }

    /** Vârstele din adresă („5,8” sau o listă), sau null la lipsă ori la o valoare greșită (se cer din nou). @return ?list<int> */
    public static function varsteDin(mixed $v): ?array
    {
        if (is_string($v)) {
            $v = $v === '' ? [] : explode(',', $v);
        }
        if (!is_array($v) || count($v) > self::OASPETI_MAX) {
            return null;
        }
        $out = [];
        foreach (array_values($v) as $x) {
            if (!is_string($x) && !is_int($x) || !preg_match('~^\d{1,2}$~', (string) $x) || (int) $x > self::VARSTA_MAX) {
                return null;
            }
            $out[] = (int) $x;
        }
        return $out;
    }

    /** Vârstele unei camere pentru adresă și câmpurile ascunse: „5,8”, sau null fără vârste. */
    public static function varsteText(array $camera): ?string
    {
        return is_array($camera['varste'] ?? null) && $camera['varste'] !== [] ? implode(',', $camera['varste']) : null;
    }

    /** Are camere cu copii fără vârste? */
    public function faraVarste(): bool
    {
        foreach ($this->camere as $c) {
            if ($c['copii'] > 0 && ($c['varste'] ?? null) === null) {
                return true;
            }
        }
        return false;
    }

    /** Același sejur, cu vârstele copiilor date pe camere ($varste[i] = lista camerei i). */
    public function cuVarste(array $varste): self
    {
        $c = [];
        foreach ($this->camere as $i => $x) {
            $c[] = array_replace($x, ['varste' => $varste[$i] ?? $x['varste'] ?? null]);
        }
        return self::din($this->sosire, $this->plecare, $c, $this->plan, $this->cod);
    }

    public static function zi(string $z): bool
    {
        return (bool) preg_match('~^(\d{4})-(\d{2})-(\d{2})$~', $z, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    public static function nopti(string $sosire, string $plecare): int
    {
        return (int) ((strtotime($plecare . ' 00:00:00 UTC') - strtotime($sosire . ' 00:00:00 UTC')) / 86400);
    }

    /** @return list<string> nopțile sejurului: de la sosire, fără ziua plecării */
    public static function zile(string $sosire, string $plecare): array
    {
        $r = [];
        for ($t = strtotime($sosire . ' 00:00:00 UTC'), $f = strtotime($plecare . ' 00:00:00 UTC'); $t < $f; $t += 86400) {
            $r[] = gmdate('Y-m-d', $t);
        }
        return $r;
    }

    public function numarNopti(): int
    {
        return self::nopti($this->sosire, $this->plecare);
    }

    /** Planul unei camere din listă: al ei, apoi cel al sejurului. */
    public function planCamera(int $i): ?string
    {
        return $this->camere[$i]['plan'] ?? $this->plan;
    }

    public function oaspeti(int $i): int
    {
        return $this->camere[$i]['adulti'] + $this->camere[$i]['copii'];
    }

    /** Forma canonică (cheile de cache, parametrii GET /total). */
    public function canonic(): array
    {
        return ['sosire' => $this->sosire, 'plecare' => $this->plecare, 'plan' => $this->plan, 'camere' => $this->camere]
            + ($this->cod !== null ? ['cod' => mb_strtoupper($this->cod)] : []);
    }

    /** Parametrii pentru adresă (deeplinkul de rezervare) și pentru GET /total. */
    public function query(): array
    {
        $q = ['sosire' => $this->sosire, 'plecare' => $this->plecare];
        foreach ($this->camere as $i => $c) {
            $q['camere'][$i] = ['camera' => $c['camera'], 'adulti' => (string) $c['adulti'], 'copii' => (string) $c['copii']];
            if (($c['varste'] ?? null) !== null && $c['varste'] !== []) {
                $q['camere'][$i]['copii_varste'] = array_map('strval', $c['varste']);
            }
            if ($c['plan'] !== null) {
                $q['camere'][$i]['plan'] = $c['plan'];
            }
        }
        if ($this->plan !== null) {
            $q['plan'] = $this->plan;
        }
        if ($this->cod !== null) {
            $q['cod'] = $this->cod;
        }
        return $q;
    }

    /** Același sejur fără cod promoțional. */
    public function faraCod(): self
    {
        return $this->cod === null ? $this : new self($this->sosire, $this->plecare, $this->camere, $this->plan);
    }

    /** Același sejur cu alt cod (sau fără). */
    public function cuCod(?string $cod): self
    {
        return new self($this->sosire, $this->plecare, $this->camere, $this->plan, self::codCuratat($cod));
    }

    /** Același sejur cu alt plan pe toate camerele. */
    public function cuPlan(?string $plan): self
    {
        $c = array_map(static fn (array $x): array => array_replace($x, ['plan' => null]), $this->camere);
        return self::din($this->sosire, $this->plecare, $c, $plan, $this->cod);
    }
}
