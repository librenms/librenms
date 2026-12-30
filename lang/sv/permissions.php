<?php

declare(strict_types=1);

return [
    'alert' => [
        'title' => 'Larm',
        'viewAll' => ['label' => 'Visa alla larm', 'description' => 'Visa larm för varje enhet.'],
        'view' => ['label' => 'Visa larm', 'description' => 'Visa larm för enheter som användaren har åtkomst till.'],
        'detail' => ['label' => 'Visa larmdetaljer', 'description' => 'Visa fullständig information om ett larm.'],
        'update' => ['label' => 'Kvittera larm', 'description' => 'Kvittera, ta bort kvittering och lägg till anteckningar på larm.'],
        'delete' => ['label' => 'Ta bort larm', 'description' => 'Ta bort larm från larmhistoriken.'],
    ],

    'alert-log' => [
        'title' => 'Larmlogg',
        'viewAll' => ['label' => 'Visa hela larmloggen', 'description' => 'Visa larmhistorik för varje enhet.'],
        'view' => ['label' => 'Visa larmloggen', 'description' => 'Visa larmhistorik för enheter som användaren har åtkomst till.'],
    ],

    'alert-rule' => [
        'title' => 'Larmregler',
        'viewAll' => ['label' => 'Visa alla larmregler', 'description' => 'Visa varje larmregel.'],
        'view' => ['label' => 'Visa larmregler', 'description' => 'Visa larmregler för enheter som användaren har åtkomst till.'],
        'create' => ['label' => 'Skapa larmregler', 'description' => 'Lägg till nya larmregler.', 'risk' => 'Regler kan innehålla rå SQL som körs mot databasen.'],
        'update' => ['label' => 'Redigera larmregler', 'description' => 'Ändra befintliga larmregler.', 'risk' => 'Regler kan innehålla rå SQL som körs mot databasen.'],
        'delete' => ['label' => 'Ta bort larmregler', 'description' => 'Ta bort larmregler.'],
    ],

    'alert-schedule' => [
        'title' => 'Larmscheman',
        'view' => ['label' => 'Visa underhållsfönster', 'description' => 'Visa schemalagt underhåll.'],
        'create' => ['label' => 'Skapa underhållsfönster', 'description' => 'Schemalägg underhåll för att tysta larm.'],
        'update' => ['label' => 'Redigera underhållsfönster', 'description' => 'Ändra schemalagt underhåll.'],
        'delete' => ['label' => 'Ta bort underhållsfönster', 'description' => 'Ta bort schemalagt underhåll.'],
    ],

    'alert-template' => [
        'title' => 'Larmmallar',
        'view' => ['label' => 'Visa larmmallar', 'description' => 'Visa mallarna som används för larmmeddelanden.'],
        'create' => ['label' => 'Skapa larmmallar', 'description' => 'Lägg till nya larmmallar.', 'risk' => 'Mallar innehåller Blade-kod och kan köra PHP på servern.'],
        'update' => ['label' => 'Redigera larmmallar', 'description' => 'Ändra befintliga larmmallar.', 'risk' => 'Mallar innehåller Blade-kod och kan köra PHP på servern.'],
        'delete' => ['label' => 'Ta bort larmmallar', 'description' => 'Ta bort larmmallar.'],
    ],

    'alert-transport' => [
        'title' => 'Larmtransporter',
        'view' => ['label' => 'Visa larmtransporter', 'description' => 'Visa vart larm skickas, inklusive lagrade inloggningsuppgifter.'],
        'create' => ['label' => 'Skapa larmtransporter', 'description' => 'Lägg till nya mål att skicka larm till.', 'risk' => 'Transporter kan köra program på servern och skicka data till valfri adress.'],
        'update' => ['label' => 'Redigera larmtransporter', 'description' => 'Ändra vart larm skickas.', 'risk' => 'Transporter kan köra program på servern och skicka data till valfri adress.'],
        'delete' => ['label' => 'Ta bort larmtransporter', 'description' => 'Ta bort larmtransporter.'],
    ],

    'api' => [
        'title' => 'API',
        'access' => ['label' => 'Använd API:et', 'description' => 'Använd API-tokens. API:et kontrollerar fortfarande övriga behörigheter.'],
    ],

    'application' => [
        'title' => 'Applikationer',
        'viewAll' => ['label' => 'Visa alla applikationer', 'description' => 'Visa applikationer på varje enhet.'],
        'view' => ['label' => 'Visa applikationer', 'description' => 'Visa applikationer på enheter som användaren har åtkomst till.'],
        'update' => ['label' => 'Redigera applikationer', 'description' => 'Ändra applikationsdata.'],
    ],

    'auth-log' => [
        'title' => 'Autentiseringslogg',
        'view' => ['label' => 'Visa autentiseringsloggen', 'description' => 'Visa vem som loggade in, varifrån och när.'],
    ],

    'bill' => [
        'title' => 'Fakturor',
        'viewAll' => ['label' => 'Visa alla fakturor', 'description' => 'Visa varje faktura.'],
        'view' => ['label' => 'Visa fakturor', 'description' => 'Visa fakturor som användaren har åtkomst till.'],
        'create' => ['label' => 'Skapa fakturor', 'description' => 'Lägg till nya fakturor.'],
        'update' => ['label' => 'Redigera fakturor', 'description' => 'Ändra fakturainställningar.'],
        'delete' => ['label' => 'Ta bort fakturor', 'description' => 'Ta bort fakturor och deras historik.'],
    ],

    'component' => [
        'title' => 'Komponenter',
        'viewAll' => ['label' => 'Visa alla komponenter', 'description' => 'Visa komponenter på varje enhet.'],
        'view' => ['label' => 'Visa komponenter', 'description' => 'Visa komponenter på enheter som användaren har åtkomst till.'],
        'create' => ['label' => 'Skapa komponenter', 'description' => 'Lägg till nya komponenter.'],
        'update' => ['label' => 'Redigera komponenter', 'description' => 'Ändra komponentdata.'],
        'delete' => ['label' => 'Ta bort komponenter', 'description' => 'Ta bort komponenter.'],
    ],

    'config-backup' => [
        'title' => 'Konfigurationssäkerhetskopior',
        'view' => ['label' => 'Visa enhetskonfigurationer', 'description' => 'Visa säkerhetskopierade enhetskonfigurationer.', 'risk' => 'Konfigurationer innehåller ofta lösenord och nycklar.'],
        'refresh' => ['label' => 'Uppdatera enhetskonfigurationer', 'description' => 'Starta en ny säkerhetskopiering av konfigurationen nu.'],
    ],

    'custom-map' => [
        'title' => 'Anpassade kartor',
        'viewAll' => ['label' => 'Visa alla kartor', 'description' => 'Visa varje anpassad karta.'],
        'view' => ['label' => 'Visa kartor', 'description' => 'Visa kartor med enheter som användaren har åtkomst till.'],
        'create' => ['label' => 'Skapa kartor', 'description' => 'Lägg till nya anpassade kartor.'],
        'update' => ['label' => 'Redigera kartor', 'description' => 'Ändra anpassade kartor.'],
        'delete' => ['label' => 'Ta bort kartor', 'description' => 'Ta bort anpassade kartor.'],
    ],

    'customoid' => [
        'title' => 'Anpassade OID:er',
        'viewAll' => ['label' => 'Visa alla anpassade OID:er', 'description' => 'Visa anpassade OID:er på varje enhet.'],
        'view' => ['label' => 'Visa anpassade OID:er', 'description' => 'Visa anpassade OID:er på enheter som användaren har åtkomst till.'],
        'create' => ['label' => 'Skapa anpassade OID:er', 'description' => 'Lägg till nya anpassade OID:er.'],
        'update' => ['label' => 'Redigera anpassade OID:er', 'description' => 'Ändra anpassade OID:er.'],
        'delete' => ['label' => 'Ta bort anpassade OID:er', 'description' => 'Ta bort anpassade OID:er.'],
    ],

    'dashboard' => [
        'title' => 'Instrumentpaneler',
        'update' => ['label' => 'Redigera delade instrumentpaneler', 'description' => 'Ändra instrumentpaneler som andra användare delat för redigering.'],
        'delete' => ['label' => 'Ta bort valfri instrumentpanel', 'description' => 'Ta bort instrumentpaneler som ägs av andra användare.'],
        'copy' => ['label' => 'Kopiera instrumentpaneler', 'description' => 'Kopiera instrumentpaneler till andra användare.'],
    ],

    'device' => [
        'title' => 'Enheter',
        'viewAll' => ['label' => 'Visa alla enheter', 'description' => 'Visa varje enhet.'],
        'view' => ['label' => 'Visa enheter', 'description' => 'Visa enheter som användaren har åtkomst till.'],
        'create' => ['label' => 'Lägg till enheter', 'description' => 'Lägg till nya enheter.'],
        'update' => ['label' => 'Redigera enheter', 'description' => 'Ändra enhetsinställningar.'],
        'delete' => ['label' => 'Ta bort enheter', 'description' => 'Ta bort enheter och all deras data.'],
        'debug' => ['label' => 'Felsök enheter', 'description' => 'Kör snmpwalk, polling och upptäckt på begäran.', 'risk' => 'Felsökningsutdata kan visa SNMP-inloggningsuppgifter.'],
        'updateNotes' => ['label' => 'Redigera enhetsanteckningar', 'description' => 'Ändra anteckningarna för en enhet.'],
    ],

    'device-group' => [
        'title' => 'Enhetsgrupper',
        'viewAll' => ['label' => 'Visa alla enhetsgrupper', 'description' => 'Visa varje enhetsgrupp.'],
        'view' => ['label' => 'Visa enhetsgrupper', 'description' => 'Visa grupper med enheter som användaren har åtkomst till.'],
        'create' => ['label' => 'Skapa enhetsgrupper', 'description' => 'Lägg till nya enhetsgrupper.'],
        'update' => ['label' => 'Redigera enhetsgrupper', 'description' => 'Ändra enhetsgrupper.'],
        'delete' => ['label' => 'Ta bort enhetsgrupper', 'description' => 'Ta bort enhetsgrupper.'],
    ],

    'diskio' => [
        'title' => 'Disk-I/O',
        'viewAll' => ['label' => 'Visa all disk-I/O', 'description' => 'Visa disk-I/O på varje enhet.'],
        'view' => ['label' => 'Visa disk-I/O', 'description' => 'Visa disk-I/O på enheter som användaren har åtkomst till.'],
    ],

    'eventlog' => [
        'title' => 'Händelselogg',
        'viewAll' => ['label' => 'Visa hela händelseloggen', 'description' => 'Visa händelser för varje enhet.'],
        'view' => ['label' => 'Visa händelseloggen', 'description' => 'Visa händelser för enheter som användaren har åtkomst till.'],
        'create' => ['label' => 'Lägg till händelseloggposter', 'description' => 'Lägg till händelser via API:et för enheter som användaren har åtkomst till.'],
    ],

    'inventory' => [
        'title' => 'Inventarier',
        'viewAll' => ['label' => 'Visa alla inventarier', 'description' => 'Visa hårdvaruinventarier för varje enhet.'],
        'view' => ['label' => 'Visa inventarier', 'description' => 'Visa hårdvaruinventarier för enheter som användaren har åtkomst till.'],
        'purge' => ['label' => 'Rensa inventarier', 'description' => 'Ta bort inventarier som blivit kvar från borttagna enheter.'],
    ],

    'irc' => [
        'title' => 'IRC-bot',
        'join' => ['label' => 'Låt boten ansluta', 'description' => 'Be IRC-boten att gå med i en kanal.'],
        'quit' => ['label' => 'Låt boten avsluta', 'description' => 'Be IRC-boten att koppla från.'],
        'reload' => ['label' => 'Ladda om boten', 'description' => 'Be IRC-boten att läsa in sina inställningar på nytt.'],
    ],

    'link' => [
        'title' => 'Länkar',
        'viewAll' => ['label' => 'Visa alla länkar', 'description' => 'Visa varje grannlänk (CDP, LLDP, ...).'],
        'view' => ['label' => 'Visa länkar', 'description' => 'Visa länkar på enheter som användaren har åtkomst till.'],
    ],

    'location' => [
        'title' => 'Platser',
        'viewAll' => ['label' => 'Visa alla platser', 'description' => 'Visa varje plats.'],
        'view' => ['label' => 'Visa platser', 'description' => 'Visa platser för enheter som användaren har åtkomst till.'],
        'create' => ['label' => 'Skapa platser', 'description' => 'Lägg till nya platser.'],
        'update' => ['label' => 'Redigera platser', 'description' => 'Ändra platser och deras koordinater.'],
        'delete' => ['label' => 'Ta bort platser', 'description' => 'Ta bort platser.'],
    ],

    'mempool' => [
        'title' => 'Minne',
        'viewAll' => ['label' => 'Visa allt minne', 'description' => 'Visa minnesanvändning på varje enhet.'],
        'view' => ['label' => 'Visa minne', 'description' => 'Visa minnesanvändning på enheter som användaren har åtkomst till.'],
        'update' => ['label' => 'Redigera minne', 'description' => 'Ändra tröskelvärden för minne.'],
    ],

    'notification' => [
        'title' => 'Aviseringar',
        'create' => ['label' => 'Skapa aviseringar', 'description' => 'Publicera aviseringar för alla användare.'],
        'update' => ['label' => 'Redigera aviseringar', 'description' => 'Ändra aviseringar.'],
        'delete' => ['label' => 'Ta bort aviseringar', 'description' => 'Ta bort aviseringar.'],
    ],

    'outage' => [
        'title' => 'Driftstopp',
        'viewAll' => ['label' => 'Visa alla driftstopp', 'description' => 'Visa driftstoppshistorik för varje enhet.'],
        'view' => ['label' => 'Visa driftstopp', 'description' => 'Visa driftstoppshistorik för enheter som användaren har åtkomst till.'],
    ],

    'oxidized' => [
        'title' => 'Oxidized',
        'search' => ['label' => 'Sök konfigurationer', 'description' => 'Sök i texten i konfigurationssäkerhetskopior från Oxidized.'],
    ],

    'peering-db' => [
        'title' => 'PeeringDB',
        'view' => ['label' => 'Visa PeeringDB', 'description' => 'Visa data från PeeringDB.'],
    ],

    'plugin' => [
        'title' => 'Insticksprogram',
        'admin' => ['label' => 'Hantera insticksprogram', 'description' => 'Aktivera eller inaktivera insticksprogram och ändra deras inställningar.', 'risk' => 'Insticksprogram kör PHP-kod på servern.'],
    ],

    'poller' => [
        'title' => 'Pollers',
        'view' => ['label' => 'Visa pollers', 'description' => 'Visa pollers och deras status.'],
        'update' => ['label' => 'Redigera pollers', 'description' => 'Ändra pollerinställningar.'],
        'delete' => ['label' => 'Ta bort pollers', 'description' => 'Ta bort pollers.'],
    ],

    'poller-group' => [
        'title' => 'Pollergrupper',
        'create' => ['label' => 'Skapa pollergrupper', 'description' => 'Lägg till nya pollergrupper.'],
        'update' => ['label' => 'Redigera pollergrupper', 'description' => 'Ändra pollergrupper.'],
        'delete' => ['label' => 'Ta bort pollergrupper', 'description' => 'Ta bort pollergrupper.'],
    ],

    'port' => [
        'title' => 'Portar',
        'viewAll' => ['label' => 'Visa alla portar', 'description' => 'Visa varje port tillsammans med dess adresser, VLAN och FDB.'],
        'view' => ['label' => 'Visa portar', 'description' => 'Visa portar som användaren har åtkomst till, tillsammans med adresser, VLAN och FDB.'],
        'update' => ['label' => 'Redigera portar', 'description' => 'Ändra portbeskrivningar och inställningar.'],
        'delete' => ['label' => 'Ta bort portar', 'description' => 'Ta bort portar och all deras data.'],
    ],

    'port-group' => [
        'title' => 'Portgrupper',
        'viewAll' => ['label' => 'Visa alla portgrupper', 'description' => 'Visa varje portgrupp.'],
        'view' => ['label' => 'Visa portgrupper', 'description' => 'Visa grupper med portar som användaren har åtkomst till.'],
        'create' => ['label' => 'Skapa portgrupper', 'description' => 'Lägg till nya portgrupper.'],
        'update' => ['label' => 'Redigera portgrupper', 'description' => 'Ändra portgrupper.'],
        'delete' => ['label' => 'Ta bort portgrupper', 'description' => 'Ta bort portgrupper.'],
    ],

    'processor' => [
        'title' => 'Processorer',
        'viewAll' => ['label' => 'Visa alla processorer', 'description' => 'Visa CPU-användning på varje enhet.'],
        'view' => ['label' => 'Visa processorer', 'description' => 'Visa CPU-användning på enheter som användaren har åtkomst till.'],
        'update' => ['label' => 'Redigera processorer', 'description' => 'Ändra tröskelvärden för processorer.'],
    ],

    'reporting' => [
        'title' => 'Rapportering',
        'update' => ['label' => 'Ändra användningsrapportering', 'description' => 'Aktivera eller inaktivera anonym användningsrapportering.'],
    ],

    'role' => [
        'title' => 'Roller',
        'view' => ['label' => 'Visa roller', 'description' => 'Visa roller och deras behörigheter.'],
        'create' => ['label' => 'Skapa roller', 'description' => 'Lägg till nya roller.', 'risk' => 'Kan skapa en roll med valfria behörigheter.'],
        'update' => ['label' => 'Redigera roller', 'description' => 'Ändra behörigheterna i en roll.', 'risk' => 'Kan ge valfri roll, inklusive den egna, valfria behörigheter.'],
        'delete' => ['label' => 'Ta bort roller', 'description' => 'Ta bort roller.'],
    ],

    'routing' => [
        'title' => 'Routning',
        'viewAll' => ['label' => 'Visa all routning', 'description' => 'Visa BGP, OSPF, MPLS, VRF:er och rutter på varje enhet.'],
        'view' => ['label' => 'Visa routning', 'description' => 'Visa BGP, OSPF, MPLS, VRF:er och rutter på enheter som användaren har åtkomst till.'],
        'update' => ['label' => 'Redigera routning', 'description' => 'Ändra routningsdata, till exempel beskrivningar av BGP-peers.'],
    ],

    'secret' => [
        'title' => 'Hemligheter',
        'viewAll' => ['label' => 'Visa alla hemligheter', 'description' => 'Visa alla hemligheter'],
        'view' => ['label' => 'Visa hemligheter', 'description' => 'Visa hemligheter som används av enheter som användaren har åtkomst till'],
        'create' => ['label' => 'Lägg till hemligheter', 'description' => 'Lägg till nya hemligheter'],
        'update' => ['label' => 'Redigera hemligheter', 'description' => 'Ändra hemligheter'],
        'delete' => ['label' => 'Ta bort hemligheter', 'description' => 'Ta bort oanvända hemligheter'],
        'unmask' => ['label' => 'Avslöja hemligheter', 'description' => 'Visa hemlighetsvärden som lösenord och SNMP-communities', 'risk' => 'Visar inloggningsuppgifter i klartext.'],
    ],

    'sensor' => [
        'title' => 'Sensorer',
        'viewAll' => ['label' => 'Visa alla sensorer', 'description' => 'Visa hälsosensorer på varje enhet.'],
        'view' => ['label' => 'Visa sensorer', 'description' => 'Visa hälsosensorer på enheter som användaren har åtkomst till.'],
        'update' => ['label' => 'Redigera sensorer', 'description' => 'Ändra sensorgränser och larm.'],
    ],

    'service' => [
        'title' => 'Tjänster',
        'viewAll' => ['label' => 'Visa alla tjänster', 'description' => 'Visa varje tjänstekontroll.'],
        'view' => ['label' => 'Visa tjänster', 'description' => 'Visa tjänstekontroller på enheter som användaren har åtkomst till.'],
        'create' => ['label' => 'Lägg till tjänster', 'description' => 'Lägg till tjänstekontroller på enheter.', 'risk' => 'Tjänstekontroller kör kommandon på pollern.'],
        'update' => ['label' => 'Redigera tjänster', 'description' => 'Ändra tjänstekontroller.', 'risk' => 'Tjänstekontroller kör kommandon på pollern.'],
        'delete' => ['label' => 'Ta bort tjänster', 'description' => 'Ta bort tjänstekontroller.'],
    ],

    'service-template' => [
        'title' => 'Tjänstemallar',
        'view' => ['label' => 'Visa tjänstemallar', 'description' => 'Visa tjänstemallar.'],
        'create' => ['label' => 'Skapa tjänstemallar', 'description' => 'Lägg till nya tjänstemallar.', 'risk' => 'Tjänstekontroller kör kommandon på pollern.'],
        'update' => ['label' => 'Redigera tjänstemallar', 'description' => 'Ändra tjänstemallar.', 'risk' => 'Tjänstekontroller kör kommandon på pollern.'],
        'delete' => ['label' => 'Ta bort tjänstemallar', 'description' => 'Ta bort tjänstemallar.'],
    ],

    'settings' => [
        'title' => 'Inställningar',
        'view' => ['label' => 'Visa inställningar', 'description' => 'Visa globala inställningar.'],
        'update' => ['label' => 'Redigera inställningar', 'description' => 'Ändra globala inställningar.', 'risk' => 'Inställningarna omfattar programsökvägar och inloggningsuppgifter, vilket ligger nära full kontroll.'],
    ],

    'ssl-certificate' => [
        'title' => 'SSL-certifikat',
        'viewAll' => ['label' => 'Visa alla certifikat', 'description' => 'Visa varje övervakat SSL-certifikat.'],
        'view' => ['label' => 'Visa certifikat', 'description' => 'Visa certifikat på enheter som användaren har åtkomst till samt certifikat som inte är knutna till en enhet.'],
        'create' => ['label' => 'Lägg till certifikat', 'description' => 'Börja övervaka ett SSL-certifikat.'],
        'update' => ['label' => 'Redigera certifikat', 'description' => 'Ändra övervakade SSL-certifikat.'],
        'delete' => ['label' => 'Ta bort certifikat', 'description' => 'Sluta övervaka ett SSL-certifikat.'],
    ],

    'storage' => [
        'title' => 'Lagring',
        'viewAll' => ['label' => 'Visa all lagring', 'description' => 'Visa diskanvändning på varje enhet.'],
        'view' => ['label' => 'Visa lagring', 'description' => 'Visa diskanvändning på enheter som användaren har åtkomst till.'],
        'update' => ['label' => 'Redigera lagring', 'description' => 'Ändra tröskelvärden för lagring.'],
    ],

    'syslog' => [
        'title' => 'Syslog',
        'viewAll' => ['label' => 'Visa all syslog', 'description' => 'Visa syslog för varje enhet.'],
        'view' => ['label' => 'Visa syslog', 'description' => 'Visa syslog för enheter som användaren har åtkomst till.'],
        'delete' => ['label' => 'Ta bort syslog', 'description' => 'Ta bort syslog-historik.'],
    ],

    'tools' => [
        'title' => 'Verktyg',
        'oui' => ['label' => 'MAC-tillverkarsökning', 'description' => 'Slå upp tillverkaren för en MAC-adress.'],
        'ripe' => ['label' => 'RIPE-uppslagning', 'description' => 'Slå upp IP- och ASN-uppgifter i RIPE-databasen.'],
    ],

    'user' => [
        'title' => 'Användare',
        'view' => ['label' => 'Visa användare', 'description' => 'Visa användarkonton.'],
        'create' => ['label' => 'Skapa användare', 'description' => 'Lägg till nya användarkonton.', 'risk' => 'Kan skapa konton med valfri roll.'],
        'update' => ['label' => 'Redigera användare', 'description' => 'Ändra användarkonton och deras roller.', 'risk' => 'Kan ge valfri användare, inklusive sig själv, valfri roll.'],
        'delete' => ['label' => 'Ta bort användare', 'description' => 'Ta bort användarkonton.'],
        'manage' => ['label' => 'Hantera användaråtkomst', 'description' => 'Välj vilka enheter, portar och fakturor en användare har åtkomst till.', 'risk' => 'Kan ge valfri användare, inklusive sig själv, åtkomst till allt.'],
        'updatePassword' => ['label' => 'Byt lösenord', 'description' => 'Ändra lösenordet för andra användare.', 'risk' => 'Kan ta över andra konton.'],
    ],

    'vlan' => [
        'title' => 'VLAN',
        'viewAll' => ['label' => 'Visa alla VLAN', 'description' => 'Visa VLAN på varje enhet.'],
    ],

    'vminfo' => [
        'title' => 'Virtuella maskiner',
        'viewAll' => ['label' => 'Visa alla virtuella maskiner', 'description' => 'Visa virtuella maskiner på varje enhet.'],
        'view' => ['label' => 'Visa virtuella maskiner', 'description' => 'Visa virtuella maskiner på enheter som användaren har åtkomst till.'],
        'update' => ['label' => 'Redigera virtuella maskiner', 'description' => 'Ändra data för virtuella maskiner.'],
    ],

    'vulnerability' => [
        'title' => 'Sårbarheter',
        'view' => ['label' => 'Visa sårbarheter', 'description' => 'Visa kända CVE:er på sårbarhetssidan och för enheter som användaren har åtkomst till.'],
    ],

    'wireless-sensor' => [
        'title' => 'Trådlösa sensorer',
        'viewAll' => ['label' => 'Visa alla trådlösa sensorer', 'description' => 'Visa trådlösa sensorer på varje enhet.'],
        'view' => ['label' => 'Visa trådlösa sensorer', 'description' => 'Visa trådlösa sensorer på enheter som användaren har åtkomst till.'],
        'update' => ['label' => 'Redigera trådlösa sensorer', 'description' => 'Ändra gränsvärden för trådlösa sensorer.'],
        'delete' => ['label' => 'Ta bort trådlösa sensorer', 'description' => 'Ta bort trådlösa sensorer.'],
    ],

    'worker' => [
        'title' => 'Köarbetare',
        'view' => ['label' => 'Visa köer', 'description' => 'Visa köer, arbetare och misslyckade pollings- och upptäcktsjobb.'],
        'update' => ['label' => 'Hantera köjobb', 'description' => 'Försök igen eller ta bort misslyckade jobb samt spela in en enhets jobb.'],
        'horizon' => ['label' => 'Använd Horizon', 'description' => 'Öppna instrumentpanelen för Horizon för att visa och hantera alla köjobb.'],
    ],

    'rbac' => [
        'title' => 'Roller och behörigheter',
        'beta_warning_title' => 'Betafunktion',
        'beta_warning_message' => 'Det här är en betafunktion. Behörigheter kan tillämpas felaktigt. Rapportera gärna eventuella problem du hittar.',
        'manage_users' => 'Hantera användare',
        'manage_roles' => 'Hantera roller',
        'add_role' => 'Lägg till roll',
        'create_role' => 'Skapa roll',
        'create_new_role' => 'Skapa ny roll',
        'edit_role' => 'Redigera roll',
        'delete_role' => 'Ta bort roll',
        'role_name' => 'Rollnamn',
        'permissions' => 'Behörigheter',
        'actions' => 'Åtgärder',
        'all_permissions' => 'Alla behörigheter',
        'view_all_permissions' => 'Visa alla behörigheter',
        'view_permissions' => 'Visa behörigheter',
        'no_permissions' => 'Inga behörigheter tilldelade',
        'confirm_delete' => 'Är du säker på att du vill ta bort den här rollen?',
        'role_name_placeholder' => 't.ex. drift-admin',
        'search_permissions' => 'Sök behörigheter...',
        'select_all' => 'Markera alla',
        'clear_all' => 'Rensa alla',
        'save_role' => 'Spara roll',
        'update_role' => 'Uppdatera roll',
        'created' => 'Rollen :name har skapats',
        'updated' => 'Rollen :name har uppdaterats',
        'deleted' => 'Rollen :name har tagits bort',
        'role_name_regex' => 'Rollnamn får endast innehålla små bokstäver (a–z) och bindestreck (-).',
        'risky' => 'Riskfylld',
        'required_by_update' => 'Krävs för redigering eller borttagning',
    ],
    'permissions' => [
        'user_permissons' => 'Behörigheter för :name',
        'bill_access' => 'Fakturaåtkomst (:count)',
        'device_access' => 'Enhetsåtkomst (:count)',
        'device_group_access' => 'Åtkomst till enhetsgrupper (:count)',
        'port_access' => 'Portåtkomst (:count)',
        'bill_all' => 'Alla fakturor',
        'device_all' => 'Alla enheter',
        'device_group_all' => 'Alla enhetsgrupper',
        'port_all' => 'Alla portar',
        'none_configured' => 'Ingen konfigurerad',
    ],
];
