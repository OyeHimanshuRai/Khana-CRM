<?php

namespace App\Http\Controllers;

use App\Services\EventNotifier;
use App\Services\TableSessionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A guest at a table raising a hand: "Call a waiter" or "Ask for the bill".
 *
 * ---------------------------------------------------------------------------
 * The sitting comes from the guest's own cookie
 * ---------------------------------------------------------------------------
 *
 * Like every other action in the guest flow (TableOrderController, TablePaymentController): nothing in the request
 * names a table or a session, so a guest can only ever call for their own table. The request is a bell, not a
 * record - it raises an alert for the staff (EventNotifier::tableCalled), which reaches their phones, and writes
 * nothing else. It is throttled per sitting (guest-call) so it cannot become a way to buzz a restaurant all night.
 */
class TableCallController extends Controller
{
    public function __construct(
        private readonly TableSessionService $sessions,
        private readonly EventNotifier $notifier,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['kind' => ['required', 'in:waiter,bill']]);

        $session = $this->sessions->resolve($request->session()->get(TableScanController::SESSION_KEY));

        if ($session === null) {
            return redirect()->route('table.expired');
        }

        $this->notifier->tableCalled($session, $data['kind']);

        return back()->with('table_notice', $data['kind'] === 'bill'
            ? 'We have told the staff you would like the bill. Someone will bring it shortly.'
            : 'A member of staff has been called to your table. They will be with you shortly.');
    }
}
