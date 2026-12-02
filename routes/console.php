<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use App\Services\CheckoutSettlementService;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');


Artisan::command('checkout:expire-reservations', function (
    CheckoutSettlementService $settlementService
): void {
    $released = $settlementService->expireUnsentReservations();

    $this->info("Released reservations: {$released}");
})->purpose('Release expired checkout reservations that have not been sent to Stripe');

Schedule::command('checkout:expire-reservations')->everyMinute();