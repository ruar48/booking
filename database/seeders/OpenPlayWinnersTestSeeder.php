<?php

namespace Database\Seeders;

use App\Support\OpenPlayMatchingSettings;
use Illuminate\Database\Seeder;

/**
 * The live test session (see OpenPlayLiveSessionSeeder), played with every
 * level mixing and winners playing winners, then left for staff to run by
 * hand: both courts in play, a mixed line, past winners' games in the log.
 * For trying the new rules and the drag-and-drop next game on a test site —
 * never run it on the real one.
 *
 *     php artisan db:seed --class=OpenPlayWinnersTestSeeder
 *
 * The matching rules are venue-wide, so this leaves them changed: put them
 * back in the manage page's Skill matching card.
 */
class OpenPlayWinnersTestSeeder extends Seeder
{
    public function run(): void
    {
        // The evening is played through the real queue, so groups must be called.
        OpenPlayMatchingSettings::save([
            'mix_all_levels' => true,
            'winners_play_winners' => true,
            'allow_manual_assignment' => true,
            'auto_assign' => true,
        ]);

        $this->call(OpenPlayLiveSessionSeeder::class);

        // From here staff call each free court, from the drag-and-drop builder.
        OpenPlayMatchingSettings::save(['auto_assign' => false]);

        $this->command?->newLine();
        $this->command?->info('Matching rules now: mix all levels ON, winners play winners ON, call groups automatically OFF.');
        $this->command?->line('To try it: enter a score and press "Game done" on one court — its winners wait with a');
        $this->command?->line('"Winner" badge. Finish the other court with a score: its free-court builder then');
        $this->command?->line('suggests winners vs winners. Drag players between the teams and the stack, Shuffle,');
        $this->command?->line('and "Call to court".');
    }
}
