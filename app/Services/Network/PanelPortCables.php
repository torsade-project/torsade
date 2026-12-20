<?php

// torsade/app/Services/Network/PanelPortCables.php

namespace App\Services\Network;

use App\Models\Jack;
use App\Models\PanelCordEnd;
use App\Models\PatchCord;
use App\Models\PatchPanelPort;
use App\Models\TrunkLinkEnd;
use Illuminate\Database\Eloquent\Collection;

/**
 * What is at the back and at the front of ports of patch panels, as it is
 * stored now, whatever the transaction saw first.
 *
 * The back of a port takes one cable laid once, the horizontal cable of a
 * jack or a link of a trunk; its front takes one cord, a patch cord towards
 * a device or a cord between panels. The database keeps a port out of a
 * second cable of the same kind; between two kinds, the services that lay
 * them do, by looking here. To be called in the
 * transaction that writes, once the rows of the ports are locked: what is
 * found stays as it is until its end, and nothing can be laid meanwhile.
 */
final class PanelPortCables
{
    /**
     * The jack each port has at its back, by the identifier of the port.
     *
     * @param  Collection<int, PatchPanelPort>  $ports
     * @return array<int, Jack>
     */
    public function jacks(Collection $ports): array
    {
        return Jack::query()
            ->whereIn('patch_panel_port_id', $ports->modelKeys())
            ->lockForUpdate()
            ->get()
            ->keyBy('patch_panel_port_id')
            ->all();
    }

    /**
     * The name of the trunk each port has a link of at its back, by the
     * identifier of the port.
     *
     * @param  Collection<int, PatchPanelPort>  $ports
     * @return array<int, string>
     */
    public function trunks(Collection $ports): array
    {
        return TrunkLinkEnd::query()
            ->whereIn('patch_panel_port_id', $ports->modelKeys())
            ->with('link.trunk')
            ->lockForUpdate()
            ->get()
            ->mapWithKeys(fn (TrunkLinkEnd $end): array => [$end->patch_panel_port_id => $end->link->trunk->name])
            ->all();
    }

    /**
     * What each port is patched to at its front, in words, by the
     * identifier of the port: "sw-etage-1 1/0/24", or "PB-C 7".
     *
     * @param  Collection<int, PatchPanelPort>  $ports
     * @return array<int, string>
     */
    public function fronts(Collection $ports): array
    {
        return $this->cords($ports) + $this->panelCords($ports);
    }

    /**
     * The port of a device each port is patched to, by the identifier of
     * the port: "sw-etage-1 1/0/24".
     *
     * @param  Collection<int, PatchPanelPort>  $ports
     * @return array<int, string>
     */
    public function cords(Collection $ports): array
    {
        return PatchCord::query()
            ->whereIn('patch_panel_port_id', $ports->modelKeys())
            ->with('port.device')
            ->lockForUpdate()
            ->get()
            ->mapWithKeys(fn (PatchCord $cord): array => [$cord->patch_panel_port_id => $cord->port->device->name.' '.$cord->port->name])
            ->all();
    }

    /**
     * The port of a panel each port is joined to by a cord between panels,
     * by the identifier of the port: "PB-C 7".
     *
     * @param  Collection<int, PatchPanelPort>  $ports
     * @return array<int, string>
     */
    public function panelCords(Collection $ports): array
    {
        return PanelCordEnd::query()
            ->whereIn('patch_panel_port_id', $ports->modelKeys())
            ->with('cord.ends.panelPort.panel')
            ->lockForUpdate()
            ->get()
            ->mapWithKeys(fn (PanelCordEnd $end): array => [$end->patch_panel_port_id => $end->cord->portAt($end->end === 1 ? 2 : 1)->name()])
            ->all();
    }
}
