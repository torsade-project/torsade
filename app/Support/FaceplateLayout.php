<?php

// torsade/app/Support/FaceplateLayout.php

namespace App\Support;

use App\Enums\FaceplateNumbering;

/**
 * How the ports of a member are laid out on its faceplate, as on the box
 * itself: in blocks, each of one or two rows.
 *
 * Without any setting, the ports tell it: in the order of the member, a run
 * of ports of the same connector is a block; beyond twelve ports it has two
 * rows numbered by columns, 1 above, 2 below it, 3 above. A setting starts a
 * block at a port, and gives its rows and their numbering.
 *
 * Only arithmetic on what it is given: it reads nothing and decides nothing.
 * The window that arranges a faceplate works the same blocks and the same
 * places out in the browser, for its preview; both are checked against the
 * same table of cases.
 *
 * @phpstan-type Rows array{row_count: int, numbering: FaceplateNumbering}
 * @phpstan-type PlacedPort array{id: int, connector: string}
 * @phpstan-type Place array{row: int, column: int}
 * @phpstan-type Block array{ports: non-empty-list<int>, connector: string, row_count: int, numbering: FaceplateNumbering, columns: int, arranged: bool, cut: bool}
 * @phpstan-type Brace array{aggregate: int, from: int, to: int, line: int}
 */
final class FaceplateLayout
{
    /**
     * How many ports a block can have and still be worked out as one row.
     */
    public const int ONE_ROW = 12;

    /**
     * How many characters of a name without a number are written by a port,
     * and how many are kept of a longer one.
     */
    private const int MARK_LENGTH = 5;

    private const int MARK_KEPT = 4;

    /**
     * The rows of a block, and their numbering, when nothing sets them.
     *
     * @return Rows
     */
    public static function deduced(int $count): array
    {
        return ['row_count' => $count > self::ONE_ROW ? 2 : 1, 'numbering' => FaceplateNumbering::Columns];
    }

    /**
     * The blocks of a member. A block starts at the first port, at each port
     * whose connector is not the one of the port before it, and at each port
     * that has a setting.
     *
     * @param  list<PlacedPort>  $ports  In the order of the member.
     * @param  array<int, Rows>  $settings  By the port each one starts a block at.
     * @return list<Block> "arranged": a setting starts the block; "cut": nothing but that setting parts it from the block before.
     */
    public static function blocks(array $ports, array $settings): array
    {
        $runs = [];
        $before = null;

        foreach ($ports as $port) {
            $natural = $before !== $port['connector'];

            if ($natural || isset($settings[$port['id']])) {
                $runs[] = ['ports' => [], 'connector' => $port['connector'], 'cut' => ! $natural];
            }

            $runs[count($runs) - 1]['ports'][] = $port['id'];
            $before = $port['connector'];
        }

        $blocks = [];

        foreach ($runs as $run) {
            if ($run['ports'] === []) {
                continue;
            }

            $setting = $settings[$run['ports'][0]] ?? null;
            $count = count($run['ports']);
            $rows = $setting ?? self::deduced($count);

            $blocks[] = [
                'ports' => $run['ports'],
                'connector' => $run['connector'],
                'row_count' => $rows['row_count'],
                'numbering' => $rows['numbering'],
                'columns' => (int) ceil($count / $rows['row_count']),
                'arranged' => $setting !== null,
                'cut' => $run['cut'],
            ];
        }

        return $blocks;
    }

    /**
     * Where each port of a block goes, in the order of the block: the row 1
     * is the one above, and the columns start at 1. With an odd number of
     * ports, the end of the row below stays empty.
     *
     * @return list<Place>
     */
    public static function places(int $count, int $rowCount, FaceplateNumbering $numbering): array
    {
        $half = (int) ceil($count / 2);
        $places = [];

        for ($index = 0; $index < $count; $index++) {
            $places[] = match (true) {
                $rowCount === 1 => ['row' => 1, 'column' => $index + 1],
                $numbering === FaceplateNumbering::Columns => ['row' => $index % 2 + 1, 'column' => intdiv($index, 2) + 1],
                default => ['row' => $index < $half ? 1 : 2, 'column' => $index % $half + 1],
            };
        }

        return $places;
    }

    /**
     * What is written by a port, as on the box: the number its name ends
     * with, "17" for "Gi1/0/17". A name that ends with no number is written
     * as it is when it is short, "MGMT", and shortened otherwise.
     */
    public static function mark(string $name): string
    {
        if (preg_match('/[0-9]+$/D', $name, $number) === 1) {
            return $number[0];
        }

        return mb_strlen($name) <= self::MARK_LENGTH ? $name : mb_substr($name, 0, self::MARK_KEPT).'…';
    }

    /**
     * The braces that name the aggregates under a block: one for each run of
     * ports of the same aggregate, in the order of the block, over the
     * columns these ports are in. A run that goes from the end of the row
     * above to the start of the row below covers two separate stretches of
     * columns: it has a brace under each. Two braces that share a column are
     * on two lines.
     *
     * @param  list<int|null>  $aggregates  The aggregate of each port of the block, in its order.
     * @param  list<Place>  $places
     * @return list<Brace>
     */
    public static function braces(array $aggregates, array $places): array
    {
        $runs = [];

        foreach ($aggregates as $index => $aggregate) {
            if ($aggregate === null) {
                continue;
            }

            if ($index === 0 || $aggregates[$index - 1] !== $aggregate) {
                $runs[] = ['aggregate' => $aggregate, 'columns' => []];
            }

            $runs[count($runs) - 1]['columns'][$places[$index]['column']] = true;
        }

        $braces = [];

        foreach ($runs as $run) {
            $columns = array_keys($run['columns']);
            sort($columns);
            $from = null;

            foreach ($columns as $index => $column) {
                $from ??= $column;

                if (($columns[$index + 1] ?? null) !== $column + 1) {
                    $braces[] = ['aggregate' => $run['aggregate'], 'from' => $from, 'to' => $column];
                    $from = null;
                }
            }
        }

        usort($braces, fn (array $a, array $b): int => $a['from'] <=> $b['from']);

        // Each brace on the first line that is free where it starts.
        $lines = [];
        $placed = [];

        foreach ($braces as $brace) {
            $line = 0;

            while (($lines[$line] ?? 0) >= $brace['from']) {
                $line++;
            }

            $lines[$line] = $brace['to'];
            $placed[] = [...$brace, 'line' => $line + 1];
        }

        return $placed;
    }
}
