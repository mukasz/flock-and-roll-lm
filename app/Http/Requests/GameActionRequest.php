<?php

namespace App\Http\Requests;

use App\Domain\Game\Enums\Animal;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class GameActionRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'skip' => ['sometimes', 'boolean'],
            'give' => ['sometimes', 'array'],
            'give.*' => ['nullable', 'integer', 'min:0'],
            'receive' => ['sometimes', 'array'],
            'receive.*' => ['nullable', 'integer', 'min:0'],
        ];
    }

    /**
     * Configure the validator instance to reject unknown animal keys in trade payloads.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $allowedAnimals = array_column(Animal::cases(), 'value');

            foreach (['give', 'receive'] as $side) {
                $items = $this->input($side);

                if (! is_array($items)) {
                    continue;
                }

                foreach (array_keys($items) as $animalKey) {
                    if (! is_string($animalKey) || ! in_array($animalKey, $allowedAnimals, true)) {
                        $sideLabel = $side === 'give' ? 'oddawanych' : 'otrzymywanych';
                        $validator->errors()->add(
                            "{$side}.{$animalKey}",
                            "Nieznany gatunek zwierzęcia w liście {$sideLabel}."
                        );
                    }
                }
            }
        });
    }

    /**
     * Get Polish validation error messages for game actions.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'skip.boolean' => 'Niepoprawna wartość flagi pominięcia wymiany.',
            'give.array' => 'Lista oddawanych zwierząt musi być tablicą.',
            'give.*.integer' => 'Liczba oddawanych zwierząt musi być liczbą całkowitą.',
            'give.*.min' => 'Liczba oddawanych zwierząt nie może być ujemna.',
            'receive.array' => 'Lista otrzymywanych zwierząt musi być tablicą.',
            'receive.*.integer' => 'Liczba otrzymywanych zwierząt musi być liczbą całkowitą.',
            'receive.*.min' => 'Liczba otrzymywanych zwierząt nie może być ujemna.',
        ];
    }

    /**
     * Build the normalized domain payload for AdvancePhaseAction.
     *
     * @return array<string, mixed>
     */
    public function actionPayload(): array
    {
        $give = $this->normalizeSide('give');
        $receive = $this->normalizeSide('receive');

        if ($this->boolean('skip') && $give === [] && $receive === []) {
            return ['skip' => true];
        }

        if ($give === [] && $receive === [] && ! $this->has('give') && ! $this->has('receive')) {
            return [];
        }

        return [
            'give' => $give,
            'receive' => $receive,
        ];
    }

    /**
     * Cast validated numeric strings to integers and remove empty or zero entries.
     *
     * @return array<string, int>
     */
    private function normalizeSide(string $side): array
    {
        $items = $this->validated($side, []);

        if (! is_array($items)) {
            return [];
        }

        $normalized = [];

        foreach ($items as $animalKey => $quantity) {
            if (! is_string($animalKey) || $quantity === null || $quantity === '') {
                continue;
            }

            if (! is_int($quantity) && ! is_string($quantity)) {
                continue;
            }

            $intQuantity = (int) $quantity;

            if ($intQuantity <= 0) {
                continue;
            }

            $normalized[$animalKey] = $intQuantity;
        }

        return $normalized;
    }
}
