<?php

namespace App\Console\Commands;

use App\Models\Offer;
use App\Services\OfferEngine;
use Illuminate\Console\Command;

class ValidateOffers extends Command
{
    protected $signature = 'savera:validate-offers';

    protected $description = 'Fail loudly if active offers have conflicting priorities (spec §5.3)';

    public function handle(): int
    {
        $active = Offer::query()->where('status', 'active')->get()
            ->filter(fn (Offer $o) => $o->isCurrentlyActive())->values();

        OfferEngine::validateActiveOffers($active);
        $this->info('Active offers OK: '.$active->count().' checked, no priority conflicts.');

        return self::SUCCESS;
    }
}
