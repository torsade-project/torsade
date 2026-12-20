<?php

// torsade/app/Enums/CableGrade.php

namespace App\Enums;

/**
 * The grade of a cable, as its sheath tells it: the category of a copper
 * cable, the class of a fibre. Each grade belongs to one medium, declared
 * here once: what is written, what the forms offer and what is compared all
 * read it from here. OM1, OM2 and OS1 are no longer recommended for new
 * cabling; older buildings still have them.
 */
enum CableGrade: string
{
    case Cat5e = 'cat5e';
    case Cat6 = 'cat6';
    case Cat6a = 'cat6a';
    case Cat7 = 'cat7';
    case Cat7a = 'cat7a';
    case Cat8 = 'cat8';
    case Om1 = 'om1';
    case Om2 = 'om2';
    case Om3 = 'om3';
    case Om4 = 'om4';
    case Om5 = 'om5';
    case Os1 = 'os1';
    case Os1a = 'os1a';
    case Os2 = 'os2';

    /**
     * The medium the grade is a grade of.
     */
    public function medium(): LinkMedium
    {
        return match ($this) {
            self::Cat5e, self::Cat6, self::Cat6a, self::Cat7, self::Cat7a, self::Cat8 => LinkMedium::Copper,
            self::Om1, self::Om2, self::Om3, self::Om4, self::Om5 => LinkMedium::FiberMultimode,
            self::Os1, self::Os1a, self::Os2 => LinkMedium::FiberSinglemode,
        };
    }

    /**
     * The translation key of the grade's label. The classes of fibre are
     * written the same in every language.
     */
    public function label(): string
    {
        return match ($this) {
            self::Cat5e => 'Cat. 5e',
            self::Cat6 => 'Cat. 6',
            self::Cat6a => 'Cat. 6A',
            self::Cat7 => 'Cat. 7',
            self::Cat7a => 'Cat. 7A',
            self::Cat8 => 'Cat. 8',
            self::Om1 => 'OM1',
            self::Om2 => 'OM2',
            self::Om3 => 'OM3',
            self::Om4 => 'OM4',
            self::Om5 => 'OM5',
            self::Os1 => 'OS1',
            self::Os1a => 'OS1a',
            self::Os2 => 'OS2',
        };
    }

    /**
     * What is kept of a grade given with a medium: the grade when it is one
     * of the medium, nothing otherwise.
     */
    public static function fitting(?string $grade, ?string $medium): ?string
    {
        $found = self::tryFrom($grade ?? '');

        return $found !== null && $found->medium()->value === $medium ? $found->value : null;
    }

    /**
     * The grades of a medium, from the oldest to the most recent; none for
     * a medium that has no grade.
     *
     * @return list<self>
     */
    public static function of(LinkMedium $medium): array
    {
        return array_values(array_filter(self::cases(), fn (self $grade): bool => $grade->medium() === $medium));
    }
}
