# Mobile API authentication contract

Base URL examples use `http://localhost:8000`. Send JSON with
`Content-Type: application/json`. Authenticated requests send
`Authorization: Bearer <token>`.

## Register

`POST /api/register`

```json
{
  "name": "Student Example",
  "email": "student@ypu.edu.sy",
  "student_id": "20231234",
  "password": "StrongPassword123!",
  "password_confirmation": "StrongPassword123!"
}
```

`role` is ignored if supplied. Email is trimmed and lowercased, and must end
with the configured student email domain. Student IDs are trimmed, limited to
20 characters, and unique.

Success: `201 Created`

```json
{
  "token": "<plain-text-token>",
  "user": {
    "id": 1,
    "full_name": "Student Example",
    "email": "student@ypu.edu.sy",
    "student_id": "20231234"
  }
}
```

## Login

`POST /api/login`

```json
{
  "email": "student@ypu.edu.sy",
  "password": "StrongPassword123!"
}
```

Email is trimmed and lowercased. Success: `200 OK`, with the same JSON
structure as registration. The token name is `mobile`.

Invalid email/password or a department-head account:

```json
{
  "message": "بيانات الدخول غير صحيحة"
}
```

Status: `401 Unauthorized`.

## Current user

`GET /api/user` — requires a student bearer token.

```json
{
  "user": {
    "id": 1,
    "full_name": "Student Example",
    "email": "student@ypu.edu.sy",
    "student_id": "20231234"
  }
}
```

## Logout

`POST /api/logout` — requires a student bearer token. Revokes only that access
token and returns `204 No Content` with an empty body.

## Error contract

- `401` on `/api/login` means invalid credentials (including department-head
  credentials); it does **not** mean an expired session.
- `401` on other endpoints means the token is missing, expired, or invalid.
- `403` means an authenticated non-student attempted a student-only endpoint.
- `422` means validation failed. The response has a `message` and per-field
  `errors` object, for example:

  ```json
  {
    "message": "The given data was invalid.",
    "errors": {
      "email": [
        "The email field must end with one of the following: @ypu.edu.sy."
      ]
    }
  }
  ```

- `429` means too many attempts. Registration is limited to five requests per
  minute per IP; login is limited to five requests per minute per email/IP.
