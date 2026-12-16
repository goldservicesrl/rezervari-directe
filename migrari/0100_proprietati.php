<?php

declare(strict_types=1);

// Migrarea 0100: un site cu mai multe chei EasyCheck (etapa 1). Tabelul `proprietati` (câte un rând pe cheie legată) și
// coloana `proprietate` în oglinda EasyCheck, ca fiecare cheie să aibă resursele, nopțile, prețurile, planurile, taxele,
// bugetul și cursoarele ei.
//
// Compatibilitate totală cu un site cu o singură cheie: datele de dinainte au `proprietate = ''` (scopul gol), iar prima
// proprietate legată, cea de acum, păstrează acest scop; secretele și setările ei rămân cu numele de până acum. Doar
// proprietățile adăugate după ea au scopul egal cu id-ul lor (`prop_...`).
//
// Cinci tabele mici ale oglinzii (`ec_resurse`, `planuri`, `taxe_ec`, `ec_buget`, `ec_cursoare`) primesc proprietatea în
// cheia primară. Schema nu are metode de modificare a cheii primare, așa că fiecare se reface o dată:
// tabelul nou, rândurile copiate, cel vechi șters, cel nou redenumit. Pașii se pot relua după o întrerupere. Nopțile și
// prețurile pe noapte nu își schimbă cheia (id-ul camerei, `cam_` plus 16 caractere aleatoare, e unic), ci primesc doar
// coloana, ca o proprietate să-și poată reface proiecțiile fără să le atingă pe celelalte.

use Cazo\Baza\Baza;
use Cazo\Baza\Schema;
use Cazo\Nucleu\Cai;

defined('CAZO') or exit;

/**
 * Refă un tabel cu `proprietate` în cheia primară, păstrând rândurile.
 * @param array<string,string> $coloane coloanele de până acum, în definiția Schema
 * @param list<string> $cheie coloanele cheii primare noi (cu `proprietate`)
 */
$reface = static function (Schema $s, string $tabel, array $coloane, array $cheie): void {
    $b = $s->baza();
    $nou = $tabel . '_nou';
    if ($b->tabelExista($nou)) {
        if (!$b->tabelExista($tabel)) {
            $b->pdo()->exec('ALTER TABLE ' . $b->t($nou) . ' RENAME TO ' . $b->t($tabel));
            return;
        }
        $b->pdo()->exec('DROP TABLE ' . $b->t($nou));
    }
    if ($b->coloanaExista($tabel, 'proprietate')) {
        return;
    }
    $s->tabel($nou, ['proprietate' => 'text(24) implicit \'\''] + $coloane, $cheie);
    $lista = implode(', ', array_map($b->dialect()->citeaza(...), array_keys($coloane)));
    $b->pdo()->exec('INSERT INTO ' . $b->t($nou) . ' (' . $lista . ') SELECT ' . $lista . ' FROM ' . $b->t($tabel));
    $b->pdo()->exec('DROP TABLE ' . $b->t($tabel));
    $b->pdo()->exec('ALTER TABLE ' . $b->t($nou) . ' RENAME TO ' . $b->t($tabel));
};

return [
    'descriere' => 'Mai multe chei EasyCheck: tabelul proprietăților și oglinda pe proprietate',
    'ruleaza' => static function (Schema $s) use ($reface): void {
        $s->tabel('proprietati', [
            // Id-ul proprietății din EasyCheck (GET /eu › proprietate.id); identitatea ei rămâne la schimbarea cheii.
            'id' => 'cheie(24)',
            // '' pentru prima proprietate (datele de dinaintea mai multor chei), altfel același id.
            'scop' => 'text(24) implicit \'\'',
            // Prefixul cheii de acum (ec_live_<prefix>_...), pentru legarea comenzilor vechi și pentru anunțuri.
            'prefix' => 'text(16) null',
            'prefixe_vechi' => 'json null',
            'nume' => 'text(191) implicit \'\'',
            // Orașul din adresa EasyCheck și suprascrierea din panou; orașul arătat e cel din panou, altfel cel din EasyCheck.
            'oras_ec' => 'text(120) implicit \'\'',
            'oras_panou' => 'text(120) null',
            'slug' => 'text(80) implicit \'\'',
            'oras_slug' => 'text(80) implicit \'\'',
            'cui' => 'text(32) null',
            // live | proba
            'mod' => 'text(8) null',
            // easycheck | site (sursa prețului pe fiecare cheie)
            'sursa_pret' => 'text(16) null',
            // Rezumatul GET /eu (Proiectii::eu), copia din setarea `ec.cheie` a proprietății.
            'rezumat' => 'json null',
            // activa | invalida | inactiva | citire | necunoscuta
            'stare' => 'text(16) implicit \'necunoscuta\'',
            'ordine' => 'int implicit 0',
            // expeditorul și telefonul e-mailurilor comenzilor acestei proprietăți; goale = setarea generală.
            'expeditor_email' => 'text(191) null',
            'telefon' => 'text(40) null',
            'creat_la' => 'moment null',
            'actualizat_la' => 'moment null',
        ], ['id']);
        $s->index('proprietati', 'ix_proprietati_scop', ['scop']);
        $s->index('proprietati', 'ix_proprietati_oras', ['oras_slug']);

        $reface($s, 'ec_resurse', [
            'resursa' => 'cheie(32)', 'etag' => 'text(191) null', 'corp' => 'textlung null', 'hash' => 'text(64) null', 'citit_la' => 'moment null',
            'verificat_la' => 'moment null', 'schimbat_la' => 'moment null', 'invechit' => 'bool implicit 0', 'versiune' => 'int implicit 0',
            'ultima_eroare' => 'text(500) null', 'fereastra' => 'text(32) null', 'esecuri' => 'int implicit 0', 'reincercare_la' => 'moment null',
        ], ['proprietate', 'resursa']);
        $reface($s, 'planuri', [
            'id' => 'cheie(32)', 'titlu' => 'text(191)', 'fel' => 'text(32)', 'tip' => 'text(32) null', 'prag_nopti' => 'int null', 'mod' => 'text(32)',
            'din_plan' => 'text(32) null', 'regula' => 'json null', 'rotunjire' => 'text(32) null', 'pe_persoana' => 'json null', 'avans_procent' => 'int null',
            'anulare_zile' => 'int null', 'ordine' => 'int implicit 0', 'masa' => 'text(32) null', 'masa_eticheta' => 'text(191) null', 'masa_eticheta_en' => 'text(191) null',
        ], ['proprietate', 'id']);
        $reface($s, 'taxe_ec', ['nume' => 'cheie(16)', 'corp' => 'json', 'versiune' => 'int implicit 0'], ['proprietate', 'nume']);
        $reface($s, 'ec_buget', [
            'fereastra' => 'cheie(16)', 'citiri' => 'int implicit 0', 'scrieri' => 'int implicit 0', 'ramase' => 'int null', 'reset_la' => 'moment null', 'pauza_pana' => 'moment null',
        ], ['proprietate', 'fereastra']);
        $reface($s, 'ec_cursoare', ['nume' => 'cheie(64)', 'valoare' => 'text(191) null'], ['proprietate', 'nume']);

        $s->coloana('nopti', 'proprietate', 'text(24) implicit \'\'');
        $s->coloana('nopti_pret', 'proprietate', 'text(24) implicit \'\'');
        $s->index('nopti', 'ix_nopti_proprietate', ['proprietate']);
        $s->index('nopti_pret', 'ix_nopti_pret_proprietate', ['proprietate']);

        // Prima proprietate: cea a cheii de acum, dacă site-ul e deja legat (rezumatul cheii în setarea `ec.cheie`).
        $b = $s->baza();
        if ($b->valoare('SELECT 1 FROM {proprietati} LIMIT 1') !== null) {
            return;
        }
        $v = $b->valoare("SELECT valoare FROM {setari} WHERE cheie = 'ec.cheie'");
        $rez = is_string($v) ? json_decode($v, true) : null;
        if (!is_array($rez) || !is_string($rez['proprietate'] ?? null) || !preg_match('~^prop_[0-9a-f]{16}$~', $rez['proprietate'])) {
            return;
        }
        $corp = $b->valoare("SELECT corp FROM {ec_resurse} WHERE resursa = 'proprietate' AND proprietate = ''");
        $prop = is_string($corp) ? (json_decode($corp, true) ?: []) : [];
        $nume = trim((string) ($rez['nume'] ?? $prop['nume'] ?? ''));
        $oras = trim((string) ($prop['adresa']['localitate'] ?? ''));
        $cui = strtoupper((string) preg_replace('~[^0-9A-Za-z]~', '', (string) ($prop['operator']['cui'] ?? '')));
        $cui = preg_match('~^RO(\d{2,10})$~', $cui, $mc) ? $mc[1] : $cui;
        $acum = gmdate('Y-m-d H:i:s');
        $b->insereaza('proprietati', [
            'id' => $rez['proprietate'],
            'scop' => '',
            'nume' => mb_substr($nume, 0, 191),
            'oras_ec' => mb_substr($oras, 0, 120),
            'slug' => $nume !== '' ? Cai::slug($nume) : 'proprietate',
            'oras_slug' => $oras !== '' ? Cai::slug($oras) : '',
            'cui' => $cui !== '' ? mb_substr($cui, 0, 32) : null,
            'mod' => in_array($rez['mod'] ?? null, ['live', 'proba'], true) ? $rez['mod'] : null,
            'sursa_pret' => in_array($rez['sursa'] ?? null, ['easycheck', 'site'], true) ? $rez['sursa'] : null,
            'rezumat' => json_encode($rez, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'stare' => 'necunoscuta',
            'ordine' => 1,
            'creat_la' => $acum,
            'actualizat_la' => $acum,
        ]);
    },
];
