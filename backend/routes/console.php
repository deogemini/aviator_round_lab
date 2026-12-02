<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('lab:maintain')->everyMinute()->withoutOverlapping();
