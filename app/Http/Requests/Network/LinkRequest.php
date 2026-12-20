<?php

// torsade/app/Http/Requests/Network/LinkRequest.php

namespace App\Http\Requests\Network;

use App\Enums\CableGrade;
use App\Enums\LinkMedium;
use App\Enums\Status;
use App\Models\Link;
use App\Rules\GradeOfMedium;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What a link is, apart from its ends: its medium and the grade of that
 * medium, its status and its description. The ends of a link never change.
 */
class LinkRequest extends FormRequest
{
    public function authorize(): bool
    {
        $link = $this->route('link');

        return $link instanceof Link && (bool) $this->user()?->can('update', $link);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return self::linkRules();
    }

    /**
     * The rules shared with the request that creates links.
     *
     * @return array<string, array<mixed>>
     */
    public static function linkRules(): array
    {
        return [
            // Left out or empty: the medium is not known.
            'medium' => ['nullable', Rule::enum(LinkMedium::class)],
            // A grade of the medium sent with it, never of another one.
            'grade' => ['nullable', Rule::enum(CableGrade::class), new GradeOfMedium],
            'status' => ['required', Rule::enum(Status::class)],
            'description' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * The grade is left out when it is not sent: the link then keeps the
     * one it has, as long as its medium does not change.
     *
     * @return array{medium: string|null, grade?: string|null, status: string, description: string|null}
     */
    public function linkData(): array
    {
        return [
            'medium' => $this->validated('medium'),
            ...($this->exists('grade') ? ['grade' => $this->validated('grade')] : []),
            'status' => (string) $this->validated('status'),
            'description' => $this->validated('description'),
        ];
    }
}
