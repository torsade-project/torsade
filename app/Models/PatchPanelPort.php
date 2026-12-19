<?php

// torsade/app/Models/PatchPanelPort.php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A port of a patch panel. Its back takes one cable laid once at most: the
 * horizontal cable of a jack, or a link of a trunk. Its front takes one
 * cord at most: a patch cord towards a device, or a cord between panels.
 *
 * @property int $id
 * @property int $patch_panel_id
 * @property int $number
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read PatchPanel $panel
 * @property-read Jack|null $jack
 * @property-read PatchCord|null $cord
 * @property-read TrunkLinkEnd|null $trunkLinkEnd
 * @property-read PanelCordEnd|null $panelCordEnd
 */
#[Fillable(['patch_panel_id', 'number'])]
class PatchPanelPort extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<PatchPanel, $this>
     */
    public function panel(): BelongsTo
    {
        return $this->belongsTo(PatchPanel::class, 'patch_panel_id');
    }

    /**
     * The jack whose horizontal cable ends on the port, if any.
     *
     * @return HasOne<Jack, $this>
     */
    public function jack(): HasOne
    {
        return $this->hasOne(Jack::class);
    }

    /**
     * The patch cord that leaves from the port, if any.
     *
     * @return HasOne<PatchCord, $this>
     */
    public function cord(): HasOne
    {
        return $this->hasOne(PatchCord::class);
    }

    /**
     * The end of a link of a trunk the back of the port is, if any.
     *
     * @return HasOne<TrunkLinkEnd, $this>
     */
    public function trunkLinkEnd(): HasOne
    {
        return $this->hasOne(TrunkLinkEnd::class);
    }

    /**
     * The end of a cord between panels the front of the port is, if any.
     *
     * @return HasOne<PanelCordEnd, $this>
     */
    public function panelCordEnd(): HasOne
    {
        return $this->hasOne(PanelCordEnd::class);
    }

    /**
     * The ports something ends on, at their back or at their front.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function occupied(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->has('jack')->orHas('trunkLinkEnd')->orHas('cord')->orHas('panelCordEnd'));
    }

    /**
     * The ports whose back takes a cable: neither a jack nor a trunk ends
     * there.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function freeAtTheBack(Builder $query): void
    {
        $query->doesntHave('jack')->doesntHave('trunkLinkEnd');
    }

    /**
     * How the port is written: its panel and its number, "PB-A 15". The
     * panel must be loaded.
     */
    public function name(): string
    {
        return $this->panel->name.' '.$this->number;
    }

    /**
     * The port with the room of its panel, for the activity log: two rooms
     * may each have a "PB-A". The panel must be loaded with its room, the
     * floor and the building of the room.
     */
    public function auditName(): string
    {
        return $this->panel->room->path().' › '.$this->name();
    }
}
