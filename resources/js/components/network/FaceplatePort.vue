<!-- torsade/resources/js/components/network/FaceplatePort.vue -->
<script setup lang="ts">
import { TriangleAlert } from '@lucide/vue';
import type { PortShape } from '@/lib/faceplate';
import type { FaceplateCell } from '@/types';

// One port as it is drawn on a faceplate: its mark, and its cell in the
// shape of its connector, which tells whether something uses the port and
// whether it is shut down. Only a picture: what stands around it says the
// same in words.
withDefaults(
    defineProps<{
        shape: PortShape;
        // The side of the mark and of the notch: above on the first row,
        // below on the second one.
        edge?: 'top' | 'bottom';
        mark?: string | null;
        state?: FaceplateCell['connection'];
        disabled?: boolean;
        // The VLAN of an access port, a letter for a trunk.
        content?: string | null;
        deviating?: boolean;
        selected?: boolean;
    }>(),
    {
        edge: 'top',
        mark: null,
        state: 'free',
        disabled: false,
        content: null,
        deviating: false,
        selected: false,
    },
);
</script>

<template>
    <span class="faceplate-port" :data-shape="shape" :data-edge="edge">
        <span v-if="mark !== null" class="faceplate-mark">{{ mark }}</span>
        <span
            class="faceplate-cell"
            :data-state="state"
            :data-disabled="disabled"
            :data-selected="selected"
        >
            {{ content }}
            <span
                v-if="deviating"
                class="absolute -top-1.5 -right-1.5 z-1 flex size-4 items-center justify-center rounded-full bg-card"
                data-test="faceplate-deviation"
            >
                <TriangleAlert class="size-3 text-pair-orange" />
            </span>
        </span>
    </span>
</template>
