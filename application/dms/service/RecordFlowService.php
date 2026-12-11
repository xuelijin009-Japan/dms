<?php
namespace app\dms\service;

use think\Db;

/**
 * 记录管理审批流程服务
 *
 * 对接流程管理中的 WF202612020002（记录申请审批）：
 *   开始 → 生产部经理审核 → 现场QA审核 → 质量授权人审核 → 结束
 *
 * 状态机：
 *   待审核(pending_review) --提交审核--> 审核中(reviewing)
 *   审核中 --全部节点通过--> 已审核待发放(pending_issue)
 *   审核中 --任一节点退回--> 待审核(pending_review)（等同于退回开始节点）
 *
 * 设计取舍：退回时直接把流程实例置为 rejected 并取消其余待办，重新提交会新建实例，
 * 历史审批留痕完整保留。这与本项目生产批记录管理模块的既有口径一致，
 * 避免使用者面对两套行为。
 *
 * Class RecordFlowService
 * @package app\dms\service
 */
class RecordFlowService
{
    /** 审批流程编号（需求指定） */
    const DEFAULT_WORKFLOW_CODE = 'WF202612020002';

    /** 流程业务类型标识 */
    const BUSINESS_TYPE = 'dms_record';

    /** 状态：待审核 */
    const STATUS_PENDING_REVIEW = 'pending_review';

    /** 状态：审核中 */
    const STATUS_REVIEWING = 'reviewing';

    /** 状态：已审核待发放 */
    const STATUS_PENDING_ISSUE = 'pending_issue';

    /**
     * 审批任务状态文案（与 ProductionBatchFlowService::$taskStatusText 同口径）
     *
     * 详情弹窗时间线里的「已通过 / 已退回 / 待处理」标签直接取这份文案，
     * 避免两个模块对同一状态给出不同说法。
     */
    public static $taskStatusText = [
        'pending'   => '待处理',
        'approved'  => '已通过',
        'rejected'  => '已退回',
        'cancelled' => '已取消',
    ];

    /**
     * 发起记录的审核流程
     *
     * @param array  $record   记录行
     * @param int    $userId   发起人
     * @param string $userName 发起人姓名
     * @param string $flowCode 流程编号，默认 WF202612020002
     * @return array ['code'=>int,'msg'=>string]
     */
    public static function start(array $record, $userId, $userName, $flowCode = self::DEFAULT_WORKFLOW_CODE)
    {
        $recordId = isset($record['id']) ? (int) $record['id'] : 0;
        if ($recordId <= 0) {
            return ['code' => 400, 'msg' => '参数错误：缺少记录ID'];
        }

        if (isset($record['status']) && $record['status'] !== self::STATUS_PENDING_REVIEW) {
            return ['code' => 400,
                'msg' => '当前状态（' . RecordService::statusText($record['status']) . '）不允许提交审核'];
        }

        // 防止重复提交：同一条记录同时只允许一个运行中的实例
        $running = self::runningInstance($recordId);
        if ($running) {
            return ['code' => 400, 'msg' => '该记录已有审核中的流程，请勿重复提交'];
        }

        // 1. 定位流程定义（必须已发布）
        $workflow = self::findWorkflow($flowCode);
        if (!$workflow) {
            return ['code' => 404, 'msg' => '审批流程 ' . $flowCode . ' 不存在，请联系管理员'];
        }
        if ((int) $workflow['status'] !== 1) {
            return ['code' => 400, 'msg' => '审批流程「' . $workflow['workflow_name'] . '」未发布或已停用'];
        }

        // 2. 取当前版本
        $version = Db::name('workflow_version')
            ->where('workflow_id', (int) $workflow['id'])
            ->where('is_current', 1)
            ->find();

        // 3. 解析流程路径（开始 → 审批节点… → 结束）
        $path = self::buildPath((int) $workflow['id']);
        $approvalNodes = array_values(array_filter($path, function ($n) {
            return in_array($n['node_type'], ['approval', 'review'], true);
        }));
        if (empty($approvalNodes)) {
            return ['code' => 400, 'msg' => '审批流程中未配置审批节点'];
        }

        // 4. 首个节点必须有人可处理，否则提交后无人可批
        $firstAssignees = self::nodeAssigneeIds($approvalNodes[0]);
        if (empty($firstAssignees)) {
            return ['code' => 400,
                'msg' => '流程首节点「' . $approvalNodes[0]['node_name'] . '」未配置审批人员，请先在流程管理中完善'];
        }

        $now  = date('Y-m-d H:i:s');
        $code = 'IN' . date('YmdHis') . str_pad((string) mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);

        Db::startTrans();
        try {
            // 5. 创建流程实例
            $instanceId = Db::name('workflow_instance')->insertGetId([
                'instance_code'   => $code,
                'workflow_id'     => (int) $workflow['id'],
                'version_id'      => $version ? (int) $version['id'] : 0,
                'business_type'   => self::BUSINESS_TYPE,
                'business_id'     => $recordId,
                'business_title'  => self::businessTitle($record),
                'initiator_id'    => (int) $userId,
                'initiator_name'  => (string) $userName,
                'status'          => 'running',
                'current_node_id' => (int) $approvalNodes[0]['id'],
                'start_time'      => $now,
                'create_time'     => $now,
                'update_time'     => $now,
            ]);

            // 6. 仅为第一个审批节点生成待办
            self::createTasks($instanceId, $approvalNodes[0], $now);

            // 7. 写启动日志
            Db::name('workflow_log')->insert([
                'instance_id'   => $instanceId,
                'node_name'     => $approvalNodes[0]['node_name'],
                'action'        => 'start',
                'operator_id'   => (int) $userId,
                'operator_name' => (string) $userName,
                'remark'        => '记录提交审核：' . (isset($record['record_no']) ? $record['record_no'] : ''),
                'create_time'   => $now,
            ]);

            // 8. 回写业务状态为「审核中」
            Db::name(RecordService::TABLE)->where('id', $recordId)->update([
                'status'               => self::STATUS_REVIEWING,
                'workflow_id'          => (int) $workflow['id'],
                'workflow_code'        => (string) $workflow['workflow_code'],
                'workflow_instance_id' => $instanceId,
                'submit_time'          => $now,
                'update_time'          => $now,
            ]);

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[RecordFlow start] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '提交审核失败：' . $e->getMessage()];
        }

        return ['code' => 200, 'msg' => '已提交审核，等待「' . $approvalNodes[0]['node_name'] . '」处理'];
    }

    /**
     * 审批通过
     *
     * @param int    $taskId
     * @param int    $userId
     * @param string $userName
     * @param string $opinion
     * @return array
     */
    public static function approve($taskId, $userId, $userName, $opinion = '')
    {
        $task = Db::name('workflow_task')->where('id', (int) $taskId)->find();
        if (!$task) {
            return ['code' => 404, 'msg' => '审批任务不存在'];
        }
        if ((int) $task['assignee_id'] !== (int) $userId) {
            return ['code' => 403, 'msg' => '该任务不属于当前用户'];
        }
        if ($task['status'] !== 'pending') {
            return ['code' => 400, 'msg' => '该任务已处理，请勿重复操作'];
        }

        $instance = Db::name('workflow_instance')->where('id', (int) $task['instance_id'])->find();
        if (!$instance || $instance['business_type'] !== self::BUSINESS_TYPE) {
            return ['code' => 404, 'msg' => '流程实例不存在'];
        }
        $node = Db::name('workflow_node')->where('id', (int) $task['node_id'])->find();

        $now = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            Db::name('workflow_task')->where('id', (int) $taskId)->update([
                'status'   => 'approved',
                'opinion'  => $opinion ?: '同意',
                'end_time' => $now,
            ]);

            Db::name('workflow_log')->insert([
                'instance_id'   => (int) $task['instance_id'],
                'task_id'       => (int) $taskId,
                'node_name'     => $node ? $node['node_name'] : '',
                'action'        => 'approve',
                'operator_id'   => (int) $userId,
                'operator_name' => (string) $userName,
                'remark'        => $opinion ?: '审批通过',
                'create_time'   => $now,
            ]);

            // 同节点是否还有待办（会签场景）
            $remain = Db::name('workflow_task')
                ->where('instance_id', (int) $task['instance_id'])
                ->where('node_id', (int) $task['node_id'])
                ->where('status', 'pending')
                ->count();

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            return ['code' => 500, 'msg' => '审批失败：' . $e->getMessage()];
        }

        if ($remain > 0) {
            return ['code' => 200, 'msg' => '审批通过，等待同节点其他审批人处理'];
        }

        return self::advance((int) $task['instance_id'], (int) $task['node_id'], $userId, $userName);
    }

    /**
     * 审批退回（回到开始节点 → 记录状态回到「待审核」，发起人可修改后重新提交）
     *
     * @param int    $taskId
     * @param int    $userId
     * @param string $userName
     * @param string $opinion 退回原因，必填
     * @return array
     */
    public static function reject($taskId, $userId, $userName, $opinion = '')
    {
        $task = Db::name('workflow_task')->where('id', (int) $taskId)->find();
        if (!$task) {
            return ['code' => 404, 'msg' => '审批任务不存在'];
        }
        if ((int) $task['assignee_id'] !== (int) $userId) {
            return ['code' => 403, 'msg' => '该任务不属于当前用户'];
        }
        if ($task['status'] !== 'pending') {
            return ['code' => 400, 'msg' => '该任务已处理，请勿重复操作'];
        }
        if (mb_strlen(trim($opinion)) < 2) {
            return ['code' => 400, 'msg' => '退回必须填写原因'];
        }

        $instance = Db::name('workflow_instance')->where('id', (int) $task['instance_id'])->find();
        if (!$instance || $instance['business_type'] !== self::BUSINESS_TYPE) {
            return ['code' => 404, 'msg' => '流程实例不存在'];
        }
        $node = Db::name('workflow_node')->where('id', (int) $task['node_id'])->find();

        $now      = date('Y-m-d H:i:s');
        $recordId = (int) $instance['business_id'];

        Db::startTrans();
        try {
            Db::name('workflow_task')->where('id', (int) $taskId)->update([
                'status'   => 'rejected',
                'opinion'  => $opinion,
                'end_time' => $now,
            ]);

            // 同实例其余待办一并取消，避免退回后仍有人收到待办
            Db::name('workflow_task')
                ->where('instance_id', (int) $task['instance_id'])
                ->where('status', 'pending')
                ->update(['status' => 'cancelled', 'end_time' => $now]);

            // 实例结束（本次审批作废，重新提交时新建实例，历史留痕）
            Db::name('workflow_instance')->where('id', (int) $task['instance_id'])->update([
                'status'      => 'rejected',
                'end_time'    => $now,
                'update_time' => $now,
            ]);

            Db::name('workflow_log')->insert([
                'instance_id'   => (int) $task['instance_id'],
                'task_id'       => (int) $taskId,
                'node_name'     => $node ? $node['node_name'] : '',
                'action'        => 'reject',
                'operator_id'   => (int) $userId,
                'operator_name' => (string) $userName,
                'remark'        => '退回开始节点：' . $opinion,
                'create_time'   => $now,
            ]);

            // 记录状态回到「待审核」
            Db::name(RecordService::TABLE)->where('id', $recordId)->update([
                'status'      => self::STATUS_PENDING_REVIEW,
                'update_time' => $now,
            ]);

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[RecordFlow reject] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '退回失败：' . $e->getMessage()];
        }

        return ['code' => 200, 'msg' => '已退回，记录状态变更为待审核'];
    }

    /**
     * 流转到下一审批节点；无下一节点则整条流程完成
     *
     * @param int    $instanceId
     * @param int    $currentNodeId
     * @param int    $userId
     * @param string $userName
     * @return array
     */
    private static function advance($instanceId, $currentNodeId, $userId = 0, $userName = '')
    {
        $instance = Db::name('workflow_instance')->where('id', $instanceId)->find();
        if (!$instance) {
            return ['code' => 404, 'msg' => '流程实例不存在'];
        }

        $path = self::buildPath((int) $instance['workflow_id']);
        $approvalNodes = array_values(array_filter($path, function ($n) {
            return in_array($n['node_type'], ['approval', 'review'], true);
        }));

        $currentIndex = -1;
        foreach ($approvalNodes as $i => $n) {
            if ((int) $n['id'] === (int) $currentNodeId) {
                $currentIndex = $i;
                break;
            }
        }

        $now = date('Y-m-d H:i:s');

        // 向后找下一个有处理人的节点（无人节点跳过，避免流程卡死）
        for ($i = $currentIndex + 1; $i < count($approvalNodes); $i++) {
            $next = $approvalNodes[$i];
            $assignees = self::nodeAssigneeIds($next);
            if (empty($assignees)) {
                continue;
            }

            Db::startTrans();
            try {
                self::createTasks($instanceId, $next, $now);

                Db::name('workflow_instance')->where('id', $instanceId)->update([
                    'current_node_id' => (int) $next['id'],
                    'update_time'     => $now,
                ]);

                Db::name('workflow_log')->insert([
                    'instance_id'   => $instanceId,
                    'node_name'     => $next['node_name'],
                    'action'        => 'advance',
                    'operator_id'   => (int) $userId,
                    'operator_name' => (string) $userName,
                    'remark'        => '流转到节点：' . $next['node_name'],
                    'create_time'   => $now,
                ]);

                Db::commit();
            } catch (\Exception $e) {
                Db::rollback();
                \think\Log::error('[RecordFlow advance] ' . $e->getMessage());
                return ['code' => 500, 'msg' => '流程流转失败：' . $e->getMessage()];
            }

            return ['code' => 200, 'msg' => '审批通过，已流转至「' . $next['node_name'] . '」'];
        }

        // 所有节点通过 → 完成
        return self::complete($instanceId, $userId, $userName);
    }

    /**
     * 完成流程：实例置 completed，记录状态置「已审核待发放」
     *
     * @param int    $instanceId
     * @param int    $userId
     * @param string $userName
     * @return array
     */
    private static function complete($instanceId, $userId = 0, $userName = '')
    {
        $instance = Db::name('workflow_instance')->where('id', $instanceId)->find();
        if (!$instance) {
            return ['code' => 404, 'msg' => '流程实例不存在'];
        }

        $now      = date('Y-m-d H:i:s');
        $recordId = (int) $instance['business_id'];

        Db::startTrans();
        try {
            Db::name('workflow_instance')->where('id', $instanceId)->update([
                'status'      => 'completed',
                'end_time'    => $now,
                'update_time' => $now,
            ]);

            Db::name('workflow_log')->insert([
                'instance_id'   => $instanceId,
                'action'        => 'complete',
                'operator_id'   => (int) $userId,
                'operator_name' => (string) $userName,
                'remark'        => '审批流程全部完成，记录状态变更为已审核待发放',
                'create_time'   => $now,
            ]);

            Db::name(RecordService::TABLE)->where('id', $recordId)->update([
                'status'      => self::STATUS_PENDING_ISSUE,
                'audit_time'  => $now,
                'update_time' => $now,
            ]);

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[RecordFlow complete] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '流程完成处理失败：' . $e->getMessage()];
        }

        return ['code' => 200, 'msg' => '审批流程全部完成，记录状态已变更为「已审核待发放」'];
    }

    /**
     * 当前用户在某条记录上的待办任务
     *
     * @param int $recordId
     * @param int $userId
     * @return array|null
     */
    public static function myPendingTask($recordId, $userId)
    {
        $recordId = (int) $recordId;
        $userId   = (int) $userId;
        if ($recordId <= 0 || $userId <= 0) {
            return null;
        }

        return Db::name('workflow_task')
            ->alias('t')
            ->join('els_workflow_instance i', 't.instance_id = i.id', 'INNER')
            ->where('i.business_type', self::BUSINESS_TYPE)
            ->where('i.business_id', $recordId)
            ->where('i.status', 'running')
            ->where('t.assignee_id', $userId)
            ->where('t.status', 'pending')
            ->field('t.id, t.node_id, t.assignee_name, i.id AS instance_id')
            ->order('t.id asc')
            ->find();
    }

    /**
     * 记录当前运行中的流程实例
     *
     * @param int $recordId
     * @return array|null
     */
    public static function runningInstance($recordId)
    {
        return Db::name('workflow_instance')
            ->where('business_type', self::BUSINESS_TYPE)
            ->where('business_id', (int) $recordId)
            ->where('status', 'running')
            ->order('id desc')
            ->find();
    }

    /**
     * 审批进度（供详情弹窗展示）
     *
     * 返回结构对齐「生产批记录明细」弹窗（ProductionBatchFlowService::progress）：
     *   instance { instance_code, status, initiator_name, start_time, end_time }
     *   nodes    [ { node_id, node_name, node_key, status, tasks[] } ]   ← 节点时间线
     *   logs     [ ... ]                                                 ← 原始流水（向后兼容保留）
     *
     * nodes 是详情弹窗时间线的数据源：即使流程已退回，也能让发起人看到整条流程还剩几步。
     * logs / instance.code 为历史字段，保留以兼容既有调用方（打印/补打弹窗仍在用）。
     *
     * @param int $recordId
     * @return array
     */
    public static function progress($recordId)
    {
        $instance = self::runningInstance($recordId);
        if (!$instance) {
            // 没有运行中的实例时取最近一次，便于查看已完成/已退回的历史
            $instance = Db::name('workflow_instance')
                ->where('business_type', self::BUSINESS_TYPE)
                ->where('business_id', (int) $recordId)
                ->order('id desc')
                ->find();
        }
        if (!$instance) {
            return ['instance' => null, 'nodes' => [], 'logs' => [], 'steps' => []];
        }

        $logs = Db::name('workflow_log')
            ->where('instance_id', (int) $instance['id'])
            ->order('id asc')
            ->select();

        // ===== 节点时间线：按流程定义中的审批节点顺序展开 =====
        $nodes = [];
        $workflowPath = self::approvalNodes((int) $instance['workflow_id']);
        if ($workflowPath) {
            $tasks = Db::name('workflow_task')
                ->where('instance_id', (int) $instance['id'])
                ->order('id asc')
                ->select();

            $taskByNode = [];
            foreach ($tasks as $t) {
                $taskByNode[(int) $t['node_id']][] = $t;
            }

            $currentNodeId = isset($instance['current_node_id']) ? (int) $instance['current_node_id'] : 0;
            foreach ($workflowPath as $n) {
                $nodeId    = (int) $n['id'];
                $nodeTasks = isset($taskByNode[$nodeId]) ? $taskByNode[$nodeId] : [];

                // 节点状态与批记录同口径：任一退回 → rejected；全部通过 → approved；
                // 有待办且是当前节点 → processing；否则 waiting
                $status = 'waiting';
                if (!empty($nodeTasks)) {
                    $anyRejected = false;
                    $anyPending  = false;
                    $allApproved = true;
                    foreach ($nodeTasks as $t) {
                        if ($t['status'] === 'rejected') { $anyRejected = true; }
                        if ($t['status'] === 'pending')  { $anyPending = true; }
                        if ($t['status'] !== 'approved') { $allApproved = false; }
                    }
                    if ($anyRejected) {
                        $status = 'rejected';
                    } elseif ($allApproved) {
                        $status = 'approved';
                    } elseif ($anyPending) {
                        $status = ($currentNodeId === $nodeId) ? 'processing' : 'waiting';
                    }
                }

                $taskList = [];
                foreach ($nodeTasks as $t) {
                    $taskList[] = [
                        'id'            => (int) $t['id'],
                        'assignee_id'   => (int) $t['assignee_id'],
                        'assignee_name' => $t['assignee_name'] ?: '—',
                        'status'        => $t['status'],
                        'status_text'   => self::$taskStatusText[$t['status']] ?? $t['status'],
                        'opinion'       => $t['opinion'] ?: '',
                        'end_time'      => $t['end_time'] ?: '',
                    ];
                }

                $nodes[] = [
                    'node_id'   => $nodeId,
                    'node_name' => $n['node_name'],
                    'node_key'  => $n['node_key'],
                    'status'    => $status,
                    'tasks'     => $taskList,
                ];
            }
        }

        return [
            'instance' => [
                'id'         => (int) $instance['id'],
                'code'       => $instance['instance_code'],   // 历史字段名
                'instance_code' => $instance['instance_code'], // 与批记录明细对齐
                'status'     => $instance['status'],
                'status_text' => self::instanceStatusText($instance['status']),
                'initiator_name' => isset($instance['initiator_name']) ? (string) $instance['initiator_name'] : '',
                'start_time' => $instance['start_time'],
                'end_time'   => $instance['end_time'],
            ],
            'nodes' => $nodes,
            'logs' => $logs,
        ];
    }

    /**
     * 流程定义中的审批节点（按出度路径顺序）
     *
     * 与 ProductionBatchFlowService::buildPath 同口径：从开始节点沿连线走到结束节点，
     * 只取 approval / review 类型节点，保证时间线顺序与流程图一致，
     * 而不是按 ID 排序（按 ID 排序在并行分支时会与实际流转不符）。
     *
     * @param int $workflowId
     * @return array
     */
    public static function approvalNodes($workflowId)
    {
        $workflowId = (int) $workflowId;
        if ($workflowId <= 0) {
            return [];
        }

        $nodes = Db::name('workflow_node')
            ->where('workflow_id', $workflowId)
            ->order('sort_order asc, id asc')
            ->select();

        // 按流程连线确定顺序；连线表缺失或为空时退化为按 sort_order 排序
        $nodeIds = array_map(function ($n) { return (int) $n['id']; }, $nodes);

        $ordered = [];
        try {
            $conns = Db::name('workflow_connection')
                ->where('workflow_id', $workflowId)
                ->order('id asc')
                ->select();
            if ($conns) {
                // 以连线建立邻接表，从 start 节点做一次遍历
                $adj = [];
                foreach ($conns as $c) {
                    $adj[(int) $c['source_node_id']][] = (int) $c['target_node_id'];
                }
                $startId = 0;
                foreach ($nodes as $n) {
                    if ($n['node_type'] === 'start') { $startId = (int) $n['id']; break; }
                }
                if ($startId > 0) {
                    $visited = [];
                    $queue   = [$startId];
                    while ($queue) {
                        $cur = array_shift($queue);
                        if (isset($visited[$cur])) { continue; }
                        $visited[$cur] = true;
                        if (isset($adj[$cur])) {
                            foreach ($adj[$cur] as $next) {
                                if (!isset($visited[$next])) { $queue[] = $next; }
                            }
                        }
                    }
                    foreach ($nodes as $n) {
                        if (isset($visited[(int) $n['id']])) { $ordered[] = $n; }
                    }
                }
            }
        } catch (\Exception $e) {
            // 连线表结构差异时不影响主流程，退回按 sort_order 排序
            $ordered = [];
        }

        if (!$ordered) {
            $ordered = $nodes;
        }

        return array_values(array_filter($ordered, function ($n) {
            return in_array($n['node_type'], ['approval', 'review'], true);
        }));
    }

    /**
     * 流程实例状态文案
     *
     * @param string $status
     * @return string
     */
    public static function instanceStatusText($status)
    {
        $map = [
            'running'   => '审批中',
            'completed' => '已完成',
            'rejected'  => '已退回',
            'cancelled' => '已取消',
        ];
        return isset($map[$status]) ? $map[$status] : (string) $status;
    }

    /**
     * 按编号查流程定义
     *
     * @param string $flowCode
     * @return array|null
     */
    public static function findWorkflow($flowCode)
    {
        return Db::name('workflow_definition')
            ->where('workflow_code', (string) $flowCode)
            ->whereNull('delete_time')
            ->find() ?: null;
    }

    /**
     * 解析流程路径（开始 → … → 结束），沿用流程管理模块的既有遍历口径
     *
     * @param int $workflowId
     * @return array 有序节点列表
     */
    public static function buildPath($workflowId)
    {
        $nodes = Db::name('workflow_node')
            ->where('workflow_id', (int) $workflowId)
            ->order('sort_order asc, id asc')
            ->select();
        if (empty($nodes)) {
            return [];
        }

        $nodeMap = [];
        $startId = 0;
        foreach ($nodes as $n) {
            $nodeMap[(int) $n['id']] = $n;
            if ($n['node_type'] === 'start' && $startId === 0) {
                $startId = (int) $n['id'];
            }
        }
        if ($startId === 0) {
            return $nodes;
        }

        $connections = Db::name('workflow_connection')
            ->where('workflow_id', (int) $workflowId)
            ->order('sort_order asc, id asc')
            ->select();

        $adj = [];
        foreach ($connections as $c) {
            $adj[(int) $c['source_node_id']][] = (int) $c['target_node_id'];
        }

        $path    = [];
        $visited = [];
        $cursor  = $startId;
        // 节点数量作为上限，防止环状连线导致死循环
        $guard = count($nodes) + 1;

        while ($cursor > 0 && isset($nodeMap[$cursor]) && !isset($visited[$cursor]) && $guard-- > 0) {
            $visited[$cursor] = true;
            $path[] = $nodeMap[$cursor];

            if ($nodeMap[$cursor]['node_type'] === 'end') {
                break;
            }

            $next = isset($adj[$cursor]) ? $adj[$cursor] : [];
            $cursor = 0;
            foreach ($next as $nid) {
                if (!isset($visited[$nid]) && isset($nodeMap[$nid])) {
                    $cursor = $nid;
                    break;
                }
            }
        }

        return $path;
    }

    /**
     * 解析节点处理人ID列表
     *
     * config.assignees = [{"type":"user|role","id":2,"name":"薛利进"}]
     * role 类型通过 username 桥接展开到 els_tms_user（沿用流程管理模块的既有口径）
     *
     * @param array $node els_workflow_node 行
     * @return array 用户ID列表
     */
    private static function nodeAssigneeIds($node)
    {
        $config = isset($node['config']) ? $node['config'] : '';
        if (is_string($config)) {
            $config = json_decode($config, true);
        }
        if (!is_array($config)) {
            return [];
        }

        $assignees = isset($config['assignees']) && is_array($config['assignees'])
            ? $config['assignees'] : [];
        if (empty($assignees)) {
            return [];
        }

        $userIds = [];
        $roleIds = [];
        foreach ($assignees as $a) {
            if (!is_array($a) || empty($a['id'])) {
                continue;
            }
            if (isset($a['type']) && $a['type'] === 'role') {
                $roleIds[] = (int) $a['id'];
            } else {
                $userIds[] = (int) $a['id'];
            }
        }

        // 角色展开：els_user_role(els_user) → username → els_tms_user.id
        if ($roleIds) {
            try {
                $usernames = Db::name('user_role')
                    ->alias('ur')
                    ->join('els_user u', 'ur.user_id = u.id', 'LEFT')
                    ->whereIn('ur.role_id', $roleIds)
                    ->where('u.username', '<>', '')
                    ->column('u.username');
                $usernames = array_values(array_unique(array_filter($usernames ?: [])));
                if ($usernames) {
                    $tmsIds = Db::name('tms_user')
                        ->whereIn('username', $usernames)
                        ->where('status', 1)
                        ->where('is_deleted', 0)
                        ->column('id');
                    foreach ($tmsIds ?: [] as $id) {
                        $userIds[] = (int) $id;
                    }
                }
            } catch (\Exception $e) {
                \think\Log::error('[RecordFlow nodeAssigneeIds] 角色展开失败: ' . $e->getMessage());
            }
        }

        return array_values(array_unique(array_filter($userIds)));
    }

    /**
     * 为指定节点生成待办任务
     *
     * @param int    $instanceId
     * @param array  $node
     * @param string $now
     * @return int 生成数量
     */
    private static function createTasks($instanceId, array $node, $now)
    {
        $userIds = self::nodeAssigneeIds($node);
        if (empty($userIds)) {
            return 0;
        }

        // 批量取姓名，避免逐条查询
        $nameMap = [];
        $users = Db::name('tms_user')->whereIn('id', $userIds)->field('id, real_name, username')->select();
        foreach ($users as $u) {
            $nameMap[(int) $u['id']] = $u['real_name'] ?: $u['username'];
        }

        $count = 0;
        foreach ($userIds as $uid) {
            Db::name('workflow_task')->insert([
                'instance_id'   => (int) $instanceId,
                'node_id'       => (int) $node['id'],
                'task_type'     => 'approval',
                'assignee_id'   => (int) $uid,
                'assignee_name' => isset($nameMap[$uid]) ? $nameMap[$uid] : '',
                'status'        => 'pending',
                'start_time'    => $now,
                'create_time'   => $now,
            ]);
            $count++;
        }
        return $count;
    }

    /**
     * 流程实例标题（列表/通知展示用）
     *
     * @param array $record
     * @return string
     */
    private static function businessTitle(array $record)
    {
        $no   = isset($record['record_no']) ? $record['record_no'] : '';
        $name = isset($record['record_name']) ? $record['record_name'] : '';
        $parts = array_filter([$no, $name]);
        return $parts ? implode(' / ', $parts) : ('记录#' . (isset($record['id']) ? $record['id'] : ''));
    }
}
