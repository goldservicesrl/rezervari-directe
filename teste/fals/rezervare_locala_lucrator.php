<?php

declare(strict_types=1);

// Lucrătorul testului de concurență al rezervărilor locale (audit 22.12.2026, SP-05): un proces propriu, cu conexiunea lui la baza
// partajată, care așteaptă fișierul de start și trimite o rezervare prin TransportLocal. Argumente: fișierul JSON de configurare.
// Scrie pe ieșire „<status> <cod>” și nimic altceva.

define('CAZO', true);
require dirname(__DIR__, 2) . '/app/incarca.php';

use Cazo\Baza\Baza;
use Cazo\Nucleu\Aplicatie;
use Cazo\Nucleu\CeasFix;
use Cazo\Nucleu\Config;
use Cazo\Securitate\Chei;

$c = json_decode((string) file_get_contents($argv[1]), true);
$baza = Baza::conecteaza($c['baza'], $c['prefix']);
$cfg = new Config(['id_instalare' => 'test', 'site_url' => 'https://cazo.test', 'limba_implicita' => 'ro', 'limbi' => ['ro', 'en'], 'rescriere' => true,
    'baza' => ['driver' => $c['baza']['driver'], 'prefix' => $c['prefix']], 'cale_public' => $c['privat']], $c['privat']);
$app = new Aplicatie($cfg, new Chei(str_repeat("\x42", 32)), $baza, new CeasFix((int) $c['acum']));
$transport = new \Cazo\Local\TransportLocal($app);
$limita = microtime(true) + 20;
while (!is_file($c['start']) && microtime(true) < $limita) {
    usleep(1000);
}
$r = $transport->trimite('POST', 'https://cazo.test/api/v1/rezervari', ['Idempotency-Key' => $c['cheie']], $c['corp'], []);
$j = json_decode($r->corp, true);
echo $r->status . ' ' . (is_array($j) ? ($j['eroare']['cod'] ?? $j['stare'] ?? '') : '');
