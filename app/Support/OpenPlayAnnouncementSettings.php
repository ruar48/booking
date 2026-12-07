<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Whether, how and what live displays speak. One set for every device, kept
 * in the settings table.
 */
final class OpenPlayAnnouncementSettings
{
    private const GROUP = 'open_play';

    private const KEY = 'announcements';

    private const DEFAULTS = [
        'enabled' => true,
        // Seconds to wait before speaking, and between sentences.
        'delay' => 0,
        'pause' => 0.3,
        'rate' => 0.95,
        // Percent of the device's own volume.
        'volume' => 100,
        'repeat' => 1,
        // "Sarah M." instead of "Sarah".
        'full_names' => false,
        // Scores are never spoken: results say who beat whom, without numbers.
        'say_result' => true,
        'say_court_call' => true,
        'say_next' => true,
    ];

    /**
     * @return array<string, bool|int|float>
     */
    public static function current(): array
    {
        $saved = Setting::query()
            ->where('group', self::GROUP)
            ->where('key', self::KEY)
            ->value('value');

        return [
            ...self::DEFAULTS,
            ...array_intersect_key(is_array($saved) ? $saved : [], self::DEFAULTS),
        ];
    }

    /**
     * @param  array<string, bool|int|float>  $values  Any of the settings; the rest stay as they are.
     */
    public static function save(array $values): void
    {
        Setting::query()->updateOrCreate(
            ['group' => self::GROUP, 'key' => self::KEY],
            ['value' => [...self::current(), ...array_intersect_key($values, self::DEFAULTS)]],
        );
    }
}
