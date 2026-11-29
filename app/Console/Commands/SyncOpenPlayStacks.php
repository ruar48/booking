<?php

namespace App\Console\Commands;

use App\Services\OpenPlayStackService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Safety net only: courts are filled the moment something changes. This picks
 * up what no tap triggers, such as a player's level being edited, and clears
 * courts left "playing" after a session is over.
 */
#[Signature('open-play:sync-stacks')]
#[Description('Fill free open play courts and clear the stacks of sessions that are over')]
class SyncOpenPlayStacks extends Command
{
    public function handle(OpenPlayStackService $stackService): int
    {
        $filled = $stackService->fillRunningSessions();
        $closed = $stackService->closeFinishedSessions();

        $this->info("Checked {$filled} running session(s), closed {$closed} finished session(s).");

        return self::SUCCESS;
    }
}
