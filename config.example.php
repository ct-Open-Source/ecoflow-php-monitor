<?php

return [

    /*
    |--------------------------------------------------------------------------
    | EcoFlow Cloud
    |--------------------------------------------------------------------------
    */

    'host' => 'https://api.ecoflow.com',

    'accessKey' => 'DEIN_ACCESS_KEY',

    'secretKey' => 'DEIN_SECRET_KEY',

    'serial' => 'SERIENNUMMER_DES_WECHSELRICHTERS',

    /*
    |--------------------------------------------------------------------------
    | Debug
    |--------------------------------------------------------------------------
    */

    'debug' => false,

    'verifySSL' => true,

    /*
    |--------------------------------------------------------------------------
    | CSV
    |--------------------------------------------------------------------------
    */

    /*
     * Speicherintervall in Sekunden.
     */
    'csvInterval' => 60,

    /*
     * Maximales Alter (Sekunden) des letzten vollständigen
     * MQTT-Snapshots, damit ein Messpunkt gespeichert wird.
     *
     * 0 = Prüfung deaktivieren
     */
    'maxSnapshotAge' => 10,

];