<?php

namespace App\Filament\Admin\Resources\Requests\RelationManagers;

use App\Models\Category;
use App\Models\Department;
use App\Models\RequestEvent;
use App\Models\ServiceRequest;
use App\Services\RequestEventPresenter;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class EventsRelationManager extends RelationManager
{
    protected static bool $isLazy = false;

    protected static string $relationship = 'requestEvents';

    protected static ?string $title = null;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('requests.events.title');
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('requests.events.title'))
            ->recordTitleAttribute('event_type')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with('actor')
                ->orderByDesc('created_at'))
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('requests.events.created_at'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('event_type')
                    ->label(__('requests.events.type'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state, RequestEvent $record): string => $this->presenter()->present($record)['title'])
                    ->color(fn (?string $state): string => match ($state) {
                        'status_changed' => 'info',
                        'redirected' => 'danger',
                        'note' => 'warning',
                        'created' => 'success',
                        'classification_changed' => 'gray',
                        default => 'gray',
                    }),
                TextColumn::make('description')
                    ->label(__('requests.events.details'))
                    ->state(fn (RequestEvent $record): string => $this->presenter()->present($record)['description'])
                    ->wrap(),
                TextColumn::make('actor_label')
                    ->label(__('requests.events.actor'))
                    ->state(fn (RequestEvent $record): string => $this->presenter()->present($record)['actor_label']),
                TextColumn::make('reason')
                    ->label(__('requests.events.reason'))
                    ->state(fn (RequestEvent $record): ?string => $this->presenter()->present($record)['reason'])
                    ->wrap(),
                TextColumn::make('is_internal')
                    ->label(__('requests.events.visibility'))
                    ->state(fn (RequestEvent $record): ?bool => $record->event_type === 'note' ? $record->is_internal : null)
                    ->formatStateUsing(fn (?bool $state): ?string => $state === null
                        ? null
                        : __($state ? 'requests.notes.internal' : 'requests.notes.visible_to_student'))
                    ->badge()
                    ->color(fn (?bool $state): string => $state === false ? 'success' : 'warning'),
            ])
            ->recordActions([])
            ->toolbarActions([]);
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    private function presenter(): RequestEventPresenter
    {
        /** @var ServiceRequest $request */
        $request = $this->getOwnerRecord();

        return new RequestEventPresenter(
            $this->departmentNames($request),
            $this->categoryNames($request),
        );
    }

    /**
     * @return array<int, string>
     */
    private function departmentNames(ServiceRequest $request): array
    {
        if (isset($this->departmentNamesById)) {
            return $this->departmentNamesById;
        }

        $this->departmentNamesById = [];
        $events = $request->requestEvents()->get(['from_value', 'to_value', 'metadata']);

        if ($events->isEmpty()) {
            return $this->departmentNamesById;
        }

        $departmentIds = $events
            ->flatMap(fn (RequestEvent $event): array => [$event->from_value, $event->to_value])
            ->filter(fn (?string $id): bool => $id !== null && ctype_digit($id))
            ->map(fn (string $id): int => (int) $id)
            ->unique()
            ->values();

        if ($departmentIds->isEmpty()) {
            return $this->departmentNamesById;
        }

        $this->departmentNamesById = Department::query()
            ->whereKey($departmentIds)
            ->pluck('name', 'id')
            ->mapWithKeys(fn (string $name, int|string $id): array => [(int) $id => $name])
            ->all();

        return $this->departmentNamesById;
    }

    /**
     * @return array<int, string>
     */
    private function categoryNames(ServiceRequest $request): array
    {
        if (isset($this->categoryNamesById)) {
            return $this->categoryNamesById;
        }

        $this->categoryNamesById = [];
        $categoryIds = $request->requestEvents()
            ->where('event_type', 'classification_changed')
            ->get(['metadata'])
            ->flatMap(fn (RequestEvent $event): array => [
                data_get($event->metadata, 'changes.category_id.old'),
                data_get($event->metadata, 'changes.category_id.new'),
            ])
            ->filter(fn (mixed $id): bool => is_numeric($id))
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        if ($categoryIds->isEmpty()) {
            return $this->categoryNamesById;
        }

        $this->categoryNamesById = Category::query()
            ->whereKey($categoryIds)
            ->get()
            ->mapWithKeys(fn (Category $category): array => [
                $category->getKey() => $category->localized_name,
            ])
            ->all();

        return $this->categoryNamesById;
    }

    /**
     * @var array<int, string>|null
     */
    private ?array $departmentNamesById = null;

    /**
     * @var array<int, string>|null
     */
    private ?array $categoryNamesById = null;
}
