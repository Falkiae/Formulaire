<?php

declare(strict_types=1);

namespace Keepnew\Tests\Geo;

use Keepnew\Availability\AvailabilityEngine;
use Keepnew\Availability\BusyBlock;
use Keepnew\Availability\EngineConfig;
use Keepnew\Availability\Interval;
use Keepnew\Availability\JobDraft;
use Keepnew\Availability\TechnicianContext;
use Keepnew\Geo\GeoPoint;
use Keepnew\Geo\PostalMatrixGeoProvider;
use Keepnew\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

/** Deux clients du même code postal ne sont pas forcément voisins. */
final class PostalMatrixGeoProviderTest extends TestCase
{
    use Sandbox;

    /**
     * Points de rue publics (BeST Address) et temps réel par la route, dans le
     * sens le plus long. © openrouteservice.org by HeiGIT, données ©
     * OpenStreetMap contributors.
     */
    private const REAL = [
        ['4000', [50.6175, 5.5745], [50.6660, 5.5538], 16.0],
        ['4000', [50.6175, 5.5745], [50.6433, 5.5571], 9.4],
        ['4020', [50.6437, 5.6342], [50.6308, 5.5772], 14.5],
        ['4600', [50.7145, 5.6979], [50.7525, 5.6786], 11.2],
        ['4970', [50.3905, 5.9331], [50.4798, 5.9973], 19.2],
        ['6960', [50.3653, 5.6361], [50.2561, 5.6515], 20.7],
        ['6960', [50.3517, 5.6589], [50.2816, 5.7136], 12.2],
        ['5100', [50.4045, 4.8745], [50.4482, 4.8713], 14.7],
        ['4500', [50.5197, 5.2352], [50.5180, 5.2391], 4.1],
    ];

    private function minutes(GeoPoint $a, GeoPoint $b): ?float
    {
        $s = (new PostalMatrixGeoProvider($this->sandbox()))->travelSeconds($a, $b);

        return $s === null ? null : $s / 60;
    }

    public function testSamePostalCodeFollowsTheRealRoad(): void
    {
        foreach (self::REAL as [$postal, $a, $b, $real]) {
            $estimate = (float) $this->minutes(new GeoPoint($a[0], $a[1], $postal), new GeoPoint($b[0], $b[1], $postal));
            self::assertGreaterThanOrEqual($real - 5, $estimate, "$postal : trop court pour $real min de route");
            self::assertLessThanOrEqual($real + 8, $estimate, "$postal : bien trop long pour $real min de route");
        }
    }

    public function testNeighboursAndTheSamePlaceStayAtFiveMinutes(): void
    {
        self::assertSame(5.0, $this->minutes(new GeoPoint(50.7375, 5.6990, '4600'), new GeoPoint(50.7375, 5.6990, '4600')), 'deux prestations à l\'atelier');
        self::assertSame(5.0, $this->minutes(new GeoPoint(50.7375, 5.6990, '4600'), new GeoPoint(50.7380, 5.6995, '4600')));
    }

    public function testAnUnknownAddressCountsTenMinutes(): void
    {
        $known = new GeoPoint(50.7375, 5.6990, '4600');
        $unknown = new GeoPoint(null, null, '4600');
        self::assertSame(10.0, $this->minutes($known, $unknown));
        self::assertSame(10.0, $this->minutes($unknown, $known));
        self::assertSame(10.0, $this->minutes($unknown, $unknown));
    }

    public function testMissingPostalCodesAreNotTheSamePlace(): void
    {
        self::assertNull($this->minutes(new GeoPoint(50.7375, 5.6990, ''), new GeoPoint(50.4669, 4.8675, '')));
        self::assertNull($this->minutes(new GeoPoint(50.7375, 5.6990), new GeoPoint(50.4669, 4.8675)));
    }

    public function testTheTableStillAnswersBothWays(): void
    {
        $db = $this->sandbox();
        $db->run("DELETE FROM postal_travel_matrix WHERE from_postal IN ('4600','4970') OR to_postal IN ('4600','4970')");
        $geo = new PostalMatrixGeoProvider($db);
        [$a, $b] = [new GeoPoint(null, null, '4600'), new GeoPoint(null, null, '4970')];
        self::assertNull($geo->travelSeconds($a, $b));
        $db->insert('postal_travel_matrix', ['from_postal' => '4600', 'to_postal' => '4970', 'duration_min' => 47]);
        self::assertSame(47 * 60, $geo->travelSeconds($a, $b));
        self::assertSame(47 * 60, $geo->travelSeconds($b, $a));
    }

    public function testSlotsLeaveTimeToCrossTheTown(): void
    {
        // Fin à 10:00 au nord de Manhay ; le client suivant est au sud, même code postal.
        $utc = new \DateTimeZone('UTC');
        $day = '2027-07-06';
        $at = static fn (string $h): \DateTimeImmutable => new \DateTimeImmutable("$day $h", $utc);
        $tech = new TechnicianContext(1, [], new GeoPoint(), [$day => [new Interval($at('06:00'), $at('16:00'))]], [
            $day => [new BusyBlock(new Interval($at('06:00'), $at('08:00')), new GeoPoint(50.3653, 5.6361, '6960'))],
        ], 8);
        $first = fn (GeoPoint $where): string => (new AvailabilityEngine(new EngineConfig(slotStepMin: 5, minLeadHours: 0), new PostalMatrixGeoProvider($this->sandbox())))
            ->onsiteSlots(new JobDraft('onsite', 60, 60, [], $where), [$tech], $at('00:00'), $at('22:00'), $at('00:00')->modify('-10 days'))[0]
            ->start->setTimezone(new \DateTimeZone('Europe/Brussels'))->format('H:i');

        self::assertSame('10:25', $first(new GeoPoint(50.2561, 5.6515, '6960')));
        self::assertSame('10:10', $first(new GeoPoint(null, null, '6960')), 'adresse pas encore connue');
        self::assertSame('10:05', $first(new GeoPoint(50.3655, 5.6363, '6960')), 'voisin');
    }
}
