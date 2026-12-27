<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

/**
 * Production has no long-lived queue worker: the scheduler runs it
 * (routes/console.php, README → Scheduled tasks).
 */
class QueueScheduleTest extends TestCase
{
    private function scheduled(string $command): ?Event
    {
        return collect(app(Schedule::class)->events())
            ->first(fn (Event $event): bool => str_contains((string) $event->command, $command));
    }

    public function test_the_scheduler_drains_the_queue_every_minute_without_overlapping(): void
    {
        $worker = $this->scheduled('queue:work');

        $this->assertNotNull($worker, 'queue:work is not scheduled');
        $this->assertSame('* * * * *', $worker->expression);
        $this->assertStringContainsString('--stop-when-empty', (string) $worker->command);
        $this->assertStringContainsString('--max-time=50', (string) $worker->command);
        $this->assertTrue($worker->withoutOverlapping);
        $this->assertSame(10, $worker->expiresAt);
        $this->assertTrue($worker->runInBackground);
        $this->assertTrue($worker->onOneServer);
    }

    public function test_failed_jobs_are_pruned_daily(): void
    {
        $prune = $this->scheduled('queue:prune-failed');

        $this->assertNotNull($prune);
        $this->assertSame('0 0 * * *', $prune->expression);
        $this->assertStringContainsString('--hours=720', (string) $prune->command);
    }

    public function test_expired_ledger_notifications_run_daily_without_overlapping(): void
    {
        $run = $this->scheduled('ledgers:notify-expired');

        $this->assertNotNull($run, 'ledgers:notify-expired is not scheduled');
        $this->assertSame('0 0 * * *', $run->expression);
        $this->assertTrue($run->withoutOverlapping);
        $this->assertTrue($run->onOneServer);
    }

    public function test_scheduled_transactions_sync_daily_without_overlapping(): void
    {
        $run = $this->scheduled('schedules:sync');

        $this->assertNotNull($run, 'schedules:sync is not scheduled');
        $this->assertSame('0 0 * * *', $run->expression);
        $this->assertTrue($run->withoutOverlapping);
        $this->assertTrue($run->onOneServer);
    }

    public function test_payment_reminders_run_daily_without_overlapping(): void
    {
        $run = $this->scheduled('schedules:remind');

        $this->assertNotNull($run, 'schedules:remind is not scheduled');
        $this->assertSame('0 0 * * *', $run->expression);
        $this->assertTrue($run->withoutOverlapping);
        $this->assertTrue($run->onOneServer);
    }

    public function test_schedule_notifications_run_daily_without_overlapping(): void
    {
        $run = $this->scheduled('schedules:notify');

        $this->assertNotNull($run, 'schedules:notify is not scheduled');
        $this->assertSame('0 0 * * *', $run->expression);
        $this->assertTrue($run->withoutOverlapping);
        $this->assertTrue($run->onOneServer);
    }

    public function test_the_retention_prune_runs_daily_without_overlapping(): void
    {
        $run = $this->scheduled('retention:prune');

        $this->assertNotNull($run, 'retention:prune is not scheduled');
        $this->assertSame('0 0 * * *', $run->expression);
        $this->assertTrue($run->withoutOverlapping);
        $this->assertTrue($run->onOneServer);
    }
}
