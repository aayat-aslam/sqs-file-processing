<?php

namespace Tests\Feature;

use App\Models\OutboxMessage;
use App\Models\ProcessedFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FileApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('s3');
    }

    public function test_upload_stores_file_and_outbox_message(): void
    {
        $response = $this->postJson('/api/files', [
            'file' => UploadedFile::fake()->create('report.pdf', 100),
        ]);

        $response->assertAccepted()->assertJsonPath('status', 'pending');

        $file = ProcessedFile::sole();

        Storage::disk('s3')->assertExists($file->s3_path);
        $this->assertSame(1, OutboxMessage::where('file_uuid', $file->file_uuid)->count());
    }

    public function test_upload_with_same_idempotency_key_returns_existing_file(): void
    {
        $headers = ['Idempotency-Key' => 'upload-key-123'];

        $first = $this->postJson('/api/files', [
            'file' => UploadedFile::fake()->create('report.pdf', 100),
        ], $headers)->assertAccepted();

        $second = $this->postJson('/api/files', [
            'file' => UploadedFile::fake()->create('report.pdf', 100),
        ], $headers)->assertOk();

        $this->assertSame($first->json('file_uuid'), $second->json('file_uuid'));
        $this->assertSame(1, ProcessedFile::count());
        $this->assertSame(1, OutboxMessage::count());
        $this->assertCount(1, Storage::disk('s3')->allFiles());
    }

    public function test_index_lists_files_newest_first(): void
    {
        $older = ProcessedFile::factory()->create();
        $newer = ProcessedFile::factory()->completed()->create();

        $this->getJson('/api/files')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.file_uuid', $newer->file_uuid)
            ->assertJsonPath('data.1.file_uuid', $older->file_uuid);
    }

    public function test_show_returns_file(): void
    {
        $file = ProcessedFile::factory()->create();

        $this->getJson("/api/files/{$file->file_uuid}")
            ->assertOk()
            ->assertJsonPath('data.file_uuid', $file->file_uuid);
    }

    public function test_download_returns_signed_url_for_completed_file(): void
    {
        Storage::disk('s3')->buildTemporaryUrlsUsing(
            fn (string $path): string => "https://s3.test/{$path}?signed"
        );

        $file = ProcessedFile::factory()->completed()->create();

        $this->getJson("/api/files/{$file->file_uuid}/download")
            ->assertOk()
            ->assertJsonPath('download_url', "https://s3.test/processed/{$file->file_uuid}/result.txt?signed");
    }

    public function test_download_is_rejected_until_file_is_completed(): void
    {
        $file = ProcessedFile::factory()->create();

        $this->getJson("/api/files/{$file->file_uuid}/download")->assertConflict();
    }

    public function test_retry_requeues_failed_file(): void
    {
        $file = ProcessedFile::factory()->failed()->create();

        $this->postJson("/api/files/{$file->file_uuid}/retry")
            ->assertAccepted()
            ->assertJsonPath('data.status', 'pending');

        $this->assertNull($file->fresh()->error_message);
        $this->assertSame(1, OutboxMessage::where('file_uuid', $file->file_uuid)->count());
    }

    public function test_retry_is_rejected_for_file_that_has_not_failed(): void
    {
        $file = ProcessedFile::factory()->processing()->create();

        $this->postJson("/api/files/{$file->file_uuid}/retry")->assertConflict();

        $this->assertSame(0, OutboxMessage::count());
    }
}
