<?php

// torsade/app/Http/Requests/Network/FaceplateRequest.php

namespace App\Http\Requests\Network;

use App\Enums\FaceplateNumbering;
use App\Models\FaceplateBlock;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The faceplate of a member as its window shows it: every block, by the port
 * it starts at, with its rows and their numbering; and the version of the
 * faceplate the window was opened on.
 */
class FaceplateRequest extends FormRequest
{
    /**
     * How many blocks a faceplate takes at most: more than the ports of the
     * largest box.
     */
    public const int MAX_BLOCKS = 1024;

    public function authorize(): bool
    {
        return (bool) $this->user()?->can('update', FaceplateBlock::class);
    }

    /**
     * That each port is one of the member, and that no block goes over two
     * connectors, is checked by App\Services\Network\Faceplates, on the
     * ports it holds while it writes.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'version' => ['required', 'string', 'max:64'],
            'blocks' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_BLOCKS],
            'blocks.*' => ['array:first_port_id,row_count,numbering'],
            'blocks.*.first_port_id' => ['required', 'integer', 'min:1', 'distinct'],
            'blocks.*.row_count' => ['required', 'integer', 'in:1,2'],
            'blocks.*.numbering' => ['required', Rule::enum(FaceplateNumbering::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'version.*' => __('The faceplate could not be read: open the window again.'),
            'blocks.max' => __('Too many blocks are given at once.'),
            'blocks.*' => __('The faceplate could not be read: open the window again.'),
            'blocks.*.array' => __('The faceplate could not be read: open the window again.'),
            'blocks.*.first_port_id.distinct' => __('Two blocks start at this port.'),
            'blocks.*.first_port_id.*' => __('A block starts at a port of the member.'),
            'blocks.*.row_count.*' => __('A block has one or two rows.'),
            'blocks.*.numbering.*' => __('The rows of a block are numbered by columns or by rows.'),
        ];
    }

    public function version(): string
    {
        return (string) $this->validated('version');
    }

    /**
     * Every block, in the order it was given.
     *
     * @return list<array{first_port_id: int, row_count: int, numbering: FaceplateNumbering}>
     */
    public function blocks(): array
    {
        /** @var list<array{first_port_id: int|string, row_count: int|string, numbering: string}> $validated */
        $validated = $this->validated('blocks');

        return array_map(fn (array $block): array => [
            'first_port_id' => (int) $block['first_port_id'],
            'row_count' => (int) $block['row_count'],
            'numbering' => FaceplateNumbering::from($block['numbering']),
        ], $validated);
    }
}
