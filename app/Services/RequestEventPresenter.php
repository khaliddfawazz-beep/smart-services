<?php

namespace App\Services;

use App\Enums\RequestStatus;
use App\Models\RequestEvent;

/**
 * @see https://filamentphp.com/docs/4.x/resources/managing-relationships#creating-a-relation-manager
 */
class RequestEventPresenter
{
    /**
     * @param  array<int, string>  $departmentNames
     * @return array{title: string, description: string, reason: ?string, actor_label: string}
     */
    public function __construct(
        private readonly array $departmentNames,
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
            'classification_changed' => __('requests.events.classification_description'),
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
}
