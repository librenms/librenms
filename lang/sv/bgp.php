<?php

declare(strict_types=1);

return [
    'error_codes' => [
        0 => 'Reserverad',
        1 => 'Fel i meddelandehuvud',
        2 => 'Fel i OPEN-meddelande',
        3 => 'Fel i UPDATE-meddelande',
        4 => 'Hålltimer har löpt ut',
        5 => 'Fel i tillståndsmaskin (FSM)',
        6 => 'Avslut (Cease)',
        7 => 'Fel i ROUTE-REFRESH-meddelande',
    ],
    'error_subcodes' => [
        1 => [
            0 => 'Ospecificerat',
            1 => 'Anslutningen är inte synkroniserad',
            2 => 'Felaktig meddelandelängd',
            3 => 'Felaktig meddelandetyp',
        ],
        2 => [
            0 => 'Ospecificerat',
            1 => 'Versionsnummer stöds inte',
            2 => 'Felaktigt peer-AS',
            3 => 'Felaktig BGP-identifierare',
            4 => 'Valfri parameter stöds inte',
            5 => '[Utfasad]',
            6 => 'Oacceptabel hålltid',
            7 => 'Rollfel (tillfälligt BGP-utkast)',
        ],
        3 => [
            0 => 'Ospecificerat',
            1 => 'Felformaterad attributlista',
            2 => 'Okänt välkänt attribut',
            3 => 'Saknat välkänt attribut',
            4 => 'Fel i attributflaggor',
            5 => 'Fel i attributlängd',
            6 => 'Ogiltigt ORIGIN-attribut',
            7 => '[Utfasad]',
            8 => 'Ogiltigt NEXT_HOP-attribut',
            9 => 'Fel i valfritt attribut',
            10 => 'Ogiltigt nätverksfält',
            11 => 'Felformaterad AS_PATH',
        ],
        5 => [
            0 => 'Ospecificerat fel',
            1 => 'Oväntat meddelande mottaget i tillståndet OpenSent',
            2 => 'Oväntat meddelande mottaget i tillståndet OpenConfirm',
            3 => 'Oväntat meddelande mottaget i tillståndet Established',
        ],
        6 => [
            0 => 'Reserverad',
            1 => 'Maximalt antal prefix uppnått',
            2 => 'Administrativ avstängning',
            3 => 'Peer bortkonfigurerad',
            4 => 'Administrativ återställning',
            5 => 'Anslutning avvisad',
            6 => 'Annan konfigurationsändring',
            7 => 'Hantering av anslutningskollision',
            8 => 'Slut på resurser',
            9 => 'Hård återställning',
        ],
    ],
];
