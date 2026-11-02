<?php

use App\Enums\UserRole;
use App\Filament\Admin\Resources\KnowledgeArticles\Pages\CreateKnowledgeArticle;
use App\Models\Category;
use App\Models\Department;
use App\Models\KnowledgeArticle;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Livewire\Livewire;

uses()->group('safety-net');

beforeEach(function () {
    $this->department = Department::create(['name' => 'IT Support']);
    $this->otherDepartment = Department::create(['name' => 'Student Affairs']);
    $this->head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $this->department->id,
    ]);
    $this->otherHead = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $this->otherDepartment->id,
    ]);
    $this->ownCategory = Category::create([
        'key' => 'accounts',
        'department_id' => $this->department->id,
        'name_ar' => 'الحسابات',
        'name_en' => 'Accounts',
    ]);
    $this->otherCategory = Category::create([
        'key' => 'facilities',
        'department_id' => $this->otherDepartment->id,
        'name_ar' => 'المرافق',
        'name_en' => 'Facilities',
    ]);
    $this->ownArticle = KnowledgeArticle::forceCreate([
        'department_id' => $this->department->id,
        'title' => 'IT guide',
        'category_id' => $this->ownCategory->id,
        'content' => 'IT article content',
        'is_published' => true,
        'created_by' => $this->head->id,
        'updated_by' => $this->head->id,
    ]);
    $this->otherArticle = KnowledgeArticle::forceCreate([
        'department_id' => $this->otherDepartment->id,
        'title' => 'Facilities guide',
        'category_id' => $this->otherCategory->id,
        'content' => 'Facilities article content',
        'is_published' => true,
        'created_by' => $this->otherHead->id,
        'updated_by' => $this->otherHead->id,
    ]);
});

test('department heads cannot view, edit, or delete another department article', function () {
    expect($this->head->can('view', $this->otherArticle))->toBeFalse()
        ->and($this->head->can('update', $this->otherArticle))->toBeFalse()
        ->and($this->head->can('delete', $this->otherArticle))->toBeFalse()
        ->and($this->head->can('view', $this->ownArticle))->toBeTrue();
});

test('forged article ownership fields are replaced with the authenticated head values', function () {
    $this->actingAs($this->head);

    $page = new CreateKnowledgeArticle;
    $method = new ReflectionMethod($page, 'handleRecordCreation');
    $method->setAccessible(true);
    $article = $method->invoke($page, [
        'title' => 'Forged payload article',
        'category_id' => $this->ownCategory->id,
        'content' => 'Submitted content',
        'is_published' => true,
        'department_id' => $this->otherDepartment->id,
        'created_by' => $this->otherHead->id,
        'updated_by' => $this->otherHead->id,
    ]);

    expect($article->department_id)->toBe($this->department->id)
        ->and($article->created_by)->toBe($this->head->id)
        ->and($article->updated_by)->toBe($this->head->id);
});

test('category relationship rejects categories owned by another department', function () {
    $this->actingAs($this->head);
    Filament::setCurrentPanel('admin');

    Livewire::test(CreateKnowledgeArticle::class)
        ->fillForm([
            'title' => 'Invalid category article',
            'category_id' => $this->otherCategory->id,
            'content' => 'Content',
            'is_published' => true,
        ])
        ->call('create')
        ->assertHasFormErrors(['category_id']);

    expect(KnowledgeArticle::query()->where('title', 'Invalid category article')->exists())->toBeFalse();
});

test('knowledge article category options contain only active department categories ordered by sort order', function () {
    $this->laterCategory = Category::create([
        'key' => 'software',
        'department_id' => $this->department->id,
        'name_ar' => 'البرمجيات',
        'name_en' => 'Software',
        'sort_order' => 2,
    ]);
    Category::create([
        'key' => 'inactive',
        'department_id' => $this->department->id,
        'name_ar' => 'غير نشط',
        'name_en' => 'Inactive',
        'is_active' => false,
        'sort_order' => 1,
    ]);

    $this->actingAs($this->head);
    Filament::setCurrentPanel('admin');
    $originalLocale = app()->getLocale();

    try {
        app()->setLocale('en');

        Livewire::test(CreateKnowledgeArticle::class)
            ->assertFormFieldExists('category_id', fn (Select $field): bool => (
                $field->getOptions() === [
                    $this->ownCategory->id => 'Accounts',
                    $this->laterCategory->id => 'Software',
                ]
            ));
    } finally {
        app()->setLocale($originalLocale);
    }
});
