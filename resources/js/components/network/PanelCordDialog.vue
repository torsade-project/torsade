<!-- torsade/resources/js/components/network/PanelCordDialog.vue -->
<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import NativeSelect from '@/components/NativeSelect.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { trans, transChoice } from '@/lib/i18n';
import { store } from '@/routes/panel-cords';
import type { PanelGroup, PanelPort, PanelPortFrontChoice } from '@/types';

// Ports of a panel, one or several that follow one another, joined by cords
// to as many consecutive ports of a panel of the site, the same one
// included, from a first port: it enchains two trunks in a room on the way,
// or joins two jacks. A port that already has a cord is not offered.
const props = defineProps<{
    open: boolean;
    panel: { id: number; name: string };
    // The ports of the panel to patch, by number.
    ports: PanelPort[];
    // The panels of the site that are not retired, asked for when the
    // window opens, then the ports of the one chosen.
    panels?: PanelGroup[];
    fronts?: PanelPortFrontChoice[];
}>();

const emit = defineEmits<{
    // Told before the window closes, once the cords are saved.
    saved: [];
    close: [];
}>();

// How many ports a refusal names at most, as the server does.
const NAMED = 10;

const form = useForm<{
    panel_port_ids: number[];
    opposite_panel_id: number | null;
    first_port: number | null;
    color: string;
    description: string;
}>({
    panel_port_ids: [],
    opposite_panel_id: null,
    first_port: null,
    color: '',
    description: '',
});

const loading = ref<boolean>(false);
// The panel whose ports came: those of a panel chosen before are not shown
// in their place while the list is on its way.
const frontsOf = ref<number | null>(null);

// Only what the window lists is asked again, and the address of the page
// stays what it is.
const ask = (only: string, data: Record<string, number> = {}): void => {
    router.reload({
        only: [only],
        data,
        preserveUrl: true,
        onStart: () => {
            loading.value = true;
        },
        onSuccess: () => {
            if (only === 'oppositeFronts') {
                frontsOf.value = data.opposite;
            }
        },
        onFinish: () => {
            loading.value = false;
        },
    });
};

watch(
    () => props.open,
    (open) => {
        if (!open) {
            return;
        }

        form.clearErrors();
        form.panel_port_ids = props.ports.map((port) => port.id);
        form.opposite_panel_id = null;
        form.first_port = null;
        form.description = '';
        // The colour typed before is kept: the cords of a panel are often
        // of one colour.
        frontsOf.value = null;

        if (props.panels === undefined) {
            ask('sitePanels');
        }
    },
);

const choosePanel = (id: number | null): void => {
    form.opposite_panel_id = id;
    form.first_port = null;
    form.clearErrors('opposite_panel_id', 'first_port');

    if (id !== null) {
        ask('oppositeFronts', { opposite: id });
    }
};

const fronts = computed<PanelPortFrontChoice[]>(() =>
    frontsOf.value !== null && frontsOf.value === form.opposite_panel_id
        ? (props.fronts ?? [])
        : [],
);

const opposite = computed<PanelGroup['panels'][number] | null>(
    () =>
        (props.panels ?? [])
            .flatMap((group) => group.panels)
            .find((panel) => panel.id === form.opposite_panel_id) ?? null,
);

// The ports being patched, when the panel in front is the same one: a cord
// joins two different ports.
const own = computed<Set<number>>(
    () =>
        new Set(
            form.opposite_panel_id === props.panel.id
                ? props.ports.map((port) => port.number)
                : [],
        ),
);

// The first port in front: the others follow it.
const firstChoices = computed<PanelPortFrontChoice[]>(() =>
    fronts.value.filter(
        (port) => port.cord === null && !own.value.has(port.number),
    ),
);

type Pair = { near: number; far: number; front: PanelPortFrontChoice | null };

// Which port in front each port of the panel goes to.
const pairs = computed<Pair[]>(() => {
    const first = form.first_port;

    if (first === null) {
        return [];
    }

    return props.ports.map((port, index) => ({
        near: port.number,
        far: first + index,
        front: fronts.value[first + index - 1] ?? null,
    }));
});

// What is wrong with the series, told before anything is sent: the words
// the server uses when it refuses the same series.
const hint = computed<string | null>(() => {
    const panel = opposite.value;

    if (panel === null || pairs.value.length === 0) {
        return null;
    }

    if (pairs.value.some((pair) => pair.front === null)) {
        return trans(
            'The series would end on the port :last of :panel, past its last port, the :max.',
            {
                last: pairs.value[pairs.value.length - 1].far,
                panel: panel.name,
                max: panel.port_count,
            },
        );
    }

    if (pairs.value.some((pair) => own.value.has(pair.far))) {
        return trans(
            'A cord joins two different ports: choose ports of :panel that are not those ticked.',
            { panel: panel.name },
        );
    }

    const taken = pairs.value
        .filter((pair) => pair.front !== null && pair.front.cord !== null)
        .map((pair) =>
            trans(':port is patched to :target', {
                port: `${panel.name} ${pair.far}`,
                target: pair.front?.cord ?? '',
            }),
        );

    if (taken.length === 0) {
        return null;
    }

    const shown = taken.slice(0, NAMED).join(', ');

    return transChoice(
        ':cords: unpatch it first.|:cords: unpatch them first.',
        taken.length,
        {
            cords:
                taken.length > NAMED
                    ? transChoice(
                          ':items and :count more',
                          taken.length - NAMED,
                          { items: shown },
                      )
                    : shown,
        },
    );
});

const submit = (): void => {
    form.post(store(props.panel.id).url, {
        preserveScroll: true,
        onSuccess: () => {
            emit('saved');
            emit('close');
        },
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
        <DialogContent class="sm:max-w-xl" data-test="panel-cord-dialog">
            <form class="grid gap-5" @submit.prevent="submit">
                <DialogHeader>
                    <DialogTitle>{{
                        ports.length === 1
                            ? $t('Patch the port :port to a panel', {
                                  port: `${panel.name} ${ports[0].number}`,
                              })
                            : $tc(
                                  'Patch :count port to a panel|Patch :count ports to a panel',
                                  ports.length,
                              )
                    }}</DialogTitle>
                    <DialogDescription>{{
                        $t(
                            'A cord from the front of a port of :panel to the front of a port of a panel of the site: it enchains two trunks, or joins two jacks.',
                            { panel: panel.name },
                        )
                    }}</DialogDescription>
                </DialogHeader>

                <div class="grid gap-x-4 gap-y-5 sm:grid-cols-[1fr_11rem]">
                    <div class="grid content-start gap-2">
                        <Label for="panel-cord-panel">{{ $t('Panel') }}</Label>
                        <NativeSelect
                            id="panel-cord-panel"
                            :model-value="form.opposite_panel_id"
                            name="opposite_panel_id"
                            required
                            data-test="panel-cord-panel"
                            :disabled="panels === undefined"
                            :aria-invalid="
                                form.errors.opposite_panel_id
                                    ? 'true'
                                    : undefined
                            "
                            @update:model-value="
                                (value) =>
                                    choosePanel(
                                        typeof value === 'number'
                                            ? value
                                            : null,
                                    )
                            "
                        >
                            <option :value="null" disabled>
                                {{ $t('Choose a panel') }}
                            </option>
                            <optgroup
                                v-for="group in panels ?? []"
                                :key="group.room"
                                :label="group.place"
                            >
                                <option
                                    v-for="choice in group.panels"
                                    :key="choice.id"
                                    :value="choice.id"
                                >
                                    {{ choice.name }} —
                                    {{ choice.connector_label }}
                                </option>
                            </optgroup>
                        </NativeSelect>
                        <InputError :message="form.errors.opposite_panel_id" />
                    </div>
                    <div class="grid content-start gap-2">
                        <Label for="panel-cord-port">{{
                            ports.length === 1 ? $t('Port') : $t('First port')
                        }}</Label>
                        <NativeSelect
                            id="panel-cord-port"
                            v-model="form.first_port"
                            name="first_port"
                            required
                            class="font-mono"
                            data-test="panel-cord-port"
                            :disabled="
                                form.opposite_panel_id === null || loading
                            "
                            :aria-invalid="
                                hint || form.errors.first_port
                                    ? 'true'
                                    : undefined
                            "
                        >
                            <option :value="null" disabled>—</option>
                            <option
                                v-for="port in firstChoices"
                                :key="port.number"
                                :value="port.number"
                            >
                                {{ port.number }}
                            </option>
                        </NativeSelect>
                    </div>
                </div>

                <div class="-mt-3 grid gap-1.5">
                    <p
                        v-if="hint"
                        class="text-sm text-error"
                        data-test="panel-cord-hint"
                    >
                        {{ hint }}
                    </p>
                    <InputError v-else :message="form.errors.first_port" />
                    <InputError :message="form.errors.panel_port_ids" />
                    <p
                        v-if="loading"
                        class="text-sm text-muted-foreground"
                        role="status"
                    >
                        {{ $t('Loading the ports…') }}
                    </p>
                    <p v-else class="text-sm text-muted-foreground">
                        {{
                            $t(
                                'Only the ports without a cord are offered: the front of a port takes one.',
                            )
                        }}
                    </p>
                </div>

                <!-- Always there, so that a screen reader is told when the
                     pairs change. -->
                <div
                    v-if="ports.length > 1"
                    class="grid gap-1.5 rounded-md bg-sunken px-3 py-2 text-sm"
                    role="status"
                    data-test="panel-cord-preview"
                >
                    <span class="text-muted-foreground">{{
                        $t('Cords laid')
                    }}</span>
                    <ul
                        v-if="pairs.length > 0 && opposite"
                        class="grid max-h-48 grid-cols-[repeat(auto-fill,minmax(11rem,1fr))] gap-x-4 gap-y-0.5 overflow-y-auto font-mono"
                    >
                        <li
                            v-for="pair in pairs"
                            :key="pair.near"
                            :class="
                                pair.front === null ||
                                pair.front.cord !== null ||
                                own.has(pair.far)
                                    ? 'text-error'
                                    : ''
                            "
                            data-test="panel-cord-preview-line"
                        >
                            {{ panel.name }} {{ pair.near }} →
                            {{ opposite.name }} {{ pair.far }}
                        </li>
                    </ul>
                    <span v-else class="text-muted-foreground">{{
                        $t('No cord yet.')
                    }}</span>
                </div>

                <div class="grid gap-x-4 gap-y-5 sm:grid-cols-[11rem_1fr]">
                    <div class="grid content-start gap-2">
                        <Label for="panel-cord-color">{{ $t('Colour') }}</Label>
                        <Input
                            id="panel-cord-color"
                            v-model="form.color"
                            name="color"
                            maxlength="32"
                            autocomplete="off"
                            :aria-invalid="
                                form.errors.color ? 'true' : undefined
                            "
                        />
                        <InputError :message="form.errors.color" />
                    </div>
                    <div class="grid content-start gap-2">
                        <Label for="panel-cord-description">{{
                            $t('Description')
                        }}</Label>
                        <Textarea
                            id="panel-cord-description"
                            v-model="form.description"
                            name="description"
                            maxlength="255"
                            rows="1"
                            :aria-invalid="
                                form.errors.description ? 'true' : undefined
                            "
                        />
                        <InputError :message="form.errors.description" />
                    </div>
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="emit('close')"
                    >
                        {{ $t('Cancel') }}
                    </Button>
                    <Button
                        type="submit"
                        :disabled="
                            form.processing ||
                            form.first_port === null ||
                            hint !== null
                        "
                        data-test="save-panel-cord"
                    >
                        <Spinner v-if="form.processing" />
                        {{ $t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
