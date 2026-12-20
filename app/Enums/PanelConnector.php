<?php

// torsade/app/Enums/PanelConnector.php

namespace App\Enums;

/**
 * What the ports of a patch panel take: copper, or one of the fibre
 * connectors.
 */
enum PanelConnector: string
{
    case Rj45 = 'rj45';
    case Lc = 'lc';
    case Sc = 'sc';
    case St = 'st';
    case Mpo = 'mpo';
    case Other = 'other';

    /**
     * The translation key of the connector's label.
     */
    public function label(): string
    {
        return match ($this) {
            self::Rj45 => 'RJ45',
            self::Lc => 'LC fibre',
            self::Sc => 'SC fibre',
            self::St => 'ST fibre',
            self::Mpo => 'MPO fibre',
            self::Other => 'Other',
        };
    }

    /**
     * What the connector takes: copper or a fibre. Nothing is known of
     * another connector, which is never compared.
     */
    public function family(): ?CableFamily
    {
        return match ($this) {
            self::Rj45 => CableFamily::Copper,
            self::Lc, self::Sc, self::St, self::Mpo => CableFamily::Fibre,
            self::Other => null,
        };
    }

    /**
     * The connector as a sentence names it: "RJ45", "LC fibre".
     */
    public function inSentence(): string
    {
        $label = (string) __($this->label());

        return $this === self::Rj45 ? $label : mb_lcfirst($label);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (self $connector): array => ['value' => $connector->value, 'label' => __($connector->label())],
            self::cases(),
        );
    }
}
