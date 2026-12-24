<?php

namespace App\Console\Commands;

use App\Jobs\ProcessFileJob;
use App\Models\OutboxMessage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PublishOutboxMessages extends Command
{
    protected $signature = 'outbox:publish';

    protected $description = 'Publish pending outbox messages to SQS';

    public function handle(): int
    {
        $messages = DB::transaction(function () {
            $messages = OutboxMessage::query()
                ->whereNull('published_at')
                ->where(function ($query) {
                    $query->whereNull('locked_until')
                        ->orWhere('locked_until', '<', now());
                })
                ->orderBy('id')
                ->lock('FOR UPDATE SKIP LOCKED')
                ->limit(50)
                ->get();

            foreach ($messages as $message) {
                $message->update([
                    'locked_until' => now()->addMinutes(2),
                ]);
            }

            return $messages;
        });

        foreach ($messages as $message) {
            try {
                ProcessFileJob::dispatch(
                    $message->file_uuid
                )->onQueue('file-processing');

                $message->update([
                    'published_at' => now(),
                    'locked_until' => null,
                ]);
            } catch (\Throwable $exception) {
                Log::error('Outbox publishing failed', [
                    'message_id' => $message->id,
                    'file_uuid' => $message->file_uuid,
                    'error' => $exception->getMessage(),
                ]);

                // The lock expires, allowing another publishing attempt.
            }
        }

        return self::SUCCESS;
    }
}
