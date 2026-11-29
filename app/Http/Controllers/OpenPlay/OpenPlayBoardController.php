<?php

namespace App\Http\Controllers\OpenPlay;

use App\Exceptions\OpenPlayStackException;
use App\Http\Controllers\Controller;
use App\Http\Requests\OpenPlay\EndOpenPlayBoardRequest;
use App\Models\OpenPlaySession;
use App\Services\OpenPlayStackService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/**
 * Staff starting, winding down and ending a paddle-stacking session.
 */
class OpenPlayBoardController extends Controller
{
    public function __construct(
        private readonly OpenPlayStackService $stackService,
    ) {}

    public function start(OpenPlaySession $open_play): RedirectResponse
    {
        $this->authorize('update', $open_play);

        return $this->attempt(
            fn () => $this->stackService->startBoard($open_play),
            __('Session started — the live display is on.'),
        );
    }

    public function lastGames(OpenPlaySession $open_play): RedirectResponse
    {
        $this->authorize('update', $open_play);

        return $this->attempt(
            fn () => $this->stackService->lastGames($open_play),
            __('Last games — no more groups will be called.'),
        );
    }

    public function end(EndOpenPlayBoardRequest $request, OpenPlaySession $open_play): RedirectResponse
    {
        return $this->attempt(
            fn () => $this->stackService->endBoard($open_play, $request->boolean('call_off')),
            __('Session ended.'),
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
