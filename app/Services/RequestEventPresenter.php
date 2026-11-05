<?php

namespace App\Services;

use App\Enums\RequestPriority;
use App\Enums\RequestStatus;
use App\Enums\RequestType;
use App\Models\RequestEvent;

/**
 * @see https://filamentphp.com/docs/4.x/resources/managing-relationships#creating-a-relation-manager
 */
class RequestEventPresenter
{
    /**
     * @param  array<int, string>  $departmentNames
     * @param  array<int, string>  $categoryNames
     * @return array{title: string, description: string, reason: ?string, actor_label: string}
     */
    public function __construct(
        private readonly array $departmentNames,
        private readonly array $categoryNames = [],
    ) {}

    /**
     * @return array{title: string, description: string, reason: ?string, actor_label: string}
     */
    public function present(RequestEvent $event): array
    {
        $type = $event->event_type;
        $title = in_array($type, [
            'created',
            'redirected',
            'status_changed',
            'note',
            'classification_changed',
        ], true)
            ? __("requests.events.types.{$type}")
            : __('requests.events.types.unknown');

        $description = match ($type) {
            'redirected' => __('requests.events.redirect_description', [
                'from' => $this->departmentName($event->from_value),
                'to' => $this->departmentName($event->to_value),
            ]),
            'status_changed' => __('requests.events.status_description', [
                'from' => $this->statusLabel($event->from_value),
                'to' => $this->statusLabel($event->to_value),
            ]),
            'created' => __('requests.events.created_description', [
                'status' => $this->statusLabel($event->to_value),
            ]),
            'note' => __('requests.events.note_description'),
            'classification_changed' => $this->classificationDescription($event),
            default => __('requests.events.unknown_description'),
        };

        return [
            'title' => $title,
            'description' => $description,
            'reason' => $event->reason,
            'actor_label' => $event->actor?->name ?? __('requests.events.system_actor'),
        ];
    }

    private function departmentName(?string $departmentId): string
    {
        if ($departmentId === null || ! ctype_digit($departmentId)) {
            return __('requests.events.unknown_department');
        }

        return $this->departmentNames[(int) $departmentId]
            ?? __('requests.events.unknown_department');
    }

    private function statusLabel(?string $status): string
    {
        return RequestStatus::tryFrom($status ?? '')?->getLabel()
            ?? __('requests.events.unknown_status');
    }

    private function classificationDescription(RequestEvent $event): string
    {
        $changes = $event->metadata['changes'] ?? null;

        if (! is_array($changes)) {
            return __('requests.events.classification_description');
        }

        $lines = [];

        foreach (['type', 'category_id', 'priority'] as $field) {
            $change = $changes[$field] ?? null;

            if (! is_array($change) || ! array_key_exists('old', $change) || ! array_key_exists('new', $change)) {
                continue;
            }

            $fieldLabel = $field === 'category_id'
                ? __('requests.fields.category')
                : __("requests.fields.{$field}");

            $lines[] = __('requests.events.classification_change', [
                'field' => $fieldLabel,
                'old' => $this->classificationValue($field, $change['old']),
                'new' => $this->classificationValue($field, $change['new']),
            ]);
        }

        return $lines === []
            ? __('requests.events.classification_description')
            : implode(__('requests.events.classification_separator'), $lines);
    }

    private function classificationValue(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return __('requests.type.unclassified');
        }

        return match ($field) {
            'type' => RequestType::tryFrom((string) $value)?->getLabel() ?? __('requests.events.unknown_classification'),
            'priority' => RequestPriority::tryFrom((string) $value)?->getLabel() ?? __('requests.events.unknown_classification'),
            'category_id' => is_numeric($value)
                ? ($this->categoryNames[(int) $value] ?? __('requests.events.unknown_category'))
                : __('requests.events.unknown_category'),
            default => __('requests.events.unknown_classification'),
        };
    }
}
