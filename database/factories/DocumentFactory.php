<?php

namespace Database\Factories;

use App\Models\Document;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Document>
 */
class DocumentFactory extends Factory
{
    protected $model = Document::class;

    public function definition(): array
    {
        return [
            'user_id'       => User::factory(),
            'task_id'       => null,
            'document_type' => $this->faker->randomElement(['NID', 'Passport', 'Birth Certificate', 'Trade License']),
            'file_name'     => $this->faker->word() . '.pdf',
            'storage_path'  => 'vault/documents/' . Str::uuid() . '.pdf',
            'disk'          => 'local',
            'mime_type'     => 'application/pdf',
            'file_size'     => $this->faker->numberBetween(1024, 512000),
            'is_verified'   => false,
            'expiry_date'   => null,
        ];
    }

    public function verified(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_verified' => true,
        ]);
    }
}
