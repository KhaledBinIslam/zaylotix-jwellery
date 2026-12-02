<?php

namespace App\Support\Dashboard;

use App\Support\Gold\RateSummary;

/**
 * The gold-rate module's contribution to the owner's home page: one tile per purity that has a real, approved rate.
 * (Registered in config('zaylotix.dashboard_providers'); see DashboardWidgets for the contract.)
 */
class RatesWidgets
{
    public function permission(): ?string
    {
        return 'rates.view';
    }

    /** @return list<array<string, mixed>> */
    public function widgets(): array
    {
        return RateSummary::tiles();
    }
}
