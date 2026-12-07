<?php

declare(strict_types=1);

namespace App\Category;

/**
 * Startliste der Kategorien und Regeln. Feste IDs, damit Regeln und spätere Auswertungen
 * darauf verweisen können. Gruppen haben glatte Hunderter, Unterkategorien die Zahlen dahinter.
 */
final class DefaultCategories
{
    public const TRANSFER = 1300;
    public const LOAN_RATE = 1101;
    public const SAVING = 1104;

    /** @var array<int, array{0: string, 1: string, 2: string, 3: array<int, string>}> id => [Name, Art, Farbe, Unterkategorien] */
    public const TREE = [
        100 => ['Einnahmen', 'income', '#15803d', [101 => 'Gehalt', 102 => 'Erstattungen', 103 => 'Zinsen & Dividenden', 104 => 'Sonstige Einnahmen']],
        200 => ['Wohnen', 'expense', '#b45309', [201 => 'Miete & Hausgeld', 202 => 'Strom, Gas & Wasser', 203 => 'Rundfunkbeitrag', 204 => 'Einrichtung & Haushalt', 205 => 'Reparaturen & Handwerker']],
        300 => ['Telefon & Internet', 'expense', '#0e7490', [301 => 'Handy', 302 => 'Internet & Festnetz']],
        400 => ['Mobilität', 'expense', '#1d4ed8', [401 => 'Tanken & Laden', 402 => 'Werkstatt & Wartung', 403 => 'Kfz-Steuer', 404 => 'Bus & Bahn', 405 => 'Parken & Maut']],
        500 => ['Lebensmittel & Alltag', 'expense', '#65a30d', [501 => 'Supermarkt', 502 => 'Drogerie', 503 => 'Restaurant & Café', 504 => 'Lieferdienste', 505 => 'Bäcker & Metzger']],
        600 => ['Einkäufe', 'expense', '#c2410c', [601 => 'Online-Shopping', 602 => 'Kleidung & Schuhe', 603 => 'Elektronik', 604 => 'Bücher & Medien', 605 => 'Geschenke', 606 => 'Baumarkt & Garten']],
        700 => ['Versicherungen', 'expense', '#7c3aed', [701 => 'Kranken & Pflege', 702 => 'Haftpflicht & Hausrat', 703 => 'Kfz-Versicherung', 704 => 'Leben & Rente', 705 => 'Sonstige Versicherungen']],
        800 => ['Abos & Mitgliedschaften', 'expense', '#db2777', [801 => 'Streaming', 802 => 'Software & Cloud', 803 => 'Zeitungen & Zeitschriften', 804 => 'Fitness & Vereine']],
        900 => ['Gesundheit', 'expense', '#dc2626', [901 => 'Apotheke', 902 => 'Arzt & Zahnarzt', 903 => 'Optiker']],
        1000 => ['Freizeit & Urlaub', 'expense', '#0891b2', [1001 => 'Reisen & Hotel', 1002 => 'Hobbys', 1003 => 'Veranstaltungen & Kino']],
        1100 => ['Finanzen', 'expense', '#475569', [1101 => 'Kreditrate', 1102 => 'Sondertilgung', 1103 => 'Bankgebühren', 1104 => 'Sparen & Anlage', 1105 => 'Steuern & Abgaben']],
        1200 => ['Sonstiges', 'expense', '#6b7280', [1201 => 'Bargeld', 1202 => 'Spenden', 1203 => 'Sonstige Ausgaben']],
        self::TRANSFER => ['Umbuchung', 'transfer', '#94a3b8', []],
    ];

    /**
     * Mitgelieferte Regeln: Kategorie => Suchbegriffe (Groß-/Kleinschreibung egal; Empfänger oder Zweck enthält).
     * Eigene Regeln haben Vorrang.
     *
     * @var array<int, array{0: int, 1: list<string>}> Kategorie => [Richtung (-1 Ausgang, 1 Eingang, 0 egal), Begriffe]
     */
    public const RULES = [
        101 => [1, ['Gehalt', 'Lohn/Gehalt', 'Bezüge']],
        104 => [1, ['Kindergeld', 'Familienkasse']],
        103 => [1, ['Zinsen', 'Dividende', 'Ertrag']],
        201 => [-1, ['Miete', 'Hausgeld', 'Hausverwaltung', 'Wohnungsbau']],
        202 => [-1, ['Stadtwerke', 'E.ON', 'EnBW', 'Vattenfall', 'Abschlag Strom', 'Abschlag Gas', 'Wasserversorgung', 'Energie']],
        203 => [-1, ['Rundfunk ARD', 'Beitragsservice']],
        301 => [-1, ['congstar', 'Vodafone', 'O2 ', 'Telefonica', 'Telekom Deutschland', 'Fraenk', 'Klarmobil', 'Mobilfunk']],
        302 => [-1, ['1&1', 'M-net', 'Kabel Deutschland', 'Pyur']],
        401 => [-1, ['ARAL', 'Shell', 'ESSO', 'JET ', 'TotalEnergies', 'Agip', 'Tankstelle', 'OMV', 'Ladestrom', 'EnBW mobility', 'Ionity']],
        403 => [-1, ['Kraftfahrzeugsteuer', 'Kfz-Steuer', 'Bundeskasse']],
        404 => [-1, ['DB Vertrieb', 'Deutsche Bahn', 'Deutschlandticket', 'FlixBus', 'VVM', 'MVV']],
        405 => [-1, ['Parkhaus', 'Parken', 'APCOA', 'EasyPark', 'Contipark', 'Maut']],
        501 => [-1, ['REWE', 'EDEKA', 'ALDI', 'LIDL', 'Kaufland', 'NETTO', 'PENNY', 'Norma', 'tegut', 'Globus']],
        502 => [-1, ['dm-drogerie', 'dm drogerie', 'Rossmann', 'Müller Drogerie']],
        504 => [-1, ['Lieferando', 'Wolt', 'Uber Eats']],
        601 => [-1, ['Amazon', 'AMZN', 'eBay', 'Otto ', 'Zalando', 'Temu']],
        603 => [-1, ['MediaMarkt', 'Saturn', 'Cyberport', 'notebooksbilliger']],
        606 => [-1, ['OBI ', 'Hornbach', 'Bauhaus', 'toom', 'Hagebau']],
        701 => [-1, ['Krankenkasse', 'AOK', 'Techniker Krankenkasse', 'Barmer', 'DAK', 'Debeka', 'Krankenversicherung']],
        702 => [-1, ['Haftpflicht', 'Hausrat']],
        703 => [-1, ['Kfz-Versicherung', 'HUK-COBURG', 'Kfz Versicherung']],
        705 => [-1, ['Versicherung', 'Allianz', 'ERGO', 'AXA', 'Generali', 'R+V']],
        801 => [-1, ['Netflix', 'Spotify', 'Disney Plus', 'DisneyPlus', 'Amazon Prime', 'DAZN', 'Sky Deutschland', 'Apple.com/bill', 'YouTube']],
        802 => [-1, ['Microsoft', 'Google Storage', 'Google One', 'Dropbox', 'Adobe', 'JetBrains', 'Anthropic', 'OpenAI']],
        804 => [-1, ['Fitness', 'McFit', 'Urban Sports', 'Mitgliedsbeitrag']],
        901 => [-1, ['Apotheke']],
        902 => [-1, ['Zahnarzt', 'Praxis Dr', 'Arztpraxis']],
        1101 => [-1, ['Darlehen', 'Tilgung', 'Kreditrate', 'Annuität']],
        1102 => [-1, ['Sondertilgung']],
        1103 => [-1, ['Kontoführung', 'Entgelt', 'Kartengebühr', 'Jahresgebühr']],
        1105 => [-1, ['Finanzamt', 'Steuer']],
        1201 => [-1, ['Geldautomat', 'Bargeldauszahlung', 'GAA ', 'Auszahlung']],
    ];
}
