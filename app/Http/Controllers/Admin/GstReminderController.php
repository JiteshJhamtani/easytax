<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\GstReminder;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class GstReminderController extends Controller
{
    public function index(): View
    {
        return view('admin.gst-reminders', [
            'reminders' => GstReminder::with(['application.service', 'application.agent', 'application.subAgent'])
                ->latest('due_at')->orderByDesc('id')->paginate(25),
            'enabled' => GstReminder::enabled(),
        ]);
    }

    public function stop(GstReminder $reminder): RedirectResponse
    {
        abort_unless(GstReminder::whereKey($reminder->id)->whereIn('status', ['scheduled', 'awaiting_consent'])->update(['status' => 'stopped']), 409);

        return back()->with('success', 'Reminder stopped.');
    }
}
