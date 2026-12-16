<?php

declare(strict_types=1);

// Migrarea 0101: proprietatea fiecărei comenzi (o comandă = o proprietate). Comenzile de până acum aparțin primei
// proprietăți (singura legată), deci primesc id-ul ei; comenzile făcute cu o cheie legată mai târziu o primesc de la creare.
// Fără proprietate (site fără cheie, comenzi locale), coloana rămâne NULL.

use Cazo\Baza\Schema;

defined('CAZO') or exit;

return [
    'descriere' => 'Proprietatea comenzii',
    'ruleaza' => static function (Schema $s): void {
        $s->coloana('comenzi', 'proprietate', 'text(24) null');
        $s->index('comenzi', 'ix_comenzi_proprietate', ['proprietate']);
        $b = $s->baza();
        $id = $b->valoare('SELECT id FROM {proprietati} WHERE scop = \'\' ORDER BY ordine, id LIMIT 1');
        if (is_string($id) && $id !== '') {
            $b->executa('UPDATE {comenzi} SET proprietate = ? WHERE proprietate IS NULL AND (cheie_prefix IS NULL OR cheie_prefix <> ?)', [$id, 'cazoloc0']);
        }
    },
];
