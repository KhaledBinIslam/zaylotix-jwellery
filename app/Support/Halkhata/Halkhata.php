<?php

namespace App\Support\Halkhata;

use App\Models\CustomerMessage;
use App\Models\Party;
use App\Models\Shop;
use App\Models\User;
use App\Models\WhatsappCredential;
use App\Models\WhatsappMessageTemplate;
use App\Support\Accounting\ChartOfAccountsTemplate as T;
use App\Support\Accounting\PartyRef;
use App\Support\Ledger\LedgerService;
use App\Support\LedgerScreens\LedgerActions;
use App\Support\Math\Decimal;
use App\Support\Parties\PhoneNumber;
use App\Support\Reports\DuesReport;
use App\Support\Reports\ReportScope;
use App\Support\Tenancy;
use DateTimeImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Halkhata / CRM (docs/jewellery/12_HALKHATA.md): who owes the shop money or gold, upcoming birthdays/anniversaries,
 * and the reminder / greeting messages produced for them.
 *
 * Every figure is read from the ledger (DuesReport for the list, LedgerService for a single customer) as an exact
 * string. NOTHING here sends a message by itself: a message leaves the shop only when a user clicks a wa.me link,
 * copies the text, or explicitly confirms a WhatsApp Business API send; each of those is recorded in the append-only
 * customer_messages table by log().
 */
final class Halkhata
{
    public const PLACEHOLDERS = ['{name}', '{due}', '{shop}'];

    public const LANGS = ['bn', 'en'];

    private const BN = ['0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪', '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯'];

    // ------------------------------------------------------------------ dues

    /**
     * Customers with an outstanding money and/or gold due in the scope's branch (or the whole business), merged from
     * DuesReport's money and gold sections. `money_due` / `gold_due_fine` are the scope's figures; `due_text` is what
     * the customer owes the WHOLE business (what a reminder must say), identical to the ledger balance.
     *
     * @return list<array<string, mixed>>
     */
    public static function dues(ReportScope $s, ?string $minDue = null, string $sort = 'amount', ?string $search = null, bool $withMessages = true): array
    {
        $scoped = DuesReport::build($s);
        $whole = $s->branchId === null ? $scoped
            : DuesReport::build(ReportScope::make($s->rootId, null, Tenancy::businessShopIds(), $s->from, $s->to, $s->owner));

        $rows = self::merge($scoped);
        if ($rows === []) {
            return [];
        }
        $totals = self::merge($whole);
        $parties = Party::query()->customers()->whereIn('id', array_keys($rows))->get(['id', 'name', 'phone'])->keyBy('id');
        $last = $withMessages ? self::lastMessages(array_keys($rows)) : [];
        $needle = $search !== null ? mb_strtolower(trim($search)) : '';
        $today = new DateTimeImmutable(ReportScope::today());
        $min = $minDue !== null && $minDue !== '' ? Decimal::of($minDue) : null;

        $out = [];
        foreach ($rows as $pid => $r) {
            $party = $parties->get($pid);
            if (! $party) {
                continue; // not a customer of this business (DuesReport only reads this business's lines)
            }
            if ($min !== null && Decimal::of($r['money'])->lt($min)) {
                continue;
            }
            // search: name (case-insensitive substring) or phone (substring)
            if ($needle !== '' && ! str_contains(mb_strtolower((string) $party->name), $needle) && ! str_contains((string) $party->phone, $needle)) {
                continue;
            }
            $all = $totals[$pid] ?? $r;
            $out[] = [
                'party_id' => $pid,
                'name' => $party->name,
                'phone' => $party->phone,
                'wa_phone' => self::waPhone($party->phone),
                'money_due' => $r['money'],
                'gold_due_fine' => $r['gold'],
                'oldest_date' => $r['oldest'],
                'age_days' => (int) (new DateTimeImmutable($r['oldest']))->diff($today)->days,
                'due_text' => ['bn' => self::dueText($all['money'], $all['gold'], 'bn'), 'en' => self::dueText($all['money'], $all['gold'], 'en')],
                'last_message' => $last[$pid] ?? null,
            ];
        }

        usort($out, $sort === 'age'
            ? fn ($a, $b) => $b['age_days'] <=> $a['age_days'] ?: Decimal::of($b['money_due'])->cmp($a['money_due']) ?: $a['party_id'] <=> $b['party_id']
            : fn ($a, $b) => Decimal::of($b['money_due'])->cmp($a['money_due']) ?: Decimal::of($b['gold_due_fine'])->cmp($a['gold_due_fine']) ?: $a['party_id'] <=> $b['party_id']);

        return $out;
    }

    /** @return array<int, array{money: string, gold: string, oldest: string}> */
    private static function merge(array $report): array
    {
        $rows = [];
        foreach ($report['money']['rows'] as $r) {
            $rows[$r['party_id']] = ['money' => $r['balance'], 'gold' => '0.00000', 'oldest' => $r['oldest_date']];
        }
        foreach ($report['gold']['rows'] as $r) {
            $rows[$r['party_id']] ??= ['money' => '0.00', 'gold' => '0.00000', 'oldest' => $r['oldest_date']];
            $rows[$r['party_id']]['gold'] = $r['balance'];
            $rows[$r['party_id']]['oldest'] = min($rows[$r['party_id']]['oldest'], $r['oldest_date']);
        }

        return $rows;
    }

    /** What one customer owes the whole business right now, straight from the ledger. @return array{money: string, gold: string} */
    public static function partyDue(Party $party): array
    {
        $b = app(LedgerService::class)->partyBalances(PartyRef::customer($party->id));
        $money = $b->moneyBalance(LedgerActions::acc(T::ACCOUNTS_RECEIVABLE));
        $goldRef = LedgerActions::acc(T::CUSTOMER_GOLD_DUE);
        $gold = Decimal::zero();
        foreach ($b->gold as $g) {
            if ($g->account->key() === $goldRef->key()) {
                $gold = $gold->add($g->balanceFine());
            }
        }

        return ['money' => $money->max(Decimal::zero())->toScale(2), 'gold' => $gold->max(Decimal::zero())->toScale(5)];
    }

    // ------------------------------------------------------------------ occasions

    /**
     * Active customers whose birthday or anniversary falls within the next $days days (today included). A 29 February
     * date is celebrated on 28 February in a non-leap year.
     *
     * @return list<array<string, mixed>>
     */
    public static function occasions(int $days = 30): array
    {
        $today = new DateTimeImmutable(ReportScope::today());
        $out = [];
        Party::query()->customers()->active()
            ->where(fn ($q) => $q->whereNotNull('birthday')->orWhereNotNull('anniversary'))
            ->orderBy('id')->select(['id', 'name', 'phone', 'birthday', 'anniversary', 'shop_id'])
            ->chunk(500, function ($chunk) use (&$out, $today, $days) {
                foreach ($chunk as $p) {
                    foreach (['birthday', 'anniversary'] as $kind) {
                        if (! $p->{$kind}) {
                            continue;
                        }
                        $next = self::nextOccurrence($p->{$kind}->format('m-d'), $today);
                        $in = (int) $today->diff($next)->days;
                        if ($in <= $days) {
                            $out[] = ['party_id' => (int) $p->id, 'name' => $p->name, 'phone' => $p->phone, 'wa_phone' => self::waPhone($p->phone),
                                'kind' => $kind, 'date' => $p->{$kind}->format('Y-m-d'), 'next_date' => $next->format('Y-m-d'), 'days_until' => $in];
                        }
                    }
                }
            });
        $last = self::lastMessages(array_unique(array_column($out, 'party_id')));
        $dues = [];
        foreach ($out as &$o) {
            $o['last_message'] = $last[$o['party_id']] ?? null;
            $d = $dues[$o['party_id']] ??= self::partyDue(Party::query()->findOrFail($o['party_id']));
            $o['due_text'] = ['bn' => self::dueText($d['money'], $d['gold'], 'bn'), 'en' => self::dueText($d['money'], $d['gold'], 'en')];
        }
        unset($o);
        usort($out, fn ($a, $b) => $a['days_until'] <=> $b['days_until'] ?: $a['party_id'] <=> $b['party_id'] ?: strcmp($a['kind'], $b['kind']));

        return $out;
    }

    private static function nextOccurrence(string $md, DateTimeImmutable $today): DateTimeImmutable
    {
        foreach ([(int) $today->format('Y'), (int) $today->format('Y') + 1] as $y) {
            [$m, $d] = array_map('intval', explode('-', $md));
            if ($m === 2 && $d === 29 && ! checkdate(2, 29, $y)) {
                $d = 28;
            }
            $date = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $m, $d));
            if ($date >= $today) {
                return $date;
            }
        }

        return $date;
    }

    // ------------------------------------------------------------------ text

    /** The international number wa.me and the Cloud API want (8801XXXXXXXXX), or null when it is not a valid BD mobile. */
    public static function waPhone(?string $phone): ?string
    {
        if ($phone === null || ! PhoneNumber::isValid($phone)) {
            return null;
        }
        $digits = PhoneNumber::digits($phone); // folded to 01XXXXXXXXX

        return '88'.$digits;
    }

    /** "৳৪০,৮৪৯.৫০ এবং ১.৮৩৩ গ্রাম স্বর্ণ (বিশুদ্ধ)" — exact strings, lakh grouping, Bangla digits in Bangla. */
    public static function dueText(string $money, string $gold, string $lang): string
    {
        $parts = [];
        if (Decimal::of($money)->isPositive() || Decimal::of($gold)->isZero()) {
            $parts[] = __('halkhata.due_money', ['amount' => self::money($money, $lang)], $lang);
        }
        if (Decimal::of($gold)->isPositive()) {
            $g = str_contains($gold, '.') ? rtrim(rtrim($gold, '0'), '.') : $gold;
            $parts[] = __('halkhata.due_gold', ['grams' => $lang === 'bn' ? strtr($g, self::BN) : $g], $lang);
        }

        return implode(__('halkhata.due_and', [], $lang), $parts);
    }

    public static function money(string $value, string $lang): string
    {
        [$int, $frac] = array_pad(explode('.', ltrim($value, '-')), 2, '');
        $int = ltrim($int, '0') ?: '0';
        if (strlen($int) > 3) {
            $rest = substr($int, 0, -3);
            $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $int = $rest.','.substr($int, -3);
        }
        $out = '৳'.$int.'.'.substr($frac.'00', 0, 2);

        return $lang === 'bn' ? strtr($out, self::BN) : $out;
    }

    /** Replaces {name} {due} {shop}; nothing else in the text is interpreted. */
    public static function render(string $template, string $name, string $due, string $shop): string
    {
        return strtr($template, ['{name}' => $name, '{due}' => $due, '{shop}' => $shop]);
    }

    /** Click-to-chat link: opens WhatsApp with the text typed in, the user still presses send. */
    public static function waLink(string $waPhone, string $text): string
    {
        return 'https://wa.me/'.$waPhone.'?text='.rawurlencode($text);
    }

    /** The business's own name, in the message's language. */
    public static function shopName(string $lang): string
    {
        $root = Shop::withoutGlobalScopes()->find(Tenancy::shop()->businessRootId());

        return (string) ($lang === 'en' ? ($root->name_en ?: $root->name) : $root->name);
    }

    /** @return array<string, array{bn: string, en: string}> */
    public static function defaultTemplates(): array
    {
        $out = [];
        foreach (CustomerMessage::PURPOSES as $p) {
            $out[$p] = ['bn' => __("halkhata.template.{$p}", [], 'bn'), 'en' => __("halkhata.template.{$p}", [], 'en')];
        }

        return $out;
    }

    /**
     * Validates a template key: `default` (the built-in text for the purpose), `edited` (the user changed the text on
     * screen) or `custom:<id>` (one of this shop's saved WhatsApp templates). Returns the saved template or null.
     */
    public static function template(string $key): ?WhatsappMessageTemplate
    {
        if ($key === 'default' || $key === 'edited') {
            return null;
        }
        if (preg_match('/^custom:(\d+)$/', $key, $m)) {
            $t = WhatsappMessageTemplate::query()->find((int) $m[1]);
            if ($t) {
                return $t;
            }
        }
        throw ValidationException::withMessages(['template_key' => __('halkhata.err.template')]);
    }

    // ------------------------------------------------------------------ log

    /** @return array<int, array{at: string, channel: string, purpose: string, status: string}> latest message per party */
    public static function lastMessages(array $partyIds): array
    {
        if ($partyIds === []) {
            return [];
        }
        $ids = CustomerMessage::query()->whereIn('party_id', $partyIds)->groupBy('party_id')->selectRaw('MAX(id) as id')->pluck('id');
        $out = [];
        foreach (CustomerMessage::query()->whereIn('id', $ids)->get() as $m) {
            $out[(int) $m->party_id] = ['at' => $m->created_at->timezone('Asia/Dhaka')->format('Y-m-d H:i'), 'channel' => $m->channel, 'purpose' => $m->purpose, 'status' => $m->status];
        }

        return $out;
    }

    public static function log(Party $party, User $by, string $purpose, string $channel, string $templateKey, string $text, ?string $phone, string $status, ?string $providerId = null, ?string $error = null): CustomerMessage
    {
        return CustomerMessage::create([
            'shop_id' => Tenancy::id(),
            'business_id' => Tenancy::shop()->businessRootId(),
            'party_id' => $party->id,
            'purpose' => $purpose,
            'channel' => $channel,
            'template_key' => $templateKey,
            'text' => $text,
            'phone' => $phone,
            'status' => $status,
            'provider_message_id' => $providerId,
            'error' => $error === null ? null : mb_substr($error, 0, 255),
            'sent_by' => $by->id,
        ]);
    }

    /** The shop's WhatsApp Business credentials if connected AND switched on: the acting branch's own first, else the business root's. */
    public static function credential(): ?WhatsappCredential
    {
        $ids = array_values(array_unique([(int) Tenancy::id(), Tenancy::shop()->businessRootId()]));
        foreach ($ids as $id) {
            $c = WhatsappCredential::withoutGlobalScopes()->where('shop_id', $id)->where('is_active', true)->first();
            if ($c) {
                return $c;
            }
        }

        return null;
    }
}
