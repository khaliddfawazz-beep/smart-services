<?php

use App\Enums\RequestStatus;
use App\Enums\UserRole;
use App\Filament\Admin\Resources\Requests\Pages\ViewRequest;
use App\Models\Department;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Services\RedirectRequest;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses()->group('safety-net');

beforeEach(function () {
    Storage::fake('attachments');
    $GLOBALS['attachmentTestTempFiles'] = [];
});

afterEach(function () {
    foreach ($GLOBALS['attachmentTestTempFiles'] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

function attachmentTestStudent(): User
{
    return User::factory()->create([
        'role' => UserRole::STUDENT,
        'department_id' => null,
    ]);
}

function attachmentTestHead(Department $department): User
{
    return User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
        'department_id' => $department->id,
        'must_change_password' => false,
    ]);
}

function attachmentTestPayload(Department $department, array $values = []): array
{
    return array_merge([
        'title' => 'Broken classroom projector',
        'description' => 'The projector does not turn on in room 204.',
        'location' => 'Room 204',
        'department_id' => $department->id,
    ], $values);
}

function attachmentTestFile(string $name = 'request.jpg', ?string $clientMime = null): UploadedFile
{
    return attachmentTestUploadedFile(
        $name,
        attachmentTestFileBytes(pathinfo($name, PATHINFO_EXTENSION)),
        $clientMime,
    );
}

function attachmentTestFileBytes(string $extension): string
{
    return match (strtolower($extension)) {
        'jpg', 'jpeg' => (string) base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAABAAEDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWm5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDi6KKK+ZP3E//Z', true),
        'png' => (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC', true),
        'webp' => (string) base64_decode('UklGRjwAAABXRUJQVlA4IDAAAADQAQCdASoBAAEAAUAmJaACdLoB+AADsAD+8ut//NgVzXPv9//S4P0uD9Lg/9KQAAA=', true),
        default => throw new InvalidArgumentException('Unsupported image fixture extension.'),
    };
}

function attachmentTestUploadedFile(string $name, string $content, ?string $clientMime = null): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'request-attachment-');
    if ($path === false || file_put_contents($path, $content) === false) {
        throw new RuntimeException('The image test fixture could not be created.');
    }

    $GLOBALS['attachmentTestTempFiles'][] = $path;

    return new UploadedFile($path, $name, $clientMime, UPLOAD_ERR_OK, true);
}

function attachmentTestPendingUpload(
    User $student,
    string $path = 'random/request.jpg',
    string $mime = 'image/jpeg',
    ?string $expiresAt = null,
    ?string $claimedAt = null,
    string $content = 'attachment bytes',
): string {
    $id = (string) Str::uuid();
    $now = now();

    Storage::disk('attachments')->put($path, $content);

    DB::table('pending_uploads')->insert([
        'id' => $id,
        'student_id' => $student->id,
        'path' => $path,
        'mime' => $mime,
        'size' => strlen($content),
        'expires_at' => $expiresAt ?? $now->copy()->addDay(),
        'claimed_at' => $claimedAt,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    return $id;
}

function attachmentTestRequest(User $student, Department $department, ?string $path): ServiceRequest
{
    if ($path !== null) {
        attachmentTestPendingUpload($student, $path, content: 'private image bytes');
    }

    return ServiceRequest::factory()->create([
        'student_id' => $student->id,
        'current_department_id' => $department->id,
        'status' => RequestStatus::NEW,
        'attachment_path' => $path,
    ]);
}

test('students can upload jpg png and webp images with content-derived mime types', function (string $extension, string $mime) {
    $student = attachmentTestStudent();
    $response = $this->actingAs($student)
        ->post('/api/uploads', [
            'image' => attachmentTestFile("request.{$extension}", 'text/plain'),
        ], ['Accept' => 'application/json']);

    $response->assertCreated()
        ->assertJsonStructure(['upload' => ['id', 'mime', 'size', 'expires_at']])
        ->assertJsonPath('upload.mime', $mime);

    expect($response->json('upload.size'))->toBeInt()->toBeGreaterThan(0)
        ->and(Str::isUuid($response->json('upload.id')))->toBeTrue();

    $upload = DB::table('pending_uploads')->sole();

    expect($upload->student_id)->toBe($student->id)
        ->and($upload->mime)->toBe($mime)
        ->and($upload->expires_at)->not->toBeNull()
        ->and($upload->claimed_at)->toBeNull()
        ->and($upload->path)->not->toContain('request.');

    expect(now()->diffInHours($response->json('upload.expires_at')))->toBeGreaterThanOrEqual(23);
    Storage::disk('attachments')->assertExists($upload->path);
})->with([
    'jpg' => ['jpg', 'image/jpeg'],
    'png' => ['png', 'image/png'],
    'webp' => ['webp', 'image/webp'],
]);

test('upload determines the allowed image type from content despite a mismatched extension', function () {
    $student = attachmentTestStudent();

    $response = $this->actingAs($student)
        ->post('/api/uploads', [
            'image' => attachmentTestUploadedFile(
                'misleading.jpg',
                attachmentTestFileBytes('webp'),
                'application/octet-stream',
            ),
        ], ['Accept' => 'application/json']);

    $response->assertCreated()->assertJsonPath('upload.mime', 'image/webp');

    $upload = DB::table('pending_uploads')->sole();
    expect(Str::endsWith($upload->path, '.webp'))->toBeTrue();
});

test('upload rejects php content renamed to jpg and rejects svg content', function () {
    $student = attachmentTestStudent();

    $this->actingAs($student)
        ->post('/api/uploads', [
            'image' => attachmentTestUploadedFile('payload.jpg', '<?php echo "not an image";', 'image/jpeg'),
        ], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonStructure(['errors' => ['image']]);

    $this->post('/api/uploads', [
        'image' => attachmentTestUploadedFile('vector.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'),
    ], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['image']]);

    expect(DB::table('pending_uploads')->count())->toBe(0);
});

test('upload rejects files over five megabytes and a missing image', function () {
    $student = attachmentTestStudent();

    $this->actingAs($student)
        ->post('/api/uploads', [
            'image' => attachmentTestUploadedFile(
                'oversized.jpg',
                attachmentTestFileBytes('jpg').str_repeat('x', 5 * 1024 * 1024 + 1),
            ),
        ], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['image']]);

    $this->post('/api/uploads', [], ['Accept' => 'application/json'])
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['image']]);
});

test('upload requires a student and rate limits each student to twenty uploads per hour', function () {
    $department = Department::factory()->create();
    $student = attachmentTestStudent();
    $head = attachmentTestHead($department);

    $this->post('/api/uploads', ['image' => attachmentTestFile()], ['Accept' => 'application/json'])
        ->assertUnauthorized();

    $this->actingAs($head)
        ->post('/api/uploads', ['image' => attachmentTestFile()], ['Accept' => 'application/json'])
        ->assertForbidden();

    $this->actingAs($student);

    foreach (range(1, 20) as $number) {
        $this->post('/api/uploads', [
            'image' => attachmentTestFile("request-{$number}.jpg"),
        ], ['Accept' => 'application/json'])->assertCreated();
    }

    $this->post('/api/uploads', ['image' => attachmentTestFile()], ['Accept' => 'application/json'])
        ->assertTooManyRequests()
        ->assertJsonPath('code', 'too_many_requests')
        ->assertHeader('Retry-After');
});

test('a valid upload is claimed once when creating a request and returned in request details', function () {
    $department = Department::factory()->create();
    $student = attachmentTestStudent();

    $uploadId = $this->actingAs($student)
        ->post('/api/uploads', ['image' => attachmentTestFile()], ['Accept' => 'application/json'])
        ->assertCreated()
        ->json('upload.id');

    $response = $this->postJson('/api/requests', attachmentTestPayload($department, [
        'attachment_id' => $uploadId,
    ]))->assertCreated();

    $requestId = $response->json('request.id');
    $upload = DB::table('pending_uploads')->where('id', $uploadId)->sole();
    $request = ServiceRequest::query()->findOrFail($requestId);

    expect($request->attachment_path)->toBe($upload->path)
        ->and($upload->claimed_at)->not->toBeNull();

    Storage::disk('attachments')->assertExists($upload->path);

    $this->getJson("/api/requests/{$requestId}")
        ->assertOk()
        ->assertJsonPath('request.attachment.mime', 'image/jpeg')
        ->assertJsonPath('request.attachment.size', $upload->size)
        ->assertJsonMissingPath('request.attachment.url');
});

test('a request without an attachment still succeeds and details return null attachment', function () {
    $department = Department::factory()->create();

    $response = $this->actingAs(attachmentTestStudent())
        ->postJson('/api/requests', attachmentTestPayload($department))
        ->assertCreated();

    $this->getJson('/api/requests/'.$response->json('request.id'))
        ->assertOk()
        ->assertJsonPath('request.attachment', null);
});

test('request creation rejects uploads owned by another student, expired, or already claimed', function () {
    $department = Department::factory()->create();
    $student = attachmentTestStudent();
    $otherStudent = attachmentTestStudent();
    $foreignUpload = attachmentTestPendingUpload($otherStudent, 'foreign.jpg');
    $expiredUpload = attachmentTestPendingUpload(
        $student,
        'expired.jpg',
        expiresAt: now()->subSecond()->toDateTimeString(),
    );
    $claimedUpload = attachmentTestPendingUpload(
        $student,
        'claimed.jpg',
        claimedAt: now()->subMinute()->toDateTimeString(),
    );

    foreach ([$foreignUpload, $expiredUpload, $claimedUpload] as $uploadId) {
        $this->actingAs($student)
            ->postJson('/api/requests', attachmentTestPayload($department, [
                'attachment_id' => $uploadId,
            ]))
            ->assertUnprocessable()
            ->assertJsonStructure(['errors' => ['attachment_id']]);
    }

    expect(ServiceRequest::query()->count())->toBe(0);
});

test('invalid attachment errors use the localized validation contract', function (string $locale, string $message) {
    $department = Department::factory()->create();

    $this->actingAs(attachmentTestStudent())
        ->withHeader('Accept-Language', $locale)
        ->postJson('/api/requests', attachmentTestPayload($department, [
            'attachment_id' => (string) Str::uuid(),
        ]))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('errors.attachment_id.0', $message);
})->with([
    'English' => ['en', 'The selected image upload is invalid, expired, or already used.'],
    'Arabic' => ['ar', 'الصورة المحددة غير صالحة أو منتهية الصلاحية أو مستخدمة مسبقاً.'],
]);

test('an idempotent replay with the same attachment returns the original request without claiming twice', function () {
    $department = Department::factory()->create();
    $student = attachmentTestStudent();
    $uploadId = attachmentTestPendingUpload($student);
    $key = (string) Str::uuid();
    $payload = attachmentTestPayload($department, ['attachment_id' => $uploadId]);

    $first = $this->actingAs($student)
        ->postJson('/api/requests', $payload, ['Idempotency-Key' => $key])
        ->assertCreated();
    $second = $this->postJson('/api/requests', $payload, ['Idempotency-Key' => $key])
        ->assertOk()
        ->assertJsonPath('request.id', $first->json('request.id'));

    expect(ServiceRequest::query()->count())->toBe(1)
        ->and(DB::table('request_events')->count())->toBe(1)
        ->and(DB::table('pending_uploads')->where('id', $uploadId)->value('claimed_at'))->not->toBeNull()
        ->and($second->json('request.id'))->toBe($first->json('request.id'));
});

test('idempotency payload hashes include the attachment ID', function () {
    $department = Department::factory()->create();
    $student = attachmentTestStudent();
    $firstUploadId = attachmentTestPendingUpload($student, 'first.jpg');
    $secondUploadId = attachmentTestPendingUpload($student, 'second.jpg');
    $key = (string) Str::uuid();

    $this->actingAs($student)
        ->postJson('/api/requests', attachmentTestPayload($department, [
            'attachment_id' => $firstUploadId,
        ]), ['Idempotency-Key' => $key])
        ->assertCreated();

    $this->postJson('/api/requests', attachmentTestPayload($department, [
        'attachment_id' => $secondUploadId,
    ]), ['Idempotency-Key' => $key])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'idempotency_key_reused');

    expect(DB::table('pending_uploads')->where('id', $secondUploadId)->value('claimed_at'))->toBeNull()
        ->and(ServiceRequest::query()->count())->toBe(1);
});

test('a failed request transaction leaves its upload unclaimed', function () {
    $department = Department::factory()->create();
    $student = attachmentTestStudent();
    $uploadId = attachmentTestPendingUpload($student);

    \App\Models\RequestEvent::creating(fn (): bool => false);

    $this->actingAs($student)
        ->postJson('/api/requests', attachmentTestPayload($department, [
            'attachment_id' => $uploadId,
        ]))
        ->assertServerError();

    expect(ServiceRequest::query()->count())->toBe(0)
        ->and(DB::table('pending_uploads')->where('id', $uploadId)->value('claimed_at'))->toBeNull();
});

test('only the owning student can stream an attachment with safe response headers', function () {
    $department = Department::factory()->create();
    $student = attachmentTestStudent();
    $otherStudent = attachmentTestStudent();
    $path = 'random/request.jpg';
    Storage::disk('attachments')->put($path, 'private image bytes');
    $request = attachmentTestRequest($student, $department, $path);
    $this->actingAs($student);

    $this->get("/api/requests/{$request->id}/attachment")
        ->assertOk()
        ->assertStreamedContent('private image bytes')
        ->assertHeader('Content-Type', 'image/jpeg')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Cache-Control', 'private');

    $this->actingAs($otherStudent)
        ->get("/api/requests/{$request->id}/attachment")
        ->assertNotFound();

    $this->app['auth']->forgetGuards();
    $this->get("/api/requests/{$request->id}/attachment")
        ->assertUnauthorized();
});

test('department heads are forbidden from the student attachment API and public paths do not serve attachments', function () {
    $department = Department::factory()->create();
    $student = attachmentTestStudent();
    $head = attachmentTestHead($department);
    $path = 'random/request.jpg';
    Storage::disk('attachments')->put($path, 'private image bytes');
    $request = attachmentTestRequest($student, $department, $path);

    $this->actingAs($head)
        ->get("/api/requests/{$request->id}/attachment")
        ->assertForbidden();

    expect(Str::startsWith(
        config('filesystems.disks.attachments.root'),
        public_path().DIRECTORY_SEPARATOR,
    ))->toBeFalse()
        ->and(array_values(config('filesystems.links')))->not->toContain(config('filesystems.disks.attachments.root'));

    expect(Storage::disk('public')->exists($path))->toBeFalse();
    $this->get('/storage/'.$path)
        ->assertForbidden()
        ->assertDontSee('private image bytes');
});

test('the current department head can preview and download an attachment while another department cannot', function () {
    $department = Department::factory()->create();
    $otherDepartment = Department::factory()->create();
    $student = attachmentTestStudent();
    $path = 'random/request.jpg';
    Storage::disk('attachments')->put($path, 'private image bytes');
    $request = attachmentTestRequest($student, $department, $path);
    $head = attachmentTestHead($department);
    Filament::setCurrentPanel('admin');

    $this->actingAs($head)
        ->get(route('admin.requests.attachment', ['id' => $request->id]))
        ->assertOk()
        ->assertStreamedContent('private image bytes')
        ->assertHeader('Content-Type', 'image/jpeg');

    $this->get(route('admin.requests.attachment', ['id' => $request->id, 'download' => 1]))
        ->assertOk()
        ->assertHeader('Content-Disposition', 'attachment; filename="request.jpg"');

    $view = Livewire::test(ViewRequest::class, ['record' => $request->getRouteKey()])
        ->assertSee(route('admin.requests.attachment', ['id' => $request->id]), false)
        ->assertSee(route('admin.requests.attachment', [
            'id' => $request->id,
            'download' => 1,
        ]), false)
        ->assertSee(__('requests.attachment.download'));

    expect($view->html())->toContain('<img src="');

    $this->actingAs(attachmentTestHead($otherDepartment))
        ->get(route('admin.requests.attachment', ['id' => $request->id]))
        ->assertForbidden();
});

test('attachment access follows a request after it is redirected', function () {
    $sourceDepartment = Department::factory()->create();
    $targetDepartment = Department::factory()->create();
    $student = attachmentTestStudent();
    $path = 'random/request.jpg';
    Storage::disk('attachments')->put($path, 'private image bytes');
    $request = attachmentTestRequest($student, $sourceDepartment, $path);
    $oldHead = attachmentTestHead($sourceDepartment);
    $newHead = attachmentTestHead($targetDepartment);

    app(RedirectRequest::class)->handle($request, $targetDepartment->id, 'Reassigned', $oldHead);

    $this->actingAs($oldHead)
        ->get(route('admin.requests.attachment', ['id' => $request->id]))
        ->assertForbidden();

    $this->actingAs($newHead)
        ->get(route('admin.requests.attachment', ['id' => $request->id]))
        ->assertOk()
        ->assertStreamedContent('private image bytes');
});

test('upload pruning deletes expired unclaimed files and preserves claimed or unexpired uploads', function () {
    $student = attachmentTestStudent();
    $expiredId = attachmentTestPendingUpload(
        $student,
        'expired.jpg',
        expiresAt: now()->subSecond()->toDateTimeString(),
    );
    $unexpiredId = attachmentTestPendingUpload($student, 'unexpired.jpg');
    $claimedId = attachmentTestPendingUpload(
        $student,
        'claimed.jpg',
        expiresAt: now()->subSecond()->toDateTimeString(),
        claimedAt: now()->subMinute()->toDateTimeString(),
    );

    $this->artisan('uploads:prune')->assertSuccessful();

    expect(DB::table('pending_uploads')->where('id', $expiredId)->exists())->toBeFalse()
        ->and(DB::table('pending_uploads')->where('id', $unexpiredId)->exists())->toBeTrue()
        ->and(DB::table('pending_uploads')->where('id', $claimedId)->exists())->toBeTrue();

    Storage::disk('attachments')->assertMissing('expired.jpg');
    Storage::disk('attachments')->assertExists('unexpired.jpg');
    Storage::disk('attachments')->assertExists('claimed.jpg');
});
