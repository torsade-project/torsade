<?php

// torsade/app/Http/Requests/Network/TrunkRequest.php

namespace App\Http\Requests\Network;

use App\Enums\CableGrade;
use App\Enums\LinkMedium;
use App\Enums\Status;
use App\Models\Trunk;
use App\Rules\GradeOfMedium;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TrunkRequest extends FormRequest
{
    public function authorize(): bool
    {
        $trunk = $this->route('trunk');

        return (bool) ($trunk instanceof Trunk
            ? $this->user()?->can('update', $trunk)
            : $this->user()?->can('create', Trunk::class));
    }

    /**
     * The shape of a trunk only. That its two panels exist, are different
     * and of one site, that they no longer change once it has a link, and
     * that its name is free on the site, depend on stored data:
     * App\Services\Network\Trunks enforces them.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // "R-01", as written on the cable.
            'name' => ['required', 'string', 'max:'.Trunk::MAX_NAME_LENGTH],
            'panel_a_id' => ['required', 'integer'],
            'panel_b_id' => ['required', 'integer'],
            // Neither a DAC nor an AOC is laid in a wall.
            'medium' => ['required', Rule::enum(LinkMedium::class)->only(Trunk::MEDIA)],
            'grade' => ['nullable', Rule::enum(CableGrade::class), new GradeOfMedium],
            // How many fibres or pairs: told for information.
            'capacity' => ['nullable', 'integer', 'min:1', 'max:'.Trunk::MAX_CAPACITY],
            'length_m' => ['nullable', 'integer', 'min:1', 'max:'.Trunk::MAX_LENGTH_M],
            'status' => ['required', Rule::enum(Status::class)],
            'description' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * The medium of a trunk is its type of cable, as its window names it.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['medium' => __('type of cable')];
    }

    /**
     * The grade is left out when it is not sent: the trunk then keeps the
     * one it has, as long as its type of cable does not change.
     *
     * @return array{name: string, panel_a_id: int, panel_b_id: int, medium: string, grade?: string|null, capacity: int|null, length_m: int|null, status: string, description: string|null}
     */
    public function trunkData(): array
    {
        return [
            'name' => (string) $this->validated('name'),
            'panel_a_id' => (int) $this->validated('panel_a_id'),
            'panel_b_id' => (int) $this->validated('panel_b_id'),
            'medium' => (string) $this->validated('medium'),
            ...($this->exists('grade') ? ['grade' => $this->validated('grade')] : []),
            'capacity' => $this->validated('capacity') === null ? null : (int) $this->validated('capacity'),
            'length_m' => $this->validated('length_m') === null ? null : (int) $this->validated('length_m'),
            'status' => (string) $this->validated('status'),
            'description' => $this->validated('description'),
        ];
    }
}
