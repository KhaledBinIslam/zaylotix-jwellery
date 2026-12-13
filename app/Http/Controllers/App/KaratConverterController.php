<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Support\Gold\KaratConverter;
use App\Support\Gold\ShopPricing;
use App\Support\Gold\ShopPricingException;
use App\Support\Gold\Weight;
use App\Support\Math\Decimal;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use InvalidArgumentException;

/** Karat converter: how much pure gold (or alloy) to add to change a piece's karat. Calculation only; stores nothing. */
class KaratConverterController extends Controller
{
    public function index()
    {
        return Inertia::render('App/Converter/Index', ['karats' => ['24', '22', '21', '18']]);
    }

    public function calculate(Request $request)
    {
        $karat = ['regex:/^\d{1,2}(\.\d{1,2})?$/'];
        $request->validate([
            'weight' => ['required', 'array'],
            'weight.mode' => ['nullable', Rule::in(['gram', 'traditional'])],
            'weight.*' => ['nullable', 'max:20'],
            'from' => ['required', ...$karat],
            'to' => ['required', ...$karat],
            'add' => ['nullable', ...$karat],
        ]);

        try {
            $weight = ShopPricing::weight((array) $request->input('weight'));
            $add = $request->input('add');
            $r = KaratConverter::convert(
                $weight,
                Decimal::of((string) $request->input('from')),
                Decimal::of((string) $request->input('to')),
                $add === null || $add === '' ? null : Decimal::of((string) $add),
            );
        } catch (ShopPricingException $e) {
            return $this->fail($e->getMessage());
        } catch (InvalidArgumentException $e) {
            return $this->fail($this->message($e->getMessage()));
        }

        return response()->json([
            'mode' => $r['mode'],
            'from' => (string) $request->input('from'),
            'to' => (string) $request->input('to'),
            'add_karat' => $r['add_karat']?->toString(),
            'final_karat' => $r['final_karat']->toScale(2),
            'weight' => $this->view($weight),
            'add' => $this->view($r['add']),
            'remove' => $this->view($r['remove']),
            'fine' => $this->view($r['fine']),
            'alloy' => $this->view($r['alloy']),
            'total' => $this->view($r['total']),
        ]);
    }

    /** Grams, total points and the jeweller's notation in both languages. */
    private function view(Weight $w): array
    {
        return [
            'grams' => $w->grams()->toString(),
            'points' => $w->points(2)->toString(),
            'text_bn' => $w->format('bn'),
            'text_en' => $w->format('en'),
        ];
    }

    private function message(string $code): string
    {
        $bn = app()->getLocale() !== 'en';

        return match ($code) {
            'weight' => $bn ? 'সোনার ওজন লিখুন (শূন্যের বেশি)।' : 'Enter the weight of the gold (more than zero).',
            'add_higher' => $bn ? 'যে সোনা যোগ করবেন তার ক্যারেট টার্গেট ক্যারেটের চেয়ে বেশি হতে হবে।' : 'The gold you add must be a higher karat than the target.',
            'add_lower' => $bn ? 'যা যোগ করবেন তার ক্যারেট টার্গেট ক্যারেটের চেয়ে কম হতে হবে।' : 'What you add must be a lower karat than the target.',
            default => $bn ? 'ক্যারেট ১ থেকে ২৪-এর মধ্যে দিন।' : 'Karat must be between 1 and 24.',
        };
    }

    private function fail(string $message)
    {
        return response()->json(['message' => $message], 422);
    }
}
