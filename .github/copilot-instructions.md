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
