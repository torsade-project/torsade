<?php

// torsade/app/Rules/GradeOfMedium.php

namespace App\Rules;

use App\Enums\CableGrade;
use App\Enums\LinkMedium;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The grade of a cable goes with its medium, sent with it: an OM4 is a
 * multimode fibre, and a medium without grades, or left empty, has none.
 */
final class GradeOfMedium implements DataAwareRule, ValidationRule
{
    /**
     * @var array<string, mixed>
     */
    private array $data = [];

    /**
     * @param  array<string, mixed>  $data
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $grade = is_string($value) ? CableGrade::tryFrom($value) : null;

        // What is not a grade at all is told by the rule of the enum.
        if ($grade === null) {
            return;
        }

        $medium = is_string($this->data['medium'] ?? null) ? LinkMedium::tryFrom($this->data['medium']) : null;

        if ($medium === null || CableGrade::of($medium) === []) {
            $fail(__('This medium has no grade.'));

            return;
        }

        if ($grade->medium() !== $medium) {
            $fail(__('The grade :grade is not one of the medium :medium.', ['grade' => __($grade->label()), 'medium' => __($medium->label())]));
        }
    }
}
