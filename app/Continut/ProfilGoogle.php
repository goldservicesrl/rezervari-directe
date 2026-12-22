<?php

declare(strict_types=1);

namespace Cazo\Continut;

defined('CAZO') or exit;

/**
 * Adresa profilului Google al afacerii, venită din EasyCheck sau copiată de gazdă din Google Maps. Se primesc doar adresele
 * https ale Google: `maps.google.<țară>`, `google.<țară>/maps…`, `maps.app.goo.gl/…`, `g.page/…` (și `g.page/r/<id>`) și
 * `share.google/…` (legătura „Distribuie” a profilului). Orice altceva (alt domeniu, http, utilizator sau port în adresă,
 * caractere de control) se respinge, ca nicio adresă străină să nu ajungă în `sameAs` și `hasMap`.
 */
final class ProfilGoogle
{
    public const MAXIM = 500;

    /** Adresa curățată (https, fără fragment), sau null când nu e o adresă de profil Google. */
    public static function valideaza(string $adresa): ?string
    {
        $adresa = trim($adresa);
        if ($adresa === '' || strlen($adresa) > self::MAXIM || preg_match('~[\x00-\x20"<>\\\\^`{|}]~', $adresa)) {
            return null;
        }
        $p = parse_url($adresa);
        if (!is_array($p) || strtolower((string) ($p['scheme'] ?? '')) !== 'https' || isset($p['user']) || isset($p['pass']) || isset($p['port'])) {
            return null;
        }
        $gazda = strtolower((string) ($p['host'] ?? ''));
        $cale = (string) ($p['path'] ?? '');
        $tld = '(?:[a-z]{2,3}|co\.[a-z]{2}|com\.[a-z]{2})';
        $bun = match (true) {
            (bool) preg_match('~^maps\.google\.' . $tld . '$~', $gazda) => true,
            (bool) preg_match('~^(?:www\.)?google\.' . $tld . '$~', $gazda) => str_starts_with($cale, '/maps'),
            $gazda === 'maps.app.goo.gl' => strlen($cale) > 1,
            $gazda === 'g.page' => strlen($cale) > 1,
            $gazda === 'share.google' => strlen($cale) > 1,
            default => false,
        };
        if (!$bun) {
            return null;
        }
        return 'https://' . $gazda . $cale . (isset($p['query']) ? '?' . $p['query'] : '');
    }
}
