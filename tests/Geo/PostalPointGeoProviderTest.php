<?php

declare(strict_types=1);

namespace Keepnew\Tests\Geo;

use Keepnew\Availability\AvailabilityEngine;
use Keepnew\Availability\BusyBlock;
use Keepnew\Availability\EngineConfig;
use Keepnew\Availability\Interval;
use Keepnew\Availability\JobDraft;
use Keepnew\Availability\TechnicianContext;
use Keepnew\Geo\ChainGeoProvider;
use Keepnew\Geo\GeoPoint;
use Keepnew\Geo\HaversineGeoProvider;
use Keepnew\Geo\PostalPointGeoProvider;
use PHPUnit\Framework\TestCase;

/**
 * Trajet estimé avec le code postal seul : le client qui réserve en ligne
 * choisit son créneau avant de donner son adresse.
 */
final class PostalPointGeoProviderTest extends TestCase
{
    private const FILE = __DIR__ . '/../../config/postal-points.php';

    private function minutes(GeoPoint $a, GeoPoint $b): ?float
    {
        $s = (new PostalPointGeoProvider(self::FILE))->travelSeconds($a, $b);

        return $s === null ? null : $s / 60;
    }

    private function postal(string $code): GeoPoint
    {
        return new GeoPoint(null, null, $code);
    }

    public function testFileCoversBelgium(): void
    {
        $points = require self::FILE;
        self::assertGreaterThan(1100, count($points));
        foreach ($points as $postal => [$lat, $lng]) {
            self::assertMatchesRegularExpression('/^[1-9]\d{3}$/', (string) $postal);
            self::assertTrue($lat > 49.4 && $lat < 51.6 && $lng > 2.5 && $lng < 6.5, "Position fausse : $postal");
        }
    }

    public function testPostalCodesAloneGiveARealisticTravel(): void
    {
        // Trajets de référence de la matrice livrée avec la plateforme.
        foreach ([['4000', '4040', 12], ['4000', '4100', 15], ['4000', '4800', 35], ['4000', '4500', 30]] as [$a, $b, $expected]) {
            self::assertEqualsWithDelta($expected, $this->minutes($this->postal($a), $this->postal($b)), 10, "$a-$b");
        }
        self::assertEqualsWithDelta(25, $this->minutes($this->postal('4600'), $this->postal('4430')), 5);
    }

    public function testLongTravelIsNotCountedAtTownSpeed(): void
    {
        // Visé–Namur : plus d'une heure, mais pas les deux heures d'avant.
        $min = $this->minutes($this->postal('4600'), $this->postal('5000'));
        self::assertGreaterThan(55, $min);
        self::assertLessThan(85, $min);
    }

    public function testExactAddressIsKeptWhenKnown(): void
    {
        $exact = new GeoPoint(50.7375, 5.6990, '4600');
        self::assertEqualsWithDelta(
            (new HaversineGeoProvider())->travelSeconds($exact, new GeoPoint(50.6584, 5.5311)),
            (new PostalPointGeoProvider(self::FILE))->travelSeconds($exact, $this->postal('4430')),
            30,
        );
    }

    public function testNeverLessThanFiveMinutes(): void
    {
        self::assertSame(5.0, $this->minutes($this->postal('4600'), $this->postal('4600')));
    }

    public function testUnknownPostalOrMissingFileStaysUnknown(): void
    {
        self::assertNull($this->minutes($this->postal('4600'), $this->postal('0000')));
        self::assertNull($this->minutes($this->postal('4600'), new GeoPoint()));
        self::assertNull((new PostalPointGeoProvider('/nulle/part.php'))->travelSeconds($this->postal('4600'), $this->postal('4430')));
    }

    public function testOnlineSlotsLeaveTimeForTheRoad(): void
    {
        // Le technicien finit à Visé à 11:45 ; un client d'Ans réserve en ligne.
        $utc = new \DateTimeZone('UTC');
        $day = '2027-02-02';
        $at = static fn (string $h): \DateTimeImmutable => new \DateTimeImmutable("$day $h", $utc);
        $tech = new TechnicianContext(
            technicianId: 1,
            skillIds: [],
            homePoint: new GeoPoint(),
            windowsByDate: [$day => [new Interval($at('07:00'), $at('16:00'))]],
            busyByDate: [$day => [new BusyBlock(new Interval($at('07:30'), $at('10:45')), new GeoPoint(50.7375, 5.6990, '4600'))]],
            maxJobsPerDay: 8,
        );
        $first = static function (ChainGeoProvider $geo) use ($tech, $at): string {
            $slots = (new AvailabilityEngine(new EngineConfig(slotStepMin: 30, minLeadHours: 0), $geo))
                ->onsiteSlots(new JobDraft('onsite', 90, 90, [], new GeoPoint(null, null, '4430')), [$tech], $at('00:00'), $at('23:00'), $at('00:00')->modify('-10 days'));

            return $slots[0]->start->setTimezone(new \DateTimeZone('Europe/Brussels'))->format('H:i');
        };

        self::assertSame('12:00', $first(new ChainGeoProvider(new HaversineGeoProvider())), 'Avant : la route n\'était pas comptée.');
        self::assertSame('12:30', $first(new ChainGeoProvider(new HaversineGeoProvider(), new PostalPointGeoProvider(self::FILE))));
    }
}
