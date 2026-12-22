<?php

declare(strict_types=1);

namespace Cazo\Securitate;

defined('CAZO') or exit;

/**
 * Recunoașterea unui proxy sau CDN din fața site-ului (audit 22.12.2026, SP-02).
 *
 * Fără `proxy_increzut` în config.php, adresa vizitatorului e REMOTE_ADDR (Ip::client). Pe un site din spatele Cloudflare sau al
 * altui proxy, REMOTE_ADDR e adresa proxy-ului, iar limitele pe IP/24 (rezervări, intrarea în panou, codurile, taxa locală) devin ale
 * tuturor vizitatorilor la un loc. Clasa doar observă: o cerere cu antetele unui proxy cunoscut sosește de la o adresă care nu e în
 * `proxy_increzut`. Nu are niciodată încredere singură în antete: propunerea o aplică gazda, în config.php.
 */
final class Proxy
{
    /** Rețelele Cloudflare (https://www.cloudflare.com/ips/), cele publicate la data auditului. */
    public const CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
        '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /** Antetele pe care le pun proxy-urile cunoscute (numele în litere mici). */
    private const ANTETE_CLOUDFLARE = ['cf-connecting-ip', 'cf-ray', 'cf-ipcountry'];
    private const ANTETE_PROXY = ['x-forwarded-for', 'x-real-ip', 'forwarded', 'via', 'x-forwarded-proto'];

    /**
     * Ce se vede la o cerere: `felul` (`cloudflare` sau `proxy`) și rețelele propuse pentru `proxy_increzut`; null când cererea vine
     * direct, când adresa ei e deja în `proxy_increzut` ori când antetele nu arată un proxy.
     *
     * @param array<string,string> $antete numele în litere mici
     * @param string[] $increzute rețelele din `proxy_increzut`
     * @return array{fel:string, adresa:string, retele:list<string>}|null
     */
    public static function observa(string $remote, array $antete, array $increzute): ?array
    {
        if (@inet_pton($remote) === false) {
            return null;
        }
        foreach ($increzute as $r) {
            if (is_string($r) && Ip::inRetea($remote, $r)) {
                return null;
            }
        }
        $cf = array_intersect(self::ANTETE_CLOUDFLARE, array_keys($antete)) !== [];
        $cfAdresa = self::dinCloudflare($remote);
        if ($cf || $cfAdresa) {
            // Cloudflare: lista oficială acoperă toate adresele de la care sosesc cererile.
            return ['fel' => 'cloudflare', 'adresa' => $remote, 'retele' => self::CLOUDFLARE];
        }
        // Alt proxy: antetele de redirecționare nu bat singure (le poate scrie oricine), dar vin de la o adresă privată, de bucla locală
        // sau rezervată, adică de la un proxy din aceeași rețea sau de pe aceeași mașină (nginx în fața Apache, un balansor).
        if (array_intersect(self::ANTETE_PROXY, array_keys($antete)) !== [] && !self::publica($remote)) {
            return ['fel' => 'proxy', 'adresa' => $remote, 'retele' => [$remote . (str_contains($remote, ':') ? '/128' : '/32')]];
        }
        return null;
    }

    public static function dinCloudflare(string $ip): bool
    {
        foreach (self::CLOUDFLARE as $r) {
            if (Ip::inRetea($ip, $r)) {
                return true;
            }
        }
        return false;
    }

    private static function publica(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /** Rândul gata de lipit în config.php (SP-02), cu rețelele propuse între ghilimele simple. */
    public static function linieConfig(array $retele): string
    {
        return "'proxy_increzut' => ['" . implode("', '", $retele) . "'],";
    }
}
