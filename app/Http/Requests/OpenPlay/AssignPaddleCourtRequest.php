<?php

namespace App\Http\Requests\OpenPlay;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Staff choosing who plays on a court. Whether the choice is allowed is up to
 * OpenPlayStackService, which checks it under the session lock.
 */
class AssignPaddleCourtRequest extends FormRequest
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
            'entry_ids' => ['required', 'array', 'min:2', 'max:4'],
            'entry_ids.*' => ['integer', 'distinct'],
            'teams' => ['sometimes', 'array', 'max:4'],
            'teams.*' => ['integer', 'in:1,2'],
            'override' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return list<int>
     */
    public function entryIds(): array
    {
        return array_map(intval(...), array_values($this->validated('entry_ids')));
    }

    /**
     * The teams staff chose, by entry id. Players left out go wherever makes
     * the teams fairest.
     *
     * @return array<int, int>
     */
    public function teams(): array
    {
        return array_map(intval(...), $this->validated('teams', []));
    }
}
