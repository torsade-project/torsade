<?php

// torsade/app/Http/Requests/Network/PanelCordRequest.php

namespace App\Http\Requests\Network;

use App\Models\PanelCord;
use App\Models\PatchPanel;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Ports of a panel joined to as many ports of a panel: the ports of the
 * first one, the panel in front, the number of the first of its ports, and
 * what the cords are.
 */
class PanelCordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('create', PanelCord::class);
    }

    /**
     * The shape of the request only. That the ports follow one another and
     * have no cord, and that the panel in front is of the same site, not
     * retired, with enough ports from the first one, depend on stored data:
     * App\Services\Network\PanelCords enforces them.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'panel_port_ids' => ['required', 'array', 'min:1', 'max:'.PatchPanel::MAX_PORTS],
            'panel_port_ids.*' => ['integer', 'distinct'],
            'opposite_panel_id' => ['required', 'integer'],
            // The port of the panel in front the first port goes to: the
            // others follow it.
            'first_port' => ['required', 'integer', 'min:1', 'max:'.PatchPanel::MAX_PORTS],
            ...PanelCordUpdateRequest::cordRules(),
        ];
    }

    /**
     * @return list<int>
     */
    public function panelPortIds(): array
    {
        return array_values(array_map(intval(...), (array) $this->validated('panel_port_ids')));
    }

    public function oppositePanelId(): int
    {
        return (int) $this->validated('opposite_panel_id');
    }

    public function firstPort(): int
    {
        return (int) $this->validated('first_port');
    }

    /**
     * @return array{color: string|null, description: string|null}
     */
    public function cordData(): array
    {
        return [
            'color' => $this->validated('color'),
            'description' => $this->validated('description'),
        ];
    }
}
