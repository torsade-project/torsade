<!-- torsade/resources/js/components/network/CabledSteps.vue -->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { index as jacksIndex } from '@/routes/jacks';
import { show as showPanel } from '@/routes/patch-panels';
import { show as showTrunk } from '@/routes/trunks';
import type { CabledStep } from '@/types';

// The steps of a cabled path on one line, "PB-A 3 › R-01 › PB-B 3": each
// port of a panel, each trunk and each jack by its name, which leads to its
// page, with where it is in the tooltip. A trunk also tells its type of
// cable there, with its grade.
defineProps<{
    steps: CabledStep[];
}>();

const hrefOf = (step: CabledStep): string => {
    switch (step.type) {
        case 'panel_port':
            return showPanel(step.panel_id).url;
        case 'trunk':
            return showTrunk(step.id).url;
        case 'jack':
            // The list of the jacks of its floor, at its line.
            return `${jacksIndex({ query: { floor: step.floor_id } }).url}#jack-${step.id}`;
    }
};

const titleOf = (step: CabledStep): string =>
    step.type === 'trunk'
        ? [step.medium, step.places.filter(Boolean).join(' ↔ ')]
              .filter(Boolean)
              .join(' — ')
        : `${step.place} › ${step.name}`;
</script>

<template>
    <span class="font-mono" data-test="cabled-steps">
        <template v-for="(step, index) in steps" :key="index"
            ><span v-if="index > 0" class="text-muted-foreground"> › </span
            ><Link
                :href="hrefOf(step)"
                class="link whitespace-nowrap"
                :title="titleOf(step)"
                :data-step="step.type"
                >{{ step.name }}</Link
            ></template
        >
    </span>
</template>
