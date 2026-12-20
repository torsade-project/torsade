<?php

// torsade/app/Enums/LinkMedium.php

namespace App\Enums;

/**
 * What carries a link between two ports. It is optional: a link is worth
 * documenting before anyone has looked at the cable.
 *
 * A DAC is a copper cable with its connectors moulded on, an AOC a fibre
 * with its transceivers: both go straight from one port to another.
 */
enum LinkMedium: string
{
    case Copper = 'copper';
    case FiberMultimode = 'fiber_multimode';
    case FiberSinglemode = 'fiber_singlemode';
    case Dac = 'dac';
    case Aoc = 'aoc';
    case Other = 'other';

    /**
     * What a DAC was written as while it was not told from an AOC. Nothing
     * writes it any more: the activity log of that time still holds it.
     */
    private const string FORMER_DIRECT_ATTACH = 'direct_attach';

    /**
     * The translation key of the medium's label.
     */
    public function label(): string
    {
        return match ($this) {
            self::Copper => 'Copper',
            self::FiberMultimode => 'Multimode fibre',
            self::FiberSinglemode => 'Single-mode fibre',
            self::Dac => 'DAC (direct-attach copper cable)',
            self::Aoc => 'AOC (active optical cable)',
            self::Other => 'Other',
        };
    }

    /**
     * What the medium is made of. Nothing is known of another one, which is
     * never compared.
     */
    public function family(): ?CableFamily
    {
        return match ($this) {
            self::Copper, self::Dac => CableFamily::Copper,
            self::FiberMultimode, self::FiberSinglemode, self::Aoc => CableFamily::Fibre,
            self::Other => null,
        };
    }

    /**
     * The medium as a sentence names it: "copper", "multimode fibre",
     * "DAC".
     */
    public function inSentence(): string
    {
        return match ($this) {
            self::Dac => 'DAC',
            self::Aoc => 'AOC',
            default => mb_lcfirst((string) __($this->label())),
        };
    }

    /**
     * The medium with its grade, in words: "Multimode fibre OM4", "Copper
     * Cat. 6A", or the medium alone when its grade is not known.
     */
    public function described(?CableGrade $grade): string
    {
        $medium = (string) __($this->label());

        return $grade === null ? $medium : $medium.' '.__($grade->label());
    }

    /**
     * The translation key of the label of a value the activity log holds,
     * whenever it was written; null for a value that was never a medium.
     */
    public static function labelOfLogged(string $value): ?string
    {
        return $value === self::FORMER_DIRECT_ATTACH ? 'Direct-attach cable' : self::tryFrom($value)?->label();
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $medium): array => ['value' => $medium->value, 'label' => __($medium->label())],
            self::cases(),
        );
    }

    /**
     * The media a form offers, each with its grades: choosing a medium
     * offers the grades of that medium only.
     *
     * @param  list<self>|null  $media  Every medium when none is given.
     * @return list<array{value: string, label: string, grades: list<array{value: string, label: string}>}>
     */
    public static function optionsWithGrades(?array $media = null): array
    {
        return array_map(
            fn (self $medium): array => [
                'value' => $medium->value,
                'label' => __($medium->label()),
                'grades' => array_map(
                    fn (CableGrade $grade): array => ['value' => $grade->value, 'label' => __($grade->label())],
                    CableGrade::of($medium),
                ),
            ],
            $media ?? self::cases(),
        );
    }
}
