<?php

namespace App\Console\Commands;

use App\Services\CartService;
use App\Services\StockService;
use Illuminate\Console\Command;

/**
 * Scheduled maintenance + boot validation (spec §4.6, §5.3, §5.4).
 * Schedule in the host app, e.g.:
 *   Schedule::command('savera:maintenance')->everyFiveMinutes();
 *   Schedule::command('savera:validate-offers')->daily();
 * Run savera:validate-offers after any direct database edit of offers:
 * it fails loudly on conflicting active priorities.
 */
class SaveraMaintenance extends Command
{
    protected $signature = 'savera:maintenance';

    protected $description = 'Release expired stock reservations and clean expired guest carts';

    public function handle(StockService $stock, CartService $carts): int
    {
        $released = $stock->releaseExpiredReservations();
        $cleaned = $carts->cleanupExpiredGuestCarts();
        $this->info("Released {$released} expired reservation(s); cleaned {$cleaned} expired guest cart(s).");

        return self::SUCCESS;
    }
}
