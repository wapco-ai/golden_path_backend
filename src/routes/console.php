<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('diagnostics:prune', function () {
    $this->info((string) DB::connection('diagnostics')->table('evidence')
        ->where('received', '<', now()->subDays(config('diagnostics.days'))->getTimestampMs())->delete());
});
\Illuminate\Support\Facades\Schedule::command('diagnostics:prune')->hourly()
    ->when(fn () => is_file(config('database.connections.diagnostics.database')));
