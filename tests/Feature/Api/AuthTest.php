<?php

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

uses()->group('safety-net');

/**
 * @see https://laravel.com/docs/12.x/http-tests
 * @see https://laravel.com/docs/12.x/sanctum#issuing-api-tokens
 */
function apiAuthTestRegistrationPayload(array $overrides = []): array
{
    return array_replace([
        'full_name' => 'Student Example',
        'email' => 'student@ypu.edu.sy',
        'student_id' => '20231234',
        'password' => 'CorrectPassword123!',
        'password_confirmation' => 'CorrectPassword123!',
    ], $overrides);
}

function assertApiUserContract(array $payload, bool $includesToken = false): void
{
    $keys = array_keys($payload);
    sort($keys);
    $expectedKeys = $includesToken ? ['token', 'user'] : ['user'];
    sort($expectedKeys);

    expect($keys)->toBe($expectedKeys);

    $userKeys = array_keys($payload['user']);
    sort($userKeys);
    $expectedUserKeys = ['email', 'full_name', 'id', 'student_id'];
    sort($expectedUserKeys);

    expect($userKeys)->toBe($expectedUserKeys);
}

test('register returns a mobile token and only the public student fields', function () {
    $response = $this->post('/api/register', apiAuthTestRegistrationPayload([
        'full_name' => '  Student Example  ',
        'email' => '  STUDENT@YPU.EDU.SY  ',
        'student_id' => ' 20231234 ',
        'role' => UserRole::DEPARTMENT_HEAD->value,
    ]));

    $response->assertCreated();
    assertApiUserContract($response->json(), includesToken: true);

    $user = User::query()->where('email', 'student@ypu.edu.sy')->firstOrFail();

    expect($response->json('token'))->toBeString()
        ->and($response->json('user.full_name'))->toBe('Student Example')
        ->and($response->json('user.email'))->toBe('student@ypu.edu.sy')
        ->and($response->json('user.student_id'))->toBe('20231234')
        ->and($user->role)->toBe(UserRole::STUDENT)
        ->and(Hash::check('CorrectPassword123!', $user->password))->toBeTrue()
        ->and($user->tokens()->firstOrFail()->name)->toBe('mobile');
});

test('register rejects the old name field and localizes the full name attribute', function () {
    $payload = apiAuthTestRegistrationPayload();
    unset($payload['full_name']);
    $payload['name'] = 'Legacy Name';

    $this->postJson('/api/register', $payload, ['Accept-Language' => 'en'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('errors.full_name.0', 'The Full name field is required.');

    $this->postJson('/api/register', $payload, ['Accept-Language' => 'ar'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('message', 'البيانات المدخلة غير صالحة.')
        ->assertJsonPath('errors.full_name.0', 'حقل الاسم الكامل مطلوب.');
});

test('a registered student can log in with the same password', function () {
    $this->post('/api/register', apiAuthTestRegistrationPayload())->assertCreated();

    $response = $this->post('/api/login', [
        'email' => ' STUDENT@YPU.EDU.SY ',
        'password' => 'CorrectPassword123!',
    ]);

    $response->assertOk();
    assertApiUserContract($response->json(), includesToken: true);
    expect($response->json('token'))->toBeString()
        ->and(PersonalAccessToken::query()->latest('id')->firstOrFail()->name)->toBe('mobile');
});

test('register rejects an email outside the configured domain', function () {
    $response = $this->post('/api/register', apiAuthTestRegistrationPayload([
        'email' => 'student@gmail.com',
    ]));

    $response->assertUnprocessable()
        ->assertJsonStructure(['message', 'errors' => ['email']]);
});

test('register rejects a duplicate email', function () {
    User::factory()->create(['email' => 'student@ypu.edu.sy']);

    $response = $this->post('/api/register', apiAuthTestRegistrationPayload());

    $response->assertUnprocessable()
        ->assertJsonStructure(['message', 'errors' => ['email']]);
});

test('register rejects a duplicate student id', function () {
    User::factory()->create(['student_id' => '20231234']);

    $response = $this->post('/api/register', apiAuthTestRegistrationPayload([
        'email' => 'another@ypu.edu.sy',
    ]));

    $response->assertUnprocessable()
        ->assertJsonStructure(['message', 'errors' => ['student_id']]);
});

test('register rejects a password confirmation mismatch', function () {
    $response = $this->post('/api/register', apiAuthTestRegistrationPayload([
        'password_confirmation' => 'DifferentPassword123!',
    ]));

    $response->assertUnprocessable()
        ->assertJsonStructure(['message', 'errors' => ['password']]);
});

test('register rejects a password shorter than the default minimum', function () {
    $response = $this->post('/api/register', apiAuthTestRegistrationPayload([
        'password' => 'short',
        'password_confirmation' => 'short',
    ]));

    $response->assertUnprocessable()
        ->assertJsonStructure(['message', 'errors' => ['password']]);
});

test('login returns a token for a student', function () {
    User::factory()->create([
        'email' => 'student@ypu.edu.sy',
        'password' => 'CorrectPassword123!',
        'role' => UserRole::STUDENT,
    ]);

    $response = $this->post('/api/login', [
        'email' => ' STUDENT@YPU.EDU.SY ',
        'password' => 'CorrectPassword123!',
    ]);

    $response->assertOk();
    assertApiUserContract($response->json(), includesToken: true);
    expect($response->json('token'))->toBeString()
        ->and(PersonalAccessToken::query()->firstOrFail()->name)->toBe('mobile');
});

test('login rejects an incorrect password with the generic error', function () {
    User::factory()->create([
        'email' => 'student@ypu.edu.sy',
        'password' => 'CorrectPassword123!',
        'role' => UserRole::STUDENT,
    ]);

    $this->post('/api/login', [
        'email' => 'student@ypu.edu.sy',
        'password' => 'WrongPassword123!',
    ], ['Accept-Language' => 'ar'])->assertUnauthorized()
        ->assertExactJson([
            'code' => 'invalid_credentials',
            'message' => 'البريد الإلكتروني أو كلمة المرور غير صحيحة.',
        ]);
});

test('department head login returns the generic error and creates no token', function () {
    User::factory()->create([
        'email' => 'head@example.test',
        'password' => 'CorrectPassword123!',
        'role' => UserRole::DEPARTMENT_HEAD,
    ]);

    $this->post('/api/login', [
        'email' => 'head@example.test',
        'password' => 'CorrectPassword123!',
    ], ['Accept-Language' => 'ar'])->assertUnauthorized()
        ->assertExactJson([
            'code' => 'invalid_credentials',
            'message' => 'البريد الإلكتروني أو كلمة المرور غير صحيحة.',
        ]);

    expect(PersonalAccessToken::query()->count())->toBe(0);
});

test('current user returns only the public user fields with a valid token', function () {
    $registration = $this->post('/api/register', apiAuthTestRegistrationPayload());
    $token = $registration->json('token');

    $response = $this->withHeader('Authorization', 'Bearer '.$token)->get('/api/user');

    $response->assertOk();
    assertApiUserContract($response->json());
});

test('current user rejects requests without a token as JSON', function () {
    $this->get('/api/user', ['Accept-Language' => 'ar'])
        ->assertUnauthorized()
        ->assertExactJson([
            'code' => 'unauthenticated',
            'message' => 'يجب تسجيل الدخول.',
        ]);
});

test('logout revokes only the real current login token', function () {
    User::factory()->create([
        'email' => 'student@ypu.edu.sy',
        'password' => 'CorrectPassword123!',
        'role' => UserRole::STUDENT,
    ]);

    $login = $this->post('/api/login', [
        'email' => 'student@ypu.edu.sy',
        'password' => 'CorrectPassword123!',
    ]);
    $token = $login->json('token');

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->post('/api/logout')
        ->assertNoContent();

    expect(PersonalAccessToken::query()->count())->toBe(0);

    $this->app['auth']->forgetGuards();

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->get('/api/user')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'unauthenticated');
});

test('tokens older than thirty days are rejected', function () {
    $this->post('/api/register', apiAuthTestRegistrationPayload())->assertCreated();
    $login = $this->post('/api/login', [
        'email' => 'student@ypu.edu.sy',
        'password' => 'CorrectPassword123!',
    ]);
    $token = $login->json('token');

    $this->travel(31)->days();

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->get('/api/user')
        ->assertUnauthorized()
        ->assertJsonStructure(['message']);
});

test('the sixth login attempt in one minute is rate limited', function () {
    User::factory()->create([
        'email' => 'student@ypu.edu.sy',
        'password' => 'CorrectPassword123!',
        'role' => UserRole::STUDENT,
    ]);

    $payload = [
        'email' => 'student@ypu.edu.sy',
        'password' => 'WrongPassword123!',
    ];

    foreach (range(1, 5) as $attempt) {
        $this->post('/api/login', $payload)->assertUnauthorized();
    }

    $this->post('/api/login', $payload)
        ->assertStatus(429)
        ->assertJsonPath('code', 'too_many_requests')
        ->assertHeader('Retry-After');
});

test('department heads are forbidden from student-only user and logout endpoints', function () {
    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
    ]);
    $token = $head->createToken('mobile')->plainTextToken;

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->get('/api/user')
        ->assertForbidden()
        ->assertJsonPath('code', 'forbidden');

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->post('/api/logout')
        ->assertForbidden()
        ->assertJsonPath('code', 'forbidden');
});

test('a student can update only their trimmed full name', function () {
    $student = User::factory()->create([
        'name' => 'Before',
        'email' => 'student@ypu.edu.sy',
        'student_id' => '20231234',
        'role' => UserRole::STUDENT,
    ]);
    $token = $student->createToken('mobile')->plainTextToken;

    $this->withToken($token)->patchJson('/api/user', [
        'full_name' => '  Updated Student  ',
        'email' => 'forged@example.test',
        'student_id' => 'forged-id',
        'role' => UserRole::DEPARTMENT_HEAD->value,
    ])->assertOk()
        ->assertExactJson([
            'user' => [
                'id' => $student->id,
                'full_name' => 'Updated Student',
                'email' => 'student@ypu.edu.sy',
                'student_id' => '20231234',
            ],
        ]);

    expect($student->fresh()->name)->toBe('Updated Student')
        ->and($student->fresh()->role)->toBe(UserRole::STUDENT);
});

test('profile update rejects empty and overlong full names', function () {
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $token = $student->createToken('mobile')->plainTextToken;

    $this->withToken($token)->patchJson('/api/user', ['full_name' => ''])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonStructure(['errors' => ['full_name']]);

    $this->withToken($token)->patchJson('/api/user', ['full_name' => str_repeat('a', 256)])
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['full_name']]);
});

test('profile update requires a student token', function () {
    $this->patchJson('/api/user', ['full_name' => 'Updated'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'unauthenticated');

    $head = User::factory()->create(['role' => UserRole::DEPARTMENT_HEAD]);
    $this->withToken($head->createToken('mobile')->plainTextToken)
        ->patchJson('/api/user', ['full_name' => 'Updated'])
        ->assertForbidden()
        ->assertJsonPath('code', 'forbidden');
});

test('changing a password revokes every student token and allows the new password to log in', function () {
    $student = User::factory()->create([
        'email' => 'student@ypu.edu.sy',
        'password' => 'CorrectPassword123!',
        'role' => UserRole::STUDENT,
    ]);
    $currentToken = $student->createToken('current')->plainTextToken;
    $student->createToken('other-device')->plainTextToken;

    $this->withToken($currentToken)->putJson('/api/user/password', [
        'current_password' => 'CorrectPassword123!',
        'password' => 'NewPassword456!',
        'password_confirmation' => 'NewPassword456!',
    ])->assertNoContent();

    expect($student->tokens()->count())->toBe(0);

    $this->app['auth']->forgetGuards();
    $this->withToken($currentToken)->getJson('/api/user')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'unauthenticated');

    $this->postJson('/api/login', [
        'email' => 'student@ypu.edu.sy',
        'password' => 'NewPassword456!',
    ])->assertOk();
});

test('password change localizes an incorrect current password error', function () {
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $token = $student->createToken('mobile')->plainTextToken;
    $payload = [
        'current_password' => 'WrongPassword123!',
        'password' => 'NewPassword456!',
        'password_confirmation' => 'NewPassword456!',
    ];

    $this->withToken($token)->putJson('/api/user/password', $payload, ['Accept-Language' => 'en'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('errors.current_password.0', 'The current password is incorrect.');

    $this->withToken($token)->putJson('/api/user/password', $payload, ['Accept-Language' => 'ar'])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'البيانات المدخلة غير صالحة.')
        ->assertJsonPath('errors.current_password.0', 'كلمة المرور الحالية غير صحيحة.');
});

test('password change rejects weak, unconfirmed, and unchanged passwords', function () {
    $student = User::factory()->create([
        'password' => 'CorrectPassword123!',
        'role' => UserRole::STUDENT,
    ]);
    $token = $student->createToken('mobile')->plainTextToken;

    $this->withToken($token)->putJson('/api/user/password', [
        'current_password' => 'CorrectPassword123!',
        'password' => 'weak',
        'password_confirmation' => 'weak',
    ])->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['password']]);

    $this->withToken($token)->putJson('/api/user/password', [
        'current_password' => 'CorrectPassword123!',
        'password' => 'NewPassword456!',
        'password_confirmation' => 'DifferentPassword789!',
    ])->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['password']]);

    $this->withToken($token)->putJson('/api/user/password', [
        'current_password' => 'CorrectPassword123!',
        'password' => 'CorrectPassword123!',
        'password_confirmation' => 'CorrectPassword123!',
    ])->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['password']]);
});

test('password change requires a student token', function () {
    $payload = [
        'current_password' => 'CorrectPassword123!',
        'password' => 'NewPassword456!',
        'password_confirmation' => 'NewPassword456!',
    ];

    $this->putJson('/api/user/password', $payload)
        ->assertUnauthorized()
        ->assertJsonPath('code', 'unauthenticated');

    $head = User::factory()->create(['role' => UserRole::DEPARTMENT_HEAD]);
    $this->withToken($head->createToken('mobile')->plainTextToken)
        ->putJson('/api/user/password', $payload)
        ->assertForbidden()
        ->assertJsonPath('code', 'forbidden');
});

test('profile and password endpoints return the shared rate limit error contract', function () {
    $student = User::factory()->create(['role' => UserRole::STUDENT]);
    $token = $student->createToken('mobile')->plainTextToken;

    foreach (range(1, 10) as $attempt) {
        $this->withToken($token)->patchJson('/api/user', ['full_name' => 'Updated'])
            ->assertOk();
    }

    $this->withToken($token)->patchJson('/api/user', ['full_name' => 'Updated'])
        ->assertStatus(429)
        ->assertJsonPath('code', 'too_many_requests')
        ->assertJsonPath('message', 'Too many requests. Please try again later.')
        ->assertHeader('Retry-After');

    $this->travel(61)->seconds();

    foreach (range(1, 5) as $attempt) {
        $this->withToken($token)->putJson('/api/user/password', [
            'current_password' => 'WrongPassword123!',
            'password' => 'NewPassword456!',
            'password_confirmation' => 'NewPassword456!',
        ])->assertUnprocessable();
    }

    $this->withToken($token)->putJson('/api/user/password', [
        'current_password' => 'WrongPassword123!',
        'password' => 'NewPassword456!',
        'password_confirmation' => 'NewPassword456!',
    ])->assertStatus(429)
        ->assertJsonPath('code', 'too_many_requests')
        ->assertHeader('Retry-After');
});

test('the mobile API contract retains authentication and documents image attachments', function () {
    $contract = file_get_contents(base_path('docs/api-contract.md'));

    expect($contract)->toContain(
        'Authentication endpoints',
        '### POST /register',
        '### POST /login',
        '### GET /user',
        '### POST /logout',
        '## Rate limits',
        '### POST /uploads',
        'attachment_id',
        '### GET /requests/{id}/attachment',
    );
});
