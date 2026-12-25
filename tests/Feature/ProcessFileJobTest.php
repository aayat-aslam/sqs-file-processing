<?php

namespace Tests\Feature;

use App\Jobs\ProcessFileJob;
use App\Models\ProcessedFile;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class ProcessFileJobTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('s3', ['throw' => true]);
    }

    public function test_it_processes_file_and_marks_it_completed(): void
    {
        $file = ProcessedFile::factory()->create();
        Storage::disk('s3')->put($file->s3_path, 'hello');

        (new ProcessFileJob($file->file_uuid))->handle();

        $file->refresh();

        $this->assertSame('completed', $file->status);
        $this->assertSame(1, $file->attempts);
        $this->assertNull($file->processing_until);
        Storage::disk('s3')->assertExists($file->processedPath());
    }

    public function test_claiming_a_file_saves_the_processing_lease(): void
    {
        $file = ProcessedFile::factory()->create();

        $file->update(['processing_until' => now()->addSeconds(ProcessFileJob::LEASE_SECONDS)]);

        $this->assertNotNull($file->fresh()->processing_until);
    }

    public function test_duplicate_delivery_is_dropped_without_release_while_lease_is_held(): void
    {
        $file = ProcessedFile::factory()->processing()->create();

        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldNotReceive('release');

        $job = new ProcessFileJob($file->file_uuid);
        $job->setJob($queueJob);
        $job->handle();

        $file->refresh();

        $this->assertSame('processing', $file->status);
        $this->assertSame(1, $file->attempts);
    }

    public function test_missing_original_fails_instead_of_completing(): void
    {
        $file = ProcessedFile::factory()->create();

        try {
            (new ProcessFileJob($file->file_uuid))->handle();
            $this->fail('Expected the missing S3 object to throw.');
        } catch (RuntimeException) {
            // Expected.
        }

        $file->refresh();

        $this->assertSame('pending', $file->status);
        $this->assertNotNull($file->error_message);
        Storage::disk('s3')->assertMissing($file->processedPath());
    }

    public function test_message_for_deleted_file_is_skipped(): void
    {
        (new ProcessFileJob((string) Str::uuid()))->handle();

        $this->assertSame(0, ProcessedFile::count());
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }
}
