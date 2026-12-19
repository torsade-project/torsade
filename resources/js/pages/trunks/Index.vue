<!-- torsade/resources/js/pages/trunks/Index.vue -->
<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import NativeSelect from '@/components/NativeSelect.vue';
import StatusBadge from '@/components/network/StatusBadge.vue';
import TrunkDialog from '@/components/network/TrunkDialog.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { trans } from '@/lib/i18n';
import { formatCount } from '@/lib/numbers';
import { show as showPanel } from '@/routes/patch-panels';
import { index, show } from '@/routes/trunks';
import type {
    MediumOption,
    Option,
    PanelGroup,
    SiteOption,
    Trunk,
    TrunkFilters,
} from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: trans('Trunks'),
                href: index(),
            },
        ],
    },
});

// Every trunk, with its type of cable, the two panels it joins and how many
// links it has.
const props = defineProps<{
    trunks: Trunk[];
    // How many trunks there are, whatever the filters.
    total: number;
    filters: TrunkFilters;
    sites: SiteOption[];
    trunkMedia: MediumOption[];
    trunkStatuses: Option[];
    // The panels of the site chosen in the window of a new trunk.
    trunkPanels?: PanelGroup[];
}>();

const page = usePage();

// Only decides which buttons are shown: the server checks every action.
const canEdit = computed<boolean>(() => page.props.auth.can.editNetwork);

const filters = reactive<TrunkFilters>({ ...props.filters });

// Filtering is a plain GET request: the address of the page keeps the
// filters, so that a filtered list can be bookmarked or shared.
const applyFilters = (): void => {
    const query: Record<string, string> = {};

    if (filters.site !== '') {
        query.site = filters.site;
    }

    if (filters.status !== '') {
        query.status = filters.status;
    }

    router.get(index().url, query, { preserveState: true, replace: true });
};

const creating = ref<boolean>(false);
</script>

<template>
    <Head :title="$t('Trunks')" />

    <div class="flex flex-col gap-7">
        <div class="flex flex-wrap items-end justify-between gap-5">
            <Heading
                :title="$t('Trunks')"
                :description="
                    $t(
                        'The cables laid once between two patch panels of one site, from a building, a room or a rack to another, and the links that join their ports one for one.',
                    )
                "
            />
            <Button
                v-if="canEdit"
                type="button"
                data-test="create-trunk"
                @click="creating = true"
            >
                {{ $t('Lay a trunk') }}
            </Button>
        </div>

        <p
            v-if="total === 0"
            class="rounded-lg border border-dashed p-8 text-center text-muted-foreground"
            data-test="no-trunk-notice"
        >
            {{
                $t(
                    'No trunk yet. A trunk joins two patch panels of one site: it is laid from here or from the page of a panel.',
                )
            }}
        </p>

        <template v-else>
            <form
                class="flex flex-wrap items-end gap-x-4 gap-y-3"
                data-test="trunk-filters"
                @submit.prevent="applyFilters"
            >
                <div class="grid w-full gap-2 sm:w-56">
                    <Label for="filter-site">{{ $t('Site') }}</Label>
                    <NativeSelect
                        id="filter-site"
                        v-model="filters.site"
                        name="site"
                        class="h-9.5"
                        @change="applyFilters"
                    >
                        <option value="">{{ $t('All sites') }}</option>
                        <option
                            v-for="site in sites"
                            :key="site.id"
                            :value="String(site.id)"
                        >
                            {{ site.name }}
                        </option>
                    </NativeSelect>
                </div>

                <div class="grid w-full gap-2 sm:w-48">
                    <Label for="filter-status">{{ $t('Status') }}</Label>
                    <NativeSelect
                        id="filter-status"
                        v-model="filters.status"
                        name="status"
                        class="h-9.5"
                        @change="applyFilters"
                    >
                        <option value="">{{ $t('All statuses') }}</option>
                        <option
                            v-for="status in trunkStatuses"
                            :key="status.value"
                            :value="status.value"
                        >
                            {{ status.label }}
                        </option>
                    </NativeSelect>
                </div>
            </form>

            <p
                class="text-sm text-muted-foreground"
                role="status"
                data-test="trunks-count"
            >
                {{
                    trunks.length === total
                        ? $tc(':count trunk|:count trunks', total)
                        : $tc(
                              ':shown trunk out of :total|:shown trunks out of :total',
                              trunks.length,
                              {
                                  shown: formatCount(trunks.length),
                                  total: formatCount(total),
                              },
                          )
                }}
            </p>

            <p
                v-if="trunks.length === 0"
                class="rounded-lg border border-dashed p-4 text-muted-foreground"
            >
                {{ $t('No trunk matches these filters.') }}
            </p>

            <div v-else class="table-frame">
                <table class="table-dense" :aria-label="$t('Trunks')">
                    <thead>
                        <tr>
                            <th scope="col">{{ $t('Name') }}</th>
                            <th scope="col">{{ $t('Site') }}</th>
                            <th scope="col">{{ $t('Type of cable') }}</th>
                            <th scope="col">{{ $t('First panel') }}</th>
                            <th scope="col">{{ $t('Second panel') }}</th>
                            <th scope="col" class="text-right">
                                {{ $t('Links (of a trunk)') }}
                            </th>
                            <th scope="col">{{ $t('Status') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="trunk in trunks"
                            :key="trunk.id"
                            data-test="trunk-row"
                            :data-trunk="trunk.name"
                        >
                            <th
                                scope="row"
                                class="font-medium whitespace-nowrap"
                            >
                                <Link
                                    :href="show(trunk.id)"
                                    class="link font-mono text-sm"
                                    >{{ trunk.name }}</Link
                                >
                            </th>
                            <td>{{ trunk.site.name }}</td>
                            <td class="whitespace-nowrap">
                                {{ trunk.medium_label }}
                            </td>
                            <td
                                v-for="panel in trunk.panels"
                                :key="panel.id"
                                class="min-w-44"
                            >
                                <Link
                                    :href="showPanel(panel.id)"
                                    class="link font-mono text-sm"
                                    >{{ panel.name }}</Link
                                >
                                <div class="text-note text-muted-foreground">
                                    {{ panel.place }}
                                </div>
                            </td>
                            <td class="text-right">
                                {{ formatCount(trunk.links_count) }}
                            </td>
                            <td>
                                <StatusBadge
                                    :status="trunk.status"
                                    :label="trunk.status_label"
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </template>
    </div>

    <TrunkDialog
        :open="creating"
        :trunk="null"
        :sites="sites"
        :media="trunkMedia"
        :statuses="trunkStatuses"
        :panels="trunkPanels"
        @close="creating = false"
    />
</template>
