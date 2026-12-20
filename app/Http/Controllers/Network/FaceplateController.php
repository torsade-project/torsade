<?php

// torsade/app/Http/Controllers/Network/FaceplateController.php

namespace App\Http\Controllers\Network;

use App\Http\Controllers\Controller;
use App\Http\Requests\Network\FaceplateRequest;
use App\Models\DeviceMember;
use App\Services\Network\Faceplates;
use App\Support\Actor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * How the faceplate of a member of a device is arranged: saved all at once,
 * or given back to what its ports tell. The faceplates are read on the page
 * of the device, where the answer goes back.
 */
class FaceplateController extends Controller
{
    public function update(FaceplateRequest $request, DeviceMember $deviceMember, Faceplates $faceplates): RedirectResponse
    {
        $faceplates->arrange($deviceMember, $request->blocks(), $request->version(), Actor::fromRequest($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Faceplate saved.')]);

        return to_route('devices.show', $deviceMember->device_id);
    }

    public function destroy(Request $request, DeviceMember $deviceMember, Faceplates $faceplates): RedirectResponse
    {
        $faceplates->reset($deviceMember, Actor::fromRequest($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('The faceplate is worked out from the ports again.')]);

        return to_route('devices.show', $deviceMember->device_id);
    }
}
