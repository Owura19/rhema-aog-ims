<?php

use App\Models\PhoneVerificationCode;
use App\Models\SmsLog;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Scheduled tasks — needs the server cron:
|   * * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
|--------------------------------------------------------------------------
*/

// Delete mobile app tokens that expired more than 24 hours ago.
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// Delete SMS verification codes older than a day (PhoneVerificationCode::prunable()) and
// SMS log rows older than 12 months (SmsLog::prunable()).
Schedule::command('model:prune', ['--model' => [PhoneVerificationCode::class, SmsLog::class]])->daily();

// Weekly church programmes (config/church_programs.php) → church_services up to 8 weeks ahead.
Schedule::command('programs:generate-services')->dailyAt('01:00')->withoutOverlapping();

// Community posts, comments and photos deleted more than 30 days ago (config/community.php).
Schedule::command('community:purge-deleted')->dailyAt('02:30')->withoutOverlapping();
