<!-- torsade/resources/js/components/network/PanelPortFront.vue -->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { show as showDevice } from '@/routes/devices';
import { show as showPanel } from '@/routes/patch-panels';
import type { PanelPortFront } from '@/types';

// What a port of a panel is patched to at its front: a port of a device,
// "sw-etage-1 › 1/0/24", a port of a panel, "to PB-C 7", with its room in
// the tooltip, or nothing.
defineProps<{
    front: PanelPortFront | null;
}>();
</script>

<template>
    <span v-if="front && 'device' in front">
        <Link :href="showDevice(front.device.id)" class="link">{{
            front.device.name
        }}</Link>
        ›
        <span class="font-mono text-sm">{{ front.port.name }}</span>
    </span>
    <span v-else-if="front" class="whitespace-nowrap">
        {{ $t('to (a panel)') }}
        <Link
            :href="showPanel(front.panel_port.panel_id)"
            class="link font-mono text-sm"
            :title="`${front.panel_port.place} › ${front.panel_port.name}`"
            >{{ front.panel_port.name }}</Link
        >
    </span>
    <span v-else class="text-muted-foreground">{{ $t('Not patched') }}</span>
</template>
