<?php

namespace App\Support;

/**
 * Whether queued jobs actually run in the background. With the "sync"
 * driver (QUEUE_CONNECTION=sync) a job runs inside the request and every
 * ->delay() is ignored, so a job that re-queues itself to wait (e.g.
 * Instagram processing a video) loops back-to-back without waiting.
 */
class QueueMode
{
    public const SYNC_MESSAGE = 'Antrian (queue) server berjalan mode sync (QUEUE_CONNECTION=sync), jadi OPUS tidak bisa menunggu Instagram memproses video. Minta admin server mengubah QUEUE_CONNECTION=database di .env, lalu jalankan php artisan config:cache dan php artisan queue:restart.';

    public static function isSync(): bool
    {
        $connection = config('queue.default');

        return config("queue.connections.{$connection}.driver", $connection) === 'sync';
    }
}
