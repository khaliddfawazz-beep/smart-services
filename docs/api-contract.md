# Student Mobile API Contract

This document is verified by `ContractConformanceTest`.

**Version 1.4** · 2026-12-11 · Audience: the Flutter developer

This document is the single source of truth for the student mobile API. Do not
build against anything that is not described here (see section 9).

## Contents

1. Introduction, base URLs and endpoint summary
2. Authentication endpoints
3. User profile endpoints
4. Departments endpoint
5. Service requests endpoints
6. Enumerations
7. Rate limits and error handling
8. Breaking changes and changelog
9. Not yet available
10. Client notes

---

## 1. Introduction, base URLs and endpoint summary

### Base URL

All paths in this document are relative to the API base URL, which already ends
with `/api` (for example `POST /login` means `POST {baseUrl}/login`).

| Environment | Base URL |
|---|---|
| Development machine | `http://127.0.0.1:8000/api` |
| Android emulator | `http://10.0.2.2:8000/api` |
| Physical device on the same network | `http://<computer-LAN-IP>:8000/api` (for example `http://192.168.1.25:8000/api`) |
| Demo day (tunnel) | the HTTPS URL provided by the backend team |

Never hardcode the base URL: read it from configuration.

### Headers

```http
Accept: application/json
Content-Type: application/json
Accept-Language: ar
Authorization: Bearer <token>
```

- `Accept: application/json` is required on every call.
- `Content-Type: application/json` is required on requests with JSON bodies.
  `POST /uploads` uses `multipart/form-data`.
- `Accept-Language` is `ar` or `en`. It localizes error messages and validation
  text. Arabic is the default when the header is absent or empty. Successful
  responses return codes and bilingual names (`{ "ar": "...", "en": "..." }`);
  the client chooses which to display.
- `Authorization: Bearer <token>` is required on every endpoint except
  `POST /register` and `POST /login`.

### Conventions

- Dates are ISO 8601 strings in UTC with microseconds and a trailing `Z`, for
  example `2026-11-09T10:30:00.000000Z`. Convert to local time for display.
- Ids are integers. `student_id` is a string.
- A `204 No Content` response has an empty body.
- Unknown JSON fields may be added in future versions. Ignore fields you do not know.

### Accounts and tokens

- Only student accounts can use this API. A guest receives `401`. An
  authenticated department head receives `403` on student endpoints and `401
  invalid_credentials` on login.
- A token is valid for **30 days** from creation. An expired or revoked token
  returns `401` with code `unauthenticated`.
- Tokens are revoked on `POST /logout` (the current token only) and on a
  successful `PUT /user/password` (all tokens).

### Typical flow

1. `POST /register` or `POST /login`, then store the token securely.
2. `GET /departments` to list the departments.
3. If attaching an image, upload it with `POST /uploads` before creating the
   request.
4. `POST /requests/analyze` to get an optional department suggestion and
   knowledge-based solution before submission.
5. If the analysis answered the question and the student solved it without a
   ticket, call `POST /analyses/{id}/solved`.
6. Otherwise, submit it with `POST /requests`, including the returned
   `analysis_id` and `attachment_id` if applicable.
7. `GET /requests` and `GET /requests/{id}` to track requests.

### Endpoint summary

| Method and path | Token | Success | Possible errors |
|---|---|---|---|
| `POST /register` | no | 201 | 422, 429 |
| `POST /login` | no | 200 | 401 `invalid_credentials`, 422, 429 |
| `GET /user` | yes | 200 | 401, 403 |
| `POST /logout` | yes | 204 | 401, 403 |
| `PATCH /user` | yes | 200 | 401, 403, 422, 429 |
| `PUT /user/password` | yes | 204 | 401, 403, 422, 429 |
| `GET /departments` | yes | 200 | 401, 403 |
| `POST /uploads` | yes | 201 | 401, 403, 422, 429 |
| `POST /requests/analyze` | yes | 200 | 401, 403, 422, 429 |
| `POST /analyses/{id}/solved` | yes | 204 | 401, 403, 404, 409 `analysis_already_submitted`, 422 `analysis_not_answered`, 429 |
| `POST /requests` | yes | 201 (new) or 200 (replay) | 401, 403, 422, 429 |
| `GET /requests` | yes | 200 | 401, 403, 422 |
| `GET /requests/{id}` | yes | 200 | 401, 403, 404 |
| `GET /requests/{id}/attachment` | yes | 200 (image bytes) | 401, 403, 404 |

---

## 2. Authentication endpoints

### POST /register

Creates a student account and signs it in. No token is required.

<!-- example: register-request -->
```json
{
  "full_name": "Student Example",
  "email": "student@ypu.edu.sy",
  "student_id": "20231234",
  "password": "CorrectPassword123!",
  "password_confirmation": "CorrectPassword123!"
}
```

Rules (all enforced by the server; inputs are trimmed and the email is
lowercased by the server):

| Field | Rule |
|---|---|
| `full_name` | required, maximum 255 characters |
| `email` | required, valid, unique, and it must belong to the student university domain configured on the server (currently `ypu.edu.sy`) |
| `student_id` | required, unique, maximum 20 characters |
| `password` | required, must satisfy the server password rules, and must equal `password_confirmation` |

The client should only check that the fields are filled and that the password and
its confirmation match. For every other rule, display the messages the server
returns in `errors`. A `role` field, if sent, is ignored. The old key `name` is not
accepted (see section 8).

Success `201 Created` (the student is signed in immediately):

<!-- example: register-201 -->
```json
{
  "token": "<plain-text-token>",
  "user": {
    "id": 123,
    "full_name": "Student Example",
    "email": "student@ypu.edu.sy",
    "student_id": "20231234"
  }
}
```

Errors: `422 validation_failed` with `errors` keyed by `full_name`, `email`,
`student_id` and `password`; `429 too_many_requests`.

### POST /login

Signs in a student. No token is required.

<!-- example: login-request -->
```json
{
  "email": "student@ypu.edu.sy",
  "password": "CorrectPassword123!"
}
```

Success `200 OK` with the same body as registration (`token` and `user`).

Errors:

- `401 invalid_credentials`: wrong credentials, or the account is not a student
  account. The response never says which. This is a credentials error, NOT an
  expired session.
- `422 validation_failed`: `errors` keyed by `email` and `password`.
- `429 too_many_requests`.

<!-- example: login-401-invalid-credentials -->
```json
{
  "code": "invalid_credentials",
  "message": "The email or password is incorrect."
}
```

### GET /user

Returns the signed-in student. Use it at app start to verify a stored token.

<!-- example: user-200 -->
```json
{
  "user": {
    "id": 123,
    "full_name": "Student Example",
    "email": "student@ypu.edu.sy",
    "student_id": "20231234"
  }
}
```

Errors: `401 unauthenticated` (missing, expired or revoked token), `403 forbidden`
(not a student account).

### POST /logout

Revokes only the token used for this request. Success `204 No Content` with an
empty body. Other tokens of the same account stay valid. Errors:
`401 unauthenticated`, `403 forbidden`. The client should clear its local session
even if this call fails.

---

## 3. User profile endpoints

Both endpoints require a student token. Additional request fields are ignored.

### PATCH /user

Updates only the name. Email, student id and role cannot be changed here;
submitted values for them are ignored.

<!-- example: profile-request -->
```json
{
  "full_name": "  Updated Student  "
}
```

`full_name` is required, trimmed, and limited to 255 characters. Success `200 OK`:

<!-- example: profile-200 -->
```json
{
  "user": {
    "id": 123,
    "full_name": "Updated Student",
    "email": "student@ypu.edu.sy",
    "student_id": "20231234"
  }
}
```

Errors: `422 validation_failed` (`errors.full_name`), `401`, `403`, `429`.

### PUT /user/password

Changes the password after verifying the current one.

<!-- example: password-request -->
```json
{
  "current_password": "CorrectPassword123!",
  "password": "NewPassword456!",
  "password_confirmation": "NewPassword456!"
}
```

Rules: `current_password` must match the signed-in student's password;
`password` follows the same server rules as registration, must equal
`password_confirmation`, and must differ from `current_password`.

Success `204 No Content` with an empty body. The server revokes ALL tokens of the
student, including the token used for this request. The client must clear its
stored token, sign the user out locally, and show the login screen.

Errors: `422 validation_failed` with `errors` keyed by `current_password` or
`password`; `401`; `403`; `429`.

<!-- example: password-422-validation -->
```json
{
  "code": "validation_failed",
  "message": "The submitted data is invalid.",
  "errors": {
    "current_password": [
      "<localized message>"
    ]
  }
}
```

---

## 4. Departments endpoint

### GET /departments

Requires a student token (guest `401`, department head `403`). Returns all
departments ordered by `id`.

<!-- example: departments-200 -->
```json
{
  "data": [
    {
      "id": 1,
      "slug": "it_support",
      "name": {
        "ar": "الدعم التقني",
        "en": "IT Support"
      },
      "description": null
    },
    {
      "id": 2,
      "slug": "maintenance_facilities",
      "name": {
        "ar": "الصيانة والمرافق",
        "en": "Maintenance & Facilities"
      },
      "description": null
    },
    {
      "id": 3,
      "slug": "student_affairs",
      "name": {
        "ar": "شؤون الطلاب",
        "en": "Student Affairs"
      },
      "description": null
    }
  ]
}
```

`description` may be `null`; keep a local fallback text. Use `slug`, never `id`,
to choose department icons or local texts.

---

## 5. Service requests endpoints

All endpoints in this section require a student token. A student only ever sees
their own requests.

### POST /uploads

Uploads one image before a request exists. Send `multipart/form-data` with the
`image` field. The content must be JPEG (`jpg` or `jpeg`), PNG, or WebP and must
not exceed 5 MB. File type is determined from the content, not the extension or
client MIME type; SVG and all other formats are rejected. The server stores the
file privately using a random name. An unclaimed upload expires after 24 hours.

Limit: 20 uploads per hour per student.

Success `201 Created`:

<!-- example: uploads-201 -->
```json
{
  "upload": {
    "id": "550e8400-e29b-41d4-a716-446655440000",
    "mime": "image/jpeg",
    "size": 12345,
    "expires_at": "2026-11-12T10:30:00.000000Z"
  }
}
```

The UUID may be used once, by the same student, in `POST /requests` before it
expires. Invalid, expired, claimed, or other-student upload IDs return `422`
with an `errors.attachment_id` message.

### POST /requests/analyze

Analyzes a request before it is submitted and stores one private analysis for
the authenticated student. It does not create a service request. Send a title
and description; location is optional. Inputs are trimmed, and the description
must contain 10 to 5000 characters.

Omit `department_id` for automatic triage. The response may suggest a
department, category, request type, priority, and summary. If a safe, relevant
knowledge answer is available, it also returns steps and article sources.
Provide an existing `department_id` to choose the department manually; the
server skips triage and leaves category, type, priority, and summary null.

The knowledge question is `title`, a newline, and `description`; location is
not included. Safety-risk text is never sent to retrieval or answer generation.
Whenever `safety_risk` is true, the solution is safety-blocked. Otherwise, when
triage fails, requests manual review, or the remaining time budget is too small
for RAG, the solution is unavailable. An AI failure still returns `200` with
`analysis.status` set to `unavailable`; validation, authentication, and
rate-limit errors retain their normal HTTP statuses.

Clients must check `analysis.safety_risk` first. Whenever it is `true`, show the
safety state regardless of `analysis.status`, `needs_manual_department`, or
`solution.status`.

<!-- example: analyze-auto-request -->
```json
{
  "title": "Wi-Fi connection problem",
  "description": "I cannot connect to the campus wireless network.",
  "location": "Building A, room 204"
}
```

<!-- example: analyze-auto-answered -->
```json
{
  "analysis": {
    "id": 101,
    "status": "success",
    "mode": "auto",
    "safety_risk": false,
    "needs_manual_department": false,
    "suggestion": {
      "department": {
        "id": 1,
        "slug": "it_support",
        "name": {
          "ar": "الدعم التقني",
          "en": "IT Support"
        }
      },
      "category": {
        "key": "network",
        "name": {
          "ar": "الشبكة",
          "en": "Network"
        }
      },
      "type": "issue",
      "priority": "medium",
      "summary": "The student cannot connect to campus Wi-Fi."
    },
    "solution": {
      "status": "answered",
      "steps": [
        "Restart the device and reconnect to the campus network."
      ],
      "sources": [
        {
          "article_id": 25,
          "title": "Connecting to campus Wi-Fi"
        }
      ]
    }
  }
}
```

<!-- example: analyze-auto-no-answer -->
```json
{
  "analysis": {
    "id": 102,
    "status": "success",
    "mode": "auto",
    "safety_risk": false,
    "needs_manual_department": false,
    "suggestion": {
      "department": {
        "id": 1,
        "slug": "it_support",
        "name": {
          "ar": "الدعم التقني",
          "en": "IT Support"
        }
      },
      "category": {
        "key": "network",
        "name": {
          "ar": "الشبكة",
          "en": "Network"
        }
      },
      "type": "issue",
      "priority": "medium",
      "summary": "The student cannot connect to campus Wi-Fi."
    },
    "solution": {
      "status": "no_answer",
      "steps": [],
      "sources": []
    }
  }
}
```

<!-- example: analyze-auto-safety -->
```json
{
  "analysis": {
    "id": 103,
    "status": "success",
    "mode": "auto",
    "safety_risk": true,
    "needs_manual_department": false,
    "suggestion": {
      "department": {
        "id": 2,
        "slug": "maintenance_facilities",
        "name": {
          "ar": "الصيانة والمرافق",
          "en": "Maintenance & Facilities"
        }
      },
      "category": {
        "key": "electricity",
        "name": {
          "ar": "الكهرباء",
          "en": "Electricity"
        }
      },
      "type": "issue",
      "priority": "high",
      "summary": "A possible electrical hazard was reported."
    },
    "solution": {
      "status": "safety_blocked",
      "steps": [],
      "sources": []
    }
  }
}
```

<!-- example: analyze-auto-unavailable-ai-failure -->
```json
{
  "analysis": {
    "id": 104,
    "status": "unavailable",
    "mode": "auto",
    "safety_risk": true,
    "needs_manual_department": true,
    "suggestion": {
      "department": null,
      "category": null,
      "type": null,
      "priority": null,
      "summary": null
    },
    "solution": {
      "status": "safety_blocked",
      "steps": [],
      "sources": []
    }
  }
}
```

<!-- example: analyze-auto-needs-manual-department -->
```json
{
  "analysis": {
    "id": 105,
    "status": "success",
    "mode": "auto",
    "safety_risk": false,
    "needs_manual_department": true,
    "suggestion": {
      "department": null,
      "category": null,
      "type": "issue",
      "priority": "medium",
      "summary": "Please choose the department that should handle this request."
    },
    "solution": {
      "status": "unavailable",
      "steps": [],
      "sources": []
    }
  }
}
```

<!-- example: analyze-manual-answered -->
```json
{
  "analysis": {
    "id": 106,
    "status": "success",
    "mode": "manual",
    "safety_risk": false,
    "needs_manual_department": false,
    "suggestion": {
      "department": {
        "id": 2,
        "slug": "maintenance_facilities",
        "name": {
          "ar": "الصيانة والمرافق",
          "en": "Maintenance & Facilities"
        }
      },
      "category": null,
      "type": null,
      "priority": null,
      "summary": null
    },
    "solution": {
      "status": "answered",
      "steps": [
        "Restart the device and reconnect it."
      ],
      "sources": [
        {
          "article_id": 27,
          "title": "Facilities troubleshooting guide"
        }
      ]
    }
  }
}
```

| Field | Rule |
|---|---|
| `title` | required, maximum 255 characters |
| `description` | required, 10 to 5000 characters |
| `location` | optional (omit or `null`), maximum 255 characters |
| `department_id` | optional; if supplied, must identify an existing department |

Strings are trimmed by the server. Character limits count Unicode characters.
The response contains no model output, safety-term matches, confidence, scores,
or retrieval counters. Limit: 6 analyses per minute and 30 per hour per student.

### POST /analyses/{id}/solved

Marks an answered analysis as solved without creating a ticket. Send no request
body. The analysis must belong to the authenticated student; a missing or
another-student ID returns `404 not_found`. A successful call returns `204 No
Content` with an empty body. Repeating the call after it has been marked solved
also returns `204`.

Only analyses with `rag_status: "answered"` can be marked solved. Other RAG
statuses return `422 analysis_not_answered`. An analysis already submitted with
a request returns `409 analysis_already_submitted`. Limit: 20 calls per minute
per student.

<!-- example: analyses-solved-request -->
```http
POST /api/analyses/101/solved
Authorization: Bearer <token>
```

<!-- example: analyses-solved-204 -->
```http
HTTP/1.1 204 No Content
```

### POST /requests

Submits a final request. The server decides the student, the initial status,
routing, dates, priority and all internal classification fields; client-sent
values for those are ignored. Optionally include the stored `analysis_id` from
`POST /requests/analyze`; the client cannot supply or override any analysis
details.

To attach an image, first upload it with `POST /uploads` and supply the returned
UUID as `attachment_id`.

<!-- example: requests-post-request -->
```json
{
  "title": "Wi-Fi connection problem",
  "description": "I cannot connect to the campus wireless network.",
  "location": "Building A, room 204",
  "department_id": 1,
  "attachment_id": "550e8400-e29b-41d4-a716-446655440000",
  "analysis_id": 101
}
```

| Field | Rule |
|---|---|
| `title` | required, maximum 255 characters |
| `description` | required, 10 to 5000 characters |
| `location` | optional (omit or `null`), maximum 255 characters |
| `department_id` | required, must identify an existing department |
| `attachment_id` | optional UUID for an unexpired, unclaimed upload belonging to the authenticated student |
| `analysis_id` | optional integer identifying an analysis belonging to this student, created within the last 24 hours, with no outcome and no linked ticket |

An invalid `analysis_id` returns `422 validation_failed` with an
`errors.analysis_id` entry. A valid analysis is linked inside the request
transaction; the stored suggestion and summary are copied to the ticket and its
outcome becomes `submitted`. Classification is prefilled only when the chosen
department matches the stored suggestion, and the suggested category must be
active and belong to that department. Selecting another department keeps the
stored suggestion visible but leaves classification unfilled. Manual-mode
analyses remain `student_manual` routed.

Strings are trimmed by the server. Character limits count Unicode characters.

Optional header: `Idempotency-Key: <UUID>`. Reuse the same key only when retrying
the same payload, including the same `attachment_id` and `analysis_id` (see
section 10). A replay
for the same student with the same payload returns the original request with
`200 OK` and the same body as the original `201`, without claiming the upload
again. Reusing the key with a different payload returns `422
idempotency_key_reused`. Keys are scoped to the student.

New request `201 Created`:

<!-- example: requests-post-201 -->
```json
{
  "request": {
    "id": 123,
    "title": "Wi-Fi connection problem",
    "description": "I cannot connect to the campus wireless network.",
    "location": "Building A, room 204",
    "status": "new",
    "department": {
      "id": 1,
      "slug": "it_support",
      "name": {
        "ar": "الدعم التقني",
        "en": "IT Support"
      }
    },
    "created_at": "2026-11-09T10:30:00.000000Z"
  }
}
```

Validation error `422` (keys can be `title`, `description`, `location`,
`department_id`, `attachment_id`, `analysis_id`):

<!-- example: requests-post-422 -->
```json
{
  "code": "validation_failed",
  "message": "The submitted data is invalid.",
  "errors": {
    "title": [
      "The Title field is required."
    ]
  }
}
```

For an unavailable analysis, the field error is keyed by `analysis_id`:

<!-- example: requests-post-422-analysis-id -->
```json
{
  "code": "validation_failed",
  "message": "The submitted data is invalid.",
  "errors": {
    "analysis_id": [
      "The selected analysis is invalid, expired, already used, or not available."
    ]
  }
}
```

### GET /requests

Returns the student's requests, newest first, 15 per page.

| Query parameter | Meaning |
|---|---|
| `limit` | Ignored; the page size is fixed at 15. |
| `page` | Page number, starting at 1. Non-positive and non-numeric values resolve to page 1. |
| `group` | optional: `active` (`new`, `in_progress`) or `completed` (`resolved`, `closed`). Any other value returns `422`. Omit it for all requests. |

The `limit` is ignored; only `group` is validated. Other query parameters are
ignored.

```http
GET /api/requests?group=active&page=1
```

Response `200 OK`:

<!-- example: requests-get-200 -->
```json
{
  "data": [
    {
      "id": 124,
      "title": "Projector is not working",
      "status": "new",
      "department": {
        "id": 2,
        "slug": "maintenance_facilities",
        "name": {
          "ar": "الصيانة والمرافق",
          "en": "Maintenance & Facilities"
        }
      },
      "created_at": "2026-11-10T08:15:00.000000Z"
    },
    {
      "id": 123,
      "title": "Wi-Fi connection problem",
      "status": "in_progress",
      "department": {
        "id": 1,
        "slug": "it_support",
        "name": {
          "ar": "الدعم التقني",
          "en": "IT Support"
        }
      },
      "created_at": "2026-11-09T10:30:00.000000Z"
    }
  ],
  "links": {
    "first": "http://127.0.0.1:8000/api/requests?page=1",
    "last": "http://127.0.0.1:8000/api/requests?page=1",
    "prev": null,
    "next": null
  },
  "meta": {
    "current_page": 1,
    "from": 1,
    "last_page": 1,
    "links": [
      {
        "url": null,
        "page": null,
        "label": "&laquo; Previous",
        "active": false
      },
      {
        "url": "http://127.0.0.1:8000/api/requests?page=1",
        "page": 1,
        "label": "1",
        "active": true
      },
      {
        "url": null,
        "page": null,
        "label": "Next &raquo;",
        "active": false
      }
    ],
    "path": "http://127.0.0.1:8000/api/requests",
    "per_page": 15,
    "to": 2,
    "total": 2
  }
}
```

`meta` may contain additional standard pagination fields. Rely only on
`current_page`, `last_page`, `per_page` and `total`. Load the next page while
`current_page < last_page`.

### GET /requests/{id}

Returns one of the student's requests. A request owned by another student and an
unknown id both return `404 not_found`.

<!-- example: requests-show-200 -->
```json
{
  "request": {
    "id": 123,
    "title": "Wi-Fi connection problem",
    "description": "I cannot connect to the campus wireless network.",
    "location": "Building A, room 204",
    "status": "new",
    "department": {
      "id": 3,
      "slug": "student_affairs",
      "name": {
        "ar": "شؤون الطلاب",
        "en": "Student Affairs"
      }
    },
    "suggested_department": null,
    "type": "issue",
    "category": null,
    "attachment": {
      "mime": "image/jpeg",
      "size": 12345
    },
    "priority": "medium",
    "created_at": "2026-11-09T10:30:00.000000Z",
    "updated_at": "2026-11-09T10:50:00.000000Z",
    "redirect_count": 1,
    "timeline": [
      {
        "type": "created",
        "created_at": "2026-11-09T10:30:00.000000Z"
      },
      {
        "type": "status_changed",
        "to_status": "in_progress",
        "created_at": "2026-11-09T10:45:00.000000Z"
      },
      {
        "type": "redirected",
        "from_department": {
          "id": 1,
          "slug": "it_support",
          "name": {
            "ar": "الدعم التقني",
            "en": "IT Support"
          }
        },
        "to_department": {
          "id": 3,
          "slug": "student_affairs",
          "name": {
            "ar": "شؤون الطلاب",
            "en": "Student Affairs"
          }
        },
        "created_at": "2026-11-09T10:50:00.000000Z"
      },
      {
        "type": "note",
        "message": "Your request is being reviewed.",
        "created_at": "2026-11-09T11:00:00.000000Z"
      }
    ]
  }
}
```

Field notes:

- `attachment` is `null` when no image was submitted; otherwise it contains
  only `mime` and `size`. The response never exposes a file URL.
- `department` is the department that currently owns the request.
  `suggested_department` is a separate object (or `null`) and is never the current owner.
- `type`, `category`, `priority` and `suggested_department` may be `null`. Requests
  created from the app currently have `type = null` and `category = null` until a
  department head classifies them. Show a neutral "not classified" label.
- `category` has the shape `{ "key": "network", "name": { "ar": "...", "en": "..." } }`
  when present.
- `redirect_count` is the number of times the request was redirected to another
  department.
- After a redirect the request is `new` again in the receiving department. Always
  use the `status` field for the current status. Never derive it from the last
  `status_changed` event.
- `timeline` is in ascending chronological order (oldest first) and contains only
  student-visible events. Event types and their fields:

| `type` | Extra fields |
|---|---|
| `created` | none |
| `status_changed` | `to_status` (a status code) |
| `redirected` | `from_department`, `to_department` (department objects) |
| `note` | `message` (text written for the student) |

  Redirect reasons, internal notes, internal classification changes, event
  metadata and staff identities are never returned. Ignore event types you do not
  know.

### GET /requests/{id}/attachment

Streams the attached image bytes for the authenticated student who owns the
request. The response has the stored `Content-Type`, `X-Content-Type-Options:
nosniff`, and `Cache-Control: private`. Requests without an image, unknown IDs,
and requests owned by another student return `404`; guests receive `401` and
department heads receive `403`.

### Status meaning for the student

| `status` | Meaning |
|---|---|
| `new` | Submitted and waiting for the department to start (also after a redirect) |
| `in_progress` | The department is working on it |
| `resolved` | The department marked it as solved |
| `closed` | Finished; no more changes |

---

## 6. Enumerations

| Field | Values |
|---|---|
| Request `status` | `new`, `in_progress`, `resolved`, `closed` |
| Request `type` | `issue`, `service_request`, `inquiry` (nullable) |
| Request `priority` | `low`, `medium`, `high` (nullable) |
| Timeline event `type` | `created`, `status_changed`, `redirected`, `note` |
| Department `slug` | `it_support`, `maintenance_facilities`, `student_affairs` |

Request categories have a stable `key` and a bilingual `name`. Keys by department:

| Department | Category keys |
|---|---|
| `it_support` | `network`, `accounts`, `hardware`, `printers`, `software`, `other` |
| `maintenance_facilities` | `electricity`, `plumbing`, `hvac`, `furniture`, `cleaning`, `other` |
| `student_affairs` | `documents`, `registration`, `student_card`, `schedules_exams`, `other` |

Treat any unknown enum value as "unknown" and never crash on it.

---

## 7. Rate limits and error handling

### Rate limits

A limited request returns `429` with the shared JSON error body and a
`Retry-After` header containing the wait in seconds.

| Endpoint | Limit | Counted per |
|---|---:|---|
| `POST /register` | 5 per minute | client IP |
| `POST /login` | 5 per minute | normalized email and client IP |
| `POST /requests/analyze` | 6 per minute; 30 per hour | student |
| `POST /analyses/{id}/solved` | 20 per minute | student |
| `POST /requests` | 10 per hour | student (an idempotent replay still counts) |
| `POST /uploads` | 20 per hour | student |
| `PATCH /user` | 10 per minute | student |
| `PUT /user/password` | 5 per minute | student |

```http
HTTP/1.1 429 Too Many Requests
Retry-After: 42
```

### Error format

Every API error has a stable `code` and a localized `message`. Validation errors
also include `errors`, keyed by request field; each value is an array of localized
messages. Codes and keys never change with `Accept-Language`. Never parse or match
message texts.

### Error codes

| HTTP | `code` | Meaning |
|---:|---|---|
| 401 | `invalid_credentials` | Login credentials are invalid or belong to a non-student account |
| 401 | `unauthenticated` | A valid bearer token is required (missing, expired or revoked) |
| 403 | `forbidden` | The authenticated account cannot use student endpoints |
| 404 | `not_found` | The resource does not exist or is not visible to this student |
| 409 | `analysis_already_submitted` | The analysis has already been submitted with a request |
| 422 | `validation_failed` | A field failed validation; see `errors` |
| 422 | `analysis_not_answered` | The analysis does not contain an answer that can be marked solved |
| 422 | `idempotency_key_reused` | The idempotency key was used with a different payload |
| 429 | `too_many_requests` | A rate limit was exceeded; see `Retry-After` |
| 500 | `server_error` | An unexpected server error occurred |

### Validation keys by endpoint

These are the complete `errors` keys returned for invalid input. Endpoints with
`—` do not validate request fields.

| Endpoint | Validation error keys |
|---|---|
| `POST /register` | `email`, `full_name`, `password`, `student_id` |
| `POST /login` | `email`, `password` |
| `GET /user` | — |
| `POST /logout` | — |
| `PATCH /user` | `full_name` |
| `PUT /user/password` | `current_password`, `password` |
| `GET /departments` | — |
| `POST /uploads` | `image` |
| `POST /requests/analyze` | `department_id`, `description`, `location`, `title` |
| `POST /analyses/{id}/solved` | — |
| `POST /requests` | `analysis_id`, `attachment_id`, `department_id`, `description`, `idempotency_key`, `location`, `title` |
| `GET /requests` | `group` |
| `GET /requests/{id}` | — |
| `GET /requests/{id}/attachment` | — |

### Error bodies

`401 invalid_credentials` (login only):

<!-- example: error-401-invalid-credentials -->
```json
{
  "code": "invalid_credentials",
  "message": "The email or password is incorrect."
}
```

`401 unauthenticated`:

<!-- example: error-401-unauthenticated -->
```json
{
  "code": "unauthenticated",
  "message": "Authentication is required."
}
```

`403 forbidden`:

<!-- example: error-403-forbidden -->
```json
{
  "code": "forbidden",
  "message": "You are not allowed to perform this action."
}
```

`404 not_found`:

<!-- example: error-404-not-found -->
```json
{
  "code": "not_found",
  "message": "The requested resource was not found."
}
```

`409 analysis_already_submitted`:

<!-- example: analysis-solved-409-already-submitted -->
```json
{
  "code": "analysis_already_submitted",
  "message": "This analysis has already been submitted with a request."
}
```

`422 validation_failed`:

<!-- example: error-422-validation-failed -->
```json
{
  "code": "validation_failed",
  "message": "The submitted data is invalid.",
  "errors": {
    "full_name": [
      "The Full name field is required."
    ]
  }
}
```

`422 analysis_not_answered`:

<!-- example: analysis-solved-422-not-answered -->
```json
{
  "code": "analysis_not_answered",
  "message": "Only answered analyses can be marked as solved."
}
```

`422 idempotency_key_reused`:

<!-- example: error-422-idempotency-key-reused -->
```json
{
  "code": "idempotency_key_reused",
  "message": "This idempotency key was already used with a different request."
}
```

`429 too_many_requests` (with the `Retry-After` header shown above):

<!-- example: error-429-too-many-requests -->
```json
{
  "code": "too_many_requests",
  "message": "Too many requests. Please try again later."
}
```

`500 server_error`:

<!-- example: error-500-server-error -->
```json
{
  "code": "server_error",
  "message": "An unexpected server error occurred."
}
```

Message texts above are the English versions; with `Accept-Language: ar` the same
codes return Arabic messages.

---

## 8. Breaking changes and changelog

### Version 1.4 (2026-12-11)

- **Solved analyses:** added `POST /analyses/{id}/solved` with idempotent `204`
  success, ownership checks, a 20-per-minute student limit, and distinct
  `analysis_not_answered` / `analysis_already_submitted` errors.
- **Analysis submission:** added optional `analysis_id` to `POST /requests`,
  including stored-analysis linking, conditional classification prefill, and
  `errors.analysis_id` validation. Idempotency now includes `analysis_id`.

### Version 1.3 (2026-12-10)

- **Request analysis:** added `POST /requests/analyze` with automatic and manual
  department modes, safety blocking, and optional knowledge-based solutions.
  This is additive; it does not create a request or change `POST /requests`.

### Version 1.2 (2026-11-11)

- **Image attachments:** added `POST /uploads`, optional `attachment_id` on
  `POST /requests`, the `attachment` detail field, and
  `GET /requests/{id}/attachment`. This is additive; existing requests without
  images continue to work.

### Version 1.1 (2026-11-11)

- **Registration name:** send `full_name` instead of `name` in `POST /register`.
  The old `name` key is not accepted; omitting `full_name` produces an error under
  `errors.full_name`.
- **New endpoints:** `PATCH /user` and `PUT /user/password`.
- **Password change:** a successful change revokes ALL tokens, including the
  current one. Clear the stored token and return to the login screen.
- **Departments:** `GET /departments` is available for authenticated students.
- **Shared shapes:** departments use `slug` and a nested bilingual `name`;
  categories use a nested bilingual `name`.
- **Timeline:** ascending order; `created` and `status_changed` events are visible.
- **Errors:** all errors use a stable `code` and a localized `message`.

---

## 9. Not yet available

Do not build against these. Each will arrive with a new contract version.

- Announcements.
- Password recovery (forgot password).

Until the AI analysis exists, the student always chooses the department manually.

---

## 10. Client notes

- **Idempotency:** generate a new UUID for every submission the user starts, reuse
  it only when retrying the same payload (including `attachment_id` and
  `analysis_id`) after a network failure or a server error, and generate a new
  one if the user edits any field.
- **401 handling:** a 401 on `POST /login` is a credentials error to show inline. A
  401 on any other endpoint means the session is invalid: clear the token and go to
  the login screen.
- **429 handling:** disable the action and wait the number of seconds in
  `Retry-After`.
- **Validation errors:** show each `errors.<field>` message under its field.
- **Language:** send `Accept-Language` matching the app language and read the
  localized `name` accordingly.
- **Token storage:** keep the token in secure storage, never in logs.
- **Image upload:** let the user pick one image and shrink it on the device before
  uploading so it stays under 5 MB (for example JPEG quality 80 and a maximum side of
  about 1600 px). Send it as `multipart/form-data` in the field `image` and let the HTTP
  client set the multipart boundary. If the upload succeeds but `POST /requests` fails,
  retry with the same `attachment_id` (it stays valid for 24 hours).
- **Showing an attachment:** `GET /requests/{id}/attachment` requires the `Authorization`
  header. Load it with the HTTP client (or an image widget that accepts request headers),
  never as a public URL. Handle `404` (no image) and show a placeholder on failure.
