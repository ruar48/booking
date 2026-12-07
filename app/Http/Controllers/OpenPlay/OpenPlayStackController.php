<?php

namespace App\Http\Controllers\OpenPlay;

use App\Exceptions\OpenPlayStackException;
use App\Http\Controllers\Controller;
use App\Http\Requests\OpenPlay\AssignPaddleCourtRequest;
use App\Http\Requests\OpenPlay\FinishPaddleGameRequest;
use App\Http\Requests\OpenPlay\HoldStackEntryRequest;
use App\Http\Requests\OpenPlay\LockPartnersRequest;
use App\Http\Requests\OpenPlay\PaddleLiveScoreRequest;
use App\Http\Requests\OpenPlay\PaddleResultRequest;
use App\Http\Requests\OpenPlay\StackOpenPlayPlayerRequest;
use App\Http\Requests\OpenPlay\UpdatePlayerLevelRequest;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayStackEntry;
use App\Models\Player;
use App\Models\Resource;
use App\Services\OpenPlayStackService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/**
 * Staff running a paddle-stacking session from the manage page.
 */
class OpenPlayStackController extends Controller
{
    public function __construct(
        private readonly OpenPlayStackService $stackService,
    ) {}

    public function store(StackOpenPlayPlayerRequest $request, OpenPlaySession $open_play): RedirectResponse
    {
        $player = Player::query()->findOrFail($request->integer('player_id'));

        return $this->attempt(
            fn () => $this->stackService->stack($open_play, $player),
            __('Paddle stacked.'),
        );
    }

    public function storeEveryone(OpenPlaySession $open_play): RedirectResponse
    {
        $this->authorize('update', $open_play);

        try {
            $stacked = $this->stackService->stackEveryone($open_play);
        } catch (OpenPlayStackException $e) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $e->getMessage()]);

            return back();
        }

        Inertia::flash('toast', [
            'type' => $stacked > 0 ? 'success' : 'error',
            'message' => $stacked > 0
                ? trans_choice(':count paddle stacked.|:count paddles stacked.', $stacked, ['count' => $stacked])
                : __('Every paid player is already in the stack.'),
        ]);

        return back();
    }

    public function destroy(OpenPlaySession $open_play, OpenPlayStackEntry $stackEntry): RedirectResponse
    {
        $this->authorize('update', $open_play);

        return $this->attempt(
            fn () => $this->stackService->sitOut($open_play, $stackEntry),
            __('Player is sitting out.'),
        );
    }

    public function hold(HoldStackEntryRequest $request, OpenPlaySession $open_play, OpenPlayStackEntry $stackEntry): RedirectResponse
    {
        $onHold = $request->boolean('on_hold');

        return $this->attempt(
            fn () => $this->stackService->hold($open_play, $stackEntry, $onHold),
            $onHold ? __('Kept their place, but they won\'t be called yet.') : __('Ready to be called again.'),
        );
    }

    public function lockPartners(LockPartnersRequest $request, OpenPlaySession $open_play, OpenPlayStackEntry $stackEntry): RedirectResponse
    {
        return $this->attempt(
            fn () => $this->stackService->lockPartners($open_play, $stackEntry, $request->integer('partner_entry_id')),
            __('Partners locked in.'),
        );
    }

    public function unlockPartners(OpenPlaySession $open_play, OpenPlayStackEntry $stackEntry): RedirectResponse
    {
        $this->authorize('update', $open_play);

        return $this->attempt(
            fn () => $this->stackService->unlockPartners($open_play, $stackEntry),
            __('Partners unlocked.'),
        );
    }

    public function updateLevel(UpdatePlayerLevelRequest $request, OpenPlaySession $open_play, Player $player): RedirectResponse
    {
        return $this->attempt(
            fn () => $this->stackService->changeLevel($open_play, $player, $request->skillLevel()),
            __('Level changed to :level.', ['level' => $request->skillLevel()->label()]),
        );
    }

    public function finish(FinishPaddleGameRequest $request, OpenPlaySession $open_play, Resource $resource): RedirectResponse
    {
        return $this->attempt(
            fn () => $this->stackService->finishGame($open_play, $resource, $request->team1Score(), $request->team2Score()),
            __('Game on :court finished.', ['court' => $resource->name]),
        );
    }

    public function score(PaddleLiveScoreRequest $request, OpenPlaySession $open_play, Resource $resource): RedirectResponse
    {
        return $this->attempt(
            fn () => $this->stackService->updateScore($open_play, $resource, $request->integer('team1_score'), $request->integer('team2_score')),
            __('Score updated.'),
        );
    }

    public function call(OpenPlaySession $open_play, Resource $resource): RedirectResponse
    {
        $this->authorize('update', $open_play);

        return $this->attempt(
            fn () => $this->stackService->callNext($open_play, $resource),
            __('Next group called to :court.', ['court' => $resource->name]),
        );
    }

    public function assign(AssignPaddleCourtRequest $request, OpenPlaySession $open_play, Resource $resource): RedirectResponse
    {
        return $this->attempt(
            fn () => $this->stackService->assign($open_play, $resource, $request->entryIds(), $request->boolean('override'), $request->teams()),
            __('Players assigned to :court.', ['court' => $resource->name]),
        );
    }

    public function result(PaddleResultRequest $request, OpenPlaySession $open_play, OpenPlayMatch $stackGame): RedirectResponse
    {
        return $this->attempt(
            fn () => $this->stackService->correctResult($open_play, $stackGame, $request->integer('team1_score'), $request->integer('team2_score')),
            __('Result saved.'),
        );
    }

    private function attempt(callable $change, string $success): RedirectResponse
    {
        try {
            $change();
        } catch (OpenPlayStackException $e) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $e->getMessage()]);

            return back();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $success]);

        return back();
    }
}
