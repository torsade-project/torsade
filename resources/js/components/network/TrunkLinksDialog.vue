<!-- torsade/resources/js/components/network/TrunkLinksDialog.vue -->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import InputError from '@/components/InputError.vue';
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
import { trans } from '@/lib/i18n';
import { store } from '@/routes/trunks/links';
import type { PanelPortBack, Trunk } from '@/types';

// Consecutive ports of the first panel of a trunk joined to as many
// consecutive ports of the second: a first port on each side, and how many.
// Which port goes with which is shown before anything is saved, with the
// ports in the way: the back of a port takes one cable.
const props = defineProps<{
    open: boolean;
    trunk: Trunk;
    // The ports of each panel, by number, with what is at their back.
    backs: [PanelPortBack[], PanelPortBack[]];
}>();

const emit = defineEmits<{
    close: [];
}>();

const MAX_LINKS = 96;

const form = useForm<{
    first_port_a: number | string;
    first_port_b: number | string;
    quantity: number | string;
}>({
    first_port_a: 1,
    first_port_b: 1,
    quantity: 1,
});

// The first port of a panel free at its back.
const firstFree = (ports: PanelPortBack[]): number =>
    ports.find((port) => port.cable === null)?.number ?? 1;

watch(
    () => props.open,
    (open) => {
        if (!open) {
            return;
        }

        form.clearErrors();
        form.first_port_a = firstFree(props.backs[0]);
        form.first_port_b = firstFree(props.backs[1]);
        form.quantity = 1;
    },
);

type Side = { name: string; cable: string | null; missing: boolean };

const sideAt = (panel: 0 | 1, number: number): Side => {
    const port = props.backs[panel][number - 1];

    return {
        name: `${props.trunk.panels[panel].name} ${number}`,
        cable: port?.cable ?? null,
        missing: port === undefined,
    };
};

const pairs = computed<[Side, Side][]>(() => {
    const [a, b, quantity] = [
        Number(form.first_port_a),
        Number(form.first_port_b),
        Number(form.quantity),
    ];

    if (
        ![a, b, quantity].every((value) => Number.isInteger(value) && value > 0)
    ) {
        return [];
    }

    return Array.from({ length: Math.min(quantity, MAX_LINKS) }, (_, index) => [
        sideAt(0, a + index),
        sideAt(1, b + index),
    ]);
});

const blocked = computed<boolean>(() =>
    pairs.value.some((pair) =>
        pair.some((side) => side.missing || side.cable !== null),
    ),
);

const told = (side: Side): string =>
    side.missing
        ? trans(':port (no such port)', { port: side.name })
        : side.cable === null
          ? side.name
          : `${side.name} (${side.cable})`;

const submit = (): void => {
    form.post(store(props.trunk.id).url, {
        preserveScroll: true,
        onSuccess: () => emit('close'),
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
        <DialogContent class="sm:max-w-xl" data-test="trunk-links-dialog">
            <form class="grid gap-5" @submit.prevent="submit">
                <DialogHeader>
                    <DialogTitle>{{ $t('Add links') }}</DialogTitle>
                    <DialogDescription>{{
                        $t(
                            'Consecutive ports of :first joined one for one to consecutive ports of :second, from a first port on each: all of them, or none.',
                            {
                                first: trunk.panels[0].name,
                                second: trunk.panels[1].name,
                            },
                        )
                    }}</DialogDescription>
                </DialogHeader>

                <div class="grid gap-x-4 gap-y-5 sm:grid-cols-3">
                    <div class="grid content-start gap-2">
                        <Label for="links-first-a">{{
                            $t('First port of :panel', {
                                panel: trunk.panels[0].name,
                            })
                        }}</Label>
                        <Input
                            id="links-first-a"
                            v-model="form.first_port_a"
                            name="first_port_a"
                            type="number"
                            min="1"
                            :max="trunk.panels[0].port_count"
                            required
                            data-test="links-first-a"
                            :aria-invalid="
                                form.errors.first_port_a ? 'true' : undefined
                            "
                        />
                    </div>
                    <div class="grid content-start gap-2">
                        <Label for="links-first-b">{{
                            $t('First port of :panel', {
                                panel: trunk.panels[1].name,
                            })
                        }}</Label>
                        <Input
                            id="links-first-b"
                            v-model="form.first_port_b"
                            name="first_port_b"
                            type="number"
                            min="1"
                            :max="trunk.panels[1].port_count"
                            required
                            data-test="links-first-b"
                            :aria-invalid="
                                form.errors.first_port_b ? 'true' : undefined
                            "
                        />
                    </div>
                    <div class="grid content-start gap-2">
                        <Label for="links-quantity">{{
                            $t('Number of links')
                        }}</Label>
                        <Input
                            id="links-quantity"
                            v-model="form.quantity"
                            name="quantity"
                            type="number"
                            min="1"
                            :max="MAX_LINKS"
                            required
                            data-test="links-quantity"
                            :aria-invalid="
                                form.errors.quantity ? 'true' : undefined
                            "
                        />
                    </div>
                </div>

                <div class="-mt-3 grid gap-1.5">
                    <p
                        v-if="blocked"
                        class="text-sm text-error"
                        data-test="links-hint"
                    >
                        {{
                            $t(
                                'Some of these ports do not exist or already have a cable at their back: the back of a port takes one.',
                            )
                        }}
                    </p>
                    <template v-else>
                        <InputError :message="form.errors.first_port_a" />
                        <InputError :message="form.errors.first_port_b" />
                        <InputError :message="form.errors.quantity" />
                    </template>
                </div>

                <!-- Always there, so that a screen reader is told when the
                     pairs change. -->
                <div
                    class="grid gap-1.5 rounded-md bg-sunken px-3 py-2 text-sm"
                    role="status"
                    data-test="links-preview"
                >
                    <span class="text-muted-foreground">{{
                        $t('Links that will be added')
                    }}</span>
                    <ul
                        v-if="pairs.length > 0"
                        class="grid max-h-48 gap-y-0.5 overflow-y-auto font-mono"
                    >
                        <li
                            v-for="(pair, index) in pairs"
                            :key="index"
                            :class="
                                pair.some((side) => side.missing || side.cable)
                                    ? 'text-error'
                                    : ''
                            "
                            data-test="links-preview-line"
                        >
                            {{ told(pair[0]) }} ↔ {{ told(pair[1]) }}
                        </li>
                    </ul>
                    <span v-else class="text-muted-foreground">{{
                        $t('No link yet.')
                    }}</span>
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
                            form.processing || pairs.length === 0 || blocked
                        "
                        data-test="save-trunk-links"
                    >
                        <Spinner v-if="form.processing" />
                        {{ $t('Save') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
