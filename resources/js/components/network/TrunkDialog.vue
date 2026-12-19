<!-- torsade/resources/js/components/network/TrunkDialog.vue -->
<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import NativeSelect from '@/components/NativeSelect.vue';
import MediumFields from '@/components/network/MediumFields.vue';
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
import { store, update } from '@/routes/trunks';
import type {
    MediumOption,
    Option,
    PanelGroup,
    SiteOption,
    Trunk,
} from '@/types';

// A trunk between two panels of a site, laid or modified. Opened from the
// list, its site is chosen first; from the page of a panel, that panel is
// its first one. The panels are those of the site that are not retired, by
// room. Once the trunk has a link, its two panels no longer change.
const props = defineProps<{
    open: boolean;
    // The trunk to modify, or null for a new one.
    trunk: Trunk | null;
    // The site of the trunk when it is known, or the sites to choose among.
    site?: SiteOption | null;
    sites?: SiteOption[];
    // The panel a new trunk starts from, if any.
    panel?: { id: number; name: string } | null;
    media: MediumOption[];
    statuses: Option[];
    // The panels of the site, asked for when the window opens or when a
    // site is chosen.
    panels?: PanelGroup[];
}>();

const emit = defineEmits<{
    close: [];
}>();

const form = useForm<{
    name: string;
    panel_a_id: number | null;
    panel_b_id: number | null;
    medium: string;
    grade: string;
    capacity: number | string;
    length_m: number | string;
    status: string;
    description: string;
}>({
    name: '',
    panel_a_id: null,
    panel_b_id: null,
    medium: '',
    grade: '',
    capacity: '',
    length_m: '',
    status: 'active',
    description: '',
});

const siteId = ref<number | null>(null);
const loading = ref<boolean>(false);
// The site whose panels came: those of a site chosen before are not shown
// in their place while the list is on its way.
const panelsOf = ref<number | null>(null);

// A trunk that has a link keeps its panels: they are told, not chosen.
const locked = computed<boolean>(() => (props.trunk?.links_count ?? 0) > 0);

const look = (id: number): void => {
    siteId.value = id;

    // Only the panels are asked again, and the address of the page stays
    // what it is.
    router.reload({
        only: ['trunkPanels'],
        data: { panels: id },
        preserveUrl: true,
        onStart: () => {
            loading.value = true;
        },
        onSuccess: () => {
            panelsOf.value = id;
        },
        onFinish: () => {
            loading.value = false;
        },
    });
};

const chooseSite = (id: number | null): void => {
    form.panel_a_id = null;
    form.panel_b_id = null;
    form.clearErrors('panel_a_id', 'panel_b_id');

    if (id !== null) {
        look(id);
    }
};

watch(
    () => props.open,
    (open) => {
        if (!open) {
            return;
        }

        const trunk = props.trunk;

        form.clearErrors();
        form.name = trunk?.name ?? '';
        form.panel_a_id = trunk?.panels[0].id ?? props.panel?.id ?? null;
        form.panel_b_id = trunk?.panels[1].id ?? null;
        form.medium = trunk?.medium ?? '';
        form.grade = trunk?.grade ?? '';
        form.capacity = trunk?.capacity ?? '';
        form.length_m = trunk?.length_m ?? '';
        form.status = trunk?.status ?? 'active';
        form.description = trunk?.description ?? '';
        siteId.value = null;
        panelsOf.value = null;

        const site = trunk?.site ?? props.site ?? null;

        if (site !== null && !locked.value) {
            look(site.id);
        }
    },
);

const groups = computed<PanelGroup[]>(() =>
    siteId.value !== null && panelsOf.value === siteId.value
        ? (props.panels ?? [])
        : [],
);

// The panels one end can be given: never the panel of the other end.
const without = (id: number | null): PanelGroup[] =>
    groups.value
        .map((group) => ({
            ...group,
            panels: group.panels.filter((panel) => panel.id !== id),
        }))
        .filter((group) => group.panels.length > 0);

const ends = computed(() => [
    {
        field: 'panel_a_id' as const,
        id: 'trunk-panel-a',
        label: 'first' as const,
        groups: without(form.panel_b_id),
    },
    {
        field: 'panel_b_id' as const,
        id: 'trunk-panel-b',
        label: 'second' as const,
        groups: without(form.panel_a_id),
    },
]);

const submit = (): void => {
    const options = {
        preserveScroll: true,
        onSuccess: () => emit('close'),
    };

    if (props.trunk) {
        form.put(update(props.trunk.id).url, options);
    } else {
        form.post(store().url, options);
    }
};

const onOpenChange = (open: boolean): void => {
    if (!open) {
        emit('close');
    }
};
</script>

<template>
    <Dialog :open="open" @update:open="onOpenChange">
        <DialogContent class="sm:max-w-xl" data-test="trunk-dialog">
            <form class="grid gap-5" @submit.prevent="submit">
                <DialogHeader>
                    <DialogTitle>{{
                        trunk ? $t('Edit the trunk') : $t('Lay a trunk')
                    }}</DialogTitle>
                    <DialogDescription>{{
                        $t(
                            'A cable laid once between two patch panels of one site. Its links, port by port, are added on its page.',
                        )
                    }}</DialogDescription>
                </DialogHeader>

                <div class="grid gap-x-4 gap-y-5 sm:grid-cols-[1fr_11rem]">
                    <div class="grid content-start gap-2">
                        <Label for="trunk-name">{{ $t('Name') }}</Label>
                        <Input
                            id="trunk-name"
                            v-model="form.name"
                            name="name"
                            required
                            maxlength="64"
                            autocomplete="off"
                            class="font-mono"
                            :aria-invalid="
                                form.errors.name ? 'true' : undefined
                            "
                        />
                        <InputError :message="form.errors.name" />
                    </div>
                    <div class="grid content-start gap-2">
                        <Label for="trunk-status">{{ $t('Status') }}</Label>
                        <NativeSelect
                            id="trunk-status"
                            v-model="form.status"
                            name="status"
                            :aria-invalid="
                                form.errors.status ? 'true' : undefined
                            "
                        >
                            <option
                                v-for="option in statuses"
                                :key="option.value"
                                :value="option.value"
                            >
                                {{ option.label }}
                            </option>
                        </NativeSelect>
                        <InputError :message="form.errors.status" />
                    </div>
                </div>

                <div v-if="trunk === null && !site && sites" class="grid gap-2">
                    <Label for="trunk-site">{{ $t('Site') }}</Label>
                    <NativeSelect
                        id="trunk-site"
                        :model-value="siteId"
                        name="site"
                        required
                        data-test="trunk-site"
                        @update:model-value="
                            (value) =>
                                chooseSite(
                                    typeof value === 'number' ? value : null,
                                )
                        "
                    >
                        <option :value="null" disabled>
                            {{ $t('Choose a site') }}
                        </option>
                        <option
                            v-for="option in sites"
                            :key="option.id"
                            :value="option.id"
                        >
                            {{ option.name }}
                        </option>
                    </NativeSelect>
                </div>

                <!-- The two panels, told when the trunk has links. -->
                <div
                    v-if="trunk && locked"
                    class="grid gap-1 rounded-md bg-sunken px-3 py-2 text-sm"
                    data-test="trunk-panels-locked"
                >
                    <span v-for="panel in trunk.panels" :key="panel.id"
                        >{{ panel.place }} ›
                        <span class="font-mono">{{ panel.name }}</span></span
                    >
                    <span class="text-muted-foreground">{{
                        $t(
                            'The two panels of a trunk that has links do not change: take its links away first.',
                        )
                    }}</span>
                    <InputError
                        :message="
                            form.errors.panel_a_id ?? form.errors.panel_b_id
                        "
                    />
                </div>
                <div v-else class="grid gap-x-4 gap-y-5 sm:grid-cols-2">
                    <div
                        v-for="end in ends"
                        :key="end.field"
                        class="grid content-start gap-2"
                    >
                        <Label :for="end.id">{{
                            end.label === 'first'
                                ? $t('First panel')
                                : $t('Second panel')
                        }}</Label>
                        <NativeSelect
                            :id="end.id"
                            v-model="form[end.field]"
                            :name="end.field"
                            required
                            :data-test="end.id"
                            :disabled="siteId === null || loading"
                            :aria-invalid="
                                form.errors[end.field] ? 'true' : undefined
                            "
                        >
                            <option :value="null" disabled>
                                {{ $t('Choose a panel') }}
                            </option>
                            <optgroup
                                v-for="group in end.groups"
                                :key="group.room"
                                :label="group.place"
                            >
                                <option
                                    v-for="panel in group.panels"
                                    :key="panel.id"
                                    :value="panel.id"
                                >
                                    {{ panel.name }} —
                                    {{ panel.connector_label }}
                                </option>
                            </optgroup>
                        </NativeSelect>
                        <InputError :message="form.errors[end.field]" />
                    </div>
                    <p
                        v-if="loading"
                        class="text-sm text-muted-foreground sm:col-span-2"
                        role="status"
                    >
                        {{ $t('Loading the panels…') }}
                    </p>
                </div>

                <div class="grid gap-x-4 gap-y-5 sm:grid-cols-2">
                    <MediumFields
                        id="trunk"
                        v-model:medium="form.medium"
                        v-model:grade="form.grade"
                        :media="media"
                        :errors="form.errors"
                        :label="$t('Type of cable')"
                        required
                    />
                </div>

                <div class="grid gap-x-4 gap-y-5 sm:grid-cols-2">
                    <div class="grid content-start gap-2">
                        <Label for="trunk-capacity">{{ $t('Capacity') }}</Label>
                        <Input
                            id="trunk-capacity"
                            v-model="form.capacity"
                            name="capacity"
                            type="number"
                            min="1"
                            max="999"
                            :aria-invalid="
                                form.errors.capacity ? 'true' : undefined
                            "
                        />
                        <InputError :message="form.errors.capacity" />
                        <p class="text-sm text-muted-foreground">
                            {{
                                $t(
                                    'How many fibres, or pairs of copper: for information.',
                                )
                            }}
                        </p>
                    </div>
                    <div class="grid content-start gap-2">
                        <Label for="trunk-length">{{ $t('Length (m)') }}</Label>
                        <Input
                            id="trunk-length"
                            v-model="form.length_m"
                            name="length_m"
                            type="number"
                            min="1"
                            max="99999"
                            :aria-invalid="
                                form.errors.length_m ? 'true' : undefined
                            "
                        />
                        <InputError :message="form.errors.length_m" />
                    </div>
                </div>

                <div class="grid gap-2">
                    <Label for="trunk-description">{{
                        $t('Description')
                    }}</Label>
                    <Textarea
                        id="trunk-description"
                        v-model="form.description"
                        name="description"
                        maxlength="1000"
                        rows="2"
                        :aria-invalid="
                            form.errors.description ? 'true' : undefined
                        "
                    />
                    <InputError :message="form.errors.description" />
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
                            form.panel_a_id === null ||
                            form.panel_b_id === null
                        "
                        data-test="save-trunk"
                    >
                        <Spinner v-if="form.processing" />
                        {{ $t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
