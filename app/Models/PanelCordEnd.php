<?php

// torsade/app/Models/PanelCordEnd.php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One of the two ends of a cord between panels: the front of a port of a
 * patch panel, which is the end of one cord at most.
 *
 * @property int $id
 * @property int $panel_cord_id
 * @property int $patch_panel_port_id
 * @property int $end
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read PanelCord $cord
 * @property-read PatchPanelPort $panelPort
 */
#[Fillable(['panel_cord_id', 'patch_panel_port_id', 'end'])]
class PanelCordEnd extends Model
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
     * @return BelongsTo<PanelCord, $this>
     */
    public function cord(): BelongsTo
    {
        return $this->belongsTo(PanelCord::class, 'panel_cord_id');
    }

    /**
     * @return BelongsTo<PatchPanelPort, $this>
     */
    public function panelPort(): BelongsTo
    {
        return $this->belongsTo(PatchPanelPort::class, 'patch_panel_port_id');
    }
}
