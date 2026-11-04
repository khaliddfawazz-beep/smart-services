<?php

namespace Database\Factories;

use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Models\Category;
use App\Models\Department;
use App\Models\ServiceRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use RuntimeException;

/**
 * @extends Factory<ServiceRequest>
 *
 * @see https://laravel.com/docs/12.x/eloquent-factories
 */
class ServiceRequestFactory extends Factory
{
    protected $model = ServiceRequest::class;

    public function definition(): array
    {
        $status = fake()->randomElement(RequestStatus::cases());

        return [
            'student_id' => User::factory(),
            'title' => fake()->sentence(),
            'description' => fake()->paragraph(),
            'type' => fake()->boolean(25) ? null : fake()->randomElement(RequestType::cases()),
            'priority' => fake()->randomElement(RequestPriority::cases()),
            'status' => $status,
            'current_department_id' => Department::factory(),
            'department_assigned_at' => now(),
            'redirect_count' => 0,
            'resolved_at' => $status === RequestStatus::RESOLVED ? now() : null,
            'closed_at' => $status === RequestStatus::CLOSED ? now() : null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (ServiceRequest $request): void {
            if ($request->category_id !== null) {
                return;
            }

            if (! $request->current_department_id) {
                throw new RuntimeException('A service request factory requires a current department.');
            }

            $category = Category::query()
                ->active()
                ->where('department_id', $request->current_department_id)
                ->first();

            if (! $category) {
                $category = Category::query()->firstOrCreate(
                    [
                        'department_id' => $request->current_department_id,
                        'key' => 'factory_other',
                    ],
                    [
                        'name_ar' => 'أخرى',
                        'name_en' => 'Other',
                        'is_active' => true,
                        'sort_order' => 0,
                    ],
                );
            }

            $request->category_id = $category->getKey();
        });
    }
}
