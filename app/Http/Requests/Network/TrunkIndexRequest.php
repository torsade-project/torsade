<?php

// torsade/app/Http/Requests/Network/TrunkIndexRequest.php

namespace App\Http\Requests\Network;

use App\Enums\Status;
use App\Models\Trunk;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class TrunkIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('viewAny', Trunk::class);
    }

    /**
     * The filters of the list of trunks, all optional, and what the window
     * of a new trunk asks for.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'site' => ['nullable', 'integer', Rule::exists('sites', 'id')],
            'status' => ['nullable', Rule::enum(Status::class)],
            // The site whose panels the window of a trunk lists.
            'panels' => ['nullable', 'integer', Rule::exists('sites', 'id')],
        ];
    }

    public function site(): ?int
    {
        return $this->validated('site') === null ? null : (int) $this->validated('site');
    }

    public function status(): ?string
    {
        return $this->validated('status') === null ? null : (string) $this->validated('status');
    }

    public function panelsSite(): ?int
    {
        return $this->validated('panels') === null ? null : (int) $this->validated('panels');
    }
}
