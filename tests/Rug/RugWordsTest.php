<?php

declare(strict_types=1);

namespace Keepnew\Tests\Rug;

use Keepnew\Rug\RugWords;
use PHPUnit\Framework\TestCase;

/** Dates, heures et listes telles qu'elles se lisent dans le suivi des tapis. */
final class RugWordsTest extends TestCase
{
    public function testDates(): void
    {
        $today = '2027-01-11'; // un lundi
        self::assertSame('mercredi 13', RugWords::date('2027-01-13', $today));
        self::assertSame('lundi 1er février', RugWords::date('2027-02-01', $today));
        self::assertSame('mercredi 13 janvier', RugWords::date('2027-01-13', $today, true));
        self::assertSame('Aujourd\'hui, lundi 11', RugWords::day('2027-01-11', $today));
        self::assertSame('Demain, mardi 12', RugWords::day('2027-01-12', $today));
        self::assertSame('Mercredi 13', RugWords::day('2027-01-13', $today));
        self::assertSame('demain', RugWords::soon('2027-01-12', $today));
        self::assertSame('1er févr.', RugWords::short('2027-02-01'));
    }

    public function testPastDays(): void
    {
        $today = '2027-01-11';
        self::assertSame('aujourd\'hui', RugWords::soonPast('2027-01-11', $today));
        self::assertSame('hier', RugWords::soonPast('2027-01-10', $today));
        self::assertSame('samedi', RugWords::soonPast('2027-01-09', $today));
        self::assertSame('le 3 janvier', RugWords::soonPast('2027-01-03', $today));
        // 23h30 UTC la veille : déjà le 11 en Belgique.
        self::assertSame('depuis aujourd\'hui', RugWords::since('2027-01-10 23:30:00', $today));
    }

    public function testHoursNumbersAndNames(): void
    {
        self::assertSame('9h à 12h30', RugWords::span('09:00:00', '12:30:00'));
        self::assertSame('entre 9h25 et 10h', RugWords::between('09:25', '10:00'));
        self::assertSame(['20 min', '1 h', '1 h 35'], array_map(RugWords::minutes(...), [20, 60, 95]));
        self::assertSame('T-26-0419 et 0420', RugWords::numbers(['T-26-0419', null, 'T-26-0420']));
        self::assertSame('T-26-0999 et T-27-0001', RugWords::numbers(['T-26-0999', 'T-27-0001']));
        self::assertSame('Anne, Paul et Marie', RugWords::join(['Anne', 'Paul', 'Marie']));
        self::assertSame('', RugWords::join([]));
        self::assertSame(['1 client', '3 clients'], [RugWords::count(1, 'client'), RugWords::count(3, 'client')]);
    }

    public function testOldHistoryUsesTheNewWords(): void
    {
        self::assertSame('Parti chez le partenaire', RugWords::event('Remis au partenaire (lot n° 12)'));
        self::assertSame('Problème : tache', RugWords::event('Anomalie : tache'));
        self::assertSame('Demande annulée', RugWords::event('Commande annulée'));
        self::assertSame('Appelé ce matin', RugWords::event('Appelé ce matin'));
    }
}
