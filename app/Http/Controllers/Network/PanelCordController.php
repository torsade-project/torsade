<?php

// torsade/app/Http/Controllers/Network/PanelCordController.php

namespace App\Http\Controllers\Network;

use App\Http\Controllers\Controller;
use App\Http\Requests\Network\PanelCordRequest;
use App\Http\Requests\Network\PanelCordUpdateRequest;
use App\Models\PatchPanel;
use App\Services\Network\PanelCords;
use App\Support\Actor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * The cords between panels, laid, changed and taken away from the page of a
 * panel; several are taken away at once with the patch cords of the same
 * ports (see PatchCordController::destroyMany()). Each route of this
 * controller is behind the panel cord policy (see routes/network.php).
 */
class PanelCordController extends Controller
{
    /**
     * Ports of a panel joined to as many ports of a panel: all of them, or
     * none.
     */
    public function store(PanelCordRequest $request, PatchPanel $patchPanel, PanelCords $cords): RedirectResponse
    {
        $created = $cords->create(
            $patchPanel,
            $request->panelPortIds(),
            $request->oppositePanelId(),
            $request->firstPort(),
            $request->cordData(),
            Actor::fromRequest($request),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice(':count port patched.|:count ports patched.', $created)]);

        return to_route('patch-panels.show', $patchPanel);
    }

    /**
     * The colour and the description of a cord. The cord is taken by its
     * identifier, not looked for before the service: one taken away in the
     * meantime is told in words.
     */
    public function update(PanelCordUpdateRequest $request, int $panelCord, PanelCords $cords): RedirectResponse
    {
        $cords->update($panelCord, $request->cordData(), Actor::fromRequest($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Cord updated.')]);

        return back();
    }

    /**
     * Taken by its identifier too, a cord taken away in the meantime
     * leaving nothing to do.
     */
    public function destroy(Request $request, int $panelCord, PanelCords $cords): RedirectResponse
    {
        $cords->delete($panelCord, Actor::fromRequest($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Port unpatched.')]);

        return back();
    }
}
