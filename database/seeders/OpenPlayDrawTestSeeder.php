<?php

namespace Database\Seeders;

use App\Support\OpenPlayMatchingSettings;
use Illuminate\Database\Seeder;

/**
 * The live test session (see OpenPlayLiveSessionSeeder), played with players
 * mixed up — each game drawn from the first six in line, whoever misses the
 * draw playing next — then left for staff to run by hand. For trying the
 * draw on a test site; never run it on the real one.
 *
 *     php artisan db:seed --class=OpenPlayDrawTestSeeder
 *
 * Winners play winners is turned off, so every game is a draw. The matching
 * rules are venue-wide, so this leaves them changed: put them back in the
 * manage page's Skill matching card.
 */
class OpenPlayDrawTestSeeder extends Seeder
{
    public function run(): void
    {
        // The evening is played through the real queue, so groups must be called.
        OpenPlayMatchingSettings::save([
            'mix_up_players' => true,
            'mix_all_levels' => true,
            'winners_play_winners' => false,
            'max_wait_minutes' => 20,
            'allow_manual_assignment' => true,
            'auto_assign' => true,
        ]);

        $this->call(OpenPlayLiveSessionSeeder::class);

        // From here staff call each court, and can watch who the draw leaves out.
        OpenPlayMatchingSettings::save(['auto_assign' => false]);

        $this->command?->newLine();
        $this->command?->info('Matching rules now: mix up players ON, mix all levels ON, winners play winners OFF,');
        $this->command?->info('longest wait 20 minutes, call groups automatically OFF.');
        $this->command?->line('To try it: enter a score and press "Game done" on a court. Its free-court builder shows');
        $this->command?->line('four drawn from the first six in the stack; press "Call to court". The two left out get');
        $this->command?->line('"Missed the draw · plays next" and must be in the next game. Finished players rejoin');
        $this->command?->line('the stack as winner, loser, other winner, other loser.');
    }
}
