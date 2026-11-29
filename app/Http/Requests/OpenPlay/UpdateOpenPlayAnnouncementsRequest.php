<?php

namespace App\Http\Requests\OpenPlay;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Changing the live displays' voice. Only what is sent changes, so switching
 * it off doesn't save someone else's half-made edits.
 */
class UpdateOpenPlayAnnouncementsRequest extends FormRequest
{
    private const SWITCHES = ['enabled', 'full_names', 'say_score', 'say_result', 'say_court_call', 'say_next'];

    private const WHOLE_NUMBERS = ['delay', 'volume', 'repeat'];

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
            ...array_fill_keys(self::SWITCHES, ['sometimes', 'boolean']),
            'delay' => ['sometimes', 'integer', 'min:0', 'max:30'],
            'pause' => ['sometimes', 'numeric', 'min:0', 'max:3'],
            'rate' => ['sometimes', 'numeric', 'min:0.6', 'max:1.4'],
            'volume' => ['sometimes', 'integer', 'min:10', 'max:100'],
            'repeat' => ['sometimes', 'integer', 'min:1', 'max:3'],
        ];
    }

    /**
     * @return array<string, bool|int|float>
     */
    public function settings(): array
    {
        $settings = [];

        foreach ($this->validated() as $key => $value) {
            $settings[$key] = match (true) {
                in_array($key, self::SWITCHES, true) => (bool) $value,
                in_array($key, self::WHOLE_NUMBERS, true) => (int) $value,
                default => (float) $value,
            };
        }

        return $settings;
    }
}
