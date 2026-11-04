<?php

namespace Modules\CloudCode\app\Jobs;

use App\Exceptions\CloudCode\CloudCodeDisabledException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessCloudCodeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public int $appId,
        public string $functionName,
        public array $payload = [],
    ) {}

    public function handle(): void
    {
        throw new CloudCodeDisabledException;
    }
}
