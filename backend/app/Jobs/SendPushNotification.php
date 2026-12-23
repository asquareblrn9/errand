<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\FcmService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Deliver a push notification to some users' devices, off the request path.
 */
class SendPushNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var int[] seconds between retries */
    public array $backoff = [10, 60];

    /**
     * @param  string[]  $userIds
     */
    public function __construct(
        public readonly array $userIds,
        public readonly string $title,
        public readonly string $body,
        public readonly array $data = [],
        public readonly string $sound = 'default',
    ) {}

    public function handle(FcmService $fcm): void
    {
        $fcm->sendToUsers($this->userIds, $this->title, $this->body, $this->data, $this->sound);
    }
}
