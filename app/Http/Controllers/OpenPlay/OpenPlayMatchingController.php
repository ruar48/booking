<?php

namespace App\Http\Controllers\OpenPlay;

use App\Http\Controllers\Controller;
use App\Http\Requests\OpenPlay\UpdateOpenPlayMatchingRequest;
use App\Models\OpenPlaySession;
use App\Services\OpenPlayStackService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

class OpenPlayMatchingController extends Controller
{
    public function update(UpdateOpenPlayMatchingRequest $request, OpenPlaySession $open_play, OpenPlayStackService $stackService): RedirectResponse
    {
        $stackService->updateMatching($open_play, $request->settings());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Matching rules saved.')]);

        return back();
    }
}
