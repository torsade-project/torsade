<!-- torsade/resources/js/components/network/MediumFields.vue -->
<script setup lang="ts">
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import NativeSelect from '@/components/NativeSelect.vue';
import { Label } from '@/components/ui/label';
import type { MediumOption, Option } from '@/types';

// What carries a link or a trunk, and its grade: the category of a copper
// cable, the class of a fibre. Only the grades of the medium chosen are
// offered, and a medium that has none hides the field. Choosing another
// medium empties a grade that no longer goes with it.
const props = defineProps<{
    // What the identifiers of the two fields start with.
    id: string;
    media: MediumOption[];
    errors: { medium?: string; grade?: string };
    // Whether a medium must be chosen: that of a link may not be known.
    required?: boolean;
    // How the first field is named, when it is not the medium of a link.
    label?: string;
}>();

const medium = defineModel<string>('medium', { required: true });
const grade = defineModel<string>('grade', { required: true });

const gradesOf = (value: string): Option[] =>
    props.media.find((option) => option.value === value)?.grades ?? [];

const grades = computed<Option[]>(() => gradesOf(medium.value));

// The medium chosen is read from what is given: the model still holds the
// former one until the window has been drawn again.
const choose = (value: string | number | null | undefined): void => {
    const chosen = typeof value === 'string' ? value : '';

    medium.value = chosen;

    if (!gradesOf(chosen).some((option) => option.value === grade.value)) {
        grade.value = '';
    }
};
</script>

<template>
    <div class="grid content-start gap-2">
        <Label :for="`${id}-medium`">{{ label ?? $t('Medium') }}</Label>
        <NativeSelect
            :id="`${id}-medium`"
            :model-value="medium"
            name="medium"
            :required="required"
            :aria-invalid="errors.medium ? 'true' : undefined"
            @update:model-value="choose"
        >
            <option v-if="required" value="" disabled>
                {{ $t('Choose a type of cable') }}
            </option>
            <option v-else value="">{{ $t('Not specified') }}</option>
            <option
                v-for="option in media"
                :key="option.value"
                :value="option.value"
            >
                {{ option.label }}
            </option>
        </NativeSelect>
        <InputError :message="errors.medium" />
    </div>
    <div v-if="grades.length > 0" class="grid content-start gap-2">
        <Label :for="`${id}-grade`">{{ $t('Grade') }}</Label>
        <NativeSelect
            :id="`${id}-grade`"
            v-model="grade"
            name="grade"
            :aria-invalid="errors.grade ? 'true' : undefined"
        >
            <option value="">{{ $t('Not specified') }}</option>
            <option
                v-for="option in grades"
                :key="option.value"
                :value="option.value"
            >
                {{ option.label }}
            </option>
        </NativeSelect>
        <InputError :message="errors.grade" />
    </div>
</template>
