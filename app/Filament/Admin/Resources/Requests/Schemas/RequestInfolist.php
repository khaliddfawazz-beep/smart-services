<?php

namespace App\Filament\Admin\Resources\Requests\Schemas;

use App\Enums\RequestPriority;
use App\Enums\RequestType;
use App\Models\ServiceRequest;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class RequestInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('requests.view_sections.request_details'))
                    ->schema([
                        TextEntry::make('title')
                            ->label(__('requests.fields.title'))
                            ->columnSpanFull(),
                        TextEntry::make('description')
                            ->label(__('requests.fields.description'))
                            ->extraAttributes(['class' => 'whitespace-pre-line'])
                            ->columnSpanFull(),
                        TextEntry::make('location')
                            ->label(__('requests.fields.location'))
                            ->placeholder(__('requests.neutral')),
                        TextEntry::make('created_at')
                            ->label(__('requests.fields.submitted'))
                            ->dateTime(),
                        TextEntry::make('attachment_path')
                            ->label(__('requests.fields.attachment'))
                            ->formatStateUsing(function (?string $state, ServiceRequest $record): ?HtmlString {
                                if ($state === null) {
                                    return null;
                                }

                                $previewUrl = route('admin.requests.attachment', ['id' => $record->id]);
                                $downloadUrl = route('admin.requests.attachment', [
                                    'id' => $record->id,
                                    'download' => 1,
                                ]);

                                return new HtmlString(
                                    '<div class="space-y-2"><img src="'.e($previewUrl).'" alt="'.e(__('requests.fields.attachment')).'" class="max-h-96 rounded-lg"><p><a href="'.e($downloadUrl).'">'.e(__('requests.attachment.download')).'</a></p></div>',
                                );
                            })
                            ->html()
                            ->visible(fn (ServiceRequest $record): bool => $record->attachment_path !== null)
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make(__('requests.view_sections.student'))
                    ->schema([
                        TextEntry::make('student.name')
                            ->label(__('requests.fields.student')),
                        TextEntry::make('student.student_id')
                            ->label(__('requests.fields.student_id')),
                    ])
                    ->columns(2),
                Section::make(__('requests.view_sections.classification'))
                    ->schema([
                        TextEntry::make('type')
                            ->label(__('requests.fields.type'))
                            ->formatStateUsing(fn (?RequestType $state): string => $state?->getLabel() ?? __('requests.type.unclassified'))
                            ->badge(),
                        TextEntry::make('category.name')
                            ->label(__('requests.fields.category'))
                            ->placeholder(__('requests.neutral')),
                        TextEntry::make('priority')
                            ->label(__('requests.fields.priority'))
                            ->badge(),
                        TextEntry::make('status')
                            ->label(__('requests.fields.status'))
                            ->badge(),
                    ])
                    ->columns(2),
                Section::make(__('requests.view_sections.ai_suggestion'))
                    ->description(__('requests.ai.suggestion_warning'))
                    ->schema([
                        TextEntry::make('ai_empty')
                            ->label(__('requests.ai.empty_label'))
                            ->state(__('requests.ai.empty'))
                            ->visible(fn (ServiceRequest $record): bool => $record->aiResult === null)
                            ->columnSpanFull(),
                        TextEntry::make('aiResult.suggested_type')
                            ->label(__('requests.fields.type'))
                            ->formatStateUsing(fn (?string $state): string => RequestType::tryFrom($state ?? '')?->getLabel() ?? __('requests.neutral'))
                            ->visible(fn (ServiceRequest $record): bool => $record->aiResult !== null)
                            ->badge(),
                        TextEntry::make('aiResult.suggested_priority')
                            ->label(__('requests.fields.priority'))
                            ->formatStateUsing(fn (?string $state): string => RequestPriority::tryFrom($state ?? '')?->getLabel() ?? __('requests.neutral'))
                            ->visible(fn (ServiceRequest $record): bool => $record->aiResult !== null)
                            ->badge(),
                        TextEntry::make('aiResult.suggestedCategory.name')
                            ->label(__('requests.fields.category'))
                            ->placeholder(__('requests.neutral'))
                            ->visible(fn (ServiceRequest $record): bool => $record->aiResult !== null),
                        TextEntry::make('aiResult.suggestedDepartment.name')
                            ->label(__('requests.ai.suggested_department'))
                            ->placeholder(__('requests.neutral'))
                            ->visible(fn (ServiceRequest $record): bool => $record->aiResult !== null),
                        TextEntry::make('aiResult.summary')
                            ->label(__('requests.ai.summary'))
                            ->placeholder(__('requests.neutral'))
                            ->extraAttributes(['class' => 'whitespace-pre-line'])
                            ->columnSpanFull()
                            ->visible(fn (ServiceRequest $record): bool => $record->aiResult !== null),
                    ])
                    ->columns(2),
            ]);
    }
}
