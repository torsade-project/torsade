<!-- torsade/resources/js/pages/trunks/Show.vue -->
<script setup lang="ts">
import { Head, Link, router, setLayoutProps, usePage } from '@inertiajs/vue3';
import { Unlink } from '@lucide/vue';
import { computed, ref } from 'vue';
import { toast } from 'vue-sonner';
import ConfirmDialog from '@/components/ConfirmDialog.vue';
import CabledSteps from '@/components/network/CabledSteps.vue';
import Deviation from '@/components/network/Deviation.vue';
import Fact from '@/components/network/Fact.vue';
import FactBand from '@/components/network/FactBand.vue';
import PanelPortFront from '@/components/network/PanelPortFront.vue';
import StatusBadge from '@/components/network/StatusBadge.vue';
import TrunkDialog from '@/components/network/TrunkDialog.vue';
import TrunkLinksDialog from '@/components/network/TrunkLinksDialog.vue';
import { Button } from '@/components/ui/button';
import { trans, transChoice } from '@/lib/i18n';
import { formatCount } from '@/lib/numbers';
import { show as showPanel } from '@/routes/patch-panels';
import { show as showSite } from '@/routes/sites';
import { destroy, index, show } from '@/routes/trunks';
import { destroyMany } from '@/routes/trunks/links';
import type {
    Deviation as DeviationData,
    MediumOption,
    Option,
    PanelGroup,
    PanelPortBack,
    Trunk,
    TrunkLinkLine,
} from '@/types';

// A trunk: its type of cable, where its two panels are, and its links face
// to face, port by port, each with what is patched at the front of its two
// ports and the whole path that goes through it. Links are added as a series and taken away one or several at once.
const props = defineProps<{
    trunk: Trunk;
    // Its links, by the number of the port of the first panel.
    links: TrunkLinkLine[];
    deviations: DeviationData[];
    backs: [PanelPortBack[], PanelPortBack[]];
    trunkMedia: MediumOption[];
    trunkStatuses: Option[];
    sitePanels?: PanelGroup[];
}>();

setLayoutProps({
    breadcrumbs: [
        { title: trans('Trunks'), href: index() },
        { title: props.trunk.name, href: show(props.trunk.id) },
    ],
});

const page = usePage();

// Only decides which buttons are shown: the server checks every action.
const canEdit = computed<boolean>(() => page.props.auth.can.editNetwork);

const editing = ref<boolean>(false);
const adding = ref<boolean>(false);
const confirmingDeletion = ref<boolean>(false);

const capacity = computed<string | null>(() =>
    props.trunk.capacity === null
        ? null
        : props.trunk.fibre
          ? transChoice(':count fibre|:count fibres', props.trunk.capacity)
          : transChoice(':count pair|:count pairs', props.trunk.capacity),
);

const failed = (errors: Record<string, string>): void => {
    toast.error(Object.values(errors)[0] ?? trans('Something went wrong.'));
};

const confirmDeletion = (): void => {
    confirmingDeletion.value = false;

    router.delete(destroy(props.trunk.id).url, {
        preserveScroll: true,
        onError: failed,
    });
};

// --- The links ticked --------------------------------------------------------

const selected = ref<Set<number>>(new Set());

const toggle = (link: TrunkLinkLine): void => {
    const next = new Set(selected.value);

    if (next.has(link.id)) {
        next.delete(link.id);
    } else {
        next.add(link.id);
    }

    selected.value = next;
};

const named = (link: TrunkLinkLine): string =>
    `${link.ends[0].name} ↔ ${link.ends[1].name}`;

// How many links a confirmation names at most.
const LINKS_NAMED = 10;

// The links about to be taken away. Kept while the window fades out, so
// that its words do not change.
const removing = ref<TrunkLinkLine[]>([]);
const confirmingRemoval = ref<boolean>(false);

const doomed = computed<string>(() => {
    const names = removing.value.map(named);
    const shown = names.slice(0, LINKS_NAMED).join(', ');

    return names.length > LINKS_NAMED
        ? transChoice(':items and :count more', names.length - LINKS_NAMED, {
              items: shown,
          })
        : shown;
});

const askRemoval = (links: TrunkLinkLine[]): void => {
    removing.value = links;
    confirmingRemoval.value = true;
};

const confirmRemoval = (): void => {
    confirmingRemoval.value = false;

    router.delete(destroyMany(props.trunk.id).url, {
        data: { link_ids: removing.value.map((link) => link.id) },
        preserveScroll: true,
        onSuccess: () => {
            selected.value = new Set();
        },
        onError: failed,
    });
};
</script>

<template>
    <Head :title="$t('Trunk :name', { name: trunk.name })" />

    <div class="flex flex-col gap-7">
        <div class="flex flex-wrap items-end justify-between gap-5">
            <div class="flex flex-wrap items-center gap-3.5">
                <h1 class="font-mono text-title font-semibold">
                    {{ trunk.name }}
                </h1>
                <span
                    class="inline-flex h-7.5 items-center rounded-sm border border-border-strong px-3 text-sm font-medium"
                >
                    {{ $t('Trunk cable') }}
                </span>
                <StatusBadge
                    :status="trunk.status"
                    :label="trunk.status_label"
                />
            </div>
            <div v-if="canEdit" class="flex flex-wrap gap-2.5">
                <Button
                    type="button"
                    variant="outline"
                    data-test="edit-trunk"
                    @click="editing = true"
                >
                    {{ $t('Edit') }}
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    data-test="delete-trunk"
                    @click="confirmingDeletion = true"
                >
                    {{ $t('Delete') }}
                </Button>
            </div>
        </div>

        <Deviation :deviations="deviations" />

        <FactBand class="xl:grid-cols-4">
            <Fact :label="$t('Site')">
                <Link :href="showSite(trunk.site.id)" class="link">{{
                    trunk.site.name
                }}</Link>
            </Fact>
            <Fact :label="$t('Type of cable')">{{ trunk.medium_label }}</Fact>
            <Fact :label="$t('Capacity')">
                <template v-if="capacity">{{ capacity }}</template>
                <span v-else class="text-muted-foreground">{{
                    $t('Not specified')
                }}</span>
            </Fact>
            <Fact :label="$t('Length')">
                <template v-if="trunk.length_m !== null"
                    >{{ formatCount(trunk.length_m) }}
                    {{ $t('m (metres)') }}</template
                >
                <span v-else class="text-muted-foreground">{{
                    $t('Not specified')
                }}</span>
            </Fact>
        </FactBand>

        <p
            v-if="trunk.description"
            class="max-w-prose whitespace-pre-line text-muted-foreground"
        >
            {{ trunk.description }}
        </p>

        <section
            class="flex min-w-0 flex-col gap-3"
            :aria-label="$t('Links (of a trunk)')"
            data-test="trunk-links"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="text-lg font-semibold">
                    {{ $t('Links (of a trunk)') }}
                </h2>
                <div v-if="canEdit" class="flex flex-wrap gap-2.5">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        :disabled="selected.size === 0"
                        data-test="remove-trunk-links"
                        @click="
                            askRemoval(
                                links.filter((link) => selected.has(link.id)),
                            )
                        "
                    >
                        {{ $t('Take the links away') }}
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        data-test="add-trunk-links"
                        @click="adding = true"
                    >
                        {{ $t('Add links') }}
                    </Button>
                </div>
            </div>

            <p
                v-if="links.length === 0"
                class="rounded-lg border border-dashed p-4 text-muted-foreground"
                data-test="no-trunk-link"
            >
                {{
                    $t(
                        'No link yet: none of the ports of the two panels is joined by this trunk.',
                    )
                }}
            </p>

            <div v-else class="table-frame">
                <table
                    class="table-dense"
                    :aria-label="$t('Links (of a trunk)')"
                >
                    <thead>
                        <!-- Each panel above its ports and what is at their
                             front: the two sides of the trunk, face to
                             face. -->
                        <tr>
                            <th
                                v-if="canEdit"
                                scope="col"
                                rowspan="2"
                                class="w-9"
                            >
                                <span class="sr-only">{{
                                    $t('Selection')
                                }}</span>
                            </th>
                            <th
                                v-for="panel in trunk.panels"
                                :key="panel.id"
                                scope="colgroup"
                                colspan="2"
                                class="align-top whitespace-normal"
                            >
                                <Link
                                    :href="showPanel(panel.id)"
                                    class="link font-mono"
                                    >{{ panel.name }}</Link
                                >
                                <div
                                    class="text-note font-normal text-muted-foreground"
                                >
                                    {{ panel.place }}
                                </div>
                            </th>
                            <th scope="col" rowspan="2" class="align-bottom">
                                {{ $t('Path') }}
                            </th>
                            <th scope="col" rowspan="2" class="align-bottom">
                                {{ $t('Deviations') }}
                            </th>
                            <th
                                v-if="canEdit"
                                scope="col"
                                rowspan="2"
                                class="text-right align-bottom"
                            >
                                {{ $t('Actions') }}
                            </th>
                        </tr>
                        <tr>
                            <template
                                v-for="panel in trunk.panels"
                                :key="panel.id"
                            >
                                <th scope="col">{{ $t('Port') }}</th>
                                <th scope="col">{{ $t('At the front') }}</th>
                            </template>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="link in links"
                            :key="link.id"
                            :class="
                                selected.has(link.id) ? 'bg-accent' : undefined
                            "
                            data-test="trunk-link-row"
                            :data-link="named(link)"
                        >
                            <td v-if="canEdit" class="w-9">
                                <input
                                    type="checkbox"
                                    class="block size-4.5 shrink-0 rounded-xs accent-primary"
                                    :checked="selected.has(link.id)"
                                    :aria-label="
                                        $t('Select the link :link', {
                                            link: named(link),
                                        })
                                    "
                                    :data-test="`select-link-${link.ends[0].number}`"
                                    @click="toggle(link)"
                                />
                            </td>
                            <template v-for="end in link.ends" :key="end.id">
                                <td
                                    class="font-mono text-sm font-medium whitespace-nowrap"
                                >
                                    {{ end.name }}
                                </td>
                                <td class="min-w-32" data-test="trunk-front">
                                    <PanelPortFront :front="end.front" />
                                </td>
                            </template>
                            <td class="min-w-48" data-test="trunk-path">
                                <template v-if="link.path">
                                    <template v-if="link.path.from">
                                        <PanelPortFront
                                            :front="link.path.from"
                                        />
                                        <span class="text-muted-foreground">
                                            ›
                                        </span>
                                    </template>
                                    <CabledSteps
                                        class="text-sm"
                                        :steps="link.path.steps"
                                    />
                                    <template v-if="link.path.to">
                                        <span class="text-muted-foreground">
                                            ›
                                        </span>
                                        <PanelPortFront :front="link.path.to" />
                                    </template>
                                </template>
                                <span v-else class="text-muted-foreground">{{
                                    $t('Not patched')
                                }}</span>
                            </td>
                            <td class="min-w-36">
                                <Deviation
                                    :deviations="link.deviations"
                                    compact
                                />
                            </td>
                            <td v-if="canEdit" class="py-1 text-right">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon-xs"
                                    class="hover:bg-error-surface hover:text-error"
                                    :aria-label="
                                        $t('Take the link :link away', {
                                            link: named(link),
                                        })
                                    "
                                    :title="$t('Take away')"
                                    :data-test="`remove-link-${link.ends[0].number}`"
                                    @click="askRemoval([link])"
                                >
                                    <Unlink aria-hidden="true" />
                                </Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <TrunkDialog
        :open="editing"
        :trunk="trunk"
        :media="trunkMedia"
        :statuses="trunkStatuses"
        :panels="sitePanels"
        @close="editing = false"
    />

    <TrunkLinksDialog
        :open="adding"
        :trunk="trunk"
        :backs="backs"
        @close="adding = false"
    />

    <ConfirmDialog
        :open="confirmingRemoval"
        :title="$t('Take these links away?')"
        :description="
            $tc(
                ':count link will be taken away: :links. The ports stay, free at their back.|:count links will be taken away: :links. The ports stay, free at their back.',
                removing.length,
                { links: doomed },
            )
        "
        :confirm-label="$t('Take away')"
        @confirm="confirmRemoval"
        @cancel="confirmingRemoval = false"
    />

    <ConfirmDialog
        :open="confirmingDeletion"
        :title="$t('Delete this trunk?')"
        :description="
            trunk.links_count === 0
                ? $t(':name will be deleted. It has no link.', {
                      name: trunk.name,
                  })
                : $tc(
                      ':name will be deleted with its :count link. The ports of its two panels stay, free at their back.|:name will be deleted with its :count links. The ports of its two panels stay, free at their back.',
                      trunk.links_count,
                      { name: trunk.name },
                  )
        "
        :confirm-label="$t('Delete')"
        destructive
        @confirm="confirmDeletion"
        @cancel="confirmingDeletion = false"
    />
</template>
