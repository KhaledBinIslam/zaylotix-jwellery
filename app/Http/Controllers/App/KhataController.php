<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Support\LedgerScreens\KhataBook;
use App\Support\LedgerScreens\LedgerActions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/** The daily cash book of the acting branch — derived from the ledger for the chosen day, never stored. */
class KhataController extends Controller
{
    public function __construct(private KhataBook $book, private LedgerActions $actions)
    {
    }

    public function index(Request $request)
    {
        $date = $this->date($request);
        $digital = $request->boolean('digital');

        return Inertia::render('App/Khata/Index', [
            'book' => $this->book->day($date, $digital),
            'date' => $date,
            'digital' => $digital,
            'expenseCategories' => array_keys(LedgerActions::EXPENSES),
            'methods' => array_keys(LedgerActions::METHODS),
            'can' => ['manage' => Auth::guard('web')->user()->hasPermission('khata.manage')],
        ]);
    }

    public function store(Request $request)
    {
        $in = $request->all();
        $in['date'] = $this->date($request);
        $in['client_uuid'] = (string) ($in['client_uuid'] ?? '');
        $this->actions->khataEntry($in, Auth::guard('web')->user());

        return back()->with('success', __('ledger.memo.khata_'.($in['type'] ?? 'income')));
    }

    public function close(Request $request)
    {
        $this->actions->closeDay($this->date($request), (string) $request->input('counted'), $request->input('reason'), Auth::guard('web')->user());

        return back()->with('success', __('ledger.audit.close_ok', ['date' => $this->date($request)]));
    }

    private function date(Request $request): string
    {
        $d = (string) $request->input('date', '');

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : LedgerActions::today();
    }
}
