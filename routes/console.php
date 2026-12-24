<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('broadcasts:dispatch')->everyMinute()->withoutOverlapping(5);
Schedule::command('whatsapp:sync')->hourly()->withoutOverlapping();
Schedule::command('whatsapp:receipts')->everyMinute()->withoutOverlapping(5);
