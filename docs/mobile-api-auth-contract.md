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

## Submit a service request

`POST /api/requests` — requires a student bearer token. A request is created
only when this endpoint is submitted. The student must provide a department;
the server assigns the authenticated student, `new` status, routing source,
timestamps, priority, and internal/AI fields. Client-sent values for those
fields are ignored.

Required JSON fields:

- `title`: string, maximum 255 characters.
- `description`: string, 10–5000 characters.
- `department_id`: existing department ID.

Optional JSON field:

- `location`: string or `null`, maximum 255 characters.

Optional header:

- `Idempotency-Key`: UUID. Repeating a submission with the same key for the
  same student returns the original request with `200 OK`, without creating a
  second request or event. The key is scoped to the student.

Example:

```sh
curl --request POST "http://localhost:8000/api/requests" \
  --header "Authorization: Bearer <student-token>" \
  --header "Content-Type: application/json" \
  --header "Accept: application/json" \
  --header "Idempotency-Key: f51f44a1-d5c9-4c65-99cf-3660036f3302" \
  --data '{
    "title": "Projector is not working",
    "description": "The projector does not turn on in classroom 204.",
    "location": "Building A, room 204",
    "department_id": 1
  }'
```

Send the same body and key to safely retry:

```sh
curl --request POST "http://localhost:8000/api/requests" \
  --header "Authorization: Bearer <student-token>" \
  --header "Content-Type: application/json" \
  --header "Accept: application/json" \
  --header "Idempotency-Key: f51f44a1-d5c9-4c65-99cf-3660036f3302" \
  --data '{"title":"Projector is not working","description":"The projector does not turn on in classroom 204.","location":"Building A, room 204","department_id":1}'
```

New submission: `201 Created`. The response has this exact shape:

```json
{
  "request": {
    "id": 123,
    "title": "Projector is not working",
    "description": "The projector does not turn on in classroom 204.",
    "location": "Building A, room 204",
    "status": "new",
    "department": {
      "id": 1,
      "name": {
        "ar": "الدعم التقني",
        "en": "IT Support"
      }
    },
    "created_at": "2026-11-09T10:55:58.000000Z"
  }
}
```

`status` is a code, not a localized label. Department names contain both
Arabic (`ar`) and English (`en`) values; the mobile app selects/translates
labels without a locale header.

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
  Request submission is limited to ten requests per hour per authenticated
  student. A repeated idempotent submission still counts toward this limit.
- On `POST /api/requests`, `201` means a new request was created and `200`
  means the idempotency key matched an existing request. `422` means one or
  more request fields or the optional idempotency key failed validation; the
  response contains the same `message` and per-field `errors` object as other
  Auth API validation errors.

## Read student requests

Both endpoints require a student bearer token. Students can read only their
own requests. A request belonging to another student returns `404 Not Found`.

### List

`GET /api/requests?page=1` — returns the student's tickets newest first, 15
per page. Optional `group` is `active` (`new`, `in_progress`) or `completed`
(`resolved`, `closed`). Any other supplied value returns `422`.

```json
{
  "data": [
    {
      "id": 123,
      "title": "Projector is not working",
      "status": "new",
      "department": {
        "id": 1,
        "name": {
          "ar": "الدعم التقني",
          "en": "IT Support"
        }
      },
      "created_at": "2026-11-09T10:55:58.000000Z"
    }
  ],
  "links": {
    "first": "http://localhost:8000/api/requests?page=1",
    "last": "http://localhost:8000/api/requests?page=2",
    "prev": null,
    "next": "http://localhost:8000/api/requests?page=2"
  },
  "meta": {
    "current_page": 1,
    "from": 1,
    "last_page": 2,
    "links": [],
    "path": "http://localhost:8000/api/requests",
    "per_page": 15,
    "to": 15,
    "total": 17
  }
}
```

The `links` and `meta` values above are illustrative; Laravel populates them
from the current result count, page, and request URL.

### Detail

`GET /api/requests/{id}` — returns one owned request and its student-visible
timeline. `department` means the current department;
`suggested_department` is the AI suggestion and is a separate nullable object.
No AI confidence, staff identity, internal note, classification-change data,
or redirect reason is returned.

```json
{
  "request": {
    "id": 123,
    "title": "Projector is not working",
    "description": "The projector does not turn on in classroom 204.",
    "location": "Building A, room 204",
    "status": "in_progress",
    "department": {
      "id": 3,
      "name": {
        "ar": "شؤون الطلاب",
        "en": "Student Affairs"
      }
    },
    "suggested_department": {
      "id": 1,
      "name": {
        "ar": "الدعم التقني",
        "en": "IT Support"
      }
    },
    "type": "issue",
    "category": {
      "key": "projector",
      "name_ar": "جهاز العرض",
      "name_en": "Projector"
    },
    "priority": "medium",
    "created_at": "2026-11-09T10:55:58.000000Z",
    "updated_at": "2026-11-09T11:05:00.000000Z",
    "redirect_count": 1,
    "timeline": [
      {
        "type": "redirected",
        "from_department": {
          "id": 1,
          "name": {
            "ar": "الدعم التقني",
            "en": "IT Support"
          }
        },
        "to_department": {
          "id": 3,
          "name": {
            "ar": "شؤون الطلاب",
            "en": "Student Affairs"
          }
        },
        "created_at": "2026-11-09T11:00:00.000000Z"
      },
      {
        "type": "note",
        "message": "We are checking the request.",
        "created_at": "2026-11-09T11:02:00.000000Z"
      }
    ]
  }
}
```

`type`, `status`, `priority`, and timeline event `type` are codes. `category`
contains its stable key and both names; department names have `ar` and `en`
values. Nullable `location`, `suggested_department`, `type`, and `category`
are included as `null` when not set.

Timeline events contain `type` and `created_at`; redirect events additionally
contain `from_department` and `to_department`, and public note events contain
`message` when present. Internal events and classification-change events are
omitted. Redirect reasons, event metadata, and actor information are never
included.

### Read errors

- `401 Unauthorized`: the bearer token is missing, invalid, or expired.
- `403 Forbidden`: an authenticated department head attempted to use a
  student read endpoint.
- `404 Not Found`: the detail ID does not exist or belongs to another student.
- `422 Unprocessable Content`: `group` was supplied with a value other than
  `active` or `completed`; response contains `message` and per-field `errors`.
