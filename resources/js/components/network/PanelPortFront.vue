<!-- torsade/resources/js/components/network/PanelPortFront.vue -->
<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { show as showDevice } from '@/routes/devices';
import type { PanelPortFront } from '@/types';

// What a port of a panel is patched to at its front: a port of a device,
// "sw-etage-1 › 1/0/24", or nothing.
defineProps<{
    front: PanelPortFront | null;
}>();
</script>

<template>
    <span v-if="front">
        <Link :href="showDevice(front.device.id)" class="link">{{
            front.device.name
        }}</Link>
        ›
        <span class="font-mono text-sm">{{ front.port.name }}</span>
    </span>
    <span v-else class="text-muted-foreground">{{ $t('Not patched') }}</span>
</template>
