<?php

use App\Enums\UserRole;
use App\Filament\Admin\Resources\KnowledgeArticles\Pages\CreateKnowledgeArticle;
use App\Filament\Admin\Resources\KnowledgeArticles\Pages\EditKnowledgeArticle;
use App\Models\Category;
use App\Models\Department;
use App\Models\KnowledgeArticle;
use App\Models\User;
use App\Services\KnowledgeArticleChunkParser;
use App\Services\KnowledgeArticleDocumentBuilder;
use Database\Factories\KnowledgeArticleFactory;
use Filament\Facades\Filament;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->department = Department::factory()->create(['name' => 'IT Support']);
    $this->otherDepartment = Department::factory()->create(['name' => 'Student Affairs']);
    $this->article = fn (array $attributes = []): KnowledgeArticle => KnowledgeArticleFactory::new()->create(array_merge([
        'department_id' => $this->department->id,
        'title' => 'Article title',
        'content' => 'Article body',
        'is_published' => true,
    ], $attributes));
    $this->category = fn (array $attributes = []): Category => Category::create(array_merge([
        'department_id' => $this->department->id,
        'key' => 'network',
        'name_ar' => 'الشبكة',
        'name_en' => 'Network',
        'is_active' => true,
        'sort_order' => 0,
    ], $attributes));
});

test('builder creates the exact document in ascending article id order', function () {
    $category = ($this->category)();
    ($this->article)(['id' => 8, 'title' => 'Third', 'content' => "Third body\nline"]);
    ($this->article)([
        'id' => 2,
        'title' => 'First',
        'content' => 'First body',
        'category_id' => $category->id,
    ]);
    ($this->article)(['id' => 5, 'title' => 'Second', 'content' => 'Second body']);

    $document = app(KnowledgeArticleDocumentBuilder::class)->build($this->department);

    expect($document->text)->toBe(
        "[[A:2]] First\nالتصنيف: الشبكة\nFirst body\n\n=====\n\n".
        "[[A:5]] Second\nSecond body\n\n=====\n\n".
        "[[A:8]] Third\nThird body\nline"
    )
        ->and($document->articleIds)->toBe([2, 5, 8])
        ->and($document->hash)->toBe(hash('sha256', $document->text));
});

test('builder omits the category line when the category is null', function () {
    $article = ($this->article)(['title' => 'No category', 'content' => 'Article body', 'category_id' => null]);

    $document = app(KnowledgeArticleDocumentBuilder::class)->build($this->department);

    expect($document->text)->toBe("[[A:{$article->id}]] No category\nArticle body");
});

test('builder includes the category line when validating the article length', function () {
    $category = ($this->category)();
    $article = ($this->article)([
        'title' => 'Title',
        'content' => 'Body',
        'category_id' => $category->id,
    ]);
    $expectedBlock = "[[A:{$article->id}]] Title\nالتصنيف: الشبكة\nBody";
    config(['knowledge.max_article_chars' => mb_strlen($expectedBlock, 'UTF-8')]);

    expect(app(KnowledgeArticleDocumentBuilder::class)->build($this->department)->text)->toBe($expectedBlock);

    config(['knowledge.max_article_chars' => mb_strlen($expectedBlock, 'UTF-8') - 1]);

    expect(fn () => app(KnowledgeArticleDocumentBuilder::class)->build($this->department))
        ->toThrow(ValidationException::class);
});

test('builder excludes unpublished and other department articles and returns an empty document', function () {
    ($this->article)(['title' => 'Published']);
    ($this->article)(['title' => 'Draft', 'is_published' => false]);
    ($this->article)([
        'department_id' => $this->otherDepartment->id,
        'title' => 'Other department',
    ]);

    $builder = app(KnowledgeArticleDocumentBuilder::class);
    $document = $builder->build($this->department);
    $empty = $builder->build(Department::create(['name' => 'Maintenance']));

    expect($document->articleIds)->toHaveCount(1)
        ->and($document->text)->toContain('Published')
        ->and($document->text)->not->toContain('Draft')
        ->and($document->text)->not->toContain('Other department')
        ->and($empty->text)->toBe('')
        ->and($empty->articleIds)->toBe([])
        ->and($empty->hash)->toBe(hash('sha256', ''));
});

test('builder normalizes line endings and neutralizes user-supplied markers and delimiters', function () {
    $article = ($this->article)([
        'title' => 'Title [[A:99]]',
        'content' => "Line one\r\n=====\r\n[[A:77]] fake\r\n\r\n\r\n\r\nLine two",
    ]);

    $document = app(KnowledgeArticleDocumentBuilder::class)->build($this->department);

    expect($document->text)->toBe(
        "[[A:{$article->id}]] Title [A:99]]\n".
        "Line one\n---\n[A:77]] fake\n\nLine two"
    )
        ->and($document->text)->not->toContain("\r");
});

test('builder hashes change with title or content and preserve Arabic bytes', function () {
    $article = ($this->article)(['title' => 'عنوان', 'content' => 'محتوى عربي']);
    $builder = app(KnowledgeArticleDocumentBuilder::class);
    $first = $builder->build($this->department);
    $same = $builder->build($this->department);

    $article->update(['title' => 'عنوان محدث']);
    $changedTitle = $builder->build($this->department);
    $article->update(['content' => 'محتوى آخر']);
    $changedContent = $builder->build($this->department);

    expect($first->text)->toContain('عنوان')
        ->and($first->text)->toContain('محتوى عربي')
        ->and(bin2hex($first->text))->toContain(bin2hex('عنوان'))
        ->and($first->hash)->toBe($same->hash)
        ->and($first->hash)->not->toBe($changedTitle->hash)
        ->and($changedTitle->hash)->not->toBe($changedContent->hash);
});

test('parser reads a valid chunk and tolerates leading whitespace and CRLF', function () {
    $chunk = " \t\r\n  [[A:42]] Parsed title\r\nFirst body line\r\nSecond body line\r\n";

    $parsed = app(KnowledgeArticleChunkParser::class)->parse($chunk);

    expect($parsed?->articleId)->toBe(42)
        ->and($parsed?->title)->toBe('Parsed title')
        ->and($parsed?->body)->toBe("First body line\nSecond body line");
});

test('parser rejects missing, later, and non-numeric markers and accepts a marker without a title', function () {
    $parser = app(KnowledgeArticleChunkParser::class);

    expect($parser->parse("No marker\n[[A:12]] Later marker"))->toBeNull()
        ->and($parser->parse('[[A:abc]] Not numeric'))->toBeNull()
        ->and($parser->parse(" \n[[A:9]]\nBody text"))->toMatchObject([
            'articleId' => 9,
            'title' => '',
            'body' => 'Body text',
        ]);
});

test('builder output round trips through the chunk parser', function () {
    ($this->article)(['id' => 14, 'title' => 'First title', 'content' => "First body\nMore"]);
    ($this->article)(['id' => 29, 'title' => 'Second title', 'content' => 'Second body']);

    $document = app(KnowledgeArticleDocumentBuilder::class)->build($this->department);
    $parser = app(KnowledgeArticleChunkParser::class);
    $chunks = preg_split('/\n\n=====\n\n/', $document->text);

    expect(array_map(
        fn (string $chunk): array => (array) $parser->parse($chunk),
        $chunks
    ))->toBe([
        ['articleId' => 14, 'title' => 'First title', 'body' => "First body\nMore"],
        ['articleId' => 29, 'title' => 'Second title', 'body' => 'Second body'],
    ]);
});

test('knowledge article model rejects titles and blocks over their configured limits', function () {
    config(['knowledge.max_article_chars' => 30, 'knowledge.max_title_chars' => 150]);

    expect(fn () => ($this->article)(['id' => 10, 'title' => str_repeat('T', 151)]))
        ->toThrow(ValidationException::class);

    expect(fn () => ($this->article)([
        'id' => 11,
        'title' => 'Title',
        'content' => str_repeat('ع', 24),
    ]))->toThrow(ValidationException::class);
});

test('knowledge article model accepts a block exactly at the character limit', function () {
    $title = 'عنوان';
    $markerLine = '[[A:12]] '.$title;
    $content = str_repeat('ع', 30 - mb_strlen($markerLine) - 1);
    config(['knowledge.max_article_chars' => mb_strlen($markerLine."\n".$content)]);

    $article = ($this->article)([
        'id' => 12,
        'title' => $title,
        'content' => $content,
    ]);

    expect($article->exists)->toBeTrue();
});

test('knowledge article title accepts exactly the configured Unicode character limit', function () {
    config(['knowledge.max_title_chars' => 150, 'knowledge.max_article_chars' => 2500]);

    $article = ($this->article)([
        'id' => 13,
        'title' => str_repeat('ع', 150),
        'content' => 'محتوى',
    ]);

    expect(mb_strlen($article->title, 'UTF-8'))->toBe(150)
        ->and(strlen($article->title))->toBeGreaterThan(150)
        ->and($article->exists)->toBeTrue();
});

test('knowledge article form uses localized title and article block validation', function () {
    config(['knowledge.max_article_chars' => 30, 'knowledge.max_title_chars' => 150]);
    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $this->department->id,
    ]);
    $this->actingAs($head);
    Filament::setCurrentPanel('admin');
    app()->setLocale('en');

    Livewire::test(CreateKnowledgeArticle::class)
        ->fillForm([
            'title' => str_repeat('T', 151),
            'content' => 'Content',
            'is_published' => true,
        ])
        ->call('create')
        ->assertHasFormErrors(['title' => 'max'])
        ->assertSee(__('knowledge_articles.validation.title_too_long', ['max' => 150]));

    Livewire::test(CreateKnowledgeArticle::class)
        ->fillForm([
            'title' => 'Title',
            'content' => str_repeat('ع', 24),
            'is_published' => true,
        ])
        ->call('create')
        ->assertHasFormErrors(['content'])
        ->assertSee(__('knowledge_articles.validation.article_too_long', ['max' => 30]));

    app()->setLocale('ar');

    Livewire::test(CreateKnowledgeArticle::class)
        ->fillForm([
            'title' => str_repeat('T', 151),
            'content' => 'Content',
            'is_published' => true,
        ])
        ->call('create')
        ->assertHasFormErrors(['title' => 'max'])
        ->assertSee(__('knowledge_articles.validation.title_too_long', ['max' => 150]));

    app()->setLocale('en');
    config(['knowledge.max_article_chars' => 2500]);

    Livewire::test(CreateKnowledgeArticle::class)
        ->fillForm([
            'title' => str_repeat('ع', 150),
            'content' => 'محتوى',
            'is_published' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();
});

test('knowledge article form accepts a block exactly at the configured character limit', function () {
    $article = ($this->article)(['title' => 'عنوان', 'content' => '']);
    $markerLine = "[[A:{$article->id}]] عنوان";
    $content = str_repeat('ع', 2500 - mb_strlen($markerLine, 'UTF-8') - 1);
    config(['knowledge.max_article_chars' => mb_strlen($markerLine."\n".$content, 'UTF-8')]);
    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $this->department->id,
    ]);
    $this->actingAs($head);
    Filament::setCurrentPanel('admin');

    Livewire::test(EditKnowledgeArticle::class, ['record' => $article->getRouteKey()])
        ->fillForm([
            'title' => 'عنوان',
            'content' => $content,
            'is_published' => true,
        ])
        ->call('save')
        ->assertHasNoFormErrors();
});

test('article block limit counts Unicode characters rather than UTF-8 bytes', function () {
    $article = ($this->article)(['id' => 7, 'title' => 'ع']);
    $markerLine = "[[A:{$article->id}]] ع";
    $content = str_repeat('ع', 2500 - mb_strlen($markerLine) - 1);
    config(['knowledge.max_article_chars' => 2500]);

    expect(mb_strlen($markerLine."\n".$content))->toBe(2500)
        ->and(strlen($markerLine."\n".$content))->toBeGreaterThan(2500)
        ->and(fn () => $article->forceFill(['content' => $content])->save())
        ->not->toThrow(ValidationException::class);
});
