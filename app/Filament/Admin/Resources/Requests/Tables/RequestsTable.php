<?php

namespace App\Filament\Admin\Resources\Requests\Tables;

use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Models\Department;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Services\AddRequestNote;
use App\Services\ChangeRequestStatus;
use App\Services\RedirectRequest;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class RequestsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
    TextColumn::make('id')
        ->sortable()
        ->toggleable(),

    TextColumn::make('title')
        ->label(__('requests.fields.title'))
        ->searchable()
        ->limit(40)
        ->toggleable(),

    TextColumn::make('student.name')
        ->label(__('requests.fields.student'))
        ->sortable()
        ->searchable()
        ->toggleable(),

    TextColumn::make('type')
        ->label(__('requests.fields.type'))
        ->sortable()
        ->searchable()
        ->badge()
        ->toggleable(),

    TextColumn::make('priority')
        ->label(__('requests.fields.priority'))
        ->sortable()
        ->searchable()
        ->badge()
        ->toggleable(),

    TextColumn::make('status')
        ->label(__('requests.fields.status'))
        ->sortable()
        ->searchable()
        ->badge()
        ->toggleable(),

    TextColumn::make('redirected_indicator')
        ->label(__('requests.fields.redirected'))
        ->state(fn (ServiceRequest $record): ?string => $record->redirect_count > 0
            ? __('requests.events.types.redirected')
            : null)
        ->badge()
        ->color('warning')
        ->toggleable(),

    TextColumn::make('department_assigned_at')
        ->label(__('requests.fields.received'))
        ->dateTime('Y-m-d H:i') // <--- تم إصلاح الوقت هنا (أزلنا relative ووضعنا صيغة واضحة)
        ->tooltip(fn ($state): ?string => $state?->timezone(config('app.timezone'))->toDateTimeString())
        ->sortable()
        ->toggleable(),

    TextColumn::make('created_at')
        ->label(__('requests.fields.submitted'))
        ->dateTime('Y-m-d H:i')
        ->sortable()
        ->toggleable(isToggledHiddenByDefault: true),

    TextColumn::make('updated_at')
        ->label(__('requests.fields.last_updated'))
        ->dateTime('Y-m-d H:i')
        ->sortable()
        ->toggleable(isToggledHiddenByDefault: true),
])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('requests.filters.status'))
                    ->options(fn (): array => collect(RequestStatus::cases())
                        ->mapWithKeys(fn (RequestStatus $status): array => [$status->value => $status->getLabel()])
                        ->all()),
                Filter::make('redirected_only')
                    ->label(__('requests.filters.redirected_only'))
                    ->query(fn (Builder $query): Builder => $query->where('redirect_count', '>', 0)),
                SelectFilter::make('priority')
                    ->label(__('requests.filters.priority'))
                    ->options(fn (): array => collect(RequestPriority::cases())
                        ->mapWithKeys(fn (RequestPriority $priority): array => [$priority->value => $priority->getLabel()])
                        ->all()),
                SelectFilter::make('type')
                    ->label(__('requests.filters.type'))
                    ->options(fn (): array => collect(RequestType::cases())
                        ->mapWithKeys(fn (RequestType $type): array => [$type->value => $type->getLabel()])
                        ->all()),
            ])
            ->defaultSort('department_assigned_at', 'desc')
            ->recordActions([
                ViewAction::make(),

                Action::make('changeStatus')
                    ->label(__('requests.actions.change_status'))
                    ->icon('heroicon-o-arrow-path')
                    ->authorize('changeStatus')
                    ->visible(fn (ServiceRequest $record): bool => $record->status->allowsStatusChange())
                    ->schema([
                        Select::make('status')
                            ->label(__('requests.fields.new_status'))
                            ->options(function (ServiceRequest $record): array {
                                return collect($record->status->allowedTransitions())
                                    ->mapWithKeys(fn (RequestStatus $status): array => [$status->value => $status->getLabel()])
                                    ->all();
                            })
                            ->required(),
                    ])
                    ->action(function (ServiceRequest $record, array $data): void {
                        $status = RequestStatus::tryFrom($data['status']);
                        if ($status) {
                            app(ChangeRequestStatus::class)->handle($record, $status, Auth::user());
                        }
                    }),

                Action::make('addNote')
                    ->label(__('requests.actions.add_note'))
                    ->icon('heroicon-o-document-text')
                    ->authorize('addNote')
                    ->visible(fn (ServiceRequest $record): bool => $record->status->allowsNote())
                    ->schema([
                        Textarea::make('note')
                            ->label(__('requests.fields.note'))
                            ->required()
                            ->rows(4),
                        Toggle::make('is_internal')
                            ->label(__('requests.notes.internal_toggle'))
                            ->default(true),
                        Checkbox::make('confirm_public_note')
                            ->label(__('requests.notes.confirm_public'))
                            ->accepted()
                            ->required()
                            ->visible(fn (Get $get): bool => ! (bool) $get('is_internal')),
                    ])
                    ->action(function (ServiceRequest $record, array $data): void {
                        app(AddRequestNote::class)->handle(
                            $record,
                            Auth::user(),
                            $data['note'],
                            (bool) ($data['is_internal'] ?? true),
                            (bool) ($data['confirm_public_note'] ?? false),
                        );
                    }),

                Action::make('redirect')
                    ->label(__('requests.actions.redirect'))
                    ->icon('heroicon-o-arrows-right-left')
                    ->authorize('redirect')
                    ->visible(fn (ServiceRequest $record): bool => $record->status->allowsRedirect())
                    ->schema([
                        Select::make('new_department_id')
                            ->label(__('requests.fields.new_department'))
                            ->options(function (ServiceRequest $record): array {
                                return Department::query()
                                    ->where('id', '!=', $record->current_department_id)
                                    ->pluck('name', 'id')
                                    ->all();
                            })
                            ->live()
                            ->required(),

                        Checkbox::make('confirm_loop')
                            ->label(__('requests.redirect.confirm_loop'))
                            ->required()
                            ->accepted()
                            ->visible(function (callable $get, ServiceRequest $record) {
                                $targetDepartmentId = $get('new_department_id');
                                if (! $targetDepartmentId) {
                                    return false;
                                }

                                return RequestEvent::query()
                                    ->where('request_id', $record->id)
                                    ->where('event_type', 'redirected')
                                    ->where('from_value', (string) $targetDepartmentId)
                                    ->where('to_value', (string) $record->current_department_id)
                                    ->exists();
                            }),

                        Textarea::make('reason')
                            ->label(__('requests.fields.reason'))
                            ->required()
                            ->rows(4),
                    ])
                    ->action(function (ServiceRequest $record, array $data): void {
                        app(RedirectRequest::class)->handle(
                            $record,
                            (int) $data['new_department_id'],
                            $data['reason'],
                            Auth::user(),
                        );
                    }),
            ]);
    }
}