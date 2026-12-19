<?php

// torsade/app/Http/Controllers/Network/TrunkController.php

namespace App\Http\Controllers\Network;

use App\Enums\LinkMedium;
use App\Enums\Status;
use App\Http\Controllers\Controller;
use App\Http\Presenters\NetworkPresenter;
use App\Http\Requests\Network\TrunkIndexRequest;
use App\Http\Requests\Network\TrunkLinksDeleteRequest;
use App\Http\Requests\Network\TrunkLinksRequest;
use App\Http\Requests\Network\TrunkRequest;
use App\Models\PatchPanel;
use App\Models\PatchPanelPort;
use App\Models\Site;
use App\Models\Trunk;
use App\Models\TrunkLink;
use App\Services\Network\CabledPaths;
use App\Services\Network\CablingDeviations;
use App\Services\Network\Trunks;
use App\Support\Actor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The trunks between the patch panels of a site: listed, created from the
 * list or from the page of a panel, and read on a page of their own, where
 * their links are added and taken away. Each route of this controller is
 * behind the trunk policy (see routes/network.php).
 */
class TrunkController extends Controller
{
    /**
     * Every trunk, by site then by name, a number read as a number.
     *
     * The number of queries does not depend on the number of trunks.
     */
    public function index(TrunkIndexRequest $request): Response
    {
        $site = $request->site();
        $status = $request->status();

        $trunks = Trunk::query()
            ->with(['site', 'panelA.room.floor.building', 'panelB.room.floor.building'])
            ->withCount('links')
            ->when($site !== null, fn (Builder $query) => $query->where('site_id', $site))
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->get()
            ->sortBy([
                fn (Trunk $a, Trunk $b): int => strnatcasecmp($a->site->name, $b->site->name),
                fn (Trunk $a, Trunk $b): int => strnatcasecmp($a->name, $b->name),
                fn (Trunk $a, Trunk $b): int => $a->id <=> $b->id,
            ])
            ->values();

        return Inertia::render('trunks/Index', [
            'trunks' => $trunks->map(fn (Trunk $trunk): array => NetworkPresenter::trunk($trunk)),
            'total' => Trunk::query()->count(),
            'filters' => [
                'site' => $site === null ? '' : (string) $site,
                'status' => $status ?? '',
            ],
            'sites' => array_values(
                Site::query()->orderBy('name')->get(['id', 'name'])
                    ->map(fn (Site $site): array => ['id' => $site->id, 'name' => $site->name])
                    ->all(),
            ),
            ...self::windowOptions(),
            // The panels of the site chosen in the window of a new trunk,
            // looked for when it chooses one.
            'sitePanels' => Inertia::optional(fn (): array => $request->panelsSite() === null ? [] : self::panelGroups($request->panelsSite())),
        ]);
    }

    /**
     * A trunk: where its two panels are, and its links face to face, each
     * with what is patched at the front of its two ports and the whole path
     * that goes through it.
     *
     * The number of queries does not depend on the number of links.
     */
    public function show(Trunk $trunk, CablingDeviations $cabling, CabledPaths $paths): Response
    {
        $trunk->load(['site', 'panelA.room.floor.building', 'panelB.room.floor.building'])->loadCount('links');

        $links = $trunk->links()
            ->with(['ends.panelPort.cord.port.device', 'ends.panelPort.panelCordEnd.cord.ends.panelPort.panel.room.floor.building'])
            ->get()
            ->each(function (TrunkLink $link) use ($trunk): void {
                $link->portAt(1)->setRelation('panel', $trunk->panelA);
                $link->portAt(2)->setRelation('panel', $trunk->panelB);
            })
            ->sortBy(fn (TrunkLink $link): int => $link->portAt(1)->number)
            ->values();

        // The path that goes through each of its links, and what it tells.
        $map = $paths->of([$trunk->site_id]);

        return Inertia::render('trunks/Show', [
            'trunk' => NetworkPresenter::trunk($trunk),
            'links' => $links->map(fn (TrunkLink $link): array => NetworkPresenter::trunkLink($link, $map->throughTrunkLink($link), $map->ofTrunkLink($link))),
            // How the cable differs from the panels it ends on.
            'deviations' => $cabling->ofTrunk($trunk),
            // The ports of each panel, by number, with what is at their
            // back: what the window "Add links" chooses among.
            'backs' => [self::backs($trunk->panelA), self::backs($trunk->panelB)],
            ...self::windowOptions(),
            // What the window of the trunk chooses among, as long as it has
            // no link: its own panels are there, retired or not.
            'sitePanels' => Inertia::optional(fn (): array => self::panelGroups($trunk->site_id, [$trunk->panel_a_id, $trunk->panel_b_id])),
        ]);
    }

    public function store(TrunkRequest $request, Trunks $trunks): RedirectResponse
    {
        $trunk = $trunks->create($request->trunkData(), Actor::fromRequest($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Trunk created.')]);

        return to_route('trunks.show', $trunk);
    }

    public function update(TrunkRequest $request, Trunk $trunk, Trunks $trunks): RedirectResponse
    {
        $trunks->update($trunk, $request->trunkData(), Actor::fromRequest($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Trunk updated.')]);

        return to_route('trunks.show', $trunk);
    }

    public function destroy(Request $request, Trunk $trunk, Trunks $trunks): RedirectResponse
    {
        $trunks->delete($trunk, Actor::fromRequest($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Trunk deleted.')]);

        return to_route('trunks.index');
    }

    /**
     * Consecutive ports of the two panels joined one for one: all of them,
     * or none.
     */
    public function storeLinks(TrunkLinksRequest $request, Trunk $trunk, Trunks $trunks): RedirectResponse
    {
        $added = $trunks->addLinks($trunk, $request->firstPortA(), $request->firstPortB(), $request->quantity(), Actor::fromRequest($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice(':count link added to the trunk.|:count links added to the trunk.', $added)]);

        return to_route('trunks.show', $trunk);
    }

    /**
     * The links ticked taken away at once.
     */
    public function destroyLinks(TrunkLinksDeleteRequest $request, Trunk $trunk, Trunks $trunks): RedirectResponse
    {
        $removed = $trunks->removeLinks($trunk, $request->linkIds(), Actor::fromRequest($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice(':count link taken away from the trunk.|:count links taken away from the trunk.', $removed)]);

        return to_route('trunks.show', $trunk);
    }

    /**
     * What the window of a trunk chooses among, on every page that opens
     * it: the types of cable with their grades, and the statuses, agreed
     * with a trunk.
     *
     * @return array<string, mixed>
     */
    public static function windowOptions(): array
    {
        return [
            'trunkMedia' => LinkMedium::optionsWithGrades(Trunk::MEDIA),
            'trunkStatuses' => Status::options(feminine: true),
        ];
    }

    /**
     * The patch panels of a site a cable or a cord can end on, those that
     * are not retired, by building (by name), floor (lowest first), room
     * and name. The panels to keep are there whatever their status.
     *
     * @param  list<int>  $keep
     * @return list<array{room: int, place: string, panels: list<array{id: int, name: string, port_count: int, connector_label: string}>}>
     */
    public static function panelGroups(int $siteId, array $keep = []): array
    {
        $panels = PatchPanel::query()
            ->whereHas('room.floor.building', fn (Builder $query) => $query->where('site_id', $siteId))
            ->where(fn (Builder $query) => $query->where('status', '!=', Status::Retired->value)->orWhereKey($keep))
            ->with('room.floor.building')
            ->get()
            ->sort(fn (PatchPanel $a, PatchPanel $b): int => strnatcasecmp($a->room->floor->building->name, $b->room->floor->building->name)
                ?: $a->room->floor->building_id <=> $b->room->floor->building_id
                ?: $a->room->floor->level <=> $b->room->floor->level
                ?: strnatcasecmp($a->room->name, $b->room->name)
                ?: $a->room_id <=> $b->room_id
                ?: strnatcasecmp($a->name, $b->name)
                ?: $a->id <=> $b->id);

        $groups = [];

        foreach ($panels as $panel) {
            $groups[$panel->room_id] ??= ['room' => $panel->room_id, 'place' => $panel->room->path(), 'panels' => []];
            $groups[$panel->room_id]['panels'][] = [
                'id' => $panel->id,
                'name' => $panel->name,
                'port_count' => $panel->port_count,
                'connector_label' => (string) __($panel->connector->label()),
            ];
        }

        return array_values($groups);
    }

    /**
     * The ports of a panel by number, each with what is at its back: the
     * label of a jack, the name of a trunk, or nothing.
     *
     * @return list<array{number: int, cable: string|null}>
     */
    private static function backs(PatchPanel $panel): array
    {
        return array_values($panel->ports()
            ->with(['jack', 'trunkLinkEnd.link.trunk'])
            ->get()
            ->map(fn (PatchPanelPort $port): array => [
                'number' => $port->number,
                'cable' => $port->jack->label ?? $port->trunkLinkEnd?->link->trunk->name,
            ])
            ->all());
    }
}
