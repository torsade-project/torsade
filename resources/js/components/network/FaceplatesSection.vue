<!-- torsade/resources/js/components/network/FaceplatesSection.vue -->
<script setup lang="ts">
import { TriangleAlert } from '@lucide/vue';
import { computed, ref } from 'vue';
import FaceplateDialog from '@/components/network/FaceplateDialog.vue';
import FaceplatePort from '@/components/network/FaceplatePort.vue';
import MemberFaceplate from '@/components/network/MemberFaceplate.vue';
import { Button } from '@/components/ui/button';
import { trans } from '@/lib/i18n';
import type { PortShape } from '@/lib/faceplate';
import type {
    DeviceMember,
    Faceplate,
    FaceplateCell,
    Port,
    PortAggregate,
} from '@/types';

// The faceplates of a device, one per member, one under the other as the
// boxes of a stack are in a rack, with one legend for all of them. They show
// what is documented: no light, since nothing is asked to the devices.
const props = defineProps<{
    device: { name: string };
    members: DeviceMember[];
    faceplates: Faceplate[];
    // Every port of the device.
    ports: Port[];
    aggregates: PortAggregate[];
    // The ports ticked, on the faceplates and in the table alike.
    selected: ReadonlySet<number>;
    canEdit: boolean;
}>();

const emit = defineEmits<{
    toggle: [port: Port];
    locate: [port: Port];
}>();

const portsById = computed<ReadonlyMap<number, Port>>(
    () => new Map(props.ports.map((port) => [port.id, port])),
);

// Each member with its faceplate, in the order of the members.
const boxes = computed<{ member: DeviceMember; faceplate: Faceplate }[]>(() =>
    props.members.flatMap((member) => {
        const faceplate = props.faceplates.find(
            (one) => one.member_id === member.id,
        );

        return faceplate ? [{ member, faceplate }] : [];
    }),
);

// --- Arranging a faceplate ---------------------------------------------------

const arranging = ref<boolean>(false);
// Kept while the window fades out.
const arrangedId = ref<number | null>(null);

const arranged = computed(() =>
    boxes.value.find(({ member }) => member.id === arrangedId.value),
);

const arrange = (member: DeviceMember): void => {
    arrangedId.value = member.id;
    arranging.value = true;
};

// --- Legend ------------------------------------------------------------------

type LegendEntry = {
    key: string;
    label: string;
    shape: PortShape;
    state?: FaceplateCell['connection'];
    disabled?: boolean;
};

// Each entry shows the very cell it explains: the states on a cell without
// the mark of a connector, then the connectors on a free port.
const states = computed<LegendEntry[]>(() => [
    { key: 'free', label: trans('Free'), shape: 'other' },
    {
        key: 'occupied',
        label: trans('Occupied (cord or link)'),
        shape: 'other',
        state: 'occupied',
    },
    {
        key: 'planned',
        label: trans('Planned link'),
        shape: 'other',
        state: 'planned',
    },
    {
        key: 'disabled',
        label: trans('Disabled (masculine)'),
        shape: 'other',
        disabled: true,
    },
]);

const connectors = computed<LegendEntry[]>(() => [
    { key: 'rj45', label: trans('RJ45'), shape: 'rj45' },
    { key: 'sfp', label: trans('SFP cage'), shape: 'sfp' },
    { key: 'qsfp', label: trans('QSFP cage'), shape: 'qsfp' },
]);
</script>

<template>
    <div class="flex min-w-0 flex-col gap-4" data-test="faceplates">
        <ul
            class="flex flex-wrap items-center gap-x-4 gap-y-2 text-note"
            :aria-label="$t('Legend of the faceplate')"
            data-test="faceplate-legend"
        >
            <li
                v-for="entry in states"
                :key="entry.key"
                class="flex items-center gap-1.5"
                :data-entry="entry.key"
            >
                <FaceplatePort
                    :shape="entry.shape"
                    :state="entry.state"
                    :disabled="entry.disabled"
                    aria-hidden="true"
                />
                {{ entry.label }}
            </li>
            <li class="flex items-center gap-1.5" data-entry="deviation">
                <TriangleAlert
                    class="size-4 text-pair-orange"
                    aria-hidden="true"
                />
                {{ $t('Deviation') }}
            </li>
            <li
                v-for="entry in connectors"
                :key="entry.key"
                class="flex items-center gap-1.5"
                :data-entry="entry.key"
            >
                <FaceplatePort :shape="entry.shape" aria-hidden="true" />
                {{ entry.label }}
            </li>
        </ul>

        <MemberFaceplate
            v-for="{ member, faceplate } in boxes"
            :key="member.id"
            :member="member"
            :faceplate="faceplate"
            :ports="portsById"
            :aggregates="aggregates"
            :selected="selected"
            :can-edit="canEdit"
            @toggle="emit('toggle', $event)"
            @locate="emit('locate', $event)"
        >
            <template v-if="canEdit && faceplate.blocks.length > 0" #actions>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    :aria-label="
                        $t('Arrange the faceplate of the member :position', {
                            position: member.position,
                        })
                    "
                    data-test="arrange-faceplate"
                    @click="arrange(member)"
                >
                    {{ $t('Arrange the faceplate') }}
                </Button>
            </template>
        </MemberFaceplate>

        <FaceplateDialog
            v-if="canEdit && arranged"
            :key="arranged.member.id"
            :open="arranging"
            :device="device"
            :member="arranged.member"
            :faceplate="arranged.faceplate"
            :ports="portsById"
            @close="arranging = false"
        />
    </div>
</template>
