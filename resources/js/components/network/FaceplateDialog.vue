<!-- torsade/resources/js/components/network/FaceplateDialog.vue -->
<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref, useId, watch } from 'vue';
import { toast } from 'vue-sonner';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import InputError from '@/components/InputError.vue';
import NativeSelect from '@/components/NativeSelect.vue';
import FaceplatePort from '@/components/network/FaceplatePort.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Spinner } from '@/components/ui/spinner';
import {
    deducedRows,
    faceplateBlocks,
    faceplatePlaces,
    isDeduced,
    portMark,
    portShape,
} from '@/lib/faceplate';
import type {
    FaceplateNumbering,
    FaceplateRows,
    LaidOutBlock,
} from '@/lib/faceplate';
import { trans, transChoice } from '@/lib/i18n';
import { destroy, update } from '@/routes/device-members/faceplate';
import type { DeviceMember, Faceplate, Port } from '@/types';

// How the faceplate of a member is drawn, when the ports do not tell what
// its box looks like: the rows of each block and how they are numbered, and
// where a block is cut. The box is drawn again under the settings at each
// choice. Nothing is saved before "Save", then everything at once.
const props = defineProps<{
    open: boolean;
    device: { name: string };
    member: DeviceMember;
    faceplate: Faceplate;
    // Every port of the device, by its identifier.
    ports: ReadonlyMap<number, Port>;
}>();

const emit = defineEmits<{
    close: [];
}>();

type Line = { id: number; name: string; connector: string; label: string };

// The ports and the settings as they were when the window opened: what is
// saved is meant for them, and the server refuses it when they changed.
const ports = ref<Line[]>([]);
const settings = ref<ReadonlyMap<number, FaceplateRows>>(new Map());
const stored = ref<boolean>(false);

const form = useForm<{
    version: string;
    blocks: {
        first_port_id: number;
        row_count: number;
        numbering: FaceplateNumbering;
    }[];
}>({ version: '', blocks: [] });

watch(
    () => props.open,
    (open) => {
        if (!open) {
            return;
        }

        const { blocks, version } = props.faceplate;

        ports.value = blocks.flatMap((block) =>
            block.ports.map((cell) => ({
                id: cell.id,
                name: props.ports.get(cell.id)?.name ?? cell.mark,
                connector: block.connector,
                label: block.connector_label,
            })),
        );
        settings.value = new Map(
            blocks
                .filter((block) => block.arranged)
                .map((block) => [
                    block.ports[0].id,
                    {
                        row_count: block.row_count,
                        numbering: block.numbering,
                    },
                ]),
        );
        stored.value = settings.value.size > 0;
        form.clearErrors();
        form.version = version;
    },
    { immediate: true },
);

const blocks = computed<LaidOutBlock[]>(() =>
    faceplateBlocks(ports.value, settings.value),
);

const lines = computed<ReadonlyMap<number, Line>>(
    () => new Map(ports.value.map((port) => [port.id, port])),
);

const nameOf = (id: number): string => lines.value.get(id)?.name ?? '';

// "1/0/1 to 1/0/24", or the name of the only port.
const rangeOf = (block: LaidOutBlock): string => {
    const [first, last] = [
        nameOf(block.ports[0]),
        nameOf(block.ports[block.ports.length - 1]),
    ];

    return first === last ? first : trans(':first to :last', { first, last });
};

// The connector of a block and its number of ports, after their names.
const contentOf = (block: LaidOutBlock): string =>
    [
        lines.value.get(block.ports[0])?.label ?? '',
        transChoice(':count port|:count ports', block.ports.length),
    ].join(' · ');

// The ports of a block as they are drawn, row by row.
const drawnRows = (
    block: LaidOutBlock,
): { id: number; row: number; column: number }[][] => {
    const places = faceplatePlaces(
        block.ports.length,
        block.row_count,
        block.numbering,
    );

    return [1, 2]
        .map((row) =>
            block.ports
                .map((id, index) => ({ id, ...places[index] }))
                .filter((port) => port.row === row),
        )
        .filter((row) => row.length > 0);
};

// --- Choices -----------------------------------------------------------------

const prefix = useId();

const change = (next: Map<number, FaceplateRows>): void => {
    settings.value = next;
    // What was refused was told of other blocks.
    form.clearErrors();
};

const setRows = (block: LaidOutBlock, rows: FaceplateRows): void => {
    const next = new Map(settings.value);

    next.set(block.ports[0], rows);
    change(next);
};

const setRowCount = (block: LaidOutBlock, count: number): void =>
    setRows(block, {
        row_count: count,
        // One row has no numbering of its own.
        numbering: count === 1 ? 'columns' : block.numbering,
    });

// Whether the rows of a block are about to take the focus.
let focusing = false;

// The rows of a block take the focus, when what had it is gone: after the
// window has noticed, and taken it.
const focusOn = (index: number): void => {
    focusing = true;

    void nextTick(() =>
        setTimeout(() => {
            document.getElementById(`${prefix}-rows-${index}`)?.focus();
            focusing = false;
        }),
    );
};

// A menu gives the focus back to its button once it has faded out, a moment
// after the choice. A quick hand is elsewhere by then: what has the focus
// keeps it.
const onMenuClosed = (event: Event): void => {
    const focused = document.activeElement;
    const elsewhere =
        focused !== null &&
        focused !== document.body &&
        !(event.target as Element).contains(focused);

    if (focusing || elsewhere) {
        event.preventDefault();
    }
};

// The new block takes the rows its number of ports calls for.
const cutBefore = (block: LaidOutBlock, index: number, id: number): void => {
    const next = new Map(settings.value);
    const left = block.ports.indexOf(id);

    next.set(id, deducedRows(block.ports.length - left));
    change(next);

    // A block of one port cannot be cut: its button goes, which had the
    // focus.
    if (left === 1) {
        focusOn(index + 1);
    }
};

const join = (block: LaidOutBlock, index: number): void => {
    const next = new Map(settings.value);

    next.delete(block.ports[0]);
    change(next);

    // Its line is gone, with the button that had the focus.
    focusOn(index - 1);
};

const errorOf = (index: number): string | undefined =>
    Object.entries(form.errors as Record<string, string>).find(([field]) =>
        field.startsWith(`blocks.${index}.`),
    )?.[1];

// --- Saving ------------------------------------------------------------------

const submit = (): void => {
    form.blocks = blocks.value.map((block) => ({
        first_port_id: block.ports[0],
        row_count: block.row_count,
        numbering: block.numbering,
    }));
    form.put(update(props.member.id).url, {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    });
};

const confirmingReset = ref<boolean>(false);
const resetting = ref<boolean>(false);

const reset = (): void => {
    confirmingReset.value = false;

    router.delete(destroy(props.member.id).url, {
        preserveScroll: true,
        onStart: () => {
            resetting.value = true;
        },
        onFinish: () => {
            resetting.value = false;
        },
        onSuccess: () => emit('close'),
        onError: (errors) =>
            toast.error(
                Object.values(errors)[0] ?? trans('Something went wrong.'),
            ),
    });
};

const onOpenChange = (open: boolean): void => {
    if (!open) {
        emit('close');
    }
};
</script>

<template>
    <Dialog :open="open" @update:open="onOpenChange">
        <DialogContent
            class="flex flex-col overflow-hidden sm:max-w-4xl"
            data-test="faceplate-dialog"
        >
            <form
                class="flex min-h-0 flex-1 flex-col gap-5"
                @submit.prevent="submit"
            >
                <DialogHeader>
                    <DialogTitle>{{ $t('Arrange the faceplate') }}</DialogTitle>
                    <DialogDescription>{{
                        $t(
                            'The box of the member :position of :name: its blocks of ports, their rows and how they are numbered. Another connector always starts a block.',
                            { position: member.position, name: device.name },
                        )
                    }}</DialogDescription>
                </DialogHeader>

                <div
                    v-if="form.errors.version || form.errors.blocks"
                    role="alert"
                    class="rounded-lg border border-destructive bg-error-surface px-4 py-3 text-sm text-error"
                    data-test="faceplate-refused"
                >
                    {{ form.errors.version ?? form.errors.blocks }}
                </div>

                <!-- The settings scroll inside the window, its buttons stay
                     in sight; on a screen that has the room, in height as in
                     width, so does the drawing. -->
                <div
                    class="-mx-1 flex min-h-0 flex-1 flex-col gap-4 overflow-y-auto px-1"
                >
                    <ol class="flex flex-col gap-3">
                        <li
                            v-for="(block, index) in blocks"
                            :key="block.ports[0]"
                            class="flex flex-col gap-3 rounded-lg border p-3.5"
                            data-test="faceplate-setting"
                            :data-first="nameOf(block.ports[0])"
                        >
                            <p class="text-sm">
                                <span class="font-mono font-medium">{{
                                    rangeOf(block)
                                }}</span>
                                {{ ` · ${contentOf(block)} ` }}
                                <span
                                    v-if="isDeduced(block)"
                                    class="ml-1 text-muted-foreground"
                                    data-test="faceplate-deduced"
                                    >{{ $t('Deduced') }}</span
                                >
                            </p>

                            <div
                                class="flex flex-wrap items-center gap-2.5"
                                data-dense
                            >
                                <NativeSelect
                                    :id="`${prefix}-rows-${index}`"
                                    :model-value="block.row_count"
                                    class="w-auto"
                                    :aria-label="
                                        $t('Rows of the block :block', {
                                            block: rangeOf(block),
                                        })
                                    "
                                    data-test="faceplate-rows"
                                    @update:model-value="
                                        setRowCount(block, Number($event))
                                    "
                                >
                                    <option :value="1">
                                        {{ $t('One row') }}
                                    </option>
                                    <option :value="2">
                                        {{ $t('Two rows') }}
                                    </option>
                                </NativeSelect>
                                <NativeSelect
                                    v-if="block.row_count === 2"
                                    :model-value="block.numbering"
                                    class="w-auto"
                                    :aria-label="
                                        $t('Numbering of the block :block', {
                                            block: rangeOf(block),
                                        })
                                    "
                                    data-test="faceplate-numbering"
                                    @update:model-value="
                                        setRows(block, {
                                            row_count: 2,
                                            numbering:
                                                $event === 'rows'
                                                    ? 'rows'
                                                    : 'columns',
                                        })
                                    "
                                >
                                    <option value="columns">
                                        {{ $t('By columns: 1 above, 2 below') }}
                                    </option>
                                    <option value="rows">
                                        {{
                                            $t('By rows: the first half above')
                                        }}
                                    </option>
                                </NativeSelect>

                                <DropdownMenu v-if="block.ports.length > 1">
                                    <DropdownMenuTrigger as-child>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            data-test="faceplate-cut"
                                            >{{ $t('Cut before…') }}</Button
                                        >
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent
                                        align="start"
                                        class="max-h-[min(18rem,var(--reka-dropdown-menu-content-available-height))]"
                                        @close-auto-focus="onMenuClosed"
                                    >
                                        <DropdownMenuItem
                                            v-for="id in block.ports.slice(1)"
                                            :key="id"
                                            class="font-mono text-sm"
                                            @select="
                                                cutBefore(block, index, id)
                                            "
                                            >{{ nameOf(id) }}</DropdownMenuItem
                                        >
                                    </DropdownMenuContent>
                                </DropdownMenu>
                                <Button
                                    v-if="block.cut"
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    data-test="faceplate-join"
                                    @click="join(block, index)"
                                >
                                    {{ $t('Join to the block before') }}
                                </Button>
                            </div>

                            <InputError :message="errorOf(index)" />
                        </li>
                    </ol>

                    <div
                        class="flex min-w-0 flex-col gap-2 bg-card pt-1 [@media(min-width:40rem)_and_(min-height:35rem)]:sticky [@media(min-width:40rem)_and_(min-height:35rem)]:bottom-0"
                    >
                        <p
                            :id="`${prefix}-preview`"
                            class="text-sm font-medium"
                        >
                            {{ $t('Preview of the faceplate') }}
                        </p>
                        <!-- Wider than the window, it scrolls in its frame,
                             from the keyboard too. -->
                        <div
                            class="overflow-x-auto rounded-lg border bg-sunken p-4"
                            tabindex="0"
                            role="group"
                            :aria-labelledby="`${prefix}-preview`"
                            data-test="faceplate-preview"
                        >
                            <div
                                class="flex w-max items-start gap-4"
                                aria-hidden="true"
                            >
                                <div
                                    v-for="block in blocks"
                                    :key="block.ports[0]"
                                    class="flex flex-col gap-1"
                                >
                                    <div
                                        v-for="(row, index) in drawnRows(block)"
                                        :key="index"
                                        class="flex gap-1"
                                    >
                                        <FaceplatePort
                                            v-for="port in row"
                                            :key="port.id"
                                            :shape="portShape(block.connector)"
                                            :edge="
                                                port.row === 1
                                                    ? 'top'
                                                    : 'bottom'
                                            "
                                            :mark="portMark(nameOf(port.id))"
                                            data-test="preview-port"
                                            :data-port="nameOf(port.id)"
                                            :data-row="port.row"
                                            :data-column="port.column"
                                        />
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <DialogFooter>
                    <!-- Only when the member has a setting to take away. -->
                    <Button
                        v-if="stored"
                        type="button"
                        variant="outline"
                        class="sm:mr-auto"
                        :disabled="form.processing || resetting"
                        data-test="faceplate-reset"
                        @click="confirmingReset = true"
                    >
                        {{ $t('Go back to the deduced faceplate') }}
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        @click="emit('close')"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                    <Button
                        type="submit"
                        :disabled="form.processing || resetting"
                        data-test="save-faceplate"
                    >
                        <Spinner v-if="form.processing" />
                        {{ $t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <ConfirmDialog
        :open="confirmingReset"
        :title="$t('Go back to the deduced faceplate?')"
        :description="
            $t(
                'The settings of the faceplate of the member :position of :name are deleted: its blocks, their rows and their numbering are worked out from its ports again.',
                { position: member.position, name: device.name },
            )
        "
        :confirm-label="$t('Go back')"
        @confirm="reset"
        @cancel="confirmingReset = false"
    />
</template>
