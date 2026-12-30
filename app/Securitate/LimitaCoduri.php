<?php

declare(strict_types=1);

namespace Cazo\Securitate;

defined('CAZO') or exit;

/**
 * Codurile de reducere ghicite, numărate de site pe vizitator: cel mult MAXIM coduri greșite
 * diferite într-o fereastră de o oră, apoi niciun cod nu mai pleacă spre EasyCheck de la el. În tabelul `limite`
 * intră doar semne HMAC cu un secret al site-ului: nici adresa, nici codul. Adresa nu se trunchiază la /24, ca
 * vecinii să nu fie opriți împreună cu cel care ghicește.
 */
final class LimitaCoduri
{
    public const MAXIM = 10;
    public const FEREASTRA = 3600;
    /** Motivele EasyCheck care spun că s-a ghicit un cod; celelalte privesc un cod care există și se potrivește. */
    public const GHICIRE = ['inexistent', 'inactiv', 'nevalabil_inca', 'expirat'];

    /**
     * @param \Closure(): ?string $adresa adresa vizitatorului cererii în lucru; null în afara ei (cron, reluări, panou)
     * @param \Closure(): ?string $secret secretul semnului; null când nu se poate citi sau scrie (codurile merg fără limită)
     */
    public function __construct(private Limitator $limitator, private \Closure $adresa, private \Closure $secret)
    {
    }

    /**
     * Înaintea verificării unui cod. Null: vizitatorul e oprit și codul nu se verifică. Altfel, funcția de chemat cu
     * rezultatul. Un cod nou se numără dinainte (cererile simultane nu trec toate de limită) și se dă înapoi când
     * rezultatul nu e o ghicire; același cod se numără o singură dată.
     *
     * @return (\Closure(bool $ghicit): void)|null
     */
    public function incearca(string $cod): ?\Closure
    {
        $nimic = static function (bool $ghicit): void {
        };
        $adresa = ($this->adresa)();
        $adresa = $adresa !== null ? Ip::pentruSemn($adresa) : null;
        $secret = $adresa !== null ? ($this->secret)() : null;
        if ($secret === null) {
            return $nimic;
        }
        $vizitator = 'coduri:' . hash_hmac('sha256', $adresa, $secret);
        if ($this->limitator->numar($vizitator, self::FEREASTRA) >= self::MAXIM) {
            return null;
        }
        $pereche = $vizitator . ':' . hash_hmac('sha256', 'cod:' . mb_strtoupper($cod), $secret);
        if (!$this->limitator->incearca($pereche, 1, self::FEREASTRA)) {
            return $nimic;
        }
        $inapoi = function () use ($vizitator, $pereche): void {
            $this->limitator->anuleaza($vizitator, self::FEREASTRA);
            $this->limitator->anuleaza($pereche, self::FEREASTRA);
        };
        if (!$this->limitator->incearca($vizitator, self::MAXIM, self::FEREASTRA)) {
            $inapoi();
            return null;
        }
        return static function (bool $ghicit) use ($inapoi): void {
            if (!$ghicit) {
                $inapoi();
            }
        };
    }
}
