<?php

namespace Database\Factories;

use App\Models\AiResult;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiResult>
 *
 * @see https://laravel.com/docs/12.x/eloquent-factories
 */
class AiResultFactory extends Factory
{
    protected $model = AiResult::class;

    public function definition(): array
    {
        return [
            'student_id' => User::factory(),
            'input_text' => fake()->sentence(),
            'raw_response' => ['result' => 'ok'],
            'parsed_data' => ['result' => 'ok'],
            'model' => 'test-model',
            'prompt_version' => 'test-v1',
            'status' => 'success',
            'latency_ms' => 100,
            'tokens_input' => 10,
            'tokens_output' => 5,
            'suggested_type' => 'issue',
            'suggested_priority' => 'medium',
            'summary' => fake()->sentence(),
            'confidence' => '0.9000',
        ];
    }

    public function success(): static
    {
        return $this->state(fn (): array => [
            'status' => 'success',
            'raw_response' => ['result' => 'ok'],
            'error_message' => null,
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn (): array => [
            'status' => 'failed',
            'raw_response' => null,
            'error_message' => 'Analysis failed.',
        ]);
    }
}
