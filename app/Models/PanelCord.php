<?php

// torsade/app/Models/PanelCord.php

namespace App\Models;

use App\Contracts\Auditable;
use Database\Factories\PanelCordFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * A cord between panels, from the front of a port of a patch panel to the
 * front of another port, of the same panel or of another one of the site.
 * Its two ends are lines of their own, so that the database keeps the front
 * of a port out of a second cord.
 *
 * @property int $id
 * @property string|null $color
 * @property string|null $description
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, PanelCordEnd> $ends
 */
#[Fillable(['color', 'description'])]
class PanelCord extends Model implements Auditable
{
    /** @use HasFactory<PanelCordFactory> */
    use HasFactory;

    /**
     * The longest colour a cord can be written with.
     */
    public const int MAX_COLOR_LENGTH = 32;

    /**
     * The longest description a cord can have.
     */
    public const int MAX_DESCRIPTION_LENGTH = 255;

    /**
     * Its two ends, the port it was laid from first.
     *
     * @return HasMany<PanelCordEnd, $this>
     */
    public function ends(): HasMany
    {
        return $this->hasMany(PanelCordEnd::class)->orderBy('end');
    }

    /**
     * The port at one of its two ends.
     */
    public function portAt(int $end): PatchPanelPort
    {
        $found = $this->ends->first(fn (PanelCordEnd $one): bool => $one->end === $end);

        if ($found === null) {
            throw new LogicException('A cord between panels has an end 1 and an end 2.');
        }

        return $found->panelPort;
    }

    /**
     * How the activity log names the cord, kept after it is deleted: its
     * two ports, each with the room of its panel.
     */
    public function auditLabel(): string
    {
        return $this->portAt(1)->auditName().' ↔ '.$this->portAt(2)->auditName();
    }

    /**
     * The values the activity log compares before and after a change. The
     * two ends are part of the cord: they are written with it.
     *
     * @return array<string, scalar|null>
     */
    public function auditValues(): array
    {
        return [
            'panel_port_1' => $this->portAt(1)->auditName(),
            'panel_port_2' => $this->portAt(2)->auditName(),
            'color' => $this->color,
            'description' => $this->description,
        ];
    }
}
