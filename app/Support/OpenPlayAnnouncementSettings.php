<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Whether live displays speak their announcements. One switch for every
 * device, kept in the settings table.
 */
final class OpenPlayAnnouncementSettings
{
    private const GROUP = 'open_play';

    private const KEY = 'announcements';

    public static function enabled(): bool
    {
        $saved = Setting::query()
            ->where('group', self::GROUP)
            ->where('key', self::KEY)
            ->value('value');

        return (bool) ($saved['enabled'] ?? true);
    }

    public static function save(bool $enabled): void
    {
        Setting::query()->updateOrCreate(
            ['group' => self::GROUP, 'key' => self::KEY],
            ['value' => ['enabled' => $enabled]],
        );
    }
}
