<?php

// torsade/tests/Unit/FaceplateLayoutTest.php

namespace Tests\Unit;

use App\Enums\FaceplateNumbering;
use App\Support\FaceplateLayout;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * How the ports of a member are laid out on its faceplate, on a table of
 * cases that the functions of the browser are checked against as well: the
 * two sides cannot drift apart.
 */
class FaceplateLayoutTest extends TestCase
{
    /**
     * The table shared with the tests of the browser.
     *
     * @return array{marks: list<array{string, string}>, places: list<array{int, int, string, list<string>}>, faceplates: list<array{name: string, ports: list<array{string, int|null, int|null, string}>, settings: array<string, array{int, string}>, blocks: list<array{string, string, int, string, int, string, int, bool, bool, list<string>}>}>}
     */
    private static function table(): array
    {
        $json = (string) file_get_contents(dirname(__DIR__).'/fixtures/faceplate-cases.json');

        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function marks(): array
    {
        return array_column(array_map(fn (array $case): array => [$case[0], $case], self::table()['marks']), 1, 0);
    }

    /**
     * @return array<string, array{int, int, string, list<string>}>
     */
    public static function places(): array
    {
        $cases = [];

        foreach (self::table()['places'] as $case) {
            $cases["{$case[0]} ports in {$case[1]} rows by {$case[2]}"] = $case;
        }

        return $cases;
    }

    /**
     * @return array<string, array{list<array{string, int|null, int|null, string}>, array<string, array{int, string}>, list<array{string, string, int, string, int, string, int, bool, bool, list<string>}>}>
     */
    public static function faceplates(): array
    {
        $cases = [];

        foreach (self::table()['faceplates'] as $case) {
            $cases[$case['name']] = [$case['ports'], $case['settings'], $case['blocks']];
        }

        return $cases;
    }

    /**
     * What is written row by row, "1 3 5" above "2 4": every column of a row
     * is filled up to its last port.
     *
     * @param  list<array{row: int, column: int}>  $places
     * @param  list<string>  $marks
     * @return list<string>
     */
    private function drawn(array $places, array $marks, int $rows): array
    {
        $drawn = array_fill(0, $rows, []);

        foreach ($places as $index => $place) {
            $this->assertArrayNotHasKey($place['column'], $drawn[$place['row'] - 1], 'Two ports are in one place.');

            $drawn[$place['row'] - 1][$place['column']] = $marks[$index];
        }

        return array_map(function (array $row): string {
            ksort($row);

            $this->assertSame($row === [] ? [] : range(1, count($row)), array_keys($row), 'A row has a hole.');

            return implode(' ', $row);
        }, $drawn);
    }

    public function test_the_table_has_cases_of_every_sort(): void
    {
        $table = self::table();

        $this->assertGreaterThanOrEqual(15, count($table['marks']));
        $this->assertGreaterThanOrEqual(10, count($table['places']));
        $this->assertGreaterThanOrEqual(15, count($table['faceplates']));

        $blocks = array_merge(...array_column($table['faceplates'], 'blocks'));

        // One row and two, both numberings, worked out, set and cut.
        $this->assertEqualsCanonicalizing([1, 2], array_values(array_unique(array_column($blocks, 4))));
        $this->assertEqualsCanonicalizing(['columns', 'rows'], array_values(array_unique(array_column($blocks, 5))));
        $this->assertEqualsCanonicalizing([true, false], array_values(array_unique(array_column($blocks, 7), SORT_REGULAR)));
        $this->assertEqualsCanonicalizing([true, false], array_values(array_unique(array_column($blocks, 8), SORT_REGULAR)));
    }

    #[DataProvider('marks')]
    public function test_a_port_is_marked_by_the_number_its_name_ends_with(string $name, string $mark): void
    {
        $this->assertSame($mark, FaceplateLayout::mark($name));
    }

    /**
     * @param  list<string>  $rows
     */
    #[DataProvider('places')]
    public function test_the_place_of_each_port_of_a_block(int $count, int $rowCount, string $numbering, array $rows): void
    {
        $places = FaceplateLayout::places($count, $rowCount, FaceplateNumbering::from($numbering));

        $this->assertSame($rows, $this->drawn($places, array_map(strval(...), range(1, $count)), $rowCount));
    }

    /**
     * @param  list<array{string, int|null, int|null, string}>  $series
     * @param  array<string, array{int, string}>  $settings
     * @param  list<array{string, string, int, string, int, string, int, bool, bool, list<string>}>  $expected
     */
    #[DataProvider('faceplates')]
    public function test_the_blocks_of_a_member(array $series, array $settings, array $expected): void
    {
        $names = [];
        $ports = [];

        foreach ($series as [$prefix, $first, $last, $connector]) {
            foreach ($first === null ? [$prefix] : array_map(fn (int $number): string => $prefix.$number, range($first, $last)) as $name) {
                // The identifiers do not follow the order of the ports.
                $id = 1000 - count($ports);
                $names[$id] = $name;
                $ports[] = ['id' => $id, 'connector' => $connector];
            }
        }

        $ids = array_flip($names);
        $given = [];

        foreach ($settings as $name => [$rows, $numbering]) {
            $given[$ids[$name]] = ['row_count' => $rows, 'numbering' => FaceplateNumbering::from($numbering)];
        }

        $blocks = array_map(fn (array $block): array => [
            $names[$block['ports'][0]],
            $names[$block['ports'][count($block['ports']) - 1]],
            count($block['ports']),
            $block['connector'],
            $block['row_count'],
            $block['numbering']->value,
            $block['columns'],
            $block['arranged'],
            $block['cut'],
            $this->drawn(
                FaceplateLayout::places(count($block['ports']), $block['row_count'], $block['numbering']),
                array_map(fn (int $id): string => FaceplateLayout::mark($names[$id]), $block['ports']),
                $block['row_count'],
            ),
        ], FaceplateLayout::blocks($ports, $given));

        $this->assertSame($expected, $blocks);
    }

    /**
     * The aggregate of each port of a block, by its number; then the braces
     * under it: aggregate, first and last columns, line.
     *
     * @return array<string, array{list<int|null>, int, string, list<array{int, int, int, int}>}>
     */
    public static function braces(): array
    {
        $none = fn (int $count): array => array_fill(0, $count, null);

        return [
            'no aggregate' => [$none(4), 1, 'columns', []],
            'ports that follow each other in one row' => [[null, 7, 7, 7], 1, 'columns', [[7, 2, 4, 1]]],
            'ports that do not follow each other' => [[7, null, 7, 7], 1, 'columns', [[7, 1, 1, 1], [7, 3, 4, 1]]],
            'two ports of one column' => [[null, null, 7, 7], 2, 'columns', [[7, 2, 2, 1]]],
            'three ports over two columns' => [[null, 7, 7, 7], 2, 'columns', [[7, 1, 2, 1]]],
            'two aggregates in one column' => [[7, 8], 2, 'columns', [[7, 1, 1, 1], [8, 1, 1, 2]]],
            'two aggregates one port out of two' => [[7, 8, 7, 8], 2, 'columns', [[7, 1, 1, 1], [8, 1, 1, 2], [7, 2, 2, 1], [8, 2, 2, 2]]],
            'two aggregates that share the column in between' => [[7, 7, 7, 8, 8, 8], 2, 'columns', [[7, 1, 2, 1], [8, 2, 3, 2]]],
            'two aggregates side by side' => [[7, 7, 8, 8], 2, 'columns', [[7, 1, 1, 1], [8, 2, 2, 1]]],
            'one above the other, by rows' => [[7, 7, 8, 8], 2, 'rows', [[7, 1, 2, 1], [8, 1, 2, 2]]],
            'from the end of the row above to the start of the one below' => [[...$none(3), 7, 7, ...$none(3)], 2, 'rows', [[7, 1, 1, 1], [7, 4, 4, 1]]],
            'the same, long enough to join' => [[null, 7, 7, 7, 7, 7, null, null], 2, 'rows', [[7, 1, 4, 1]]],
        ];
    }

    /**
     * @param  list<int|null>  $aggregates
     * @param  list<array{int, int, int, int}>  $expected
     */
    #[DataProvider('braces')]
    public function test_the_braces_of_the_aggregates(array $aggregates, int $rowCount, string $numbering, array $expected): void
    {
        $places = FaceplateLayout::places(count($aggregates), $rowCount, FaceplateNumbering::from($numbering));

        $this->assertSame(
            $expected,
            array_map(array_values(...), FaceplateLayout::braces($aggregates, $places)),
        );
    }

    public function test_two_braces_never_share_a_column_on_one_line(): void
    {
        mt_srand(27);

        for ($draw = 0; $draw < 500; $draw++) {
            $count = mt_rand(1, 26);
            $aggregates = array_map(fn (): ?int => [null, 1, 2, 3][mt_rand(0, 3)], range(1, $count));
            $numbering = mt_rand(0, 1) === 0 ? FaceplateNumbering::Columns : FaceplateNumbering::Rows;
            $places = FaceplateLayout::places($count, 2, $numbering);
            $taken = [];
            $covered = [];

            foreach (FaceplateLayout::braces($aggregates, $places) as $brace) {
                // Two rows: two lines are always enough.
                $this->assertLessThanOrEqual(2, $brace['line']);

                foreach (range($brace['from'], $brace['to']) as $column) {
                    $this->assertArrayNotHasKey("{$brace['line']}/{$column}", $taken);
                    $taken["{$brace['line']}/{$column}"] = true;
                    $covered["{$brace['aggregate']}/{$column}"] = true;
                }
            }

            $expected = [];

            foreach ($aggregates as $index => $aggregate) {
                if ($aggregate !== null) {
                    $expected["{$aggregate}/{$places[$index]['column']}"] = true;
                }
            }

            // Every column of an aggregate is under one of its braces, and
            // no brace covers a column its aggregate is not in.
            ksort($expected);
            ksort($covered);
            $this->assertSame($expected, $covered);
        }
    }
}
