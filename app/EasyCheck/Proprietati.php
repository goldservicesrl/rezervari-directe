<?php

declare(strict_types=1);

namespace Cazo\EasyCheck;

use Cazo\Baza\Baza;
use Cazo\Nucleu\Cai;
use Cazo\Nucleu\Ceas;

defined('CAZO') or exit;

/**
 * Proprietățile site-ului: câte un rând pentru fiecare cheie EasyCheck legată.
 *
 * Un site cu o singură cheie are un singur rând și se poartă exact ca înainte. Fiecare proprietate are un `scop`: șirul
 * gol pentru prima (datele, secretele și setările de dinaintea mai multor chei nu se mută), id-ul proprietății pentru
 * celelalte. Scopul intră în coloana `proprietate` a oglinzii, în numele secretelor (`ec_cheie:<scop>`) și în sufixul
 * setărilor (`ec.cheie@<scop>`).
 *
 * Orașul arătat pe site e cel scris de gazdă în panou, altfel cel din adresa din EasyCheck. Adresa paginii unei
 * proprietăți e `/<oraș>/<proprietate>`, cu sluguri unice pe site.
 */
final class Proprietati
{
    /** Cuvintele care deschid căile site-ului: un oraș cu unul dintre ele ca slug primește un sufix. */
    public const REZERVATE = [
        'admin', 'camere', 'rooms', 'pagina', 'page', 'disponibil', 'available', 'date-legale', 'legal-information', 'termeni', 'terms',
        'confidentialitate', 'privacy', 'accesibilitate', 'accessibility', 'cookie-uri', 'cookies', 'rezerva', 'altcha', 'comanda', 'r',
        'calendar', 'plata', 'taxa', 'schimbare', 'dezabonare', 'instalare', 'media', 'teme', 'en', 'ro', 'proprietati', 'orase',
    ];

    /** Numărul cel mai mare de chei legate la un site (cât primește panoul, ca la camere). */
    public const MAXIM = 20;

    /** @var list<array>|null */
    private ?array $randuri = null;

    public function __construct(private Baza $baza, private Ceas $ceas)
    {
    }

    /** CUI-ul fără spații, puncte și prefixul „RO”, cu majuscule: „RO 123.456” și „123456” sunt același CUI. */
    public static function normalizeazaCui(?string $cui): string
    {
        $c = strtoupper((string) preg_replace('~[^0-9A-Za-z]~', '', (string) $cui));
        return preg_match('~^RO(\d{2,10})$~', $c, $m) ? $m[1] : $c;
    }

    /** @return list<array> proprietățile, în ordinea lor, cu `rezumat` și `prefixe_vechi` decodate */
    public function toate(): array
    {
        if ($this->randuri === null) {
            $this->randuri = [];
            try {
                foreach ($this->baza->toate('SELECT * FROM {proprietati} ORDER BY ordine, id') as $r) {
                    $r['rezumat'] = is_string($r['rezumat'] ?? null) ? (json_decode($r['rezumat'], true) ?: null) : null;
                    $r['prefixe_vechi'] = is_string($r['prefixe_vechi'] ?? null) ? (array) (json_decode($r['prefixe_vechi'], true) ?: []) : [];
                    $r['oras'] = self::oras($r);
                    $this->randuri[] = $r;
                }
            } catch (\PDOException) {
                // Înaintea migrării 0100: nicio proprietate (scopul gol, ca la un site cu o singură cheie).
            }
        }
        return $this->randuri;
    }

    public function uita(): void
    {
        $this->randuri = null;
    }

    public function numar(): int
    {
        return count($this->toate());
    }

    /** Orașul arătat: scris în panou, altfel din adresa EasyCheck. */
    public static function oras(array $r): string
    {
        $p = trim((string) ($r['oras_panou'] ?? ''));
        return $p !== '' ? $p : trim((string) ($r['oras_ec'] ?? ''));
    }

    public function dupaId(string $id): ?array
    {
        foreach ($this->toate() as $r) {
            if ($r['id'] === $id) {
                return $r;
            }
        }
        return null;
    }

    public function dupaScop(string $scop): ?array
    {
        foreach ($this->toate() as $r) {
            if ($r['scop'] === $scop) {
                return $r;
            }
        }
        return null;
    }

    public function dupaSlug(string $slug): ?array
    {
        foreach ($this->toate() as $r) {
            if ($r['slug'] === $slug) {
                return $r;
            }
        }
        return null;
    }

    /** Proprietatea cheii cu prefixul dat: cheia de acum sau una înlocuită de ea (comenzile mai vechi). */
    public function dupaPrefix(string $prefix): ?array
    {
        foreach ($this->toate() as $r) {
            if ($r['prefix'] === $prefix) {
                return $r;
            }
        }
        foreach ($this->toate() as $r) {
            if (in_array($prefix, $r['prefixe_vechi'], true)) {
                return $r;
            }
        }
        return null;
    }

    /** Scopul proprietății dintâi (cel folosit când cererea nu spune altceva); gol fără nicio proprietate. */
    public function scopImplicit(): string
    {
        return (string) ($this->toate()[0]['scop'] ?? '');
    }

    /** @return list<string> scopurile tuturor proprietăților (gol, dacă site-ul n-are încă rânduri: scopul gol) */
    public function scopuri(): array
    {
        $s = array_map(static fn (array $r): string => (string) $r['scop'], $this->toate());
        return $s !== [] ? $s : [''];
    }

    /** Toate cheile sunt live: doar atunci site-ul poate fi public, fără banda „Site în probă”. */
    public function toateLive(): bool
    {
        foreach ($this->toate() as $r) {
            if (($r['mod'] ?? null) !== 'live') {
                return false;
            }
        }
        return $this->toate() !== [];
    }

    public function oriceInProba(): bool
    {
        foreach ($this->toate() as $r) {
            if (($r['mod'] ?? null) === 'proba') {
                return true;
            }
        }
        return false;
    }

    /**
     * Proprietățile grupate pe orașe, în ordinea alfabetică a orașului; cele fără oraș nu intră (rămân doar în lista întreagă).
     * @return list<array{slug:string, nume:string, proprietati:list<array>}>
     */
    public function orase(): array
    {
        $g = [];
        foreach ($this->toate() as $r) {
            if ($r['oras_slug'] === '' || $r['oras'] === '') {
                continue;
            }
            $g[$r['oras_slug']] ??= ['slug' => $r['oras_slug'], 'nume' => $r['oras'], 'proprietati' => []];
            $g[$r['oras_slug']]['proprietati'][] = $r;
        }
        uasort($g, static fn (array $a, array $b): int => strcmp(mb_strtolower($a['nume']), mb_strtolower($b['nume'])));
        return array_values($g);
    }

    public function dupaOras(string $slug): ?array
    {
        foreach ($this->orase() as $o) {
            if ($o['slug'] === $slug) {
                return $o;
            }
        }
        return null;
    }

    /** Scopul proprietății care are camera dată (id-urile camerelor sunt unice), sau null. */
    public function scopCamera(string $camera): ?string
    {
        foreach (['nopti', 'nopti_pret'] as $t) {
            $s = $this->baza->valoare('SELECT proprietate FROM {' . $t . '} WHERE camera = ? LIMIT 1', [$camera]);
            if (is_string($s)) {
                return $s;
            }
        }
        foreach ($this->toate() as $r) {
            $corp = $this->baza->valoare('SELECT corp FROM {ec_resurse} WHERE resursa = \'camere\' AND proprietate = ?', [$r['scop']]);
            if (is_string($corp) && str_contains($corp, '"' . $camera . '"')) {
                return (string) $r['scop'];
            }
        }
        return null;
    }

    /** Scopul liber pentru o proprietate nouă: gol dacă nicio proprietate nu-l mai ține, altfel id-ul ei. */
    public function scopPentru(string $id): string
    {
        return $this->dupaScop('') === null ? '' : $id;
    }

    /** Slugul de oraș: din nume, fără cuvintele rezervate căilor site-ului. */
    public static function slugOras(string $oras): string
    {
        if (trim($oras) === '') {
            return '';
        }
        $s = Cai::slug($oras);
        return in_array($s, self::REZERVATE, true) ? $s . '-oras' : $s;
    }

    /** Un slug de proprietate liber (sufix numeric la dubluri), în afara rândului $exceptId. */
    public function slugLiber(string $nume, ?string $exceptId = null): string
    {
        $baza = $nume !== '' ? Cai::slug($nume) : 'proprietate';
        $baza = $baza === 'camera' ? 'proprietate' : $baza;
        $slug = $baza;
        for ($i = 2; $i < 200; $i++) {
            $alt = $this->dupaSlug($slug);
            if ($alt === null || $alt['id'] === $exceptId) {
                return $slug;
            }
            $slug = substr($baza, 0, 76) . '-' . $i;
        }
        return $baza . '-' . bin2hex(random_bytes(2));
    }

    /**
     * O proprietate nouă (cheia a trecut verificările). Scopul și ordinea se aleg aici.
     * @param array $rezumat rezumatul din GET /eu (Proiectii::eu)
     * @return array rândul creat
     */
    public function adauga(array $rezumat, string $prefix, ?string $cui, string $oras, ?string $scop = null): array
    {
        $id = (string) $rezumat['proprietate'];
        if ($this->dupaId($id) !== null) {
            throw new \LogicException('Proprietatea e deja legată.');
        }
        if ($this->numar() >= self::MAXIM) {
            throw new \OverflowException('Prea multe chei legate.');
        }
        $nume = (string) ($rezumat['nume'] ?? '');
        $acum = $this->ceas->moment();
        $ordine = 1 + (int) ($this->baza->valoare('SELECT MAX(ordine) FROM {proprietati}') ?? 0);
        $this->baza->insereaza('proprietati', [
            'id' => $id,
            'scop' => $scop ?? $this->scopPentru($id),
            'prefix' => $prefix,
            'nume' => mb_substr($nume, 0, 191),
            'oras_ec' => mb_substr($oras, 0, 120),
            'slug' => $this->slugLiber($nume),
            'oras_slug' => self::slugOras($oras),
            'cui' => $cui !== null && $cui !== '' ? mb_substr($cui, 0, 32) : null,
            'mod' => $rezumat['mod'] ?? null,
            'sursa_pret' => $rezumat['sursa'] ?? null,
            'rezumat' => json_encode($rezumat, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'stare' => 'necunoscuta',
            'ordine' => $ordine,
            'creat_la' => $acum,
            'actualizat_la' => $acum,
        ]);
        $this->uita();
        return (array) $this->dupaId($id);
    }

    /**
     * Cheia legată pe scopul dat (prima legare, înlocuirea cheii, trecerea pe altă proprietate la un site cu o singură cheie):
     * rândul scopului se creează sau se pune la zi cu rezumatul și prefixul cheii.
     */
    public function asigura(string $scop, array $rezumat, ?string $prefix): void
    {
        $id = (string) ($rezumat['proprietate'] ?? '');
        if ($id === '') {
            return;
        }
        $rand = $this->dupaScop($scop);
        if ($rand !== null && $rand['id'] !== $id) {
            // Cheia altei proprietăți pe același scop (singura cheie a site-ului): rândul vechi iese, datele se citesc din nou.
            $this->sterge($rand['id']);
            $rand = null;
        }
        if ($rand === null) {
            $this->adauga($rezumat, (string) $prefix, null, '', $scop);
            return;
        }
        $this->dinRezumat($id, $rezumat, $prefix);
    }

    /**
     * La un site cu mai multe chei, o cheie a altei proprietăți nu înlocuiește cheia unei proprietăți: se adaugă ca proprietate nouă.
     * @throws \LogicException
     */
    public function verificaLegarea(string $scop, array $rezumat): void
    {
        $rand = $this->dupaScop($scop);
        if ($rand !== null && $rand['id'] !== ($rezumat['proprietate'] ?? null) && $this->numar() > 1) {
            throw new \LogicException('alta_proprietate');
        }
    }

    /** Scoate proprietatea din listă (datele ei le șterge Conectarea). */
    public function sterge(string $id): void
    {
        $this->baza->executa('DELETE FROM {proprietati} WHERE id = ?', [$id]);
        $this->uita();
    }

    /**
     * Rezumatul nou din GET /eu: mod, sursa prețului, numele și prefixul cheii de acum. Un prefix schimbat (cheie
     * înlocuită) trece pe cel vechi în `prefixe_vechi`, ca să se recunoască în continuare comenzile ei.
     */
    public function dinRezumat(string $id, array $rezumat, ?string $prefix = null): void
    {
        $r = $this->dupaId($id);
        if ($r === null) {
            return;
        }
        $nume = (string) ($rezumat['nume'] ?? $r['nume']);
        $camp = [
            'nume' => mb_substr($nume, 0, 191),
            'mod' => $rezumat['mod'] ?? null,
            'sursa_pret' => $rezumat['sursa'] ?? null,
            'rezumat' => json_encode($rezumat, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'actualizat_la' => $this->ceas->moment(),
        ];
        if ($prefix !== null && $prefix !== '' && $prefix !== $r['prefix']) {
            $vechi = $r['prefixe_vechi'];
            if (is_string($r['prefix']) && $r['prefix'] !== '' && !in_array($r['prefix'], $vechi, true)) {
                $vechi[] = $r['prefix'];
            }
            $camp['prefix'] = $prefix;
            $camp['prefixe_vechi'] = json_encode(array_values(array_diff($vechi, [$prefix])));
        }
        $this->actualizeaza($id, $camp);
    }

    /** Adresa și firma din GET /proprietate: orașul din EasyCheck (slugul se schimbă doar dacă gazda n-a scris altul în panou) și CUI-ul. */
    public function dinProprietate(string $id, array $corp): void
    {
        $r = $this->dupaId($id);
        if ($r === null) {
            return;
        }
        $oras = mb_substr(trim((string) ($corp['adresa']['localitate'] ?? '')), 0, 120);
        $cui = self::normalizeazaCui($corp['operator']['cui'] ?? null);
        $camp = ['oras_ec' => $oras, 'cui' => $cui !== '' ? mb_substr($cui, 0, 32) : null];
        $arata = trim((string) ($r['oras_panou'] ?? '')) !== '' ? (string) $r['oras_panou'] : $oras;
        $camp['oras_slug'] = self::slugOras($arata);
        $nume = trim((string) ($corp['nume'] ?? ''));
        if ($nume !== '') {
            $camp['nume'] = mb_substr($nume, 0, 191);
            if ($r['slug'] === '' || $r['slug'] === 'proprietate') {
                $camp['slug'] = $this->slugLiber($nume, $id);
            }
        }
        if ($camp !== array_intersect_key($r, $camp)) {
            $this->actualizeaza($id, $camp);
        }
    }

    public function puneStare(string $id, string $stare): void
    {
        $r = $this->dupaId($id);
        if ($r !== null && $r['stare'] !== $stare) {
            $this->actualizeaza($id, ['stare' => $stare]);
        }
    }

    /**
     * Ce poate schimba gazda în panou: orașul arătat (gol = cel din EasyCheck), expeditorul și telefonul
     * e-mailurilor comenzilor proprietății (goale = setarea generală).
     */
    public function seteazaDinPanou(string $id, string $oras, string $expeditor, string $telefon): void
    {
        $r = $this->dupaId($id);
        if ($r === null) {
            return;
        }
        $oras = mb_substr(trim($oras), 0, 120);
        $arata = $oras !== '' && $oras !== $r['oras_ec'] ? $oras : (string) $r['oras_ec'];
        $this->actualizeaza($id, [
            'oras_panou' => $oras !== '' && $oras !== $r['oras_ec'] ? $oras : null,
            'oras_slug' => self::slugOras($arata),
            'expeditor_email' => trim($expeditor) !== '' ? mb_substr(trim($expeditor), 0, 191) : null,
            'telefon' => trim($telefon) !== '' ? mb_substr(trim($telefon), 0, 40) : null,
        ]);
    }

    private function actualizeaza(string $id, array $camp): void
    {
        $set = [];
        $val = [];
        foreach ($camp as $c => $v) {
            $set[] = $this->baza->dialect()->citeaza($c) . ' = ?';
            $val[] = $v;
        }
        $val[] = $id;
        $this->baza->executa('UPDATE {proprietati} SET ' . implode(', ', $set) . ' WHERE id = ?', $val);
        $this->uita();
    }
}
