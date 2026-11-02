<?php

use App\Enums\UserRole;
use App\Filament\Admin\Resources\KnowledgeArticles\Pages\CreateKnowledgeArticle;
use App\Models\Category;
use App\Models\Department;
use App\Models\KnowledgeArticle;
use App\Models\User;
use Filament\Facades\Filament;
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
        'name' => 'Accounts',
        'department_id' => $this->department->id,
    ]);
    $this->otherCategory = Category::create([
        'name' => 'Facilities',
        'department_id' => $this->otherDepartment->id,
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

    $page = new CreateKnowledgeArticle();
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
