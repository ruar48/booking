<?php

namespace App\Http\Controllers\OpenPlay;

use App\Enums\SkillLevel;
use App\Http\Controllers\Controller;
use App\Services\OpenPlay\OpenPlayDisplayService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The public, read-only live display. No sign-in: it is for the TV at the
 * venue and for players' own phones.
 */
class OpenPlayDisplayController extends Controller
{
    public function __construct(
        private readonly OpenPlayDisplayService $display,
    ) {}

    public function show(Request $request): Response
    {
        $level = $this->level($request);

        // Closures: the live refresh asks for "display" alone.
        return Inertia::render('open-play/display', [
            'level' => $level?->value,
            'display' => fn (): array => $this->display->current(),
            'history' => fn (): LengthAwarePaginator => $this->display->history($level),
        ]);
    }

    /** Anything that isn't a level — including ?level[]= — means all levels. */
    private function level(Request $request): ?SkillLevel
    {
        $level = $request->query('level');

        return is_string($level) ? SkillLevel::tryFrom($level) : null;
    }
}
