<?php

namespace App\Filament\Admin\Resources\Requests\Tables;

use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Models\Department;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Services\ChangeRequestStatus;
use App\Services\RedirectRequest;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

class RequestsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')->sortable(),
                TextColumn::make('title')->searchable()->limit(40),
                TextColumn::make('user.name')->label('Student')->sortable()->searchable(),
                TextColumn::make('type')
                    ->sortable()
                    ->searchable()
                    ->badge()
                    ->color(fn (RequestType $state): string => match ($state) {
                        RequestType::ISSUE => 'danger',
                        RequestType::SERVICE_REQUEST => 'info',
                        RequestType::INQUIRY => 'gray',
                    }),
                TextColumn::make('priority')
                    ->sortable()
                    ->searchable()
                    ->badge()
                    ->color(fn (RequestPriority $state): string => match ($state) {
                        RequestPriority::LOW => 'gray',
                        RequestPriority::MEDIUM => 'warning',
                        RequestPriority::HIGH => 'danger',
                    }),
                TextColumn::make('status')
                    ->sortable()
                    ->searchable()
                    ->badge()
                    ->color(fn (RequestStatus $state): string => match ($state) {
                        RequestStatus::NEW => 'info',
                        RequestStatus::ROUTED => 'primary',
                        RequestStatus::IN_PROGRESS => 'warning',
                        RequestStatus::RESOLVED => 'success',
                        RequestStatus::CLOSED => 'gray',
                        RequestStatus::REDIRECTED => 'danger',
                    }),
                TextColumn::make('created_at')->dateTime()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->options(RequestStatus::class),
                SelectFilter::make('priority')->options(RequestPriority::class),
                SelectFilter::make('type')->options(RequestType::class),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                ViewAction::make(),
                
                Action::make('changeStatus')
                    ->label('Change Status')
                    ->icon('heroicon-o-arrow-path')
                    ->schema([
                        Select::make('status')
                            ->label('New status')
                            ->options(function (ServiceRequest $record) {
                                $allowed = match ($record->status) {
                                    RequestStatus::NEW => ['routed', 'in_progress'],
                                    RequestStatus::ROUTED => ['in_progress', 'resolved'],
                                    RequestStatus::IN_PROGRESS => ['resolved', 'closed'],
                                    RequestStatus::RESOLVED => ['closed'],
                                    RequestStatus::REDIRECTED => ['in_progress', 'routed'],
                                    default => [],
                                };

                                $options = [];
                                foreach ($allowed as $value) {
                                    $options[$value] = ucfirst(str_replace('_', ' ', $value));
                                }
                                return $options;
                            })
                            ->required(),
                    ])
                    ->action(function (ServiceRequest $record, array $data): void {
                        $status = RequestStatus::tryFrom($data['status']);
                        if ($status) {
                            app(ChangeRequestStatus::class)->handle($record, $status, Auth::user());
                        }
                    }),

                // ====== زر إضافة الملاحظة (الذي كان مفقوداً) ======
                Action::make('addNote')
                    ->label('Add Note')
                    ->icon('heroicon-o-document-text')
                    ->schema([
                        Textarea::make('note')
                            ->label('Note')
                            ->required()
                            ->rows(4),
                    ])
                    ->action(function (ServiceRequest $record, array $data): void {
                        RequestEvent::create([
                            'request_id' => $record->id,
                            'event_type' => 'note',
                            'reason' => $data['note'],
                            'actor_id' => Auth::id(),
                        ]);
                    }),
                // =================================================
                    
                Action::make('redirect')
                    ->label('Redirect')
                    ->icon('heroicon-o-arrows-right-left')
                    ->schema([
                        Select::make('new_department_id')
                            ->label('New department')
                            ->options(function (ServiceRequest $record) {
                               return Department::query()
                                   ->where('id', '!=', $record->current_department_id)
                                   ->pluck('name', 'id')
                                   ->all();
                            })
                            ->live()
                            ->required(),
                            
                        Checkbox::make('confirm_loop')
                            ->label('تحذير: هذا الطلب كان في هذا القسم سابقاً وتم تحويله إليك. هل أنت متأكد من إعادته مرة أخرى؟')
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
                            ->label('Reason')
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