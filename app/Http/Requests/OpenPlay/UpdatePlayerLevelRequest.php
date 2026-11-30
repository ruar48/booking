<?php

namespace App\Http\Requests\OpenPlay;

use App\Enums\SkillLevel;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Enum;

/**
 * Staff correcting the level a player said they play at. Whether the player is
 * in the session is up to OpenPlayStackService.
 */
class UpdatePlayerLevelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('open_play'))
            && $this->user()->can('update', $this->route('player'));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'skill_level' => ['required', new Enum(SkillLevel::class)],
        ];
    }

    public function skillLevel(): SkillLevel
    {
        return $this->enum('skill_level', SkillLevel::class);
    }
}
