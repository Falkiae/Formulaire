<?php

declare(strict_types=1);

namespace Keepnew\Tests\Core;

use Keepnew\Admin\JobSearch;
use Keepnew\Core\Database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Les vraies requêtes préparées refusent un paramètre nommé répété ou fourni
 * sans être utilisé : la recherche Clients plantait à chaque saisie.
 */
final class DatabasePlaceholdersTest extends TestCase
{
    public function testRepeatedPlaceholderGetsItsOwnName(): void
    {
        [$sql, $params] = Database::expandRepeatedPlaceholders(
            'SELECT * FROM c WHERE a LIKE :q OR b LIKE :q OR d = :id OR e LIKE :q',
            ['q' => '%x%', 'id' => 3],
        );

        self::assertSame('SELECT * FROM c WHERE a LIKE :q OR b LIKE :q__2 OR d = :id OR e LIKE :q__3', $sql);
        self::assertSame(['q' => '%x%', 'id' => 3, 'q__2' => '%x%', 'q__3' => '%x%'], $params);
    }

    public function testUnusedParameterIsDropped(): void
    {
        [$sql, $params] = Database::expandRepeatedPlaceholders('SELECT 1 WHERE 1 = 1', ['now' => '2026-12-15']);

        self::assertSame('SELECT 1 WHERE 1 = 1', $sql);
        self::assertSame([], $params);
    }

    public function testTimesAndCastsAreNotPlaceholders(): void
    {
        $sql = "SELECT TIME_FORMAT(x, '%H:%i'), '10:00', y::text FROM t WHERE id = :id";
        [$out, $params] = Database::expandRepeatedPlaceholders($sql, ['id' => 1]);

        self::assertSame($sql, $out);
        self::assertSame(['id' => 1], $params);
    }

    public function testPositionalParametersUntouched(): void
    {
        self::assertSame(['SELECT ? , ?', [1, 2]], Database::expandRepeatedPlaceholders('SELECT ? , ?', [1, 2]));
    }

    /** @return iterable<array{string, string}> */
    public static function phones(): iterable
    {
        yield ['0470 12 34 56', '470123456'];
        yield ['0470/12.34.56', '470123456'];
        yield ['+32 470 12 34 56', '470123456'];
        yield ['0032 470 12 34 56', '470123456'];
        yield ['04 55 13 84 19', '455138419'];
        yield ['3456', '3456'];
    }

    #[DataProvider('phones')]
    public function testPhoneDigitsIgnoreFormatting(string $typed, string $expected): void
    {
        self::assertSame($expected, JobSearch::phoneDigits($typed));
    }
}
