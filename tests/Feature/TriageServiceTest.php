<?php

use App\Enums\RequestPriority;
use App\Enums\RequestType;
use App\Enums\TriageStatus;
use App\Models\AiResult;
use App\Models\Category;
use App\Models\Department;
use App\Models\ServiceRequest;
use App\Services\Dify\DifyGateway;
use App\Services\Dify\Exceptions\DifyException;
use App\Services\Dify\Exceptions\DifyExceptionKind;
use App\Services\Dify\WorkflowResult;
use App\Services\Triage\SafetyKeywordDetector;
use App\Services\Triage\TriageCatalogBuilder;
use App\Services\Triage\TriageInput;
use App\Services\Triage\TriageService;
use Database\Seeders\CategorySeeder;
use Database\Seeders\DepartmentSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\FakeDifyGateway;

function triageOutputFor(Department $department, Category $category, array $overrides = []): array
{
    return array_replace([
        'department_slug' => $department->slug,
        'category_key' => $category->key,
        'type' => RequestType::ISSUE->value,
        'priority' => RequestPriority::HIGH->value,
        'safety_risk' => false,
        'summary' => 'A safe summary',
        'needs_manual_review' => false,
    ], $overrides);
}

function triageServiceUsing(FakeDifyGateway $gateway): TriageService
{
    app()->instance(DifyGateway::class, $gateway);

    return app(TriageService::class);
}

function seedTriageCatalog(): void
{
    test()->seed([DepartmentSeeder::class, CategorySeeder::class]);
}

test('safety detector flags Arabic, English, normalized variants, and returns matched configured terms', function () {
    $detector = app(SafetyKeywordDetector::class);

    expect($detector->detect('ريحة غاز قوية بالمطبخ'))->not->toBeEmpty()
        ->and($detector->detect('في شرر طالع من القابس'))->not->toBeEmpty()
        ->and($detector->detect('فيه حريق بالمخبر'))->not->toBeEmpty()
        ->and($detector->detect('I smell gas near the lab'))->not->toBeEmpty()
        ->and($detector->detect('رَائِحَة غَاز في المختبر'))->not->toBeEmpty()
        ->and($detector->detect('ريحة غاز قوية بالمطبخ'))->toContain('ريحة غاز');
});

test('safety detector ignores unrelated reports and matches configured terms as whole words', function () {
    $detector = app(SafetyKeywordDetector::class);

    expect($detector->detect('الكهربا طافت بالغرفة 204'))->toBe([])
        ->and($detector->detect('النت مقطوع في مخبر 3'))->toBe([])
        ->and($detector->detect('بدي شهادة تسجيل ترم'))->toBe([])
        ->and($detector->detect('المكيف ما عم يبرد'))->toBe([])
        ->and($detector->detect('منارة الجامعة'))->toBe([]);
});

test('safety detector honors a configured term override', function () {
    config(['ai.safety.terms' => ['custom hazard']]);

    expect(app(SafetyKeywordDetector::class)->detect('custom hazard now'))->toBe(['custom hazard'])
        ->and(app(SafetyKeywordDetector::class)->detect('ريحة غاز'))->toBe([]);
});

test('catalog builder emits compact ordered JSON from the active database catalog', function () {
    seedTriageCatalog();

    $builder = app(TriageCatalogBuilder::class);
    $departments = Department::query()
        ->with(['categories' => fn ($query) => $query->where('is_active', true)->orderBy('sort_order')->orderBy('id')])
        ->orderBy('id')
        ->get();
    $expected = $departments->map(fn (Department $department) => [
        'slug' => $department->slug,
        'description' => $department->description,
        'categories' => $department->categories->pluck('key')->all(),
    ])->all();

    expect($builder->build())->toBe($expected)
        ->and($builder->toJson())->toBe(json_encode($expected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))
        ->and($builder->toJson())->not->toContain('\\u')
        ->and(json_decode($builder->toJson(), true, flags: JSON_THROW_ON_ERROR))->toBe($expected);
});

test('catalog builder trims caps and omits empty descriptions and excludes inactive categories', function () {
    seedTriageCatalog();
    config(['ai.catalog_description_max_chars' => 12]);

    $department = Department::query()->orderBy('id')->firstOrFail();
    $department->update(['description' => "  معلومات\x01 تقنية مطولة جداً  "]);
    $category = $department->categories()->firstOrFail();
    $inactive = $department->categories()->create([
        'key' => 'inactive_test',
        'name_ar' => 'غير نشطة',
        'name_en' => 'Inactive',
        'is_active' => false,
        'sort_order' => 0,
    ]);

    $built = app(TriageCatalogBuilder::class)->build();
    $departmentEntry = collect($built)->firstWhere('slug', $department->slug);

    expect(mb_strlen($departmentEntry['description']))->toBeLessThanOrEqual(12)
        ->and($departmentEntry['description'])->not->toContain("\x01")
        ->and($departmentEntry['categories'])->not->toContain($inactive->key)
        ->and($departmentEntry['categories'])->toContain($category->key);

    $department->update(['description' => '']);
    $emptyDescriptionEntry = collect(app(TriageCatalogBuilder::class)->build())->firstWhere('slug', $department->slug);
    expect($emptyDescriptionEntry)->not->toHaveKey('description');
});

test('catalog builder reflects database description changes', function () {
    seedTriageCatalog();
    $department = Department::query()->firstOrFail();
    $department->update(['description' => 'Updated by department head']);

    expect(collect(app(TriageCatalogBuilder::class)->build())->firstWhere('slug', $department->slug)['description'])
        ->toBe('Updated by department head');
});

test('catalog builder omits descriptions capped to empty', function () {
    seedTriageCatalog();
    config(['ai.catalog_description_max_chars' => 0]);
    $department = Department::query()->firstOrFail();

    expect(collect(app(TriageCatalogBuilder::class)->build())->firstWhere('slug', $department->slug))
        ->not->toHaveKey('description');
});

test('triage input composes labeled lines and omits an absent location', function () {
    expect((new TriageInput(' Broken Wi-Fi ', "  Room 12\nNeeds help  "))->studentText())
        ->toBe("Title: Broken Wi-Fi\nDescription: Room 12 Needs help")
        ->and((new TriageInput('Printer issue', 'Paper jam', 'Building A'))->studentText())
        ->toBe("Title: Printer issue\nDescription: Paper jam\nLocation: Building A");
});

test('triage input removes controls collapses whitespace and caps Arabic by characters', function () {
    config(['ai.max_input_chars' => 24]);
    $text = (new TriageInput("  مشكلة\x01 شبكة ", "  الواي فاي لا يعمل  ", "  المبنى   الأول  "))->studentText();

    expect($text)->not->toContain("\x01")
        ->and(preg_match('/\s{2,}/u', $text))->toBe(0)
        ->and(mb_strlen($text))->toBeLessThanOrEqual(24);
});

test('triage input rejects empty title and description', function () {
    expect(fn () => new TriageInput(" \t ", "\n "))
        ->toThrow(InvalidArgumentException::class);
});

test('triage service returns validated fields and calls the fake with catalog JSON and opaque student ID', function () {
    seedTriageCatalog();
    $department = Department::query()->firstOrFail();
    $category = $department->categories()->active()->firstOrFail();
    $output = triageOutputFor($department, $category, [
        'department_slug' => ' '.mb_strtoupper($department->slug).' ',
    ]);
    $gateway = new FakeDifyGateway(triageResult: new WorkflowResult($output, false, 'succeeded', 'run-42', null, 0.4, 17, 29));
    $beforeAiResults = AiResult::query()->count();
    $beforeRequests = ServiceRequest::query()->count();

    $result = triageServiceUsing($gateway)->analyze(new TriageInput('Wi-Fi issue', 'No connection'), 735);
    $expectedCatalog = app(TriageCatalogBuilder::class)->toJson();

    expect($result->status)->toBe(TriageStatus::SUCCESS)
        ->and($result->departmentSlug)->toBe($department->slug)
        ->and($result->categoryKey)->toBe($category->key)
        ->and($result->type)->toBe(RequestType::ISSUE)
        ->and($result->priority)->toBe(RequestPriority::HIGH)
        ->and($result->safetyRisk)->toBeFalse()
        ->and($result->matchedSafetyTerms)->toBe([])
        ->and($result->summary)->toBe('A safe summary')
        ->and($result->needsManualReview)->toBeFalse()
        ->and($result->issues)->toBe([])
        ->and($result->errorKind)->toBeNull()
        ->and($result->latencyMs)->toBe(29)
        ->and($result->workflowRunId)->toBe('run-42')
        ->and($result->totalTokens)->toBe(17)
        ->and($result->rawOutput)->toBe($output)
        ->and($gateway->calls)->toHaveCount(1)
        ->and($gateway->calls[0]['method'])->toBe('runTriage')
        ->and($gateway->calls[0]['arguments'][1])->toBe($expectedCatalog)
        ->and($gateway->calls[0]['arguments'][2])->toBe('student-735')
        ->and($gateway->calls[0]['arguments'][2])->not->toContain('@')
        ->and(AiResult::query()->count())->toBe($beforeAiResults)
        ->and(ServiceRequest::query()->count())->toBe($beforeRequests);
});

test('triage service rejects unknown department and category and invalid enum values', function () {
    seedTriageCatalog();
    [$department, $otherDepartment] = Department::query()->orderBy('id')->take(2)->get();
    $category = $department->categories()->active()->firstOrFail();
    $foreignCategory = $otherDepartment->categories()->active()->firstOrFail();

    $foreignCategoryResult = triageServiceUsing(new FakeDifyGateway(triageResult: new WorkflowResult(
        triageOutputFor($department, $category, ['category_key' => $foreignCategory->key]),
        false, null, null, null, null, null, 1,
    )))->analyze(new TriageInput('Title', 'Description'), 1);
    expect($foreignCategoryResult->categoryKey)->toBeNull()
        ->and($foreignCategoryResult->issues)->toContain('category_not_in_department');

    $caseMismatchResult = triageServiceUsing(new FakeDifyGateway(triageResult: new WorkflowResult(
        triageOutputFor($department, $category, ['category_key' => mb_strtoupper($category->key)]),
        false, null, null, null, null, null, 1,
    )))->analyze(new TriageInput('Title', 'Description'), 1);
    expect($caseMismatchResult->categoryKey)->toBeNull()
        ->and($caseMismatchResult->issues)->toContain('category_not_in_department');

    $inactive = $department->categories()->active()->firstOrFail();
    $inactive->update(['is_active' => false]);
    $invalidResult = triageServiceUsing(new FakeDifyGateway(triageResult: new WorkflowResult(
        triageOutputFor($department, $category, [
            'department_slug' => ' UNKNOWN ',
            'category_key' => $inactive->key,
            'type' => 'forged_type',
            'priority' => 'urgent',
        ]),
        false, null, null, null, null, null, 1,
    )))->analyze(new TriageInput('Title', 'Description'), 1);

    expect($invalidResult->departmentSlug)->toBeNull()
        ->and($invalidResult->categoryKey)->toBeNull()
        ->and($invalidResult->type)->toBeNull()
        ->and($invalidResult->priority)->toBeNull()
        ->and($invalidResult->issues)->toContain(
            'unknown_department',
            'category_not_in_department',
            'invalid_type',
            'invalid_priority',
        );
});

test('triage service combines model safety with the pre-check and sanitizes capped summaries', function () {
    seedTriageCatalog();
    config(['ai.summary_max_chars' => 6]);
    $department = Department::query()->firstOrFail();
    $category = $department->categories()->active()->firstOrFail();

    $precheckResult = triageServiceUsing(new FakeDifyGateway(triageResult: new WorkflowResult(
        triageOutputFor($department, $category, ['safety_risk' => false, 'summary' => ' <b>Summary</b> ']),
        false, null, null, null, null, null, 1,
    )))->analyze(new TriageInput('ريحة غاز', 'Strong smell'), 2);

    $modelResult = triageServiceUsing(new FakeDifyGateway(triageResult: new WorkflowResult(
        triageOutputFor($department, $category, ['safety_risk' => true]),
        false, null, null, null, null, null, 1,
    )))->analyze(new TriageInput('No danger', 'Routine issue'), 2);

    expect($precheckResult->safetyRisk)->toBeTrue()
        ->and($precheckResult->matchedSafetyTerms)->toContain('ريحة غاز')
        ->and($precheckResult->summary)->toBe('Summar')
        ->and($modelResult->safetyRisk)->toBeTrue()
        ->and($modelResult->matchedSafetyTerms)->toBe([]);
});

test('triage service converts an empty sanitized summary to null', function () {
    seedTriageCatalog();
    $department = Department::query()->firstOrFail();
    $category = $department->categories()->active()->firstOrFail();
    $result = triageServiceUsing(new FakeDifyGateway(triageResult: new WorkflowResult(
        triageOutputFor($department, $category, ['summary' => '<b></b>']),
        false, null, null, null, null, null, 1,
    )))->analyze(new TriageInput('Title', 'Description'), 7);

    expect($result->summary)->toBeNull();
});

test('triage service uses manual review for missing department and model request', function () {
    seedTriageCatalog();
    $department = Department::query()->firstOrFail();
    $category = $department->categories()->active()->firstOrFail();

    $missingDepartment = triageServiceUsing(new FakeDifyGateway(triageResult: new WorkflowResult(
        triageOutputFor($department, $category, ['department_slug' => 'missing']),
        false, null, null, null, null, null, 1,
    )))->analyze(new TriageInput('Title', 'Description'), 3);
    $requestedByModel = triageServiceUsing(new FakeDifyGateway(triageResult: new WorkflowResult(
        triageOutputFor($department, $category, ['needs_manual_review' => true]),
        false, null, null, null, null, null, 1,
    )))->analyze(new TriageInput('Title', 'Description'), 3);

    expect($missingDepartment->needsManualReview)->toBeTrue()
        ->and($requestedByModel->needsManualReview)->toBeTrue();
});

test('triage service maps fallback and structurally invalid output to safe results', function () {
    seedTriageCatalog();
    $department = Department::query()->firstOrFail();
    $category = $department->categories()->active()->firstOrFail();

    $fallback = triageServiceUsing(new FakeDifyGateway(triageResult: new WorkflowResult(
        ['fallback' => true], true, null, null, null, null, null, 5,
    )))->analyze(new TriageInput('ريحة غاز', 'Smoke'), 4);
    $invalid = triageServiceUsing(new FakeDifyGateway(triageResult: new WorkflowResult(
        ['department_slug' => $department->slug], false, null, null, null, null, null, 6,
    )))->analyze(new TriageInput('Title', 'Description'), 4);

    expect($fallback->status)->toBe(TriageStatus::FALLBACK)
        ->and($fallback->departmentSlug)->toBeNull()
        ->and($fallback->categoryKey)->toBeNull()
        ->and($fallback->type)->toBeNull()
        ->and($fallback->priority)->toBeNull()
        ->and($fallback->needsManualReview)->toBeTrue()
        ->and($fallback->safetyRisk)->toBeTrue()
        ->and($fallback->rawOutput)->toBe(['fallback' => true])
        ->and($invalid->status)->toBe(TriageStatus::INVALID_OUTPUT)
        ->and($invalid->departmentSlug)->toBeNull()
        ->and($invalid->needsManualReview)->toBeTrue();
});

test('triage service converts every Dify exception kind to a failed result without losing safety pre-check', function () {
    seedTriageCatalog();

    foreach (DifyExceptionKind::cases() as $kind) {
        $exception = new DifyException($kind, 'Gateway unavailable', latencyMs: 31, workflowRunId: 'failed-run');
        $result = triageServiceUsing(new FakeDifyGateway(triageException: $exception))
            ->analyze(new TriageInput('ريحة غاز', 'Strong smell'), 5);

        expect($result->status)->toBe(TriageStatus::FAILED)
            ->and($result->departmentSlug)->toBeNull()
            ->and($result->categoryKey)->toBeNull()
            ->and($result->type)->toBeNull()
            ->and($result->priority)->toBeNull()
            ->and($result->needsManualReview)->toBeTrue()
            ->and($result->safetyRisk)->toBeTrue()
            ->and($result->matchedSafetyTerms)->not->toBeEmpty()
            ->and($result->errorKind)->toBe($kind)
            ->and($result->latencyMs)->toBe(31)
            ->and($result->workflowRunId)->toBe('failed-run');
    }
});

test('triage logs contain only status and latency', function () {
    seedTriageCatalog();
    $department = Department::query()->firstOrFail();
    $category = $department->categories()->active()->firstOrFail();
    Log::spy();

    triageServiceUsing(new FakeDifyGateway(triageResult: new WorkflowResult(
        triageOutputFor($department, $category, ['summary' => 'Private summary']),
        false, null, null, null, null, null, 12,
    )))->analyze(new TriageInput('ريحة غاز and private student text', 'Private description'), 6);

    Log::shouldHaveReceived('info')->once()->with(
        'Triage analysis completed.',
        Mockery::on(fn (array $context): bool => $context === [
            'status' => 'success',
            'latency_ms' => 12,
        ]),
    );
});
