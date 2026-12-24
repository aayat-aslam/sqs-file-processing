<?php

namespace Database\Factories;

use App\Models\ProcessedFile;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ProcessedFile>
 */
class ProcessedFileFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $fileUuid = (string) Str::uuid();

        return [
            'file_uuid' => $fileUuid,
            'idempotency_key' => (string) Str::uuid(),
            'file_checksum' => hash('sha256', $fileUuid),
            'original_name' => fake()->word().'.pdf',
            's3_path' => "uploads/{$fileUuid}/original",
            'status' => 'pending',
            'attempts' => 0,
        ];
    }

    public function processing(): static
    {
        return $this->state(fn (): array => [
            'status' => 'processing',
            'attempts' => 1,
            'processing_until' => now()->addMinutes(3),
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn (): array => [
            'status' => 'completed',
            'attempts' => 1,
            'processed_at' => now(),
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn (): array => [
            'status' => 'failed',
            'attempts' => 5,
            'error_message' => 'Processing failed.',
        ]);
    }
}
