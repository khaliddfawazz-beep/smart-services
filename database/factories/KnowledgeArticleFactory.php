<?php

namespace Database\Factories;

use App\Models\Department;
use App\Models\KnowledgeArticle;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KnowledgeArticle>
 *
 * @see https://laravel.com/docs/12.x/eloquent-factories
 */
class KnowledgeArticleFactory extends Factory
{
    protected $model = KnowledgeArticle::class;

    public function definition(): array
    {
        return [
            'department_id' => Department::factory(),
            'title' => fake()->sentence(),
            'category_id' => null,
            'content' => fake()->paragraph(),
            'is_published' => true,
        ];
    }
}
