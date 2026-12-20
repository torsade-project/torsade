<?php

// torsade/app/Models/FaceplateBlock.php

namespace App\Models;

use App\Enums\FaceplateNumbering;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A setting of the faceplate of a member: a block of ports starts at this
 * port, with so many rows, numbered that way. The blocks without a setting
 * are worked out from the ports (App\Support\FaceplateLayout).
 *
 * @property int $id
 * @property int $device_member_id
 * @property int $first_port_id
 * @property int $row_count
 * @property FaceplateNumbering $numbering
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read DeviceMember $member
 * @property-read Port $firstPort
 */
#[Fillable(['device_member_id', 'first_port_id', 'row_count', 'numbering'])]
class FaceplateBlock extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'row_count' => 'integer',
            'numbering' => FaceplateNumbering::class,
        ];
    }

    /**
     * @return BelongsTo<DeviceMember, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(DeviceMember::class, 'device_member_id');
    }

    /**
     * The port the block starts at.
     *
     * @return BelongsTo<Port, $this>
     */
    public function firstPort(): BelongsTo
    {
        return $this->belongsTo(Port::class, 'first_port_id');
    }
}
