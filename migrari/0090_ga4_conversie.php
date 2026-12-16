<?php

declare(strict_types=1);

// Migrarea 0090 (16.12.2026): conversia `purchase` din Google Analytics 4 pleacă o singură dată pe comandă.
// `comenzi.ga4_trimisa_la`: momentul în care site-ul a dat datele conversiei browserului (UPDATE atomic, `Statistici\Ga4::revendica`).

use Cazo\Baza\Schema;

defined('CAZO') or exit;

return [
    'descriere' => 'Conversia GA4: momentul trimiterii, pe comandă',
    'ruleaza' => static function (Schema $s): void {
        $s->coloana('comenzi', 'ga4_trimisa_la', 'moment null');
    },
];
