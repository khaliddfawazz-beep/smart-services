<?php

namespace App\Console\Commands;

use App\Models\PendingUpload;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * @see https://laravel.com/docs/12.x/artisan#registering-commands
 */
class PrunePendingUploads extends Command
{
    protected $signature = 'uploads:prune';

    protected $description = 'Delete expired, unclaimed request uploads.';

    public function handle(): int
    {
        $deleted = 0;

        PendingUpload::query()
            ->whereNull('claimed_at')
            ->where('expires_at', '<=', now())
            ->chunkById(100, function ($uploads) use (&$deleted): void {
                foreach ($uploads as $upload) {
                    if (! Storage::disk('attachments')->delete($upload->path)) {
                        throw new RuntimeException("The pending upload file [{$upload->path}] could not be deleted.");
                    }

                    if (! $upload->delete()) {
                        throw new RuntimeException("The pending upload [{$upload->id}] could not be deleted.");
                    }

                    $deleted++;
                }
            });

        $this->info("Deleted {$deleted} expired pending uploads.");

        return self::SUCCESS;
    }
}
