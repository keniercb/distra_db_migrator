<?php

declare(strict_types=1);

use App\Jobs\RunScheduledMigration;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Facades\Schedule;

it('programa el job de migración todos los días a las 00:00 sin solapamiento', function () {
    $events = collect(Schedule::events())->filter(
        fn (Event $event): bool => $event instanceof CallbackEvent
            && $event->expression === '0 0 * * *',
    );

    expect($events)->toHaveCount(1);

    $event = $events->first();

    expect($event->timezone)->toBe('America/Caracas')
        ->and($event->withoutOverlapping)->toBeTrue();
});
