<?php

namespace App\Http\Controllers\OpenPlay;

use App\Http\Controllers\Controller;
use App\Http\Requests\OpenPlay\UpdateOpenPlayAnnouncementsRequest;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\OpenPlayDisplayService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

class OpenPlayAnnouncementController extends Controller
{
    public function update(UpdateOpenPlayAnnouncementsRequest $request, OpenPlaySession $open_play, OpenPlayDisplayService $display): RedirectResponse
    {
        $display->updateAnnouncements($request->settings());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Voice settings saved.')]);

        return back();
    }
}
