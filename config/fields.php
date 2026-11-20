<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Photovoltaik
    |--------------------------------------------------------------------------
    */

    'pv1Power' => [
        'mqtt'      => 'powGetPv',
        'label'     => 'PV1 Leistung',
        'unit'      => 'W',
        'type'      => 'float',
        'decimals'  => 1,
        'group'     => 'PV',
        'export'    => true,
    ],

    'pv2Power' => [
        'mqtt'      => 'powGetPv2',
        'label'     => 'PV2 Leistung',
        'unit'      => 'W',
        'type'      => 'float',
        'decimals'  => 1,
        'group'     => 'PV',
        'export'    => true,
    ],

    'pvTotalPower' => [
        'mqtt'      => null,
        'label'     => 'PV Gesamt',
        'unit'      => 'W',
        'type'      => 'float',
        'decimals'  => 1,
        'group'     => 'PV',
        'export'    => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Netz
    |--------------------------------------------------------------------------
    */

    'gridPower' => [
        'mqtt'      => 'gridConnectionPower',
        'label'     => 'Netzleistung',
        'unit'      => 'W',
        'type'      => 'float',
        'decimals'  => 1,
        'group'     => 'Netz',
        'export'    => true,
    ],

    'gridVoltage' => [
        'mqtt'      => 'gridConnectionVol',
        'label'     => 'Netzspannung',
        'unit'      => 'V',
        'type'      => 'float',
        'decimals'  => 1,
        'group'     => 'Netz',
        'export'    => true,
    ],

    'gridCurrent' => [
        'mqtt'      => 'gridConnectionAmp',
        'label'     => 'Netzstrom',
        'unit'      => 'A',
        'type'      => 'float',
        'decimals'  => 2,
        'group'     => 'Netz',
        'export'    => true,
    ],

    'gridFrequency' => [
        'mqtt'      => 'gridConnectionFreq',
        'label'     => 'Netzfrequenz',
        'unit'      => 'Hz',
        'type'      => 'float',
        'decimals'  => 2,
        'group'     => 'Netz',
        'export'    => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | PV Eingang
    |--------------------------------------------------------------------------
    */

    'pv1Voltage' => [
        'mqtt'      => 'plugInInfoPvVol',
        'label'     => 'PV1 Spannung',
        'unit'      => 'V',
        'type'      => 'float',
        'decimals'  => 2,
        'group'     => 'PV',
        'export'    => true,
    ],

    'pv1Current' => [
        'mqtt'      => 'plugInInfoPvAmp',
        'label'     => 'PV1 Strom',
        'unit'      => 'A',
        'type'      => 'float',
        'decimals'  => 2,
        'group'     => 'PV',
        'export'    => true,
    ],

    'pv2Voltage' => [
        'mqtt'      => 'plugInInfoPv2Vol',
        'label'     => 'PV2 Spannung',
        'unit'      => 'V',
        'type'      => 'float',
        'decimals'  => 2,
        'group'     => 'PV',
        'export'    => true,
    ],

    'pv2Current' => [
        'mqtt'      => 'plugInInfoPv2Amp',
        'label'     => 'PV2 Strom',
        'unit'      => 'A',
        'type'      => 'float',
        'decimals'  => 2,
        'group'     => 'PV',
        'export'    => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | System
    |--------------------------------------------------------------------------
    */

    'temperature' => [
        'mqtt'      => 'invNtcTemp3',
        'label'     => 'Temperatur',
        'unit'      => '°C',
        'type'      => 'float',
        'decimals'  => 1,
        'group'     => 'System',
        'export'    => true,
    ],

    'wifiRssi' => [
        'mqtt'      => 'moduleWifiRssi',
        'label'     => 'WLAN',
        'unit'      => 'dBm',
        'type'      => 'int',
        'group'     => 'System',
        'export'    => true,
    ],

    'status' => [
        'mqtt'      => 'gridConnectionSta',
        'label'     => 'Status',
        'unit'      => '',
        'type'      => 'string',
        'group'     => 'System',
        'export'    => true,
    ],

];