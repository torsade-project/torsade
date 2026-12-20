// torsade/resources/js/lib/ports.ts
import { trans } from '@/lib/i18n';
import type { Port, PortAggregate } from '@/types';

/**
 * What a port can power: the standard, and the word of the manufacturer
 * when there is one. Nothing without PoE.
 */
export const poeOf = (port: Port): string | null => {
    if (port.poe_type === 'none') {
        return null;
    }

    return port.poe_label
        ? `${port.poe_type_label} (${port.poe_label})`
        : port.poe_type_label;
};

/**
 * The mode and the VLANs of a port of an aggregate, which are those of the
 * aggregate: "via Po1: Trunk, native 99: 10, 20".
 */
export const viaAggregate = (
    aggregate: { id: number; name: string },
    aggregates: PortAggregate[],
): string => {
    const summary =
        aggregates.find((one) => one.id === aggregate.id)?.summary ?? null;

    return summary === null
        ? trans('via :name: no mode', { name: aggregate.name })
        : trans('via :name: :summary', { name: aggregate.name, summary });
};
