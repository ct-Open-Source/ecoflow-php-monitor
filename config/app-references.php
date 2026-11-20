<?php
/*
|--------------------------------------------------------------------------
| EcoFlow PHP Monitor
|--------------------------------------------------------------------------
|
| Version : 1.5.4
| Datei   : config/app-references.php
|
| Verbindliche App-Tagesreferenzen für rein lesende Energievergleiche.
|
| Die Werte werden als Zeichenketten gespeichert, damit ihre Dezimalstellen
| exakt verarbeitet werden können.
|
| Die Werte liest man in der Hersteller-App ab (Tagesertrag in kWh) und
| trägt sie hier von Hand ein. Die Einträge unten sind Beispiele und
| sollten durch eigene Werte ersetzt oder gelöscht werden.
|
| Beispiel:
| "3.1" wird als exakt 3,10 kWh beziehungsweise 3.100 Wh behandelt.
|
*/

return [
    // 'JJJJ-MM-TT' => 'Tagesertrag laut App in kWh',
    '2026-08-11' => '3.1',
    '2026-08-12' => '3.19',
    '2026-08-13' => '3.19',
];
