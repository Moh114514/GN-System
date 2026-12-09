<?php

namespace App\Modules\Auth\Application\Services;

use InvalidArgumentException;

/**
 * The single source of truth for permissions exposed by the application.
 *
 * Permission records intentionally contain the scope choices supported by the
 * permission itself.  A role or a user override may select only one of these
 * values; scope is never inferred from another permission in the same module.
 */
final class PermissionCatalog
{
    /** @var array<string, array{label: string, module: string, risk: string, scopes: list<string>, requires: list<string>, system_only: bool}>|null */
    private static ?array $definitions = null;

    /** @return array<string, array{label: string, module: string, risk: string, scopes: list<string>, requires: list<string>, system_only: bool}> */
    public static function all(): array
    {
        if (self::$definitions !== null) {
            return self::$definitions;
        }

        $definitions = [];
        $add = static function (
            string $module,
            string $prefix,
            array $operations,
            array $scopes,
            ?string $readPermission = null,
            array $riskOverrides = [],
            array $systemOnly = [],
        ) use (&$definitions): void {
            foreach ($operations as $operation => $label) {
                $key = $prefix.'.'.$operation;
                $risk = $riskOverrides[$operation] ?? self::riskFor($operation, $prefix);
                $requires = [];
                if ($readPermission !== null && $operation !== 'view' && $readPermission !== $key) {
                    $requires[] = $readPermission;
                }
                $definitions[$key] = [
                    'label' => $label,
                    'module' => $module,
                    'risk' => $risk,
                    'scopes' => array_values($scopes),
                    'requires' => $requires,
                    'system_only' => in_array($operation, $systemOnly, true),
                ];
            }
        };

        $add('总览 / 대시보드', 'dashboard', [
            'view' => '查看总览 / 대시보드 보기',
            'organization.view' => '查看公司级统计 / 회사 통계 보기',
            'export' => '导出总览 / 대시보드 내보내기',
        ], ['own', 'organization_read'], 'dashboard.view');
        $add('全局搜索 / 통합 검색', 'search', [
            'global.use' => '使用全局搜索 / 통합 검색 사용',
        ], ['own', 'group', 'organization_read']);
        $add('线上团队 / 온라인 팀', 'direct.team', ['view' => '查看线上团队 / 온라인 팀 보기'], ['own', 'organization_read']);
        $add('线下团队 / 오프라인 팀', 'offline.team', ['view' => '查看线下团队 / 오프라인 팀 보기'], ['group', 'organization_read']);

        foreach (['direct' => '线上', 'offline' => '线下'] as $kind => $name) {
            $scopes = $kind === 'direct' ? ['own', 'organization_read'] : ['own', 'group', 'organization_read'];
            $base = $kind.'.customers.view';
            $add($name.'客户 / '.$kind.' 고객', $kind.'.customers', [
                'view' => '查看客户 / 고객 보기',
                'create' => '新增客户 / 고객 추가',
                'update' => '编辑客户 / 고객 수정',
                'sensitive.view' => '查看敏感资料 / 민감 정보 보기',
                'sensitive.download' => '下载敏感资料 / 민감 정보 다운로드',
            ], $scopes, null, [
                'sensitive.view' => 'sensitive',
                'sensitive.download' => 'sensitive',
            ]);
            $definitions[$kind.'.customers.sensitive.view']['requires'] = [$base];
            $definitions[$kind.'.customers.sensitive.download']['requires'] = [$base, $kind.'.customers.sensitive.view'];

            $add($name.'跟进 / '.$kind.' 후속관리', $kind.'.followups', [
                'view' => '查看跟进记录 / 후속 기록 보기',
                'create' => '记录跟进 / 후속 기록 작성',
            ], $scopes, $kind.'.customers.view');
            $add($name.'客户状态 / '.$kind.' 고객 상태', $kind.'.customer_status', [
                'change' => '变更客户状态 / 고객 상태 변경',
                'rollback.request' => '申请状态回退 / 상태 롤백 요청',
                'rollback.withdraw' => '撤回状态回退 / 상태 롤백 철회',
                'rollback.review' => '审批状态回退 / 상태 롤백 심사',
            ], $scopes, $kind.'.customers.view');
            $definitions[$kind.'.customer_status.rollback.request']['risk'] = 'high';
            $definitions[$kind.'.customer_status.rollback.review']['risk'] = 'high';
            $add($name.'客户移交 / '.$kind.' 고객 이관', $kind.'.transfers', [
                'request' => '申请移交 / 이관 요청',
                'withdraw' => '撤回移交 / 이관 철회',
                'review' => '审批移交 / 이관 심사',
                'execute' => '直接移交 / 직접 이관',
                'bulk' => '批量移交 / 일괄 이관',
            ], $scopes, $kind.'.customers.view');
            $definitions[$kind.'.transfers.review']['risk'] = 'high';
            $definitions[$kind.'.transfers.execute']['risk'] = 'high';
            $definitions[$kind.'.transfers.bulk']['risk'] = 'high';
            $add($name.'订单 / '.$kind.' 주문', $kind.'.orders', [
                'view' => '查看订单 / 주문 보기',
                'create' => '登记订单 / 주문 등록',
                'draft.manage' => '管理登记草稿 / 등록 초안 관리',
                'update' => '编辑订单 / 주문 수정',
                'correct' => '更正订单 / 주문 정정',
                'cancel' => '作废订单 / 주문 취소',
                'reopen' => '重新打开订单 / 주문 재개방',
                'rollback_completed' => '回退已完成订单 / 완료 주문 롤백',
                'delete' => '删除订单 / 주문 삭제',
                'restore' => '恢复订单 / 주문 복원',
                'recycle_bin.view' => '查看订单回收站 / 주문 휴지통 보기',
            ], $scopes, null, [
                'correct' => 'high', 'rollback_completed' => 'high', 'delete' => 'high', 'restore' => 'high',
            ]);
            foreach (['draft.manage', 'update', 'correct', 'cancel', 'reopen', 'rollback_completed', 'delete', 'restore', 'recycle_bin.view'] as $operation) {
                $definitions[$kind.'.orders.'.$operation]['requires'] = [$kind.'.orders.view'];
            }
            $add($name.'到院预约 / '.$kind.' 예약', $kind.'.appointments', [
                'view' => '查看到院预约 / 예약 보기',
                'reschedule' => '修改预计到院时间 / 예약 시간 변경',
            ], $scopes, $kind.'.customers.view');
            $add($name.'订单凭证 / '.$kind.' 주문 증빙', $kind.'.order_evidence', [
                'upload' => '上传订单凭证 / 주문 증빙 업로드',
                'download' => '下载订单凭证 / 주문 증빙 다운로드',
            ], $scopes, $kind.'.orders.view', ['download' => 'sensitive']);
        }

        $add('线下渠道 / 오프라인 채널', 'offline.agents', [
            'view' => '查看代理商 / 대리점 보기', 'create' => '新增代理商 / 대리점 추가',
            'update' => '编辑代理商 / 대리점 수정', 'status' => '管理合作状态 / 협력 상태 관리',
            'grade.correct' => '更正代理商等级 / 대리점 등급 정정',
        ], ['group', 'organization_read'], 'offline.agents.view', ['grade.correct' => 'high']);

        $add('直客提成 / 직접 고객 커미션', 'direct.commissions', ['view' => '查看直客提成 / 직접 고객 커미션 보기'], ['own', 'organization_read']);
        $add('BD提成 / BD 커미션', 'bd_commissions', [
            'view' => '查看BD提成 / BD 커미션 보기', 'preview' => '预览提成 / 커미션 미리보기',
            'generate' => '生成提成 / 커미션 생성', 'approve' => '审核提成 / 커미션 승인',
            'confirm' => '确认提成 / 커미션 확정', 'adjust' => '调整提成 / 커미션 조정',
            'export' => '导出提成 / 커미션 내보내기',
        ], ['group', 'organization_read'], 'bd_commissions.view', ['generate' => 'high', 'approve' => 'high', 'confirm' => 'high', 'adjust' => 'high', 'export' => 'sensitive']);
        $add('机构销售 / 기관 매출', 'institutions.sales', [
            'view' => '查看机构销售 / 기관 매출 보기', 'detail' => '查看销售明细 / 매출 상세 보기', 'export' => '导出销售报表 / 매출 보고서 내보내기',
        ], ['organization_read', 'group'], 'institutions.sales.view');
        $add('机构回传 / 기관 회신', 'institutions.returns', [
            'view' => '查看回传资料 / 회신 자료 보기', 'template.download' => '下载回传模板 / 회신 템플릿 다운로드',
            'upload' => '上传回传资料 / 회신 자료 업로드', 'process' => '处理回传资料 / 회신 자료 처리', 'download' => '下载回传文件 / 회신 파일 다운로드',
        ], ['own', 'group', 'organization_read'], 'institutions.returns.view', ['process' => 'high', 'download' => 'sensitive']);

        $add('提醒 / 알림', 'reminders', [
            'view' => '查看提醒 / 알림 보기', 'create' => '创建提醒 / 알림 생성', 'complete' => '完成提醒 / 알림 완료',
            'snooze' => '延期提醒 / 알림 연기', 'transfer' => '转移提醒 / 알림 이관', 'cancel' => '取消提醒 / 알림 취소',
            'history.view' => '查看历史提醒 / 과거 알림 보기', 'notifications.retry' => '重试提醒通知 / 알림 재시도',
        ], ['own', 'group', 'organization_read'], 'reminders.view', ['transfer' => 'high', 'notifications.retry' => 'high']);
        $add('多维查询 / 다차원 조회', 'reports', [
            'query' => '使用多维查询 / 다차원 조회 사용', 'saved_queries.create' => '保存个人查询 / 개인 조회 저장',
            'saved_queries.update' => '编辑个人查询 / 개인 조회 수정', 'saved_queries.delete' => '删除个人查询 / 개인 조회 삭제',
            'saved_queries.shared.manage' => '管理共享查询 / 공유 조회 관리',
        ], ['own', 'group', 'organization_read'], 'reports.query', ['saved_queries.shared.manage' => 'high']);
        $add('报表导出 / 보고서 내보내기', 'reports.export', [
            'create' => '创建导出任务 / 내보내기 작업 생성', 'retry' => '重试导出任务 / 내보내기 재시도', 'download' => '下载导出文件 / 내보내기 파일 다운로드',
        ], ['own', 'group', 'organization_read'], 'reports.query', ['download' => 'sensitive']);

        $add('月结 / 월 마감', 'settlements', [
            'view' => '查看月结 / 월 마감 보기', 'detail.view' => '查看结算详情 / 정산 상세 보기', 'history.view' => '查看结算历史 / 정산 이력 보기',
            'preview' => '预览结算 / 정산 미리보기', 'generate' => '生成正式月结 / 정식 월 마감 생성', 'historical.generate' => '生成历史月结 / 과거 월 마감 생성',
            'approve' => '审核结算 / 정산 승인', 'reject' => '驳回结算 / 정산 반려', 'payment.record' => '登记付款 / 지급 등록',
            'status.correct' => '更正结算状态 / 정산 상태 정정', 'refresh' => '刷新结算 / 정산 새로고침',
            'documents.regenerate' => '重新生成结算文件 / 정산 문서 재생성', 'documents.download' => '下载结算文件 / 정산 문서 다운로드',
            'archive.download' => '下载结算归档 / 정산 보관 다운로드', 'exceptions.view' => '查看结算异常 / 정산 오류 보기', 'exceptions.download' => '下载异常报告 / 오류 보고서 다운로드',
            'runs.retry' => '重试月结批次 / 월 마감 재시도', 'runs.redispatch' => '重派月结任务 / 월 마감 재배포', 'notifications.retry' => '重试结算通知 / 정산 알림 재시도',
            'generation.regenerate' => '重新生成结算 / 정산 재생성', 'recovery.historical' => '恢复为历史结算 / 과거 정산 복구', 'recovery.batch' => '创建恢复批次 / 복구 배치 생성',
        ], ['group', 'organization_read'], 'settlements.view', [
            'generate' => 'high', 'historical.generate' => 'high', 'approve' => 'high', 'reject' => 'high', 'payment.record' => 'high',
            'status.correct' => 'high', 'refresh' => 'high', 'documents.regenerate' => 'high', 'archive.download' => 'sensitive',
            'documents.download' => 'sensitive', 'exceptions.download' => 'sensitive', 'runs.retry' => 'high', 'runs.redispatch' => 'high',
            'notifications.retry' => 'high', 'generation.regenerate' => 'high', 'recovery.historical' => 'high', 'recovery.batch' => 'high',
        ], ['generate', 'historical.generate', 'runs.retry', 'runs.redispatch', 'recovery.batch']);
        $add('已付款订单 / 已付款订单', 'settlements.paid_orders', ['correct' => '更正已付款订单 / 지급 완료 주문 정정'], ['group', 'organization_read'], 'settlements.view', ['correct' => 'high']);

        $add('员工管理 / 직원 관리', 'config.users', [
            'view' => '查看员工 / 직원 보기', 'invite' => '邀请员工 / 직원 초대', 'activate' => '启用员工 / 직원 활성화', 'deactivate' => '停用员工 / 직원 비활성화',
            'invitation.resend' => '重发邀请 / 초대 재전송', 'password.reset' => '重置密码 / 비밀번호 재설정', 'notifications.update' => '修改通知配置 / 알림 설정 수정',
        ], ['none'], 'config.users.view', ['deactivate' => 'high', 'password.reset' => 'sensitive']);
        $add('业务组 / 비즈니스 그룹', 'config.business_groups', [
            'view' => '查看业务组 / 비즈니스 그룹 보기', 'create' => '创建业务组 / 비즈니스 그룹 생성', 'update' => '编辑业务组 / 비즈니스 그룹 수정',
            'deactivate' => '停用业务组 / 비즈니스 그룹 비활성화', 'members.assign' => '分配业务组成员 / 그룹 구성원 배정', 'members.end' => '结束成员关系 / 구성원 관계 종료',
            'bd.replace' => '更换BD负责人 / BD 담당자 교체', 'agents.assign' => '分配代理商归属 / 대리점 배정', 'agents.end' => '结束代理商归属 / 대리점 배정 종료',
        ], ['none'], 'config.business_groups.view', ['deactivate' => 'high', 'members.end' => 'high', 'bd.replace' => 'high', 'agents.end' => 'high']);
        $add('配置 / 구성', 'config', [
            'customer_status.manage' => '管理客户状态 / 고객 상태 관리', 'direct_channels.manage' => '管理直客渠道 / 직접 채널 관리',
            'agent_types.manage' => '管理代理商类型 / 대리점 유형 관리', 'agent_policies.manage' => '管理代理商政策 / 대리점 정책 관리',
            'agent_grades.manage' => '管理代理商等级 / 대리점 등급 관리', 'institutions.manage' => '管理机构资料 / 기관 정보 관리',
            'dictionaries.manage' => '管理业务字典 / 업무 사전 관리', 'parameters.manage' => '管理系统参数 / 시스템 매개변수 관리',
            'direct_commission_rates.manage' => '管理直客提成费率 / 직접 커미션 요율 관리', 'agent_commission_rates.manage' => '管理代理商费率 / 대리점 요율 관리',
            'agent_special_rates.manage' => '管理特殊费率 / 특별 요율 관리', 'bd_commission_rules.manage' => '管理BD提成规则 / BD 커미션 규칙 관리',
            'settlement_periods.manage' => '管理月结周期 / 월 마감 기간 관리', 'reminder_rules.manage' => '管理提醒规则 / 알림 규칙 관리',
            'reminder_templates.manage' => '管理提醒模板 / 알림 템플릿 관리', 'notification_recipients.manage' => '管理通知接收人 / 알림 수신자 관리',
        ], ['none'], null, [
            'direct_commission_rates.manage' => 'high', 'agent_commission_rates.manage' => 'high', 'agent_special_rates.manage' => 'high',
            'bd_commission_rules.manage' => 'high', 'settlement_periods.manage' => 'high',
        ]);
        foreach (['customer', 'agent', 'settlement'] as $owner) {
            $label = match ($owner) {
                'customer' => '客户', 'agent' => '代理商', default => '月结'
            };
            $add($label.'配置历史 / '.$owner.' 구성 이력', 'config.'.$owner, [
                'history.view' => '查看配置历史 / 구성 이력 보기', 'rollback' => '回滚配置 / 구성 롤백',
            ], ['none'], null, ['rollback' => 'high']);
        }
        $add('历史导入 / 과거 데이터 가져오기', 'imports.historical', [
            'view' => '查看历史导入 / 과거 가져오기 보기', 'templates.download' => '下载导入模板 / 가져오기 템플릿 다운로드', 'upload' => '上传导入文件 / 가져오기 파일 업로드',
            'preflight' => '预检导入文件 / 가져오기 사전 검사', 'reparse' => '重新解析 / 재분석', 'issues.resolve' => '处理导入异常 / 가져오기 오류 처리',
            'issues.download' => '下载异常报告 / 오류 보고서 다운로드', 'commit' => '提交导入 / 가져오기 커밋', 'rollback' => '回滚导入 / 가져오기 롤백',
        ], ['none'], 'imports.historical.view', ['commit' => 'high', 'rollback' => 'high', 'issues.resolve' => 'high']);
        $add('基础配置导入 / 기본 구성 가져오기', 'imports.reference', [
            'view' => '查看基础配置导入 / 기본 구성 가져오기 보기', 'templates.download' => '下载配置模板 / 구성 템플릿 다운로드', 'upload' => '上传配置文件 / 구성 파일 업로드',
            'preflight' => '预检配置文件 / 구성 사전 검사', 'reparse' => '重新解析 / 재분석', 'issues.download' => '下载异常报告 / 오류 보고서 다운로드', 'commit' => '提交配置导入 / 구성 가져오기 커밋',
        ], ['none'], 'imports.reference.view', ['commit' => 'high']);
        $add('审计 / 감사', 'audit', ['view' => '查看审计日志 / 감사 로그 보기'], ['none']);
        $add('权限管理 / 권한 관리', 'auth', [
            'roles.view' => '查看角色 / 역할 보기', 'roles.manage' => '管理角色模板 / 역할 템플릿 관리', 'roles.assign' => '分配业务角色 / 업무 역할 배정',
            'permissions.assign' => '分配个人权限 / 개인 권한 배정', 'scopes.assign' => '配置数据范围 / 데이터 범위 설정', 'changes.view' => '查看权限变更 / 권한 변경 보기',
        ], ['none'], null, [
            'roles.manage' => 'high', 'roles.assign' => 'high', 'permissions.assign' => 'high', 'scopes.assign' => 'high', 'changes.view' => 'sensitive',
        ]);

        $definitions['offline.customers.create']['requires'] = ['offline.customers.view'];
        $definitions['offline.customers.update']['requires'] = ['offline.customers.view'];
        $definitions['direct.customers.create']['requires'] = ['direct.customers.view'];
        $definitions['direct.customers.update']['requires'] = ['direct.customers.view'];
        foreach (['direct', 'offline'] as $kind) {
            $definitions[$kind.'.orders.view']['requires'] = [$kind.'.customers.view'];
            $definitions[$kind.'.orders.restore']['requires'][] = $kind.'.orders.recycle_bin.view';
            $definitions[$kind.'.orders.create']['requires'] = [$kind.'.orders.view', $kind.'.customers.view'];
            $definitions[$kind.'.followups.view']['requires'] = [$kind.'.customers.view'];
            $definitions[$kind.'.appointments.view']['requires'] = [$kind.'.customers.view'];
            $definitions[$kind.'.transfers.bulk']['requires'][] = $kind.'.transfers.execute';
        }
        $definitions['audit.view']['risk'] = 'sensitive';
        $definitions['config.settlement_exchange_rates.manage'] = [
            'label' => '刷新与设置结算汇率 / 정산 환율 관리', 'module' => '结算配置 / 정산 설정',
            'risk' => 'high', 'scopes' => ['none'], 'requires' => [], 'system_only' => false,
        ];

        return self::$definitions = self::normalizeDefinitions($definitions);
    }

    /**
     * @param  array<string, array{label: string, module: string, risk: string, scopes: list<string>, requires: list<string>, system_only: bool}>  $definitions
     * @return array<string, array{label: string, module: string, risk: string, scopes: list<string>, requires: list<string>, system_only: bool}>
     */
    private static function normalizeDefinitions(array $definitions): array
    {
        foreach ($definitions as $key => &$definition) {
            $definition['system_only'] = $definition['system_only'] || in_array($key, [
                'settlements.generate', 'settlements.historical.generate', 'settlements.runs.retry', 'settlements.runs.redispatch',
                'settlements.recovery.batch',
                'imports.historical.commit', 'imports.historical.rollback', 'imports.reference.commit',
            ], true);
            $read = preg_match('/(?:\\.view|\\.download|\\.export|\\.query|\\.preview|\\.detail|global\\.use)$/', $key) === 1
                || str_starts_with($key, 'reports.export.') || str_contains($key, 'saved_queries');
            if (! $read) {
                $definition['scopes'] = array_values(array_diff($definition['scopes'], ['organization_read']));
            }
        }
        unset($definition);

        return $definitions;
    }

    public static function has(string $permission): bool
    {
        return array_key_exists($permission, self::all());
    }

    /** @return array{label: string, module: string, risk: string, scopes: list<string>, requires: list<string>, system_only: bool} */
    public static function definition(string $permission): array
    {
        $definition = self::all()[$permission] ?? null;
        if ($definition === null) {
            throw new InvalidArgumentException("Unknown permission: {$permission}");
        }

        return $definition;
    }

    private static function riskFor(string $operation, string $prefix): string
    {
        if (str_contains($operation, 'sensitive') || in_array($operation, ['download', 'export'], true)) {
            return 'sensitive';
        }
        if (str_contains($operation, 'rollback') || str_contains($operation, 'delete') || str_contains($operation, 'restore') || str_contains($operation, 'correct') || str_contains($operation, 'commit')) {
            return 'high';
        }
        if (str_starts_with($prefix, 'auth')) {
            return 'high';
        }

        return 'normal';
    }
}
