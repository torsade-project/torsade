<?php

// torsade/app/Enums/FaceplateNumbering.php

namespace App\Enums;

/**
 * How the ports of a block of two rows are numbered on the faceplate of a
 * device. Manufacturers do it in two ways: column by column, the port 1
 * above the port 2, or row by row, the first half above the second one.
 */
enum FaceplateNumbering: string
{
    case Columns = 'columns';
    case Rows = 'rows';

    /**
     * The translation key of the label.
     */
    public function label(): string
    {
        return match ($this) {
            self::Columns => 'By columns: 1 above, 2 below',
            self::Rows => 'By rows: the first half above',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $numbering): array => ['value' => $numbering->value, 'label' => __($numbering->label())],
            self::cases(),
        );
    }
}
