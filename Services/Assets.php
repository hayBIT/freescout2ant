<?php

namespace Modules\AmeiseModule\Services;

/**
 * URLs der Modul-Dateien (JS/CSS) mit Versionsparameter. Ohne ihn liefern
 * Browser und Proxys nach einem Modul-Update weiter die alte Datei aus dem
 * Cache — dann passen Skripte und Server nicht mehr zusammen.
 */
class Assets
{
    /**
     * @param string      $file Pfad relativ zu Public/, z. B. "js/crm.js"
     * @param string|null $base Öffentlicher Pfad des Moduls; Standard: der von FreeScout
     */
    public static function url(string $file, ?string $base = null): string
    {
        if ($base === null) {
            $base = \Module::getPublicPath(AMEISE_MODULE);
        }
        $mtime = @filemtime(dirname(__DIR__) . '/Public/' . $file);

        return rtrim($base, '/') . '/' . $file . '?v=' . ($mtime ?: '0');
    }
}
