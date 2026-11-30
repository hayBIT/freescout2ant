<?php

/**
 * Bootstrap der Testumgebung.
 *
 * Das Modul läuft sonst innerhalb von FreeScout. Hier ersetzen schlanke Stubs
 * die FreeScout-Klassen (App\Thread, App\Option, \Helper …) und die globalen
 * Helfer von Laravel; Datenbank und Verschlüsselung kommen aus den echten
 * Illuminate-Paketen, damit Abfragen und Migrationen wirklich laufen.
 */

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/Support/stubs.php';
