<?php

namespace App\Http\Requests\OpenPlay;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Changing the matching rules every paddle-stacking session follows.
 */
class UpdateOpenPlayMatchingRequest extends FormRequest
{
    /** Minutes, as offered in the Skill matching card. 0: no limit. */
    public const MAX_WAIT_CHOICES = [0, 10, 15, 20, 30, 45];

    public function authorize(): bool
    {
        return $this->user()->can('configureMatching', $this->route('open_play'));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'mix_advanced_intermediate' => ['required', 'boolean'],
            'mix_intermediate_beginner' => ['required', 'boolean'],
            'prioritize_same_level' => ['required', 'boolean'],
            'max_team_gap' => ['required', 'integer', 'min:0', 'max:1'],
            'auto_assign' => ['required', 'boolean'],
            'allow_manual_assignment' => ['required', 'boolean'],
            'allow_override' => ['required', 'boolean'],
            'fewest_games_first' => ['required', 'boolean'],
            'allow_back_to_back' => ['required', 'boolean'],
            'average_latecomers' => ['required', 'boolean'],
            'mix_all_levels' => ['required', 'boolean'],
            'winners_play_winners' => ['required', 'boolean'],
            'max_wait_minutes' => ['required', 'integer', Rule::in(self::MAX_WAIT_CHOICES)],
            'mix_up_players' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, bool|int>
     */
    public function settings(): array
    {
        $validated = $this->validated();

        return [
            ...array_map(fn ($value): bool => (bool) $value, $validated),
            'max_team_gap' => (int) $validated['max_team_gap'],
            'max_wait_minutes' => (int) $validated['max_wait_minutes'],
        ];
    }
}
