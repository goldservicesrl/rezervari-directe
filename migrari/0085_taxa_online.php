<?php

declare(strict_types=1);

// Migrarea 0085 (15.12.2026, planul „Taxa locală plătită online după fișă”): plata taxei locale cerută de EasyCheck
// după fișa de check-in, încasată cu cheia Stripe a gazdei, de pe acest site. `taxa_plati`: un rând pe link (jetonul semnat de
// EasyCheck, fără date personale) cu sesiunea Checkout, plata și raportul spre EasyCheck (`POST /taxa/{jeton}/plata`, cu reluări).

use Cazo\Baza\Schema;

defined('CAZO') or exit;

return [
    'descriere' => 'Plata taxei locale cerută de EasyCheck după fișa de check-in',
    'ruleaza' => static function (Schema $s): void {
        $s->tabel('taxa_plati', [
            'id' => 'id',
            'ref' => 'text(40)',
            'jeton' => 'text(64)',
            'suma' => 'bigint',
            'stare' => 'text(16)',
            'incercare' => 'int implicit 1',
            'stripe_sesiune' => 'text(80) null',
            'url' => 'text(500) null',
            'expira_la' => 'moment null',
            'stripe_pi' => 'text(80) null',
            'platit_la' => 'moment null',
            'raport' => "text(16) implicit 'nu'",
            'raport_incercari' => 'int implicit 0',
            'raport_urmatoarea' => 'moment null',
            'raport_cod' => 'text(64) null',
            'creat_la' => 'moment',
            'actualizat_la' => 'moment',
        ]);
        $s->unic('taxa_plati', 'ux_taxa_plati_ref', ['ref']);
        $s->index('taxa_plati', 'ix_taxa_plati_jeton', ['jeton']);
        $s->index('taxa_plati', 'ix_taxa_plati_raport', ['raport', 'raport_urmatoarea']);
    },
];
