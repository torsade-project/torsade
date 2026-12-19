<?php

// torsade/app/Models/Trunk.php

namespace App\Models;

use App\Contracts\Auditable;
use App\Enums\CableGrade;
use App\Enums\LinkMedium;
use App\Enums\Status;
use Database\Factories\TrunkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A trunk: a cable laid once between two different patch panels of one
 * site. Its links join each a port of the first panel to a port of the
 * second, at their backs.
 *
 * @property int $id
 * @property int $site_id
 * @property string $name
 * @property int $panel_a_id
 * @property int $panel_b_id
 * @property LinkMedium $medium
 * @property CableGrade|null $grade
 * @property int|null $capacity
 * @property int|null $length_m
 * @property string|null $description
 * @property Status $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Site $site
 * @property-read PatchPanel $panelA
 * @property-read PatchPanel $panelB
 * @property-read Collection<int, TrunkLink> $links
 */
#[Fillable(['name', 'panel_a_id', 'panel_b_id', 'medium', 'grade', 'capacity', 'length_m', 'description', 'status'])]
class Trunk extends Model implements Auditable
{
    /** @use HasFactory<TrunkFactory> */
    use HasFactory;

    /**
     * The longest name a trunk can have.
     */
    public const int MAX_NAME_LENGTH = 64;

    /**
     * The most fibres or pairs a trunk can be given.
     */
    public const int MAX_CAPACITY = 999;

    /**
     * The longest a trunk can be, in metres.
     */
    public const int MAX_LENGTH_M = 99999;

    /**
     * What a trunk can be made of: the media that are laid in a wall.
     */
    public const array MEDIA = [LinkMedium::Copper, LinkMedium::FiberMultimode, LinkMedium::FiberSinglemode];

    /**
     * Defaults of a new model, matching the defaults of the columns.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => Status::Active->value,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'medium' => LinkMedium::class,
            'grade' => CableGrade::class,
            'capacity' => 'integer',
            'length_m' => 'integer',
            'status' => Status::class,
        ];
    }

    /**
     * The site of its two panels.
     *
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * Its first panel: that of the end 1 of its links.
     *
     * @return BelongsTo<PatchPanel, $this>
     */
    public function panelA(): BelongsTo
    {
        return $this->belongsTo(PatchPanel::class, 'panel_a_id');
    }

    /**
     * Its second panel: that of the end 2 of its links.
     *
     * @return BelongsTo<PatchPanel, $this>
     */
    public function panelB(): BelongsTo
    {
        return $this->belongsTo(PatchPanel::class, 'panel_b_id');
    }

    /**
     * @return HasMany<TrunkLink, $this>
     */
    public function links(): HasMany
    {
        return $this->hasMany(TrunkLink::class);
    }

    /**
     * What the trunk is made of, in words: "Multimode fibre OM4".
     */
    public function mediumLabel(): string
    {
        return $this->medium->described($this->grade);
    }

    /**
     * How the activity log names the trunk, kept after it is deleted.
     */
    public function auditLabel(): string
    {
        return $this->name.' ('.$this->site->name.')';
    }

    /**
     * The values the activity log compares before and after a change. The
     * two panels must be loaded with their room, its floor and its
     * building.
     *
     * @return array<string, scalar|null>
     */
    public function auditValues(): array
    {
        return [
            'name' => $this->name,
            'panel_1' => $this->panelA->path(),
            'panel_2' => $this->panelB->path(),
            'cable' => $this->medium->value,
            'grade' => $this->grade?->value,
            'capacity' => $this->capacity,
            'length_m' => $this->length_m,
            'status' => $this->status->value,
            'description' => $this->description,
        ];
    }
}
