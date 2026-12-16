<?php

declare(strict_types=1);

namespace Cazo\EasyCheck;

use Cazo\Nucleu\Aplicatie;
use Cazo\Securitate\Secrete;

defined('CAZO') or exit;

/**
 * Cheile EasyCheck ale site-ului, ca grup: o cheie nouă a unei proprietăți noi se adaugă, cheia unei
 * proprietăți deja legate o înlocuiește pe a ei, iar o cheie se poate scoate.
 *
 * Toate cheile unui site sunt ale aceleiași firme: la legarea unei proprietăți noi, CUI-ul din `GET /proprietate` trebuie
 * să fie al firmei proprietăților deja legate; altfel cheia se refuză cu `alta_firma`. Înlocuirea cheii unei proprietăți nu
 * schimbă nimic la celelalte. Tot site-ul e în probă cât o cheie e de probă.
 */
final class Chei
{
    public function __construct(private Aplicatie $app)
    {
    }

    /**
     * Cheia nouă a firmei: adaugă o proprietate, înlocuiește cheia uneia legate sau (prima cheie a site-ului) o leagă.
     * @return array{actiune:string, scop:string, rezumat:array, legatura:?string, legatura_prefix:?string}
     *         actiune: `prima`, `inlocuita` sau `adaugata`
     * @throws \InvalidArgumentException forma cheii (`cheie_forma`)
     * @param bool $acceptaTema gazda a acceptat trecerea pe o temă potrivită (la a doua cheie, tema trebuie să fie „mai-multe”)
     * @throws \DomainException `alta_firma` (CUI diferit), `firma_necunoscuta` (CUI lipsă la una din părți), `camere_comune`,
     *         `tema_mai_multe` (tema activă e „una” și gazda n-a acceptat schimbarea), `fara_tema_mai_multe` (nicio temă „mai-multe”)
     * @throws EroareApi|EroareTransport|\UnexpectedValueException
     */
    public function leaga(string $cheie, ?int $utilizator = null, bool $acceptaTema = false): array
    {
        $cheie = trim($cheie);
        if (!Conectare::formaCheii($cheie)) {
            throw new \InvalidArgumentException('cheie_forma');
        }
        $app = $this->app;
        $eu = $app->ecClient($cheie)->citeste('/eu')->json() ?? throw new \UnexpectedValueException('GET /eu: corpul nu e JSON.');
        $rezumat = Proiectii::eu($eu);
        $p = $app->proprietati();
        $this->asiguraPrima();
        $existenta = $p->dupaId($rezumat['proprietate']);
        if ($existenta !== null || $p->numar() === 0) {
            // Cheia unei proprietăți deja legate (rotirea, de probă în live) sau prima cheie a site-ului: legarea de până acum.
            $scop = $existenta !== null ? (string) $existenta['scop'] : $p->scopImplicit();
            $rez = $app->inProprietate($scop, function () use ($app, $cheie, $utilizator): array {
                return $this->inlocuieste($cheie, $utilizator);
            });
            return ['actiune' => $existenta !== null ? 'inlocuita' : 'prima', 'scop' => $scop, 'rezumat' => $rez] + [
                'legatura' => $rez['legatura'] ?? null, 'legatura_prefix' => $rez['legatura_prefix'] ?? null];
        }
        $this->verificaFirma($cheie);
        $this->verificaCamere($cheie);
        // Un site cu două chei folosește doar teme „mai-multe”: tema se schimbă odată cu legarea, cu acordul gazdei.
        $tema = $this->temaDeSchimbat($p->numar() + 1);
        if ($tema !== null && !$acceptaTema) {
            throw new \DomainException('tema_mai_multe');
        }
        $scop = $p->scopPentru($rezumat['proprietate']);
        $rez = $app->inProprietate($scop, fn (): array => $app->ecConectare()->legaCheia($cheie));
        // Rândul proprietății ține acum și CUI-ul ei, citit la verificarea firmei.
        $app->inProprietate($scop, function () use ($app, $cheie): void {
            $corp = $app->ecClient()->citeste('/proprietate')->json();
            $r = $app->proprietati()->dupaScop($app->scop());
            if ($r !== null && is_array($corp)) {
                $app->proprietati()->dinProprietate((string) $r['id'], $corp);
            }
        });
        if ($tema !== null) {
            \Cazo\Controlere\AdminTeme::schimbaTema($app, $tema->slug(), (int) $utilizator);
        }
        return ['actiune' => 'adaugata', 'scop' => $scop, 'rezumat' => $rez, 'legatura' => null, 'legatura_prefix' => null];
    }

    /**
     * Un site legat de dinainte de rândurile proprietăților (cheia salvată, rezumatul ei citit): prima proprietate își capătă rândul,
     * cu scopul gol, ca o a doua cheie să se poată adăuga lângă ea.
     */
    private function asiguraPrima(): void
    {
        $app = $this->app;
        $p = $app->proprietati();
        $cheie = $app->cheieSalvata('');
        if ($p->numar() > 0 || $cheie === null || ($rez = $app->inProprietate('', static fn (): ?array => $app->ecLicenta()->cheie())) === null) {
            return;
        }
        $p->asigura('', $rez, Conectare::prefix($cheie));
        $corp = $app->inProprietate('', static fn (): ?array => $app->ecOglinda()->corp('proprietate'));
        $r = $p->dupaScop('');
        if ($r !== null && is_array($corp)) {
            $p->dinProprietate((string) $r['id'], $corp);
        }
        $app->uitaLegatura();
    }

    /** Înlocuirea cheii proprietății curente: cea de acum rămâne 24 de ore ca anterioară (rotirea, M6b). */
    private function inlocuieste(string $cheie, ?int $utilizator): array
    {
        $app = $this->app;
        $scop = $app->scop();
        $veche = $app->cheieSalvata();
        $rez = $app->ecConectare()->legaCheia($cheie);
        if ($veche !== null && !hash_equals($veche, $cheie)) {
            $app->secrete()->pune(Secrete::nume('ec_cheie_anterioara', $scop), $veche);
            $app->setariProprietate()->pune('ec.rotire', ['la' => $app->ceas()->acum()], $utilizator);
        }
        return $rez + ['rotire' => $veche !== null];
    }

    /**
     * Cheia nouă e a aceleiași firme: CUI-ul din `GET /proprietate` e cel al proprietăților legate. CUI-ul se compară fără „RO”,
     * spații și puncte.
     */
    private function verificaFirma(string $cheie): void
    {
        $nou = Proprietati::normalizeazaCui($this->app->ecClient($cheie)->citeste('/proprietate')->json()['operator']['cui'] ?? null);
        $cuiuri = [];
        foreach ($this->app->proprietati()->toate() as $r) {
            $cui = (string) ($r['cui'] ?? '');
            if ($cui === '') {
                $cui = Proprietati::normalizeazaCui($this->app->inProprietate((string) $r['scop'], fn (): ?string => $this->app->ecOglinda()->corp('proprietate')['operator']['cui'] ?? null));
            }
            $cuiuri[] = $cui;
        }
        $cuiuri = array_values(array_unique(array_filter($cuiuri, static fn (string $x): bool => $x !== '')));
        if ($nou === '' || $cuiuri === []) {
            throw new \DomainException('firma_necunoscuta');
        }
        if (count($cuiuri) !== 1 || $cuiuri[0] !== $nou) {
            throw new \DomainException('alta_firma');
        }
    }

    /** Id-urile camerelor sunt unice în EasyCheck; o cameră deja legată la altă proprietate arată o cheie dublă și se refuză. */
    private function verificaCamere(string $cheie): void
    {
        $j = $this->app->ecClient($cheie)->citeste('/camere')->json();
        foreach ((array) ($j['camere'] ?? []) as $cam) {
            if (is_array($cam) && is_string($cam['id'] ?? null) && $this->app->proprietati()->scopCamera($cam['id']) !== null) {
                throw new \DomainException('camere_comune');
            }
        }
    }

    /**
     * Scoate o proprietate din site: oglinda, secretele și setările ei se șterg; comenzile rămân (păstrează id-ul proprietății).
     * Ultima proprietate nu se scoate de aici (un site fără cheie trece prin modul fără cheie EasyCheck).
     * @throws \DomainException `ultima`
     */
    public function scoate(string $id, ?int $utilizator = null, bool $acceptaTema = false): bool
    {
        $app = $this->app;
        $p = $app->proprietati();
        $r = $p->dupaId($id);
        if ($r === null) {
            return false;
        }
        if ($p->numar() < 2) {
            throw new \DomainException('ultima');
        }
        // La o singură cheie rămase, tema trebuie să fie „una”: schimbarea cere acordul gazdei.
        $tema = $this->temaDeSchimbat($p->numar() - 1);
        if ($tema !== null && !$acceptaTema) {
            throw new \DomainException('tema_una');
        }
        $scop = (string) $r['scop'];
        $app->inProprietate($scop, function () use ($app): void {
            $app->ecOglinda()->goleste();
        });
        $b = $app->baza();
        foreach (['ec_buget', 'ec_cursoare'] as $t) {
            $b->executa('DELETE FROM ' . $b->t($t) . ' WHERE proprietate = ?', [$scop]);
        }
        foreach (Secrete::PE_PROPRIETATE as $nume) {
            $app->secrete()->sterge(Secrete::nume($nume, $scop));
        }
        foreach (\Cazo\Nucleu\Setari::PE_PROPRIETATE as $cheie) {
            $b->executa('DELETE FROM {setari} WHERE cheie = ?', [$scop === '' ? $cheie : $cheie . '@' . $scop]);
        }
        $p->sterge($id);
        $app->seteazaScop($p->scopImplicit());
        $app->uitaLegatura();
        if ($tema !== null) {
            \Cazo\Controlere\AdminTeme::schimbaTema($app, $tema->slug(), (int) $utilizator);
        }
        $app->ecOglinda()->schimbaContinutul();
        return true;
    }

    /**
     * Tema pe care site-ul trebuie s-o primească la $chei chei, sau null când cea activă se potrivește. Pentru „una” se preferă tema
     * implicită; pentru „mai-multe”, prima din catalog.
     * @throws \DomainException `fara_tema_mai_multe` sau `fara_tema_una` când nu există nicio temă de felul cerut
     */
    public function temaDeSchimbat(int $chei): ?\Cazo\Teme\Tema
    {
        $app = $this->app;
        $fel = $app->felTemaNecesar($chei);
        if ($app->temaActiva()->proprietati() === $fel) {
            return null;
        }
        $teme = $app->temePentru($fel);
        if ($teme === []) {
            throw new \DomainException($fel === 'una' ? 'fara_tema_una' : 'fara_tema_mai_multe');
        }
        foreach ($teme as $t) {
            if ($t->slug() === \Cazo\Teme\Tema::IMPLICITA) {
                return $t;
            }
        }
        return $teme[0];
    }
}
