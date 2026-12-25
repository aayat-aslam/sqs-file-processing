<?php

namespace Tests\Feature;

use App\Models\OutboxMessage;
use App\Models\ProcessedFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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
        ], ['Idempotency-Key' => (string) Str::uuid()]);

        $response->assertAccepted()->assertJsonPath('data.status', 'pending');

        $file = ProcessedFile::sole();

        Storage::disk('s3')->assertExists($file->s3_path);
        $this->assertSame(1, OutboxMessage::where('file_uuid', $file->file_uuid)->count());
    }

    public function test_upload_requires_uuid_idempotency_key(): void
    {
        $this->postJson('/api/files', [
            'file' => UploadedFile::fake()->create('report.pdf', 100),
        ], ['Idempotency-Key' => 'not-a-uuid'])->assertUnprocessable();

        $this->assertSame(0, ProcessedFile::count());
        $this->assertSame([], Storage::disk('s3')->allFiles());
    }

    public function test_upload_with_same_idempotency_key_returns_existing_file(): void
    {
        $headers = ['Idempotency-Key' => (string) Str::uuid()];
        $file = UploadedFile::fake()->createWithContent('report.txt', 'same contents');

        $first = $this->postJson('/api/files', ['file' => $file], $headers)->assertAccepted();

        $second = $this->postJson('/api/files', ['file' => $file], $headers)->assertOk();

        $this->assertSame($first->json('data.file_uuid'), $second->json('data.file_uuid'));
        $this->assertSame(1, ProcessedFile::count());
        $this->assertSame(1, OutboxMessage::count());
        $this->assertCount(1, Storage::disk('s3')->allFiles());
    }

    public function test_upload_with_same_idempotency_key_but_different_file_is_rejected(): void
    {
        $headers = ['Idempotency-Key' => (string) Str::uuid()];

        $this->postJson('/api/files', [
            'file' => UploadedFile::fake()->createWithContent('a.txt', 'first file'),
        ], $headers)->assertAccepted();

        $this->postJson('/api/files', [
            'file' => UploadedFile::fake()->createWithContent('b.txt', 'second file'),
        ], $headers)->assertConflict();

        $this->assertSame(1, ProcessedFile::count());
        $this->assertCount(1, Storage::disk('s3')->allFiles());
    }

    public function test_upload_uses_server_generated_uuid_for_storage_path(): void
    {
        $key = (string) Str::uuid();

        $this->postJson('/api/files', [
            'file' => UploadedFile::fake()->create('report.pdf', 100),
        ], ['Idempotency-Key' => $key])->assertAccepted();

        $file = ProcessedFile::sole();

        $this->assertNotSame($key, $file->file_uuid);
        $this->assertSame("uploads/{$file->file_uuid}/original", $file->s3_path);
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

    public function test_index_includes_status_counts_across_all_pages(): void
    {
        ProcessedFile::factory()->count(22)->create();
        ProcessedFile::factory()->completed()->count(3)->create();
        ProcessedFile::factory()->failed()->create();

        $this->getJson('/api/files')
            ->assertOk()
            ->assertJsonCount(20, 'data')
            ->assertJsonPath('meta.total', 26)
            ->assertJsonPath('meta.status_counts', [
                'pending' => 22,
                'processing' => 0,
                'completed' => 3,
                'failed' => 1,
            ]);
    }

    public function test_show_returns_file(): void
    {
        $file = ProcessedFile::factory()->create();

        $this->getJson("/api/files/{$file->file_uuid}")
            ->assertOk()
            ->assertJsonPath('data.file_uuid', $file->file_uuid);
    }

    public function test_download_returns_signed_attachment_url_for_original_file(): void
    {
        Storage::disk('s3')->buildTemporaryUrlsUsing(
            fn (string $path, $expiration, array $options): string => "https://s3.test/{$path}?disposition=".rawurlencode($options['ResponseContentDisposition'] ?? '')
        );

        $file = ProcessedFile::factory()->completed()->create(['original_name' => 'Annual Report.pdf']);
        Storage::disk('s3')->put($file->s3_path, 'original contents');

        $response = $this->getJson("/api/files/{$file->file_uuid}/download")
            ->assertOk()
            ->assertJsonPath('filename', 'Annual Report.pdf');

        $this->assertStringStartsWith("https://s3.test/{$file->s3_path}?", $response->json('download_url'));
        $this->assertStringContainsString(
            rawurlencode('attachment; filename="Annual Report.pdf"'),
            $response->json('download_url')
        );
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

    public function test_delete_removes_file_from_s3_and_database(): void
    {
        $file = ProcessedFile::factory()->completed()->create();
        Storage::disk('s3')->put($file->s3_path, 'original');
        Storage::disk('s3')->put($file->processedPath(), 'result');
        OutboxMessage::create([
            'message_uuid' => (string) Str::uuid(),
            'file_uuid' => $file->file_uuid,
            'payload' => ['file_uuid' => $file->file_uuid],
        ]);

        $this->deleteJson("/api/files/{$file->file_uuid}")->assertOk();

        Storage::disk('s3')->assertMissing($file->s3_path);
        Storage::disk('s3')->assertMissing($file->processedPath());
        $this->assertModelMissing($file);
        $this->assertSame(0, OutboxMessage::count());
    }

    public function test_delete_works_when_file_has_no_processed_output(): void
    {
        $file = ProcessedFile::factory()->create();
        Storage::disk('s3')->put($file->s3_path, 'original');

        $this->deleteJson("/api/files/{$file->file_uuid}")->assertOk();

        Storage::disk('s3')->assertMissing($file->s3_path);
        $this->assertModelMissing($file);
    }

    public function test_delete_is_rejected_while_a_worker_holds_the_lease(): void
    {
        $file = ProcessedFile::factory()->processing()->create();
        Storage::disk('s3')->put($file->s3_path, 'original');

        $this->deleteJson("/api/files/{$file->file_uuid}")->assertConflict();

        Storage::disk('s3')->assertExists($file->s3_path);
        $this->assertModelExists($file);
    }

    public function test_delete_is_allowed_when_processing_lease_expired(): void
    {
        $file = ProcessedFile::factory()->processing()->create(['processing_until' => now()->subMinute()]);

        $this->deleteJson("/api/files/{$file->file_uuid}")->assertOk();

        $this->assertModelMissing($file);
    }

    public function test_delete_unknown_file_returns_not_found(): void
    {
        $this->deleteJson('/api/files/'.Str::uuid())->assertNotFound();
    }

    public function test_image_files_have_a_thumbnail_url_and_other_files_do_not(): void
    {
        $image = ProcessedFile::factory()->create(['original_name' => 'photo.JPG']);
        $document = ProcessedFile::factory()->create(['original_name' => 'report.pdf']);

        $this->getJson("/api/files/{$image->file_uuid}")
            ->assertOk()
            ->assertJsonPath('data.thumbnail_url', route('files.thumbnail', $image->file_uuid));

        $this->getJson("/api/files/{$document->file_uuid}")
            ->assertOk()
            ->assertJsonPath('data.thumbnail_url', null);
    }

    public function test_thumbnail_redirects_to_signed_inline_image_url(): void
    {
        Storage::disk('s3')->buildTemporaryUrlsUsing(
            fn (string $path, $expiration, array $options): string => "https://s3.test/{$path}?".http_build_query($options)
        );

        $file = ProcessedFile::factory()->create(['original_name' => 'logo.svg']);

        $response = $this->get("/api/files/{$file->file_uuid}/thumbnail");

        $response->assertRedirect("https://s3.test/{$file->s3_path}?".http_build_query([
            'ResponseContentType' => 'image/svg+xml',
            'ResponseContentDisposition' => 'inline',
        ]));
        $this->assertStringContainsString('max-age=540', $response->headers->get('Cache-Control'));
    }

    public function test_thumbnail_is_not_available_for_non_image_files(): void
    {
        $file = ProcessedFile::factory()->create(['original_name' => 'archive.zip']);

        $this->getJson("/api/files/{$file->file_uuid}/thumbnail")->assertNotFound();
    }
}
