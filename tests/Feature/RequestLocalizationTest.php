<?php
use App\Enums\RequestStatus;
use App\Enums\RequestPriority;
use App\Enums\RequestType;
test('request enums expose translated labels and colors', function () {
    app()->setLocale('ar');

    expect(RequestStatus::NEW->getLabel())->toBe('جديد')
        ->and(RequestStatus::NEW->getColor())->toBe('info')
        ->and(RequestPriority::HIGH->getLabel())->toBe('عالي')
        ->and(RequestPriority::HIGH->getColor())->toBe('danger')
        ->and(RequestType::SERVICE_REQUEST->getLabel())->toBe('طلب خدمة')
        ->and(RequestType::SERVICE_REQUEST->getColor())->toBe('info');
});
