<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('diagnostics:prune', function () {
    $db = DB::connection('diagnostics');
    $db->table('consents')->where('expires','<=',now()->getTimestampMs())->delete();
    $db->table('audit')->where('at','<',now()->subDays(config('diagnostics.days'))->getTimestampMs())->delete();
    $this->info((string) $db->table('evidence')
        ->where('received', '<', now()->subDays(config('diagnostics.days'))->getTimestampMs())->delete());
});
\Illuminate\Support\Facades\Schedule::command('diagnostics:prune')->hourly()
    ->when(fn () => is_file(config('database.connections.diagnostics.database')));
