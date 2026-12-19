<?php

// torsade/app/Support/DateColumnConversion.php

namespace App\Support;

use Illuminate\Database\Connection;
use LogicException;

/**
 * Turns the TIMESTAMP columns of the database into DATETIME ones, and back,
 * keeping each date as it reads in the time zone given: the one its values
 * were written in.
 *
 * MariaDB stores a TIMESTAMP in UTC and converts it from and to the time
 * zone of the session, whereas a DATETIME holds what was written. Changing
 * one into the other therefore reads every value in the time zone of the
 * session: in another one than theirs, all the dates would shift.
 *
 * A migration already released uses it: what it does must not change.
 */
final readonly class DateColumnConversion
{
    public function __construct(
        private Connection $connection,
        private string $timeZone,
    ) {}

    public function toDateTime(): void
    {
        $this->convert('timestamp', 'DATETIME');
    }

    /**
     * A date of the hour that the time zone skips in spring cannot be held
     * by a TIMESTAMP: MariaDB then refuses the table, and nothing is lost.
     */
    public function toTimestamp(): void
    {
        $this->convert('datetime', 'TIMESTAMP');
    }

    /**
     * MariaDB commits each ALTER TABLE at once. Only the columns that still
     * have the former type are read: after an interruption, the conversion
     * goes on from the table where it stopped.
     */
    private function convert(string $from, string $to): void
    {
        $statements = $this->statements($from, $to);

        if ($statements === []) {
            return;
        }

        $former = $this->connection->scalar('SELECT @@session.time_zone');

        try {
            $this->connection->statement('SET time_zone = ?', [$this->timeZone]);

            foreach ($statements as $statement) {
                // Straight to PDO: when the connection is lost, Laravel opens
                // another one and runs the statement again, in the time zone
                // of the new session. The dates would shift without a word.
                $this->connection->getPdo()->exec($statement);
            }
        } finally {
            $this->connection->statement('SET time_zone = ?', [$former]);
        }
    }

    /**
     * One statement per table, for all of its columns: MariaDB copies the
     * table once. MODIFY leaves the place and the indexes of a column as
     * they are, and takes the rest from the definition it is given.
     *
     * @return list<string>
     */
    private function statements(string $from, string $to): array
    {
        $grammar = $this->connection->getSchemaGrammar();
        $tables = [];

        $columns = $this->connection->table('information_schema.COLUMNS')
            ->select([
                'TABLE_NAME as table_name',
                'COLUMN_NAME as name',
                'DATETIME_PRECISION as precision',
                'IS_NULLABLE as nullable',
                'COLUMN_DEFAULT as default',
                'EXTRA as extra',
            ])
            ->where('TABLE_SCHEMA', $this->connection->getDatabaseName())
            ->where('DATA_TYPE', $from)
            ->orderBy('TABLE_NAME')
            ->orderBy('ORDINAL_POSITION')
            ->get();

        foreach ($columns as $column) {
            $precision = (int) $column->precision > 0 ? "({$column->precision})" : '';

            // How MariaDB writes the defaults there: the text NULL for a
            // column that is empty by default, no value for one without any.
            $default = match (true) {
                $column->extra !== '' => null,
                $column->default === null => '',
                $column->default === 'NULL' => ' DEFAULT NULL',
                str_starts_with($column->default, 'current_timestamp(') => " DEFAULT CURRENT_TIMESTAMP{$precision}",
                default => null,
            };

            if ($default === null) {
                throw new LogicException("The column {$column->table_name}.{$column->name} has a default value or an attribute that its conversion would lose.");
            }

            $tables[$column->table_name][] = 'MODIFY '.$grammar->wrap($column->name)." {$to}{$precision}"
                .($column->nullable === 'YES' ? ' NULL' : ' NOT NULL')
                .$default;
        }

        $statements = [];

        foreach ($tables as $table => $changes) {
            $statements[] = 'ALTER TABLE '.$grammar->wrapTable($table).' '.implode(', ', $changes);
        }

        return $statements;
    }
}
