<?php

namespace Tests\Unit;

use App\Modules\Order\Application\Services\OrderReasonPolicy;
use DomainException;
use Tests\TestCase;

/**
 * Fifth-round reason policy: reason codes are mandatory for ordinary
 * non-first-completion actions, free-text explanations are optional except for
 * "other", real-arrival backfill and financial corrections, and a normal first
 * completion needs no reason at all.
 */
final class OrderReasonPolicyTest extends TestCase
{
    protected function tearDown(): void
    {
        app()->setLocale((string) config('app.locale'));
        parent::tearDown();
    }

    public function test_action_reason_code_matrix_covers_all_eight_codes(): void
    {
        $this->assertSame([
            'duplicate', 'misentry', 'test', 'wrong_link', 'no_arrival', 'customer_cancel', 'customer_request', 'other',
        ], OrderReasonPolicy::CODES);

        $this->assertContains('customer_cancel', OrderReasonPolicy::codesFor('cancel'));
        $this->assertNotContains('customer_request', OrderReasonPolicy::codesFor('cancel'));

        $this->assertContains('customer_request', OrderReasonPolicy::codesFor('reopen'));
        $this->assertContains('customer_request', OrderReasonPolicy::codesFor('restore_completion'));
        $this->assertContains('customer_request', OrderReasonPolicy::codesFor('restore_original'));
        $this->assertNotContains('customer_cancel', OrderReasonPolicy::codesFor('reopen'));

        foreach (['rollback_completed', 'void_completed', 'delete_with_effects'] as $action) {
            $codes = OrderReasonPolicy::codesFor($action);
            $this->assertContains('no_arrival', $codes, $action.' 必须支持“未实际到院”原因');
            $this->assertContains('misentry', $codes);
            $this->assertContains('duplicate', $codes);
            $this->assertContains('wrong_link', $codes);
            $this->assertContains('test', $codes);
            $this->assertContains('other', $codes);
            $this->assertNotContains('customer_cancel', $codes);
            $this->assertNotContains('customer_request', $codes);
        }

        $this->assertContains('misentry', OrderReasonPolicy::codesFor('complete_existing'));
        $this->assertContains('customer_request', OrderReasonPolicy::codesFor('complete_existing'));
        $this->assertNotContains('customer_cancel', OrderReasonPolicy::codesFor('complete_existing'));

        $this->assertSame([], OrderReasonPolicy::codesFor('restore'));
        $this->assertSame([], OrderReasonPolicy::codesFor('restore_trash'));
        $this->assertSame([], OrderReasonPolicy::codesFor('unknown_action'));
    }

    public function test_first_completion_is_the_only_action_without_a_mandatory_reason_code(): void
    {
        $this->assertFalse(OrderReasonPolicy::requiresCode('complete_existing', true));
        $this->assertTrue(OrderReasonPolicy::requiresCode('complete_existing'));
        $this->assertTrue(OrderReasonPolicy::requiresCode('complete_existing', false));

        foreach ([
            'cancel', 'reopen', 'rollback_completed', 'void_completed', 'delete_with_effects',
            'restore_completion', 'restore_original',
        ] as $action) {
            $this->assertTrue(OrderReasonPolicy::requiresCode($action), $action.' 必须要求原因类型');
            $this->assertTrue(OrderReasonPolicy::requiresCode($action, true), $action.' 不因首次完成标记豁免');
        }

        $this->assertFalse(OrderReasonPolicy::requiresCode('restore'));
        $this->assertFalse(OrderReasonPolicy::requiresCode('restore_trash'));
        $this->assertFalse(OrderReasonPolicy::requiresCode('soft_delete'));
    }

    public function test_description_is_required_only_for_other_backfill_or_financial_correction(): void
    {
        $this->assertFalse(OrderReasonPolicy::descriptionRequired('misentry', false, false));
        $this->assertFalse(OrderReasonPolicy::descriptionRequired('duplicate', false, false));
        $this->assertFalse(OrderReasonPolicy::descriptionRequired('no_arrival', false, false));
        $this->assertTrue(OrderReasonPolicy::descriptionRequired('other', false, false));
        $this->assertTrue(OrderReasonPolicy::descriptionRequired('misentry', true, false), '补录真实到院必须说明');
        $this->assertTrue(OrderReasonPolicy::descriptionRequired('no_arrival', true, false), '补录到院原因同样必须说明');
        $this->assertTrue(OrderReasonPolicy::descriptionRequired('misentry', false, true), '财务字段更正必须说明');
        $this->assertTrue(OrderReasonPolicy::descriptionRequired('no_arrival', false, true), '财务字段更正必须说明');
        $this->assertFalse(OrderReasonPolicy::descriptionRequired(null, false, false));
    }

    public function test_canonical_text_uses_current_locale_reason_label_and_keeps_code(): void
    {
        app()->setLocale('zh_CN');
        $this->assertSame('信息误录', OrderReasonPolicy::canonicalText('misentry'));
        $this->assertSame('未实际到院', OrderReasonPolicy::canonicalText('no_arrival'));
        $this->assertSame('客户要求恢复', OrderReasonPolicy::canonicalText('customer_request'));
        $this->assertSame('其他', OrderReasonPolicy::canonicalText('other'));
        $this->assertSame('does_not_exist', OrderReasonPolicy::canonicalText('does_not_exist'));

        app()->setLocale('ko_KR');
        $this->assertSame(__('order_lifecycle.reasons.misentry'), OrderReasonPolicy::canonicalText('misentry'));
        $this->assertNotSame('信息误录', OrderReasonPolicy::canonicalText('misentry'));
    }

    public function test_ordinary_action_requires_reason_code_but_explanation_is_optional(): void
    {
        app()->setLocale('zh_CN');

        try {
            OrderReasonPolicy::resolve(null, '只有说明没有类型', 'cancel');
            $this->fail('普通动作缺少原因类型必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.reason_code_required'), $exception->getMessage());
        }

        try {
            OrderReasonPolicy::resolve('', '   ', 'rollback_completed');
            $this->fail('空白原因类型必须按缺失处理。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.reason_code_required'), $exception->getMessage());
        }

        // Standard reason without any explanation succeeds and normalizes the
        // audit text to the localized standard label while keeping the code.
        $resolved = OrderReasonPolicy::resolve('misentry', null, 'rollback_completed');
        $this->assertSame(['reason_code' => 'misentry', 'reason' => '信息误录'], $resolved);
        $resolved = OrderReasonPolicy::resolve('misentry', '   ', 'rollback_completed');
        $this->assertSame(['reason_code' => 'misentry', 'reason' => '信息误录'], $resolved);

        // An optional explanation is trimmed and stored verbatim.
        $resolved = OrderReasonPolicy::resolve('misentry', '  核对聊天记录后更正  ', 'rollback_completed');
        $this->assertSame(['reason_code' => 'misentry', 'reason' => '核对聊天记录后更正'], $resolved);

        // no_arrival is valid for rollback/void/delete and behaves like any
        // other ordinary reason (no explanation required unless backfilling).
        $resolved = OrderReasonPolicy::resolve('no_arrival', null, 'void_completed');
        $this->assertSame(['reason_code' => 'no_arrival', 'reason' => '未实际到院'], $resolved);
        $resolved = OrderReasonPolicy::resolve('no_arrival', '', 'delete_with_effects');
        $this->assertSame(['reason_code' => 'no_arrival', 'reason' => '未实际到院'], $resolved);
    }

    public function test_other_requires_an_explanation(): void
    {
        try {
            OrderReasonPolicy::resolve('other', null, 'cancel');
            $this->fail('选择“其他”必须填写说明。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.reason_description_required'), $exception->getMessage());
        }

        try {
            OrderReasonPolicy::resolve('other', '   ', 'delete_with_effects');
            $this->fail('选择“其他”时空白说明必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('orders.errors.reason_description_required'), $exception->getMessage());
        }

        $resolved = OrderReasonPolicy::resolve('other', '  客户电话要求取消  ', 'cancel');
        $this->assertSame(['reason_code' => 'other', 'reason' => '客户电话要求取消'], $resolved);
    }

    public function test_backfill_and_financial_correction_require_explanation_for_ordinary_codes(): void
    {
        foreach (['misentry', 'duplicate', 'wrong_link'] as $code) {
            try {
                OrderReasonPolicy::resolve($code, null, 'complete_existing', false, true, false);
                $this->fail('补录真实到院必须填写说明：'.$code);
            } catch (DomainException $exception) {
                $this->assertSame(__('orders.errors.reason_description_required'), $exception->getMessage());
            }

            try {
                OrderReasonPolicy::resolve($code, '', 'complete_existing', true, false, true);
                $this->fail('财务字段更正必须填写说明：'.$code);
            } catch (DomainException $exception) {
                $this->assertSame(__('orders.errors.reason_description_required'), $exception->getMessage());
            }

            $resolved = OrderReasonPolicy::resolve($code, '已核对到院时间与财务金额', 'complete_existing', true, true, true);
            $this->assertSame(['reason_code' => $code, 'reason' => '已核对到院时间与财务金额'], $resolved);
        }
    }

    public function test_first_completion_accepts_no_reason_and_validates_only_when_a_code_is_supplied(): void
    {
        $resolved = OrderReasonPolicy::resolve(null, null, 'complete_existing', true);
        $this->assertSame(['reason_code' => null, 'reason' => ''], $resolved);

        $resolved = OrderReasonPolicy::resolve('', '', 'complete_existing', true);
        $this->assertSame(['reason_code' => null, 'reason' => ''], $resolved);

        // A normal code on first completion is accepted and normalized.
        app()->setLocale('zh_CN');
        $resolved = OrderReasonPolicy::resolve('misentry', null, 'complete_existing', true);
        $this->assertSame(['reason_code' => 'misentry', 'reason' => '信息误录'], $resolved);

        // Even on first completion an explicitly supplied code must be valid
        // for the action; otherwise it is rejected instead of silently dropped.
        try {
            OrderReasonPolicy::resolve('unknown_code', '说明', 'complete_existing', true);
            $this->fail('非法原因码即使首次完成也必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.invalid_reason_code'), $exception->getMessage());
        }

        try {
            OrderReasonPolicy::resolve('unknown_code', '说明', 'rollback_completed');
            $this->fail('非法原因码必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.invalid_reason_code'), $exception->getMessage());
        }

        // A code valid for another action is not valid here.
        try {
            OrderReasonPolicy::resolve('customer_cancel', '说明', 'rollback_completed');
            $this->fail('动作不适用的原因码必须被拒绝。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.invalid_reason_code'), $exception->getMessage());
        }

        try {
            OrderReasonPolicy::resolve('customer_request', '说明', 'cancel');
            $this->fail('取消动作不接受“客户要求恢复”。');
        } catch (DomainException $exception) {
            $this->assertSame(__('order_lifecycle.errors.invalid_reason_code'), $exception->getMessage());
        }
    }

    public function test_restore_actions_never_require_or_store_a_reason(): void
    {
        foreach (['restore', 'restore_trash'] as $action) {
            $this->assertSame(['reason_code' => null, 'reason' => ''], OrderReasonPolicy::resolve(null, null, $action));
            $this->assertSame(['reason_code' => null, 'reason' => ''], OrderReasonPolicy::resolve('other', '任何说明', $action));
        }
    }
}
