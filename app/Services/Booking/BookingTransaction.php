<?php

namespace App\Services\Booking;

use App\Exceptions\SlotTakenException;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Transaction entry point for the booking domain. On pgsql/Turso the DB's
 * row locks are the concurrency control (contracts/booking.md layer a). On
 * sqlite there are no row locks — PHP < 8.4 also cannot BEGIN IMMEDIATE
 * (Laravel only honors transaction_mode there), so concurrent DEFERRED
 * writers can deadlock instead of serializing. The contract's "single-
 * writer serialization makes the transaction itself the lock" is therefore
 * made explicit: an exclusive file lock serializes booking-domain
 * transactions per host before the DB transaction opens. No-op elsewhere.
 */
final class BookingTransaction
{
    private const LOCK_FILE = 'framework/booking-writer.lock';

    private function __construct() {}

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function run(Closure $work): mixed
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return DB::transaction($work);
        }

        $handle = fopen(storage_path(self::LOCK_FILE), 'c');

        if ($handle === false) {
            return DB::transaction($work);
        }

        flock($handle, LOCK_EX);

        try {
            return DB::transaction($work);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Booking-domain retries: the unique-index violation (layer c) must map
     * to the friendly SLOT_TAKEN error in every caller, never bubble as 500.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws Throwable
     */
    public static function runOrSlotTaken(Closure $work): mixed
    {
        try {
            return self::run($work);
        } catch (UniqueConstraintViolationException) {
            throw SlotTakenException::slotTaken();
        }
    }
}
