<?php

use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Scheduled Reconciliation Cron Jobs (BRD Section 2)
|--------------------------------------------------------------------------
*/

// Nightly at 01:00 AM: Reconcile previous day's Bill of Entry records with SWIFT (API 2.3 & 2.4)
Schedule::command('swift:reconcile-be')->dailyAt('01:00');

// Nightly at 02:00 AM: Reconcile supporting documents and trigger repush for missing IRNs (API 2.6 & 2.7)
Schedule::command('swift:reconcile-docs')->dailyAt('02:00');
