<?php


use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('telegram:send-daily-reminders')->dailyAt('22:00');
Schedule::command('security:prune-events')->dailyAt('03:15')->withoutOverlapping();
