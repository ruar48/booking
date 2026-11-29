<?php

namespace App\Http\Requests\OpenPlay;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Staff updating the running score of a game. Ties are fine mid-game.
 */
class PaddleLiveScoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('open_play'));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'team1_score' => ['required', 'integer', 'min:0', 'max:99'],
            'team2_score' => ['required', 'integer', 'min:0', 'max:99'],
        ];
    }
}
