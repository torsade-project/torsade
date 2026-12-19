<?php

// torsade/app/Http/Requests/Network/TrunkLinksRequest.php

namespace App\Http\Requests\Network;

use App\Models\PatchPanel;
use App\Models\Trunk;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Consecutive ports of the first panel of a trunk joined to as many
 * consecutive ports of the second: the first port on each side, and how
 * many.
 */
class TrunkLinksRequest extends FormRequest
{
    public function authorize(): bool
    {
        $trunk = $this->route('trunk');

        return $trunk instanceof Trunk && (bool) $this->user()?->can('update', $trunk);
    }

    /**
     * The shape of the series only. That each panel has that many ports,
     * all free at their back, depends on stored data:
     * App\Services\Network\Trunks enforces it, for all the links or for
     * none.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'first_port_a' => ['required', 'integer', 'min:1', 'max:'.PatchPanel::MAX_PORTS],
            'first_port_b' => ['required', 'integer', 'min:1', 'max:'.PatchPanel::MAX_PORTS],
            'quantity' => ['required', 'integer', 'min:1', 'max:'.PatchPanel::MAX_PORTS],
        ];
    }

    public function firstPortA(): int
    {
        return (int) $this->validated('first_port_a');
    }

    public function firstPortB(): int
    {
        return (int) $this->validated('first_port_b');
    }

    public function quantity(): int
    {
        return (int) $this->validated('quantity');
    }
}
