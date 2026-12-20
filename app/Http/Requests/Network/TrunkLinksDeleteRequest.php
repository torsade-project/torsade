<?php

// torsade/app/Http/Requests/Network/TrunkLinksDeleteRequest.php

namespace App\Http\Requests\Network;

use App\Models\PatchPanel;
use App\Models\Trunk;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Links of a trunk taken away at once: those ticked.
 */
class TrunkLinksDeleteRequest extends FormRequest
{
    public function authorize(): bool
    {
        $trunk = $this->route('trunk');

        return $trunk instanceof Trunk && (bool) $this->user()?->can('update', $trunk);
    }

    /**
     * That they are links of the trunk depends on stored data:
     * App\Services\Network\Trunks enforces it.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'link_ids' => ['required', 'array', 'min:1', 'max:'.PatchPanel::MAX_PORTS],
            'link_ids.*' => ['integer', 'distinct'],
        ];
    }

    /**
     * @return list<int>
     */
    public function linkIds(): array
    {
        return array_values(array_map(intval(...), (array) $this->validated('link_ids')));
    }
}
