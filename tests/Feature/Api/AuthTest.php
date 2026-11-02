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
        'name' => 'Student Example',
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
        'name' => '  Student Example  ',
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
    ])->assertUnauthorized()
        ->assertExactJson(['message' => 'بيانات الدخول غير صحيحة']);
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
    ])->assertUnauthorized()
        ->assertExactJson(['message' => 'بيانات الدخول غير صحيحة']);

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
    $this->get('/api/user')
        ->assertUnauthorized()
        ->assertJsonStructure(['message']);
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
        ->assertJsonStructure(['message']);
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
        ->assertJsonStructure(['message']);
});

test('department heads are forbidden from student-only user and logout endpoints', function () {
    $head = User::factory()->create([
        'role' => UserRole::DEPARTMENT_HEAD,
    ]);
    $token = $head->createToken('mobile')->plainTextToken;

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->get('/api/user')
        ->assertForbidden()
        ->assertJsonStructure(['message']);

    $this->withHeader('Authorization', 'Bearer '.$token)
        ->post('/api/logout')
        ->assertForbidden()
        ->assertJsonStructure(['message']);
});
