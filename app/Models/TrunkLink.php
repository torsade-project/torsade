<?php

// torsade/app/Models/TrunkLink.php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A link of a trunk: a port of its first panel joined to a port of its
 * second one. Its two ends are lines of their own, so that the database
 * keeps the back of a port out of a second link.
 *
 * @property int $id
 * @property int $trunk_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Trunk $trunk
 * @property-read Collection<int, TrunkLinkEnd> $ends
 */
#[Fillable(['trunk_id'])]
class TrunkLink extends Model
{
    /**
     * @return BelongsTo<Trunk, $this>
     */
    public function trunk(): BelongsTo
    {
        return $this->belongsTo(Trunk::class);
    }

    /**
     * Its two ends, the one on the first panel first.
     *
     * @return HasMany<TrunkLinkEnd, $this>
     */
    public function ends(): HasMany
    {
        return $this->hasMany(TrunkLinkEnd::class)->orderBy('end');
    }

    /**
     * The port at one of its two ends.
     */
    public function portAt(int $end): PatchPanelPort
    {
        $found = $this->ends->first(fn (TrunkLinkEnd $one): bool => $one->end === $end);

        if ($found === null) {
            throw new LogicException('A link of a trunk has an end 1 and an end 2.');
        }

        return $found->panelPort;
    }
}
