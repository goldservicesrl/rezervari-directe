<?php

declare(strict_types=1);

// Migrarea 0102 (16.12.2026, repararea recenziei „Taxa locală plătită online după fișă”): sesiunile Stripe ale fiecărui link de taxă
// (`taxa_sesiuni`: o sesiune nouă o expiră pe cea veche, iar plata unei sesiuni vechi se recunoaște oricând) și raportările spre EasyCheck
// care nu sunt prima încasare (`taxa_raportari`: a doua plată, rambursarea, contestarea), cu aceleași reluări ca raportul din `taxa_plati`.

use Cazo\Baza\Schema;

defined('CAZO') or exit;

return [
    'descriere' => 'Sesiunile Stripe ale taxei locale și raportările rambursărilor și contestărilor spre EasyCheck',
    'ruleaza' => static function (Schema $s): void {
        $s->tabel('taxa_sesiuni', [
            'id' => 'id',
            'ref' => 'text(40)',
            'sesiune' => 'text(80)',
            'suma' => 'bigint',
            'stare' => "text(16) implicit 'deschisa'",
            'stripe_pi' => 'text(80) null',
            'creat_la' => 'moment',
            'actualizat_la' => 'moment',
        ]);
        $s->unic('taxa_sesiuni', 'ux_taxa_sesiuni_sesiune', ['sesiune']);
        $s->index('taxa_sesiuni', 'ix_taxa_sesiuni_ref', ['ref']);
        $s->index('taxa_sesiuni', 'ix_taxa_sesiuni_pi', ['stripe_pi']);
        $s->tabel('taxa_raportari', [
            'id' => 'id',
            'ref' => 'text(40)',
            'tip' => 'text(24)',
            'pi' => 'text(80)',
            'suma' => 'bigint',
            'contestare' => 'text(16) null',
            'la' => 'moment',
            'cheie' => 'text(64)',
            'raport' => "text(16) implicit 'de_trimis'",
            'raport_incercari' => 'int implicit 0',
            'raport_urmatoarea' => 'moment null',
            'raport_cod' => 'text(64) null',
            'creat_la' => 'moment',
            'actualizat_la' => 'moment',
        ]);
        $s->unic('taxa_raportari', 'ux_taxa_raportari_cheie', ['cheie']);
        $s->index('taxa_raportari', 'ix_taxa_raportari_raport', ['raport', 'raport_urmatoarea']);
        $s->index('taxa_raportari', 'ix_taxa_raportari_ref', ['ref', 'tip']);
    },
];
