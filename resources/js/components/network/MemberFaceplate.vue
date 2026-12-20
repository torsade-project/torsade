<!-- torsade/resources/js/components/network/MemberFaceplate.vue -->
<script setup lang="ts">
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    reactive,
    ref,
    useId,
    watch,
} from 'vue';
import FaceplatePort from '@/components/network/FaceplatePort.vue';
import { portShape } from '@/lib/faceplate';
import { currentLocale, trans, transChoice } from '@/lib/i18n';
import { poeOf, viaAggregate } from '@/lib/ports';
import type {
    DeviceMember,
    Faceplate,
    FaceplateBlock,
    FaceplateCell,
    Port,
    PortAggregate,
} from '@/types';

// The faceplate of one member, as the box is seen in the rack. It is a grid
// with one stop for the tabulation: the arrows go from port to port in the
// order of the member, and from one row to the other. A port is ticked from
// here as from its line of the table, for whoever may change the network;
// the others are led to its line.
const props = defineProps<{
    member: DeviceMember;
    faceplate: Faceplate;
    // Every port of the device, by its identifier.
    ports: ReadonlyMap<number, Port>;
    aggregates: PortAggregate[];
    selected: ReadonlySet<number>;
    canEdit: boolean;
}>();

const emit = defineEmits<{
    // The port is ticked, or unticked.
    toggle: [port: Port];
    // Its line of the table is asked for.
    locate: [port: Port];
}>();

const titleId = useId();
const summaryId = useId();
const tipId = useId();

// "Member 1 — primary": the role is not at the start of the title.
const title = computed<string>(() =>
    trans('Member :position — :role', {
        position: props.member.position,
        role: props.member.role_label.toLocaleLowerCase(currentLocale()),
    }),
);

const aside = computed<string>(() =>
    [props.faceplate.template, props.faceplate.place]
        .filter((part) => part !== null)
        .join(' · '),
);

// What the picture shows, in words.
const summary = computed<string>(() => {
    const { ports, occupied, disabled, deviations } = props.faceplate.counts;

    return trans('Member :position: :summary', {
        position: props.member.position,
        summary: [
            transChoice(':count port|:count ports', ports),
            transChoice(':count port in use|:count ports in use', occupied),
            transChoice(
                ':count port shut down|:count ports shut down',
                disabled,
            ),
            transChoice(':count deviation|:count deviations', deviations),
        ].join(', '),
    });
});

// The cells in the order of the member, each with its block.
type Placed = { cell: FaceplateCell; block: FaceplateBlock };

const placed = computed<Placed[]>(() =>
    props.faceplate.blocks.flatMap((block) =>
        block.ports.map((cell) => ({ cell, block })),
    ),
);

// The rows of a block, each in the order of its columns. A block of two rows
// that holds one port has nothing below.
const rowsOf = (block: FaceplateBlock): FaceplateCell[][] =>
    [1, 2]
        .map((row) => block.ports.filter((cell) => cell.row === row))
        .filter((cells) => cells.length > 0);

// "1/0/1 to 1/0/24", how a block is named to assistive technologies.
const nameOf = (block: FaceplateBlock): string => {
    const first = props.ports.get(block.ports[0].id)?.name ?? '';

    return block.ports.length === 1
        ? first
        : trans(':first to :last', {
              first,
              last:
                  props.ports.get(block.ports[block.ports.length - 1].id)
                      ?.name ?? '',
          });
};

// --- What is said of a port --------------------------------------------------

const stateOf = (cell: FaceplateCell): string =>
    ({
        occupied: trans('Occupied'),
        planned: trans('Planned link'),
        free: trans('Free'),
    })[cell.connection];

const configurationOf = (port: Port): string | null =>
    port.aggregate
        ? viaAggregate(port.aggregate, props.aggregates)
        : port.summary;

// The name of a cell: the port, its connector, its state, what it carries
// and how many deviations it has. The tooltip says the rest.
const labelOf = (cell: FaceplateCell): string => {
    const port = props.ports.get(cell.id);

    if (!port) {
        return cell.mark;
    }

    return [
        port.name,
        port.connector_label,
        stateOf(cell),
        cell.enabled ? null : trans('Disabled (masculine)'),
        configurationOf(port),
        port.deviations.length > 0
            ? transChoice(
                  ':count deviation|:count deviations',
                  port.deviations.length,
              )
            : null,
    ]
        .filter(Boolean)
        .join(', ');
};

// --- Moving from port to port ------------------------------------------------

const grid = ref<HTMLElement | null>(null);

// The port the tabulation stops at: the first one until another is reached.
const reached = ref<number | null>(null);

const active = computed<number | null>(() =>
    placed.value.some(({ cell }) => cell.id === reached.value)
        ? reached.value
        : (placed.value[0]?.cell.id ?? null),
);

const elementOf = (id: number): HTMLElement | null =>
    grid.value?.querySelector<HTMLElement>(`[data-cell="${id}"]`) ?? null;

const reach = (one: Placed | undefined): void => {
    if (one) {
        // The keyboard speaks last: the tooltip leaves the pointer.
        pointed.value = null;
        reached.value = one.cell.id;
        elementOf(one.cell.id)?.focus();
    }
};

// The port above or below, when its block has one there.
const across = (from: Placed, row: number): Placed | undefined =>
    placed.value.find(
        ({ cell, block }) =>
            block === from.block &&
            cell.row === row &&
            cell.column === from.cell.column,
    );

const use = (cell: FaceplateCell): void => {
    const port = props.ports.get(cell.id);

    if (!port) {
        return;
    }

    reached.value = cell.id;

    if (props.canEdit) {
        emit('toggle', port);
    } else {
        emit('locate', port);
    }
};

const locate = (cell: FaceplateCell): void => {
    const port = props.ports.get(cell.id);

    if (port) {
        emit('locate', port);
    }
};

const onKey = (event: KeyboardEvent, cell: FaceplateCell): void => {
    if (event.ctrlKey || event.altKey || event.metaKey) {
        return;
    }

    const index = placed.value.findIndex((one) => one.cell.id === cell.id);
    const here = placed.value[index];

    switch (event.key) {
        case 'ArrowRight':
            reach(placed.value[index + 1]);
            break;
        case 'ArrowLeft':
            reach(placed.value[index - 1]);
            break;
        case 'ArrowDown':
            reach(across(here, 2));
            break;
        case 'ArrowUp':
            reach(across(here, 1));
            break;
        case 'Home':
            reach(placed.value[0]);
            break;
        case 'End':
            reach(placed.value.at(-1));
            break;
        case ' ':
            use(cell);
            break;
        case 'Enter':
            locate(cell);
            break;
        default:
            return;
    }

    event.preventDefault();
};

// --- Tooltip -----------------------------------------------------------------

// It tells the port of the last gesture: the one the pointer moved on, or the
// one reached from the keyboard or touched. Escape closes it, until another
// port is.
const frame = ref<HTMLElement | null>(null);
const tipBox = ref<HTMLElement | null>(null);
const pointed = ref<number | null>(null);
const focused = ref<number | null>(null);
const tipAt = reactive<{ left: number; top: number }>({ left: 0, top: 0 });
let touching = false;
// Where the pointer was seen last, and the port it was on when Escape closed
// its tooltip.
let seen = { x: -1, y: -1 };
let silenced: number | null = null;

const told = computed<{ cell: FaceplateCell; port: Port } | null>(() => {
    const id = pointed.value ?? focused.value;
    const cell = placed.value.find((one) => one.cell.id === id)?.cell;
    const port = id === null ? undefined : props.ports.get(id);

    return cell && port ? { cell, port } : null;
});

const closeTip = (): void => {
    pointed.value = null;
    focused.value = null;
};

const point = (event: PointerEvent): void => {
    const id = Number(
        (event.target as Element)
            .closest('[data-cell]')
            ?.getAttribute('data-cell') ?? 0,
    );

    seen = { x: event.clientX, y: event.clientY };

    // Between two ports, the one left is still told.
    if (id !== 0 && id !== silenced) {
        silenced = null;
        pointed.value = id;
    }
};

// A port that slides under a pointer that stays still, the faceplate being
// scrolled from the keyboard, is not pointed at.
const onPointerMove = (event: PointerEvent): void => {
    if (event.clientX !== seen.x || event.clientY !== seen.y) {
        point(event);
    }
};

const onPointerLeave = (): void => {
    pointed.value = null;
    silenced = null;
};

const onFocus = (event: FocusEvent, cell: FaceplateCell): void => {
    reached.value = cell.id;

    // A click with the mouse gives the focus too: the pointer already tells
    // the port, and the tooltip goes with it.
    if (
        touching ||
        (event.currentTarget as Element).matches(':focus-visible')
    ) {
        focused.value = cell.id;
    }
};

const onBlur = (cell: FaceplateCell): void => {
    if (focused.value === cell.id) {
        focused.value = null;
    }
};

// Above the port, or below it when there is no room left on the screen, and
// always within the width of the faceplate.
const placeTip = async (): Promise<void> => {
    await nextTick();

    const anchor = told.value === null ? null : elementOf(told.value.cell.id);

    if (anchor === null || frame.value === null || tipBox.value === null) {
        return;
    }

    const cell = anchor.getBoundingClientRect();
    const area = frame.value.getBoundingClientRect();
    const { offsetWidth: width, offsetHeight: height } = tipBox.value;
    const middle = cell.left + cell.width / 2 - area.left;

    tipAt.left = Math.max(
        8,
        Math.min(middle - width / 2, area.width - width - 8),
    );
    tipAt.top =
        cell.top - height - 8 >= 0
            ? cell.top - area.top - height - 8
            : cell.bottom - area.top + 8;
};

watch(told, () => void placeTip());

const onDocumentPointerDown = (event: PointerEvent): void => {
    touching = event.pointerType === 'touch';

    if (!grid.value?.contains(event.target as Node)) {
        closeTip();
    }
};

const onDocumentKeyDown = (event: KeyboardEvent): void => {
    touching = false;

    if (event.key === 'Escape') {
        silenced = pointed.value;
        closeTip();
    }
};

onMounted(() => {
    document.addEventListener('pointerdown', onDocumentPointerDown, true);
    document.addEventListener('keydown', onDocumentKeyDown, true);
});

onBeforeUnmount(() => {
    document.removeEventListener('pointerdown', onDocumentPointerDown, true);
    document.removeEventListener('keydown', onDocumentKeyDown, true);
});
</script>

<template>
    <div
        class="flex min-w-0 flex-col gap-2"
        data-test="faceplate"
        :data-member="member.position"
    >
        <div
            class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2"
        >
            <div class="flex flex-wrap items-baseline gap-x-2.5 text-sm">
                <h3 :id="titleId" class="font-medium">{{ title }}</h3>
                <span
                    v-if="aside"
                    class="text-muted-foreground"
                    data-test="faceplate-aside"
                    >{{ aside }}</span
                >
            </div>
            <slot name="actions" />
        </div>

        <p
            v-if="faceplate.blocks.length === 0"
            class="rounded-lg border bg-sunken p-4 text-muted-foreground"
        >
            {{ $t('This member has no port yet.') }}
        </p>

        <div
            v-else
            ref="frame"
            class="relative min-w-0 rounded-lg border bg-sunken"
        >
            <p :id="summaryId" class="sr-only" data-test="faceplate-summary">
                {{ summary }}
            </p>

            <!-- On a narrow screen the box scrolls inside its frame, with the
                 port reached: the page itself never scrolls sideways. -->
            <div
                class="overflow-x-auto p-4"
                data-test="faceplate-frame"
                @scroll="placeTip"
            >
                <div
                    ref="grid"
                    role="grid"
                    class="flex w-max items-start gap-4"
                    :aria-labelledby="titleId"
                    :aria-describedby="summaryId"
                    :aria-multiselectable="canEdit ? 'true' : undefined"
                    aria-readonly="true"
                    @pointerdown="point"
                    @pointermove="onPointerMove"
                    @pointerleave="onPointerLeave"
                >
                    <div
                        v-for="block in faceplate.blocks"
                        :key="block.ports[0].id"
                        role="rowgroup"
                        class="flex flex-col gap-1"
                        :aria-label="nameOf(block)"
                        data-test="faceplate-block"
                        :data-rows="block.row_count"
                        :data-numbering="block.numbering"
                    >
                        <div
                            v-for="(cells, index) in rowsOf(block)"
                            :key="index"
                            role="row"
                            class="flex gap-1"
                        >
                            <div
                                v-for="cell in cells"
                                :key="cell.id"
                                role="gridcell"
                                class="cursor-pointer rounded-xs"
                                :tabindex="cell.id === active ? 0 : -1"
                                :aria-label="labelOf(cell)"
                                :aria-selected="
                                    canEdit ? selected.has(cell.id) : undefined
                                "
                                :aria-describedby="
                                    told?.cell.id === cell.id
                                        ? tipId
                                        : undefined
                                "
                                data-test="faceplate-port"
                                :data-cell="cell.id"
                                :data-port="ports.get(cell.id)?.name"
                                :data-row="cell.row"
                                :data-column="cell.column"
                                :data-connection="cell.connection"
                                :data-enabled="cell.enabled"
                                @click="use(cell)"
                                @keydown="onKey($event, cell)"
                                @focus="onFocus($event, cell)"
                                @blur="onBlur(cell)"
                            >
                                <FaceplatePort
                                    :shape="portShape(block.connector)"
                                    :edge="cell.row === 1 ? 'top' : 'bottom'"
                                    :mark="cell.mark"
                                    :state="cell.connection"
                                    :disabled="!cell.enabled"
                                    :content="cell.content"
                                    :deviating="
                                        (ports.get(cell.id)?.deviations
                                            .length ?? 0) > 0
                                    "
                                    :selected="selected.has(cell.id)"
                                />
                            </div>
                        </div>

                        <!-- Said of each port by its name. -->
                        <div
                            v-if="block.aggregates.length > 0"
                            class="faceplate-braces"
                            :data-shape="portShape(block.connector)"
                            aria-hidden="true"
                        >
                            <span
                                v-for="brace in block.aggregates"
                                :key="`${brace.line}-${brace.from}`"
                                class="faceplate-brace"
                                :style="{
                                    gridColumn: `${brace.from} / ${brace.to + 1}`,
                                    gridRow: brace.line,
                                }"
                                data-test="faceplate-brace"
                                :data-from="brace.from"
                                :data-to="brace.to"
                                :data-line="brace.line"
                            >
                                <span class="block truncate">{{
                                    brace.name
                                }}</span>
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <div
                v-if="told"
                :id="tipId"
                ref="tipBox"
                role="tooltip"
                class="pointer-events-none absolute z-20 flex w-max max-w-[min(20rem,calc(100%-16px))] flex-col gap-0.5 rounded-sm bg-foreground px-2.5 py-1.5 text-note text-background"
                :style="{ left: `${tipAt.left}px`, top: `${tipAt.top}px` }"
                data-test="faceplate-tooltip"
            >
                <p class="font-mono font-medium">{{ told.port.name }}</p>
                <p>
                    {{ told.port.connector_label }} ·
                    {{ told.port.max_speed_label }}
                </p>
                <p v-if="poeOf(told.port)">
                    {{ $t('PoE') }} {{ poeOf(told.port) }}
                </p>
                <p v-if="!told.cell.enabled">
                    {{ $t('Disabled (masculine)') }}
                </p>
                <p v-if="configurationOf(told.port)">
                    {{ configurationOf(told.port) }}
                </p>
                <p v-if="told.port.link">
                    {{
                        told.cell.link_status === null
                            ? $t('Linked to :device :port', {
                                  device: told.port.link.device.name,
                                  port: told.port.link.port,
                              })
                            : $t('Linked to :device :port, link :status', {
                                  device: told.port.link.device.name,
                                  port: told.port.link.port,
                                  status: told.cell.link_status.toLocaleLowerCase(
                                      currentLocale(),
                                  ),
                              })
                    }}
                </p>
                <p v-if="told.cell.path">
                    {{ $t('by :path', { path: told.cell.path }) }}
                </p>
                <p v-if="told.port.jack_cord">
                    {{
                        $t('Plugged into :jack', {
                            jack: told.port.jack_cord.jack.label,
                        })
                    }}
                </p>
                <p v-if="told.port.description">{{ told.port.description }}</p>
                <p
                    v-for="(deviation, index) in told.port.deviations"
                    :key="index"
                >
                    {{ $t('Deviation:') }} {{ deviation.reason }}
                </p>
            </div>
        </div>
    </div>
</template>
