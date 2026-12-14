<?php

namespace App\Modules\Config\Application\Services;

use App\Modules\Auth\Application\Contracts\AccessContextResolver;
use App\Modules\Customer\Application\Contracts\CustomerOrderReferenceReader;
use App\Modules\Order\Application\Contracts\ReportOrderReader;
use App\Modules\Reminder\Application\Contracts\ReportReminderReader;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final readonly class NotificationVisibility
{
    public function __construct(private AccessContextResolver $access, private CustomerOrderReferenceReader $customers, private ReportOrderReader $orders, private ReportReminderReader $reminders) {}

    public function allows(int $userId, string $eventKey, ?string $link): bool
    {
        $context = $this->access->forUserId($userId);
        if (! $context->authenticated || $link === null) {
            return false;
        }
        $path = parse_url($link, PHP_URL_PATH);
        $host = parse_url($link, PHP_URL_HOST);
        if (! is_string($path) || ($host !== null && $host !== parse_url((string) config('app.url'), PHP_URL_HOST))) {
            return false;
        }
        try {
            return $this->access->using($context, function () use ($path, $userId, $eventKey): bool {
                if (preg_match('/^reminder:(\d+)$/D', $eventKey, $matches)) {
                    if (! $this->reminders->canReceiveNotification((int) $matches[1], $userId)) {
                        return false;
                    }
                }
                if (preg_match('~^/(?:direct-customers|customers)/(\d+)$~D', $path, $matches)) {
                    $this->customers->customerForOrder((int) $matches[1]);

                    return true;
                }
                if (preg_match('~^/orders/(\d+)$~D', $path, $matches)) {
                    return $this->orders->visibleOrderIds([(int) $matches[1]]) !== [];
                }

                return false;
            });
        } catch (ModelNotFoundException|AuthorizationException) {
            return false;
        } catch (HttpException $exception) {
            if (in_array($exception->getStatusCode(), [403, 404], true)) {
                return false;
            }
            throw $exception;
        }
    }
}
