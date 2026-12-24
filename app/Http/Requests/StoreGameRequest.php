<?php

namespace App\Http\Requests;

use App\Domain\Game\Enums\GameMode;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreGameRequest extends FormRequest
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
            'mode' => ['required', 'string', Rule::in([GameMode::Single->value, GameMode::Ai->value, GameMode::Pvp->value])],
        ];
    }

    /**
     * Get the validated game mode enum.
     */
    public function gameMode(): GameMode
    {
        return GameMode::from($this->string('mode')->toString());
    }
}
