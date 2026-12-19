<?php

// torsade/app/Http/Requests/Network/PanelCordUpdateRequest.php

namespace App\Http\Requests\Network;

use App\Models\PanelCord;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * What a cord between panels is, apart from its two ends, which do not
 * change: its colour and its description.
 */
class PanelCordUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('update', PanelCord::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return self::cordRules();
    }

    /**
     * The rules shared with the request that lays cords.
     *
     * @return array<string, array<mixed>>
     */
    public static function cordRules(): array
    {
        return [
            // "Blue": free text.
            'color' => ['nullable', 'string', 'max:'.PanelCord::MAX_COLOR_LENGTH],
            'description' => ['nullable', 'string', 'max:'.PanelCord::MAX_DESCRIPTION_LENGTH],
        ];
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
