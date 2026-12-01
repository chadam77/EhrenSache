<?php
declare(strict_types=1);

require_once __DIR__ . '/../../private/handlers/group_polls.php';

test('Gruppenabstimmung sortiert Vorschläge mit optionaler Start- und Endzeit', function () {
    assertSame([
        ['date' => '2026-10-24', 'time' => null],
        ['date' => '2026-10-25', 'time' => null, 'end_time' => '08:00'],
        ['date' => '2026-10-25', 'time' => '09:30', 'end_time' => '12:00'],
        ['date' => '2026-10-25', 'time' => '19:30'],
    ], groupPollOptions([
        ['date' => '2026-10-25', 'time' => '19:30', 'end_time' => ''],
        ['date' => '2026-10-24'],
        ['date' => '2026-10-25', 'end_time' => '08:00'],
        ['date' => '2026-10-25', 'time' => '09:30', 'end_time' => '12:00'],
    ]));
});

test('Gruppenabstimmung lehnt ungültige oder doppelte Vorschläge ab', function () {
    assertThrows(static fn() => groupPollOptions([['date' => '2026-02-29']]));
    assertThrows(static fn() => groupPollOptions([['date' => '2026-11-29', 'end_time' => '25:30']]));
    assertThrows(static fn() => groupPollOptions([['date' => '2026-11-29', 'time' => '20:00', 'end_time' => '19:00']]));
    assertThrows(static fn() => groupPollOptions([['date' => '2026-11-29', 'time' => '24:00']]));
    assertThrows(static fn() => groupPollOptions([['date' => '2026-11-29'], ['date' => '2026-11-29', 'time' => '']]));
});

test('Gruppenabstimmung endet an lokaler Mitternacht auch am Tag der Zeitumstellung', function () {
    $options = groupPollOptions([['date' => '2026-03-29', 'time' => '10:00', 'end_time' => '11:00']]);
    assertSame('2026-03-29 22:00:00', groupPollExpiry($options)->format('Y-m-d H:i:s'));
    $options = groupPollOptions([['date' => '2026-10-25']]);
    assertSame('2026-10-25 23:00:00', groupPollExpiry($options)->format('Y-m-d H:i:s'));
});

test('Bereits gespeicherte Datumsbereiche behalten ihr Ablaufdatum', function () {
    $options = [
        ['date' => '2026-03-27', 'time' => '10:00', 'end_date' => '2026-03-29'],
        ['date' => '2026-03-28', 'time' => null],
    ];
    assertSame('2026-03-29 22:00:00', groupPollExpiry($options)->format('Y-m-d H:i:s'));
});

test('Gruppenabstimmung normalisiert Leerraum und Großschreibung, behält aber Umlaute', function () {
    assertSame('jörg müller', groupPollName(" \tJÖRG\u{00A0} MÜLLER  "));
    assertSame('mueller', groupPollName('Mueller'));
    assertSame(null, groupPollName(" \t "));
});

test('Gruppenabstimmung zählt leere Stimmen und lehnt doppelte oder fremde Optionen ab', function () {
    assertSame([], groupPollChoices([], 2));
    assertSame([1, 0], groupPollChoices([1, 0], 2));
    assertSame(null, groupPollChoices([0, 0], 2));
    assertSame(null, groupPollChoices([2], 2));
    assertSame(null, groupPollChoices(['0'], 2));
});
