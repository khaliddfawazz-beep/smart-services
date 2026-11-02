# Copilot instructions for the smart-services Laravel + Filament app

## Working rules

1. Documentation first. Before writing any Filament code, read the official Filament documentation for the exact major version installed in this project.
2. Never guess APIs. Do not invent class names, method names, namespaces, or config keys. If something is not confirmed by the official docs, say so and ask before guessing.
3. Version safety. The installed Filament version is v4. Do not use v3 syntax. For example, use Filament\Schemas\Schema for forms, not Filament\Forms\Form.
4. Prefer generators. Use the official Artisan generators (php artisan make:filament-*) instead of hand-writing boilerplate, then edit the generated files.
5. Small, reviewable steps. Do one task at a time, explain what changed and why, and list every file created or modified.
6. Do not touch anything outside this task. Do not add API routes, AI/RAG code, or Flutter/mobile app work.
7. If a requirement conflicts with the docs or is unclear, stop and ask a precise question before continuing.

## Project context

- Stack: Laravel 12, Filament v4, MySQL.
- A Flutter mobile app for students will use the Laravel API, but this task is only the Filament web dashboard foundation.
- Only two roles exist: student and department_head. There is no System Admin, Staff, or Technician role.
- Only department heads may log in to the Filament panel. Students must never be able to access it.
- There are 3 departments: IT Support, Maintenance & Facilities, and Student Affairs. Each department head account has users.department_id and it is fixed and cannot be changed by the user.
- Tables (conceptual): users, departments, requests, request_events, and knowledge_articles.
- One single dynamic dashboard for all department heads: what each head sees is decided on the server by auth()->user()->department_id.
- Permissions must be enforced in Laravel using Policies and query scoping, not only by hiding UI.
- The interface language is Arabic (RTL) with English fallback.

## Required instruction

Always read the official Filament v4 docs before generating Filament code.
## PROJECT WORKING RULES (apply to every task)
- Environment: Windows PowerShell. Default tests (SQLite): `php artisan test`. MySQL tests: `.\vendor\bin\pest --configuration=phpunit.mysql.xml [--group=...]`. Groups: `safety-net` must ALWAYS stay green on SQLite and MySQL. `schema-contract` is MySQL-only and describes the target database design: NEVER edit a contract test to make it pass; if you think one is wrong, report it and stop. Never run tests against the `smart_services` development database.
- Database changes: NEW alter migrations only. Never edit an existing migration file. Every migration has a working `down()` and succeeds on `migrate:fresh`. If existing rows would violate a new constraint, fail with a clear message instead of deleting data. Never run `migrate:fresh`, `db:wipe` or any destructive command: tell me to run it.
- Docs first: read the Laravel 12 docs (and Filament v4 docs for dashboard work) and confirm every class/method name against `vendor/` or the existing code. Never invent columns, classes, methods, enum cases, routes, middleware aliases or config keys. Unclear items go under "Needs confirmation" and you ask me.
- Scope discipline: do only the listed tasks, no unrelated refactoring, no extra packages. List every file changed. Cite the docs page above each new class.
- Intentional behavior changes: if a task changes behavior covered by an existing test, update that test and list each changed assertion with the reason. Never weaken a test silently.
- Reporting: finish every task with: files changed, docs used, "Needs confirmation", test results before and after (both databases when relevant), and the exact commands I must run. Then STOP and wait for my confirmation.