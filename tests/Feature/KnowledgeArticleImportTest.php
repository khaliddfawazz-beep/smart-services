<?php

use App\Enums\UserRole;
use App\Filament\Admin\Resources\KnowledgeArticles\Pages\CreateKnowledgeArticle;
use App\Http\Resources\CategoryResource;
use App\Models\Category;
use App\Models\Department;
use App\Models\KnowledgeArticle;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Filament\Forms\Components\Textarea;
use Livewire\Livewire;

beforeEach(function () {
    $this->department = Department::create([
        'name' => 'IT Support',
        'slug' => 'it_support',
    ]);
    $this->docxFiles = [];
});

afterEach(function () {
    foreach ($this->docxFiles as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

function knowledgeImportDocx(object $test, array $tables): string
{
    $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'knowledge-import-'.bin2hex(random_bytes(6)).'.docx';
    $test->docxFiles[] = $path;

    $tableXml = implode('', array_map(
        fn (array $rows): string => '<w:tbl>'.implode('', array_map(
            fn (array $row): string => '<w:tr>'.
                knowledgeImportCell($row[0]).
                knowledgeImportCell($row[1]).
                '</w:tr>',
            $rows,
        )).'</w:tbl>',
        $tables,
    ));

    $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'.
        '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'.
        '<w:body><w:p><w:r><w:t>المقالة 1 - ignored heading</w:t></w:r></w:p>'.
        $tableXml.
        '<w:sectPr/></w:body></w:document>';

    $zip = new ZipArchive;
    expect($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>'.
        '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'.
        '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'.
        '<Default Extension="xml" ContentType="application/xml"/>'.
        '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'.
        '</Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>'.
        '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.
        '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'.
        '</Relationships>');
    $zip->addFromString('word/document.xml', $documentXml);
    $zip->close();

    return $path;
}

function knowledgeImportCell(string|array $value): string
{
    $paragraphs = is_array($value) ? $value : [$value];
    $paragraphXml = '';

    foreach ($paragraphs as $paragraph) {
        $segments = explode("\n", str_replace(["\r\n", "\r"], "\n", $paragraph));
        $runs = '';

        foreach ($segments as $segmentIndex => $segment) {
            foreach (preg_split('//u', $segment, -1, PREG_SPLIT_NO_EMPTY) as $character) {
                $runs .= '<w:r><w:t xml:space="preserve">'.
                    htmlspecialchars($character, ENT_XML1 | ENT_QUOTES, 'UTF-8').
                    '</w:t></w:r>';
            }

            if ($segmentIndex < count($segments) - 1) {
                $runs .= '<w:r><w:br/></w:r>';
            }
        }

        $paragraphXml .= '<w:p>'.$runs.'</w:p>';
    }

    return '<w:tc>'.$paragraphXml.'</w:tc>';
}

function runKnowledgeImport(string $slug, string $path, array $options = []): array
{
    $arguments = array_merge([
        'department_slug' => $slug,
        'path' => $path,
    ], $options);
    $exitCode = Artisan::call('knowledge:import', $arguments);

    return [$exitCode, Artisan::output()];
}

function knowledgeArticleRows(array $values): array
{
    return array_map(
        fn (array $row): array => [$row[0], $row[1]],
        $values,
    );
}

test('import parses tables only, preserves Arabic and content breaks, and supports rows in any order', function () {
    Category::create([
        'key' => 'network',
        'department_id' => $this->department->id,
        'name_ar' => 'الشبكة',
        'name_en' => 'Network',
    ]);
    $path = knowledgeImportDocx($this, [
        knowledgeArticleRows([
            ['المحتوى *', ['السطر الأول', "السطر الثاني\nمع فاصل"]],
            ['التصنيف', 'الشبكة'],
            ['الـعـنوان   *', 'إرشادات الشبكة'],
            ['منشور', 'نعم (مفعّل)'],
            ['المصدر (للتوثيق فقط)', 'ملاحظة داخلية'],
        ]),
        knowledgeArticleRows([
            ['العنوان*', 'مقالة ثانية'],
            ['المحتوى*', 'محتوى ثانٍ'],
        ]),
        knowledgeArticleRows([
            ['المصدر (للتوثيق فقط)', 'مصدر ثالث'],
            ['منشور', 'لا'],
            ['التصنيف', 'شبكة'],
            ['المحتوى *', 'محتوى ثالث'],
            ['العنوان *', 'مقالة ثالثة'],
        ]),
    ]);

    [$exitCode, $output] = runKnowledgeImport('it_support', $path);
    $articles = KnowledgeArticle::query()->orderBy('id')->get();

    expect($exitCode)->toBe(0)
        ->and($articles)->toHaveCount(3)
        ->and($articles[0]->title)->toBe('إرشادات الشبكة')
        ->and($articles[0]->content)->toBe("السطر الأول\nالسطر الثاني\nمع فاصل")
        ->and($articles[0]->is_published)->toBeTrue()
        ->and($articles[0]->category_id)->toBe(Category::query()->where('key', 'network')->value('id'))
        ->and($articles[1]->is_published)->toBeTrue()
        ->and($articles[2]->is_published)->toBeFalse()
        ->and($articles[0]->created_by)->toBeNull()
        ->and($articles[0]->updated_by)->toBeNull()
        ->and($articles[0]->sync_status->value)->toBe('not_synced')
        ->and($output)->toContain('create')
        ->and($output)->not->toContain('ignored heading');
});

test('published values accept the documented variants and unknown values warn and become false', function () {
    $path = knowledgeImportDocx($this, [
        knowledgeArticleRows([
            ['العنوان *', 'مقالة نعم'],
            ['المحتوى *', 'محتوى'],
            ['منشور', 'yes'],
        ]),
        knowledgeArticleRows([
            ['العنوان *', 'مقالة لا'],
            ['المحتوى *', 'محتوى'],
            ['منشور', 'no'],
        ]),
        knowledgeArticleRows([
            ['العنوان *', 'مقالة true'],
            ['المحتوى *', 'محتوى'],
            ['منشور', 'TRUE'],
        ]),
        knowledgeArticleRows([
            ['العنوان *', 'مقالة صفر'],
            ['المحتوى *', 'محتوى'],
            ['منشور', '0'],
        ]),
        knowledgeArticleRows([
            ['العنوان *', 'مقالة غير معروفة'],
            ['المحتوى *', 'محتوى'],
            ['منشور', 'ربما'],
        ]),
    ]);

    [$exitCode, $output] = runKnowledgeImport('it_support', $path);
    $published = KnowledgeArticle::query()->orderBy('id')->pluck('is_published')->all();

    expect($exitCode)->toBe(0)
        ->and($published)->toBe([true, false, true, false, false])
        ->and($output)->toContain('unknown published value');
});

test('category matching prefers exact labels then unique contains matches and warns when there is no match', function () {
    $exact = Category::create([
        'key' => 'accounts',
        'department_id' => $this->department->id,
        'name_ar' => 'الحسابات',
        'name_en' => 'Accounts',
    ]);
    $contains = Category::create([
        'key' => 'tech-help',
        'department_id' => $this->department->id,
        'name_ar' => 'مساعدة تقنية',
        'name_en' => 'Technical Help',
    ]);
    $containsInLabel = Category::create([
        'key' => 'services',
        'department_id' => $this->department->id,
        'name_ar' => 'خدمات',
        'name_en' => 'Services',
    ]);
    $path = knowledgeImportDocx($this, [
        knowledgeArticleRows([
            ['العنوان *', 'مطابقة دقيقة'],
            ['المحتوى *', 'محتوى'],
            ['التصنيف', 'الحسابات'],
        ]),
        knowledgeArticleRows([
            ['العنوان *', 'مطابقة جزئية'],
            ['المحتوى *', 'محتوى'],
            ['التصنيف', 'مساعدة'],
        ]),
        knowledgeArticleRows([
            ['العنوان *', 'التصنيف ضمن التسمية'],
            ['المحتوى *', 'محتوى'],
            ['التصنيف', 'خدمات الحرم'],
        ]),
        knowledgeArticleRows([
            ['العنوان *', 'بدون تصنيف'],
            ['المحتوى *', 'محتوى'],
            ['التصنيف', 'تصنيف غير موجود'],
        ]),
    ]);

    [$exitCode, $output] = runKnowledgeImport('it_support', $path);
    $articles = KnowledgeArticle::query()->orderBy('id')->get();

    expect($exitCode)->toBe(0)
        ->and($articles[0]->category_id)->toBe($exact->id)
        ->and($articles[1]->category_id)->toBe($contains->id)
        ->and($articles[2]->category_id)->toBe($containsInLabel->id)
        ->and($articles[3]->category_id)->toBeNull()
        ->and($output)->toContain('تصنيف غير موجود')
        ->and($output)->toContain('الحسابات')
        ->and($output)->toContain('مساعدة تقنية');
});

test('existing normalized titles are skipped by default and updated only when changed', function () {
    $path = knowledgeImportDocx($this, [
        knowledgeArticleRows([
            ['العنوان *', 'دليل  الشبكة'],
            ['المحتوى *', 'المحتوى الأول'],
            ['التصنيف', 'شبكة'],
            ['منشور', 'نعم'],
            ['المصدر (للتوثيق فقط)', 'مصدر أول'],
        ]),
    ]);

    Category::create([
        'key' => 'network',
        'department_id' => $this->department->id,
        'name_ar' => 'الشبكة',
        'name_en' => 'Network',
    ]);
    $existing = KnowledgeArticle::forceCreate([
        'department_id' => $this->department->id,
        'title' => 'دليل الشبكة',
        'content' => 'قديم',
        'is_published' => false,
    ]);

    [$skipCode, $skipOutput] = runKnowledgeImport('it_support', $path);
    expect($skipCode)->toBe(0)
        ->and($skipOutput)->toContain('skip')
        ->and($existing->fresh()->content)->toBe('قديم');

    [$updateCode, $updateOutput] = runKnowledgeImport('it_support', $path, ['--update' => true]);
    $updated = $existing->fresh();
    expect($updateCode)->toBe(0)
        ->and($updateOutput)->toContain('update')
        ->and($updated->content)->toBe('المحتوى الأول')
        ->and($updated->is_published)->toBeTrue()
        ->and($updated->category_id)->toBe(Category::query()->where('key', 'network')->value('id'))
        ->and($updated->source_note)->toBe('مصدر أول');

    [$unchangedCode, $unchangedOutput] = runKnowledgeImport('it_support', $path, ['--update' => true]);
    expect($unchangedCode)->toBe(0)
        ->and($unchangedOutput)->toContain('skip')
        ->and(KnowledgeArticle::query()->count())->toBe(1);
});

test('running twice is idempotent and dry run writes nothing', function () {
    $path = knowledgeImportDocx($this, [
        knowledgeArticleRows([
            ['العنوان *', 'خطة الاستيراد'],
            ['المحتوى *', 'محتوى الخطة'],
        ]),
    ]);

    [$dryCode, $dryOutput] = runKnowledgeImport('it_support', $path, ['--dry-run' => true]);
    expect($dryCode)->toBe(0)
        ->and($dryOutput)->toContain('create')
        ->and(KnowledgeArticle::query()->count())->toBe(0);

    [$firstCode] = runKnowledgeImport('it_support', $path);
    [$secondCode, $secondOutput] = runKnowledgeImport('it_support', $path);

    expect($firstCode)->toBe(0)
        ->and($secondCode)->toBe(0)
        ->and($secondOutput)->toContain('skip')
        ->and(KnowledgeArticle::query()->count())->toBe(1);
});

test('over-limit articles and unrecognized tables report errors while valid tables continue', function () {
    config([
        'knowledge.max_article_chars' => 80,
        'knowledge.max_title_chars' => 20,
    ]);
    $path = knowledgeImportDocx($this, [
        knowledgeArticleRows([
            ['العنوان *', 'مقالة صالحة'],
            ['المحتوى *', 'محتوى قصير'],
        ]),
        knowledgeArticleRows([
            ['اسم غير معروف', 'قيمة'],
            ['حقل آخر', 'قيمة أخرى'],
        ]),
        knowledgeArticleRows([
            ['العنوان *', 'مقالة طويلة'],
            ['المحتوى *', str_repeat('م', 100)],
        ]),
        knowledgeArticleRows([
            ['العنوان *', str_repeat('ط', 21)],
            ['المحتوى *', 'محتوى قصير'],
        ]),
        knowledgeArticleRows([
            ['العنوان *', 'مقالة بعد الأخطاء'],
            ['المحتوى *', 'محتوى قصير'],
        ]),
    ]);

    [$exitCode, $output] = runKnowledgeImport('it_support', $path);

    expect($exitCode)->toBe(1)
        ->and(KnowledgeArticle::query()->pluck('title')->all())
        ->toBe(['مقالة صالحة', 'مقالة بعد الأخطاء'])
        ->and($output)->toContain('Table 2')
        ->and($output)->toContain('مقالة طويلة')
        ->and($output)->toContain(str_repeat('ط', 21))
        ->and($output)->toContain('error');
});

test('unknown department is rejected before the input file is opened', function () {
    [$exitCode, $output] = runKnowledgeImport('not-a-department', 'missing.docx');

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('not-a-department')
        ->and(KnowledgeArticle::query()->count())->toBe(0);
});

test('missing files and invalid docx archives return errors and a nonzero exit code', function () {
    [$missingCode, $missingOutput] = runKnowledgeImport('it_support', 'missing-file.docx');
    $invalidPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'knowledge-invalid-'.bin2hex(random_bytes(6)).'.docx';
    $this->docxFiles[] = $invalidPath;
    file_put_contents($invalidPath, 'not a docx archive');
    [$invalidCode, $invalidOutput] = runKnowledgeImport('it_support', $invalidPath);

    expect($missingCode)->toBe(1)
        ->and($missingOutput)->toContain('file')
        ->and($invalidCode)->toBe(1)
        ->and($invalidOutput)->toContain('DOCX');
});

test('source note is stored but omitted from generated documents and API resource output', function () {
    expect(Schema::hasColumn('knowledge_articles', 'source_note'))->toBeTrue();
    $category = Category::create([
        'key' => 'accounts',
        'department_id' => $this->department->id,
        'name_ar' => 'الحسابات',
        'name_en' => 'Accounts',
    ]);
    $article = KnowledgeArticle::forceCreate([
        'department_id' => $this->department->id,
        'title' => 'مقالة موثقة',
        'content' => 'محتوى عام',
        'category_id' => $category->id,
        'source_note' => 'PRIVATE SOURCE NOTE 945',
    ]);
    $resource = CategoryResource::make($category)->resolve(request());

    expect(app(App\Services\KnowledgeArticleDocumentBuilder::class)->build($this->department)->text)
        ->not->toContain('PRIVATE SOURCE NOTE 945')
        ->and($article->toArray())->not->toHaveKey('source_note')
        ->and(json_encode($resource, JSON_THROW_ON_ERROR))
        ->not->toContain('PRIVATE SOURCE NOTE 945')
        ->and($article->source_note)->toBe('PRIVATE SOURCE NOTE 945');
});

test('source note is an optional localized Filament field', function () {
    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $this->department->id,
    ]);
    $this->actingAs($head);
    Filament::setCurrentPanel('admin');
    app()->setLocale('en');

    Livewire::test(CreateKnowledgeArticle::class)
        ->assertFormFieldExists('source_note', fn (Textarea $field): bool => (
            $field->getLabel() === 'Source (documentation only)'
        ));

    Livewire::test(CreateKnowledgeArticle::class)
        ->fillForm([
            'title' => 'Article without a source note',
            'content' => 'Public article content',
            'is_published' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    app()->setLocale('ar');

    Livewire::test(CreateKnowledgeArticle::class)
        ->assertFormFieldExists('source_note', fn (Textarea $field): bool => (
            $field->getLabel() === 'المصدر (للتوثيق فقط)'
        ));
});
