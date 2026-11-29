<?php

namespace App\Http\Requests\OpenPlay;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Staff ending the game on a court. The score is optional, but a score that
 * is given is final, so it needs a winner.
 */
class FinishPaddleGameRequest extends FormRequest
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
            'team1_score' => ['nullable', 'required_with:team2_score', 'integer', 'min:0', 'max:99'],
            'team2_score' => ['nullable', 'required_with:team1_score', 'integer', 'min:0', 'max:99', 'different:team1_score'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'team1_score.required_with' => __('Enter both scores, or neither.'),
            'team2_score.required_with' => __('Enter both scores, or neither.'),
            'team2_score.different' => __('A finished game needs a winner — the scores can\'t be tied.'),
        ];
    }

    public function team1Score(): ?int
    {
        return $this->filled('team1_score') ? $this->integer('team1_score') : null;
    }

    public function team2Score(): ?int
    {
        return $this->filled('team2_score') ? $this->integer('team2_score') : null;
    }
}
