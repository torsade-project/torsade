<?php

// torsade/app/Models/TrunkLinkEnd.php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One of the two ends of a link of a trunk: the back of a port of a patch
 * panel, which is the end of one link at most.
 *
 * @property int $id
 * @property int $trunk_link_id
 * @property int $patch_panel_port_id
 * @property int $end
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read TrunkLink $link
 * @property-read PatchPanelPort $panelPort
 */
#[Fillable(['trunk_link_id', 'patch_panel_port_id', 'end'])]
class TrunkLinkEnd extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'end' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<TrunkLink, $this>
     */
    public function link(): BelongsTo
    {
        return $this->belongsTo(TrunkLink::class, 'trunk_link_id');
    }

    /**
     * @return BelongsTo<PatchPanelPort, $this>
     */
    public function panelPort(): BelongsTo
    {
        return $this->belongsTo(PatchPanelPort::class, 'patch_panel_port_id');
    }
}
