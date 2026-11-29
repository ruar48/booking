<?php

namespace App\Http\Requests\OpenPlay;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Staff ending a session. Games still on court are called off only when asked.
 */
class EndOpenPlayBoardRequest extends FormRequest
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
            'call_off' => ['sometimes', 'boolean'],
        ];
    }
}
