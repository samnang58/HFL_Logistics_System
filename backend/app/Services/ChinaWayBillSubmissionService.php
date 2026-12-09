<?php

namespace App\Services;

use App\Jobs\ChinaWayBillSyncJob;
use App\Models\ChinaWayBillRun;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

final class ChinaWayBillSubmissionService
{
    public const CONNECTION = 'china-waybills';
    public const QUEUE = 'china-waybills';

    public function __construct(
        private readonly ChinaWayBillRunService $runs
    ) {}

    public function submit(
        array $filters,
        string $source,
        ?int $requestedBy = null
    ): ?ChinaWayBillRun {
        if (
            $source === 'api' &&
            !self::requesterAuthorized($requestedBy)
        ) {
            throw new AuthorizationException(
                'China synchronization is not authorized.'
            );
        }

        if (
            !self::integrationEnabled() ||
            !app()->bound(ChinaWayBillRunImporter::class)
        ) {
            throw new RuntimeException(
                'Background China synchronization is unavailable.'
            );
        }

        $settings = config(
            'queue.connections.' . self::CONNECTION
        );

        if (
            !is_array($settings) ||
            ($settings['driver'] ?? null) !== 'database' ||
            ($settings['connection'] ?? null) !== null ||
            ($settings['after_commit'] ?? null) !== false ||
            ($settings['retry_after'] ?? null) !== 960
        ) {
            throw new RuntimeException(
                'China synchronization queue configuration is invalid.'
            );
        }

        $queue = Queue::connection(self::CONNECTION);

        if (
            !$queue instanceof DatabaseQueue ||
            $queue->getDatabase() !== DB::connection()
        ) {
            throw new RuntimeException(
                'China synchronization queue database is invalid.'
            );
        }

        // The job row and the run row must share the
        // same database transaction and connection.
        return DB::transaction(function () use (
            $filters,
            $source,
            $requestedBy,
            $queue
        ) {
            $run = $this->runs->createQueued(
                $filters,
                $source,
                $requestedBy
            );

            if ($run === null) {
                return null;
            }

            $queue->pushOn(
                self::QUEUE,
                new ChinaWayBillSyncJob($run->id)
            );

            return $run;
        });
    }

    /**
     * Reuse the existing staff permission policy.
     * Always load current account state from the database.
     */
    public static function requesterAuthorized(
        ?int $requestedBy
    ): bool {
        if ($requestedBy === null || $requestedBy < 1) {
            return false;
        }

        $user = User::query()->find($requestedBy);

        return $user instanceof User
            && (bool) $user->is_active
            && $user->hasPermission('packages.manage');
    }

    public static function integrationEnabled(): bool
    {
        return config('hfl_erpnext_auto.china_sync_enabled') === true
            && strtolower(trim(
                (string) config('china_waybill.mode')
            )) === 'real';
    }
}
