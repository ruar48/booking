<?php

namespace App\Http\Requests\OpenPlay;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Staff entering or correcting the result of a finished game.
 */
class PaddleResultRequest extends FormRequest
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
            'team2_score' => ['required', 'integer', 'min:0', 'max:99', 'different:team1_score'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'team2_score.different' => __('A finished game needs a winner — the scores can\'t be tied.'),
        ];
    }
}
