<?php

namespace App\Http\Requests\OpenPlay;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Staff locking two waiting players in as partners. Whether they may be is up
 * to OpenPlayStackService, which checks it under the session lock.
 */
class LockPartnersRequest extends FormRequest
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
            'partner_entry_id' => [
                'required',
                'integer',
                Rule::exists('open_play_stack_entries', 'id')
                    ->where('open_play_session_id', $this->route('open_play')->id),
            ],
        ];
    }
}
