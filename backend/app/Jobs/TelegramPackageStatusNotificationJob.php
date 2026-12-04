<?php

namespace App\Jobs;

use App\Models\Package;
use App\Models\TelegramNotificationLog;
use App\Services\Telegram\TelegramPackageNotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class TelegramPackageStatusNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public array $backoff = [10, 30, 60];

    public function __construct(
        public int $packageId,
        public ?string $oldStatus,
        public string $eventKey
    ) {
        $this->afterCommit();
    }

    public function handle(
        TelegramPackageNotificationService $notifications
    ): void {
        $package = Package::find($this->packageId);

        if (!$package) {
            return;
        }

        $notifications->notifyStatusChanged(
            $package,
            $this->oldStatus,
            $this->eventKey
        );
    }

    public function failed(Throwable $exception): void
    {
        TelegramNotificationLog::query()
            ->where('event_key', $this->eventKey)
            ->update([
                'status' => 'failed',
                'error' => mb_substr($exception->getMessage(), 0, 2000),
            ]);
    }
}
