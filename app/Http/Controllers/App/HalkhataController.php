<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\CustomerMessage;
use App\Models\Party;
use App\Models\User;
use App\Models\WhatsappMessageTemplate;
use App\Support\Halkhata\Halkhata;
use App\Support\Math\Decimal;
use App\Support\Reports\ReportScope;
use App\Support\WhatsappCloudApi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Halkhata / CRM screen (docs/jewellery/12_HALKHATA.md). Lists customers who owe money or gold and upcoming
 * birthdays / anniversaries, and produces reminder / greeting messages from an editable template.
 *
 * Nothing is ever sent automatically. A message leaves only through a user action:
 *   - `message()`  records a wa.me click or a copy (the browser opens WhatsApp; the user presses send there);
 *   - `send()`     an explicit, confirmed send through the shop's own WhatsApp Business (Cloud API) credentials —
 *                  `messages.send`, rate limited, every attempt logged with its result.
 */
class HalkhataController extends Controller
{
    private const DUES_PER_PAGE = 25;

    public function index(Request $request)
    {
        $user = $this->user();
        $request->validate([
            'min_due' => ['nullable', 'regex:/^\d{1,12}(\.\d{1,2})?$/'],
            'sort' => ['nullable', Rule::in(['amount', 'age'])],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $scope = ReportScope::fromRequest($request->merge(['from' => null, 'to' => null]), $user);
        $sort = (string) ($request->input('sort') ?: 'amount');
        $credential = Halkhata::credential();
        $q = trim((string) $request->input('q', ''));
        [$dues, $duesPage, $duesTotals] = $this->duesPage(Halkhata::dues($scope, $request->input('min_due'), $sort, $q, false), (int) $request->input('page', 1));

        return Inertia::render('App/Halkhata/Index', [
            'dues' => $dues,
            'duesPage' => $duesPage,
            'duesTotals' => $duesTotals,
            'occasions' => Halkhata::occasions(30),
            'templates' => Halkhata::defaultTemplates(),
            'customTemplates' => WhatsappMessageTemplate::query()->where('send_type', 'text')->orderBy('label')->get(['id', 'label', 'message'])
                ->map(fn ($t) => ['key' => 'custom:'.$t->id, 'label' => $t->label, 'message' => $t->message])->values(),
            'shopName' => ['bn' => Halkhata::shopName('bn'), 'en' => Halkhata::shopName('en')],
            'recent' => CustomerMessage::query()->with(['party:id,name', 'sender:id,name'])->latest('id')->limit(30)->get()
                ->map(fn (CustomerMessage $m) => [
                    'id' => $m->id, 'party' => $m->party?->name, 'purpose' => $m->purpose, 'channel' => $m->channel, 'status' => $m->status,
                    'at' => $m->created_at->timezone('Asia/Dhaka')->format('Y-m-d H:i'), 'by' => $m->sender?->name, 'error' => $m->error,
                ])->values(),
            'api' => ['available' => $credential !== null, 'can_send' => $credential !== null && $user->hasPermission('messages.send')],
            'filters' => ['min_due' => $request->input('min_due'), 'sort' => $sort, 'branch' => $scope->branchId, 'q' => $q],
            'branches' => $scope->branchOptions(),
            'today' => ReportScope::today(),
        ]);
    }

    /**
     * One page (DUES_PER_PAGE) of the already sorted, filtered dues list, its page meta, and the EXACT totals over the whole
     * filtered list (Decimal sums of the same strings the rows carry). The last message is read only for the page's rows.
     *
     * @param  list<array<string, mixed>>  $all
     */
    private function duesPage(array $all, int $page): array
    {
        $total = count($all);
        $last = max(1, (int) ceil($total / self::DUES_PER_PAGE));
        $page = min(max(1, $page), $last);
        $rows = array_slice($all, ($page - 1) * self::DUES_PER_PAGE, self::DUES_PER_PAGE);
        $msgs = Halkhata::lastMessages(array_column($rows, 'party_id'));
        foreach ($rows as $i => $r) {
            $rows[$i]['last_message'] = $msgs[$r['party_id']] ?? null;
        }
        $money = Decimal::zero();
        $gold = Decimal::zero();
        foreach ($all as $r) {
            $money = $money->add($r['money_due']);
            $gold = $gold->add($r['gold_due_fine']);
        }
        $from = $rows === [] ? null : ($page - 1) * self::DUES_PER_PAGE + 1;

        return [$rows, [
            'current_page' => $page, 'last_page' => $last, 'per_page' => self::DUES_PER_PAGE, 'total' => $total,
            'from' => $from, 'to' => $from === null ? null : $from + count($rows) - 1,
        ], ['count' => $total, 'money_due' => $money->toScale(2), 'gold_due_fine' => $gold->toScale(5)]];
    }

    /** Records a wa.me click or a copy, and returns the server-rendered text and link (the same the page built). */
    public function message(Request $request)
    {
        $data = $this->validated($request, ['channel' => ['required', Rule::in(['wa_link', 'copied'])], 'party_id' => ['required', 'integer']]);
        $party = $this->party((int) $data['party_id']);
        Halkhata::template($data['template_key']);
        $text = $this->text($party, $data['template'], $data['lang']);
        $phone = Halkhata::waPhone($party->phone);
        if ($data['channel'] === 'wa_link' && $phone === null) {
            throw ValidationException::withMessages(['party_id' => __('halkhata.err.no_phone', ['name' => $party->name])]);
        }
        $m = Halkhata::log($party, $this->user(), $data['purpose'], $data['channel'], $data['template_key'], $text, $phone, $data['channel'] === 'wa_link' ? 'opened' : 'copied');

        return response()->json([
            'text' => $text,
            'wa_link' => $phone ? Halkhata::waLink($phone, $text) : null,
            'last_message' => ['at' => $m->created_at->timezone('Asia/Dhaka')->format('Y-m-d H:i'), 'channel' => $m->channel, 'purpose' => $m->purpose, 'status' => $m->status],
        ]);
    }

    /** Explicit, confirmed send through the shop's WhatsApp Business API. Untested against the live provider. */
    public function send(Request $request, WhatsappCloudApi $api)
    {
        $data = $this->validated($request, [
            'party_ids' => ['required', 'array', 'min:1', 'max:50'],
            'party_ids.*' => ['integer', 'distinct'],
            'confirm' => ['accepted'],
        ]);
        $credential = Halkhata::credential();
        if (! $credential) {
            throw ValidationException::withMessages(['party_ids' => __('halkhata.err.no_api')]);
        }
        $saved = Halkhata::template($data['template_key']);
        $parties = array_map(fn ($id) => $this->party((int) $id), $data['party_ids']);
        $creds = $credential->credentials;
        $user = $this->user();
        $ok = 0;
        $failed = 0;

        foreach ($parties as $party) {
            $phone = Halkhata::waPhone($party->phone);
            $text = $this->text($party, $data['template'], $data['lang']);
            if ($saved && $saved->send_type === 'template') {
                $due = Halkhata::partyDue($party);
                $params = [$party->name, Halkhata::dueText($due['money'], $due['gold'], $data['lang']), Halkhata::shopName($data['lang'])];
                $text = '[template:'.$saved->template_name.'] '.implode(' | ', $params);
            }
            if ($phone === null) {
                $result = ['ok' => false, 'message_id' => null, 'error' => __('halkhata.err.no_phone', ['name' => $party->name])];
            } elseif ($saved && $saved->send_type === 'template') {
                $result = $api->sendTemplate($creds, $phone, (string) $saved->template_name, (string) ($saved->language_code ?: $data['lang']), $params);
            } else {
                $result = $api->sendText($creds, $phone, $text);
            }
            Halkhata::log($party, $user, $data['purpose'], 'whatsapp_api', $data['template_key'], $text, $phone, $result['ok'] ? 'sent' : 'failed', $result['message_id'], $result['ok'] ? null : (string) $result['error']);
            $result['ok'] ? $ok++ : $failed++;
        }

        return back()->with($failed ? 'error' : 'success', __('halkhata.sent', ['ok' => $ok, 'failed' => $failed]));
    }

    private function validated(Request $request, array $extra): array
    {
        $data = $request->validate($extra + [
            'purpose' => ['required', Rule::in(CustomerMessage::PURPOSES)],
            'template_key' => ['required', 'string', 'max:60'],
            'template' => ['required', 'string', 'max:1000'],
            'lang' => ['required', Rule::in(Halkhata::LANGS)],
        ]);
        if (trim($data['template']) === '') {
            throw ValidationException::withMessages(['template' => __('halkhata.err.empty')]);
        }

        return $data;
    }

    private function party(int $id): Party
    {
        $party = Party::query()->customers()->find($id);   // BusinessScope: another business's customer is simply not found
        if (! $party) {
            abort(404);
        }

        return $party;
    }

    private function text(Party $party, string $template, string $lang): string
    {
        $due = Halkhata::partyDue($party);

        return Halkhata::render($template, $party->name, Halkhata::dueText($due['money'], $due['gold'], $lang), Halkhata::shopName($lang));
    }

    private function user(): User
    {
        return Auth::guard('web')->user();
    }
}
