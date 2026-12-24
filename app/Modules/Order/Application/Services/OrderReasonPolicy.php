<?php

namespace App\Modules\Order\Application\Services;

use DomainException;
use Illuminate\Support\Facades\Lang;

/**
 * Single source of truth for order action reason codes, requiredness and
 * canonical audit text.
 *
 * Ordinary status changes require only a reason type. A free-text explanation
 * is optional unless the selected type is "other", the action backfills a real
 * arrival fact, or a re-confirmation changes financial fields. A normal first
 * completion does not require a change reason at all.
 */
final class OrderReasonPolicy
{
    public const DUPLICATE = 'duplicate';

    public const MISENTRY = 'misentry';

    public const TEST = 'test';

    public const WRONG_LINK = 'wrong_link';

    public const NO_ARRIVAL = 'no_arrival';

    public const CUSTOMER_CANCEL = 'customer_cancel';

    public const CUSTOMER_REQUEST = 'customer_request';

    public const OTHER = 'other';

    /** @var list<string> */
    public const CODES = [
        self::DUPLICATE,
        self::MISENTRY,
        self::TEST,
        self::WRONG_LINK,
        self::NO_ARRIVAL,
        self::CUSTOMER_CANCEL,
        self::CUSTOMER_REQUEST,
        self::OTHER,
    ];

    /**
     * Applicable reason types per lifecycle action. The union is used for
     * idempotent replay checks, so a completed/cancelled state change never
     * loses a reason type that was valid when the action was first executed.
     *
     * @var array<string, list<string>>
     */
    private const ACTION_CODES = [
        'cancel' => [
            self::CUSTOMER_CANCEL, self::DUPLICATE, self::MISENTRY, self::TEST, self::WRONG_LINK, self::OTHER,
        ],
        'reopen' => [
            self::CUSTOMER_REQUEST, self::MISENTRY, self::DUPLICATE, self::TEST, self::OTHER,
        ],
        'rollback_completed' => [
            self::MISENTRY, self::DUPLICATE, self::WRONG_LINK, self::TEST, self::NO_ARRIVAL, self::OTHER,
        ],
        'void_completed' => [
            self::MISENTRY, self::DUPLICATE, self::WRONG_LINK, self::TEST, self::NO_ARRIVAL, self::OTHER,
        ],
        'delete_with_effects' => [
            self::MISENTRY, self::DUPLICATE, self::WRONG_LINK, self::TEST, self::NO_ARRIVAL, self::OTHER,
        ],
        'soft_delete' => [
            self::MISENTRY, self::DUPLICATE, self::WRONG_LINK, self::TEST, self::OTHER,
        ],
        'complete_existing' => [
            self::MISENTRY, self::DUPLICATE, self::WRONG_LINK, self::TEST, self::CUSTOMER_REQUEST, self::OTHER,
        ],
        'restore_completion' => [
            self::MISENTRY, self::DUPLICATE, self::WRONG_LINK, self::TEST, self::CUSTOMER_REQUEST, self::OTHER,
        ],
        'restore_original' => [
            self::MISENTRY, self::DUPLICATE, self::WRONG_LINK, self::TEST, self::CUSTOMER_REQUEST, self::OTHER,
        ],
    ];

    /** @var list<string> */
    private const NO_REASON_ACTIONS = ['restore', 'restore_trash'];

    /**
     * @return list<string>
     */
    public static function codesFor(string $action): array
    {
        if (in_array($action, self::NO_REASON_ACTIONS, true)) {
            return [];
        }

        return self::ACTION_CODES[$action] ?? [];
    }

    /**
     * Whether a reason type is mandatory. The first completion of an order has
     * no prior completed state to correct, so no change reason is required.
     */
    public static function requiresCode(string $action, bool $firstCompletion = false): bool
    {
        if (in_array($action, self::NO_REASON_ACTIONS, true) || $action === 'soft_delete') {
            return false;
        }
        if ($action === 'complete_existing' && $firstCompletion) {
            return false;
        }

        return in_array($action, [
            'cancel', 'reopen', 'rollback_completed', 'void_completed', 'delete_with_effects',
            'complete_existing', 'restore_completion', 'restore_original',
        ], true);
    }

    public static function descriptionRequired(?string $reasonCode, bool $backfill, bool $financialCorrection): bool
    {
        return $reasonCode === self::OTHER || $backfill || $financialCorrection;
    }

    public static function canonicalText(string $reasonCode): string
    {
        $key = 'order_lifecycle.reasons.'.$reasonCode;

        return Lang::has($key) ? (string) __($key) : $reasonCode;
    }

    /**
     * Normalize and validate a reason for an action. Returns the code and the
     * text stored in snapshot/operation/audit records. When a standard reason
     * is selected without extra explanation, the localized standard label is
     * used as the canonical audit text; the selected code is always preserved.
     *
     * @return array{reason_code: string|null, reason: string}
     */
    public static function resolve(
        ?string $reasonCode,
        ?string $reason,
        string $action,
        bool $firstCompletion = false,
        bool $backfill = false,
        bool $financialCorrection = false,
    ): array {
        if (in_array($action, self::NO_REASON_ACTIONS, true)) {
            return ['reason_code' => null, 'reason' => ''];
        }

        $code = trim((string) $reasonCode);
        $code = $code === '' ? null : $code;
        $text = trim((string) $reason);
        $allowed = self::codesFor($action);

        if ($code !== null && ! in_array($code, $allowed, true)) {
            throw new DomainException(__('order_lifecycle.errors.invalid_reason_code'));
        }
        if ($code === null && self::requiresCode($action, $firstCompletion)) {
            throw new DomainException(__('orders.errors.reason_code_required'));
        }
        if (self::descriptionRequired($code, $backfill, $financialCorrection) && $text === '') {
            throw new DomainException(__('orders.errors.reason_description_required'));
        }
        if ($text === '' && $code !== null) {
            $text = self::canonicalText($code);
        }

        return ['reason_code' => $code, 'reason' => $text];
    }
}
