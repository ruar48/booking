<?php

namespace Database\Seeders;

use App\Enums\OpenPlayBoardStatus;
use App\Enums\OpenPlayFormat;
use App\Enums\OpenPlayStackStatus;
use App\Enums\PaymentStatus;
use App\Enums\ResourceStatus;
use App\Enums\Role as RoleEnum;
use App\Enums\SkillLevel;
use App\Enums\Sport;
use App\Enums\TeamSize;
use App\Models\OpenPlayRegistration;
use App\Models\OpenPlaySession;
use App\Models\Player;
use App\Models\Resource;
use App\Models\User;
use App\Services\OpenPlayStackService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * A paddle-stacking session running right now, part-way through the evening:
 * games on court, a mixed-level line, finished games and a leaderboard. For
 * trying the live display and the manage page on a test site — never run it
 * on the real one.
 *
 *     php artisan db:seed --class=OpenPlayLiveSessionSeeder
 *
 * Run it again to start the evening over: it replaces the session it made
 * before and reuses the same players. Not part of DatabaseSeeder, since a
 * "now" session goes stale. Uses no factories: Faker isn't installed on a
 * --no-dev deployment.
 */
class OpenPlayLiveSessionSeeder extends Seeder
{
    private const TITLE = 'Live Test Open Play (seeded)';

    private const STARTED_MINUTES_AGO = 70;

    /** Minutes ago each round of games ended, with both teams' scores per court. */
    private const ROUNDS = [
        58 => [[11, 7], [8, 11]],
        46 => [[9, 11], [11, 4]],
        34 => [[11, 8], [11, 9]],
        22 => [[6, 11], [12, 10]],
        // Left without a score, as staff may do when it's busy.
        6 => [[11, 5], null],
    ];

    /**
     * Who arrived when (minutes ago), in order. The later waves have played
     * less than the first.
     */
    private const ARRIVALS = [
        self::STARTED_MINUTES_AGO => [
            ['Sarah Mendoza', SkillLevel::Beginner],
            ['Alex Perez', SkillLevel::Advanced],
            ['Mike Torres', SkillLevel::Beginner],
            ['Emily Reyes', SkillLevel::Intermediate],
            ['David Kalaw', SkillLevel::Beginner],
            ['Chris Domingo', SkillLevel::Intermediate],
            ['Rosa Lim', SkillLevel::Beginner],
            ['Jessica Lopez', SkillLevel::Advanced],
            ['Anna Santos', SkillLevel::Intermediate],
            ['Paolo Cruz', SkillLevel::Intermediate],
            ['Bea Villanueva', SkillLevel::Beginner],
            ['Marco Aquino', SkillLevel::Advanced],
            ['Liza Navarro', SkillLevel::Intermediate],
            ['Juan Castillo', SkillLevel::Beginner],
        ],
        40 => [
            ['Carlo Bautista', SkillLevel::Intermediate],
            ['Grace Tan', SkillLevel::Beginner],
            ['Nico Ramirez', SkillLevel::Advanced],
            ['Hannah Flores', SkillLevel::Beginner],
            ['Miguel Garcia', SkillLevel::Intermediate],
            ['Trisha Ocampo', SkillLevel::Intermediate],
            ['Ramon Dizon', SkillLevel::Beginner],
            ['Katrina Salazar', SkillLevel::Advanced],
            ['Jolo Pascual', SkillLevel::Beginner],
            ['Denise Chua', SkillLevel::Intermediate],
        ],
        15 => [
            ['Enzo Fernandez', SkillLevel::Advanced],
            ['Mia Gonzales', SkillLevel::Beginner],
            ['Ryan Soriano', SkillLevel::Intermediate],
            ['Ella Mercado', SkillLevel::Beginner],
            ['Vince Padilla', SkillLevel::Advanced],
            ['Camille Yap', SkillLevel::Intermediate],
            ['Leo Manalo', SkillLevel::Beginner],
            ['Patricia Uy', SkillLevel::Beginner],
            ['Gab Tolentino', SkillLevel::Advanced],
            ['Sofia Ilagan', SkillLevel::Intermediate],
        ],
    ];

    public function run(OpenPlayStackService $stackService): void
    {
        $courts = Resource::query()
            ->where('sport', Sport::Pickleball)
            ->where('status', ResourceStatus::Available)
            ->orderBy('resource_number')
            ->orderBy('name')
            ->limit(2)
            ->get();

        if ($courts->isEmpty()) {
            $this->command?->error('Add an available pickleball court first.');

            return;
        }

        $session = $this->freshSession();
        $session->resources()->sync($courts->modelKeys());

        $this->playEvening($stackService, $session, $courts->all());

        $this->command?->info('Live session ready: '.route('open-play.display'));
        $this->command?->info('Manage it at: '.route('open-play.manage', $session));
    }

    /**
     * Plays through the real queue, with the clock turned back, so the line,
     * teams, waiting times and results are exactly what the app would make.
     *
     * @param  array<int, resource>  $courts
     */
    private function playEvening(OpenPlayStackService $stackService, OpenPlaySession $session, array $courts): void
    {
        $now = now();
        $times = array_unique([...array_keys(self::ARRIVALS), ...array_keys(self::ROUNDS)]);
        rsort($times);

        try {
            foreach ($times as $minutesAgo) {
                Date::setTestNow($now->subMinutes($minutesAgo));
                $this->arrive($stackService, $session, self::ARRIVALS[$minutesAgo] ?? []);

                $scores = self::ROUNDS[$minutesAgo] ?? null;

                if ($scores === null) {
                    continue;
                }

                // Courts are free when nobody compatible is waiting, or when
                // staff turned automatic calling off. Picked before the first
                // game ends: that may call a new group to another court.
                $playing = array_filter($courts, fn (Resource $court): bool => $this->inPlay($session, $court));

                foreach ($playing as $index => $court) {
                    $stackService->finishGame($session, $court, $scores[$index][0] ?? null, $scores[$index][1] ?? null);
                }
            }
        } finally {
            Date::setTestNow();
        }

        if ($this->inPlay($session, $courts[0])) {
            $stackService->updateScore($session, $courts[0], 7, 5);
        }
    }

    /**
     * Registers these players and stacks their paddles.
     *
     * @param  list<array{string, SkillLevel}>  $players
     */
    private function arrive(OpenPlayStackService $stackService, OpenPlaySession $session, array $players): void
    {
        if ($players === []) {
            return;
        }

        foreach ($players as [$name, $level]) {
            OpenPlayRegistration::query()->create([
                'open_play_session_id' => $session->id,
                'player_id' => $this->player($name, $level)->id,
                'payment_status' => PaymentStatus::Paid,
                'amount' => 0,
            ]);
        }

        $stackService->stackEveryone($session);
    }

    private function inPlay(OpenPlaySession $session, Resource $court): bool
    {
        return $session->stackEntries()
            ->where('status', OpenPlayStackStatus::Playing)
            ->where('resource_id', $court->id)
            ->exists();
    }

    /** Only ever replaces a session this seeder made. */
    private function freshSession(): OpenPlaySession
    {
        OpenPlaySession::query()->where('title', self::TITLE)->delete();

        return OpenPlaySession::query()->create([
            'title' => self::TITLE,
            'description' => 'Seeded session for testing the live display.',
            'starts_at' => now()->subMinutes(self::STARTED_MINUTES_AGO),
            'ends_at' => now()->addHours(4),
            'location' => 'Test venue',
            // Free, so nothing is added to the revenue reports.
            'price_per_player' => 0,
            'max_players' => 40,
            'skill_level' => 'all_levels',
            'format' => OpenPlayFormat::PaddleStacking,
            'bracket_format' => null,
            'team_size' => TeamSize::Doubles,
            'board_status' => OpenPlayBoardStatus::Live,
            'board_started_at' => now(),
        ]);
    }

    private function player(string $name, SkillLevel $level): Player
    {
        $user = User::query()->firstOrCreate(
            ['email' => 'live-'.Str::slug($name).'@galaangramos.test'],
            [
                'name' => $name,
                // Random: the test site may be on the open internet.
                'password' => Hash::make(Str::password(32)),
            ],
        );

        if (! $user->email_verified_at) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        if (! $user->hasRole(RoleEnum::Player)) {
            $user->assignRole(RoleEnum::Player);
        }

        return Player::query()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'experience_level' => $level->value,
                'birthdate' => now()->subYears(25)->toDateString(),
            ],
        );
    }
}
