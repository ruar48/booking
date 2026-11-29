<?php

namespace App\Enums;

/**
 * The open play skill groups. Players register with an experience level on
 * their profile; this is the same thing as open play groups it.
 */
enum SkillLevel: string
{
    case Beginner = 'beginner';
    case Intermediate = 'intermediate';
    case Advanced = 'advanced';

    /**
     * The group a profile's experience level plays in. "Professional" is a
     * profile level of its own, but plays with the Advanced group.
     */
    public static function fromExperience(?string $experienceLevel): self
    {
        return match ($experienceLevel) {
            'professional' => self::Advanced,
            default => self::tryFrom((string) $experienceLevel) ?? self::Beginner,
        };
    }

    /** Position on the ladder; adjacent levels differ by one. */
    public function rank(): int
    {
        return match ($this) {
            self::Beginner => 0,
            self::Intermediate => 1,
            self::Advanced => 2,
        };
    }

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
