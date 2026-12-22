<?php

declare(strict_types=1);

// Migrarea 0103 (22.12.2026, auditul SEO): data ultimei salvări a unei pagini a gazdei (`pagini.actualizat_la`), pentru `<lastmod>` din
// sitemap. Paginile salvate înainte rămân fără dată, iar sitemapul le lasă fără `<lastmod>` până la prima salvare.

use Cazo\Baza\Schema;

defined('CAZO') or exit;

return [
    'descriere' => 'Data ultimei salvări a paginilor gazdei, pentru lastmod din sitemap',
    'ruleaza' => static function (Schema $s): void {
        $s->coloana('pagini', 'actualizat_la', 'moment null');
    },
];
