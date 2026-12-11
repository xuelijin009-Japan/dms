<?php
namespace app\dms\service;

use think\Db;

/**
 * 档案借阅审批流程服务
 *
 * 对接流程管理中的 WF202612090001（档案借阅流程）：
 *   开始 → 生产部经理审批 → 现场QA审批 → 结束
 *
 * 状态机（借阅申请 el_dms_archive_borrow.status）：
 *   待审核(pending_review) --提交审核--> 审核中（借阅状态仍为待审核，由流程实例驱动）
 *   审批全部通过 --> 已审核(approved)         ← 列表显示「发放」按钮
 *   发放(issue)    --> 待归还(pending_return)   ← 对应档案状态变更为「已出借」
 *   归还(return)   --> 已归还(returned)         ← 对应档案状态变更为「在库」
 *   待归还且超过借阅结束时间 --> 展示为「超时未还」（派生状态，不落库）
 *
 * 与 RecordFlowService 同构：退回时实例置 rejected 并取消其余待办，
 * 借阅状态回到「待审核」，历史审批留痕完整保留。
 *
 * Class ArchiveBorrowFlowService
 * @package app\dms\service
 */
class ArchiveBorrowFlowService
{
    /** 档案借阅审批流程编号（需求指定） */
    const DEFAULT_WORKFLOW_CODE = 'WF202612090001';

    /** 流程业务类型标识 */
    const BUSINESS_TYPE = 'dms_archive_borrow';

    /** 借阅表（不含前缀） */
    const BORROW_TABLE = 'dms_archive_borrow';

    /** 档案表（不含前缀） */
    const FILE_TABLE = 'dms_archive_file';

    /** 状态：待审核 */
    const STATUS_PENDING_REVIEW = 'pending_review';

    /** 状态：已审核 */
    const STATUS_APPROVED = 'approved';

    /** 状态：待归还 */
    const STATUS_PENDING_RETURN = 'pending_return';

    /** 状态：已归还 */
    const STATUS_RETURNED = 'returned';

    /** 派生状态：超时未还（不落库，列表按时间计算） */
    const STATUS_OVERDUE = 'overdue';

    /** 档案状态：在库 / 已出借 / 已销毁（与 ArchiveFile 控制器口径一致） */
    const FILE_IN_STOCK  = 'in_stock';
    const FILE_BORROWED  = 'borrowed';

    /**
     * 借阅申请状态文案
     *
     * @param string $status
     * @param bool   $overdue 是否已超时（仅 pending_return 时可能为 true）
     * @return string
     */
    public static function statusText($status, $overdue = false)
    {
        if ($status === self::STATUS_PENDING_RETURN && $overdue) {
            return '超时未还';
        }
        $map = [
            self::STATUS_PENDING_REVIEW => '待审核',
            self::STATUS_APPROVED       => '已审核',
            self::STATUS_PENDING_RETURN => '待归还',
            self::STATUS_RETURNED       => '已归还',
        ];
        return isset($map[$status]) ? $map[$status] : (string) $status;
    }

    /**
     * 审批任务状态文案（与 RecordFlowService::$taskStatusText 同口径）
     */
    public static $taskStatusText = [
        'pending'   => '待处理',
        'approved'  => '已通过',
        'rejected'  => '已退回',
        'cancelled' => '已取消',
    ];

    /**
     * 发起借阅申请审批流程
     *
     * @param array  $borrow   借阅申请行（需含 id / archive_no / archive_name）
     * @param int    $userId   发起人
     * @param string $userName 发起人姓名
     * @param string $flowCode 流程编号，默认 WF202612090001
     * @return array ['code'=>int,'msg'=>string,'data'=>array]
     */
    public static function start(array $borrow, $userId, $userName, $flowCode = self::DEFAULT_WORKFLOW_CODE)
    {
        $borrowId = isset($borrow['id']) ? (int) $borrow['id'] : 0;
        if ($borrowId <= 0) {
            return ['code' => 400, 'msg' => '参数错误：缺少借阅申请ID'];
        }

        // 防止重复提交：同一条借阅同时只允许一个运行中的实例
        $running = self::runningInstance($borrowId);
        if ($running) {
            return ['code' => 400, 'msg' => '该借阅申请已有审批中的流程，请勿重复提交'];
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

        // 4. 首个节点必须有人可处理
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
                'business_id'     => $borrowId,
                'business_title'  => self::businessTitle($borrow),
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
                'remark'        => '档案借阅申请：' . (isset($borrow['archive_no']) ? $borrow['archive_no'] : '')
                    . (isset($borrow['archive_name']) ? ' / ' . $borrow['archive_name'] : ''),
                'create_time'   => $now,
            ]);

            // 8. 回写借阅记录的流程关联
            Db::name(self::BORROW_TABLE)->where('id', $borrowId)->update([
                'workflow_id'          => (int) $workflow['id'],
                'workflow_instance_id' => $instanceId,
                'update_time'          => $now,
            ]);

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[ArchiveBorrowFlow start] ' . $e->getMessage());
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
     * 审批退回（借阅状态回到「待审核」）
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
        $borrowId = (int) $instance['business_id'];

        Db::startTrans();
        try {
            Db::name('workflow_task')->where('id', (int) $taskId)->update([
                'status'   => 'rejected',
                'opinion'  => $opinion,
                'end_time' => $now,
            ]);

            Db::name('workflow_task')
                ->where('instance_id', (int) $task['instance_id'])
                ->where('status', 'pending')
                ->update(['status' => 'cancelled', 'end_time' => $now]);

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
                'remark'        => '退回：' . $opinion,
                'create_time'   => $now,
            ]);

            Db::name(self::BORROW_TABLE)->where('id', $borrowId)->update([
                'status'      => self::STATUS_PENDING_REVIEW,
                'update_time' => $now,
            ]);

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[ArchiveBorrowFlow reject] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '退回失败：' . $e->getMessage()];
        }

        return ['code' => 200, 'msg' => '已退回，借阅申请状态变更为待审核'];
    }

    /**
     * 流转到下一审批节点；无下一节点则整条流程完成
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
                \think\Log::error('[ArchiveBorrowFlow advance] ' . $e->getMessage());
                return ['code' => 500, 'msg' => '流程流转失败：' . $e->getMessage()];
            }

            return ['code' => 200, 'msg' => '审批通过，已流转至「' . $next['node_name'] . '」'];
        }

        return self::complete($instanceId, $userId, $userName);
    }

    /**
     * 完成流程：借阅状态置「已审核」
     */
    private static function complete($instanceId, $userId = 0, $userName = '')
    {
        $instance = Db::name('workflow_instance')->where('id', $instanceId)->find();
        if (!$instance) {
            return ['code' => 404, 'msg' => '流程实例不存在'];
        }

        $now      = date('Y-m-d H:i:s');
        $borrowId = (int) $instance['business_id'];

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
                'remark'        => '档案借阅审批全部完成，借阅状态变更为已审核',
                'create_time'   => $now,
            ]);

            Db::name(self::BORROW_TABLE)->where('id', $borrowId)->update([
                'status'      => self::STATUS_APPROVED,
                'update_time' => $now,
            ]);

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[ArchiveBorrowFlow complete] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '流程完成处理失败：' . $e->getMessage()];
        }

        return ['code' => 200, 'msg' => '审批流程全部完成，借阅状态已变更为「已审核」'];
    }

    /**
     * 指定状态下「文件归档」来源借阅对应的档案 draft_id 集合
     *
     * 文件归档来源的档案（els_dms_doc_archive_log 按 draft_id 聚合）没有独立的
     * status 字段，其「已出借 / 占用中」状态完全由借阅表派生，因此档案列表、
     * 柜位统计、借阅下拉都统一从这里取口径，避免各处各自现算导致对不上。
     *
     * @param array $statuses
     * @return array draft_id 列表
     */
    public static function docDraftIdsByStatus(array $statuses)
    {
        if (empty($statuses)) {
            return [];
        }
        try {
            $rows = Db::name(self::BORROW_TABLE)
                ->where('archive_source', 'doc')
                ->whereIn('status', $statuses)
                ->column('archive_id');
        } catch (\Exception $e) {
            return [];
        }
        return array_values(array_unique(array_map('intval', $rows ?: [])));
    }

    /**
     * 已出借（待归还，含超时未还）的「文件归档」档案 draft_id 集合
     *
     * @return array
     */
    public static function borrowedDocDraftIds()
    {
        return self::docDraftIdsByStatus([self::STATUS_PENDING_RETURN]);
    }

    /**
     * 占用中（待审核 / 已审核 / 待归还）的「文件归档」档案 draft_id 集合
     * 供借阅下拉过滤，避免同一归档文件被重复申请借阅。
     *
     * @return array
     */
    public static function activeDocDraftIds()
    {
        return self::docDraftIdsByStatus([
            self::STATUS_PENDING_REVIEW,
            self::STATUS_APPROVED,
            self::STATUS_PENDING_RETURN,
        ]);
    }

    /**
     * 当前用户在某条借阅上的待办任务
     *
     * @param int $borrowId
     * @param int $userId
     * @return array|null
     */
    public static function myPendingTask($borrowId, $userId)
    {
        $borrowId = (int) $borrowId;
        $userId   = (int) $userId;
        if ($borrowId <= 0 || $userId <= 0) {
            return null;
        }

        return Db::name('workflow_task')
            ->alias('t')
            ->join('els_workflow_instance i', 't.instance_id = i.id', 'INNER')
            ->where('i.business_type', self::BUSINESS_TYPE)
            ->where('i.business_id', $borrowId)
            ->where('i.status', 'running')
            ->where('t.assignee_id', $userId)
            ->where('t.status', 'pending')
            ->field('t.id, t.node_id, t.assignee_name, i.id AS instance_id')
            ->order('t.id asc')
            ->find();
    }

    /**
     * 借阅当前运行中的流程实例
     *
     * @param int $borrowId
     * @return array|null
     */
    public static function runningInstance($borrowId)
    {
        return Db::name('workflow_instance')
            ->where('business_type', self::BUSINESS_TYPE)
            ->where('business_id', (int) $borrowId)
            ->where('status', 'running')
            ->order('id desc')
            ->find();
    }

    /**
     * 审批进度（供详情弹窗展示，结构对齐 RecordFlowService::progress）
     *
     * @param int $borrowId
     * @return array
     */
    public static function progress($borrowId)
    {
        $instance = self::runningInstance($borrowId);
        if (!$instance) {
            $instance = Db::name('workflow_instance')
                ->where('business_type', self::BUSINESS_TYPE)
                ->where('business_id', (int) $borrowId)
                ->order('id desc')
                ->find();
        }
        if (!$instance) {
            return ['instance' => null, 'nodes' => [], 'logs' => []];
        }

        $logs = Db::name('workflow_log')
            ->where('instance_id', (int) $instance['id'])
            ->order('id asc')
            ->select();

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
                'id'            => (int) $instance['id'],
                'code'          => $instance['instance_code'],
                'instance_code' => $instance['instance_code'],
                'status'        => $instance['status'],
                'status_text'   => self::instanceStatusText($instance['status']),
                'initiator_name' => isset($instance['initiator_name']) ? (string) $instance['initiator_name'] : '',
                'start_time'    => $instance['start_time'],
                'end_time'      => $instance['end_time'],
            ],
            'nodes' => $nodes,
            'logs'  => $logs,
        ];
    }

    /**
     * 流程定义中的审批节点（按出度路径顺序，与 RecordFlowService 同口径）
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

        $ordered = [];
        try {
            $conns = Db::name('workflow_connection')
                ->where('workflow_id', $workflowId)
                ->order('id asc')
                ->select();
            if ($conns) {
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
     */
    public static function findWorkflow($flowCode)
    {
        return Db::name('workflow_definition')
            ->where('workflow_code', (string) $flowCode)
            ->whereNull('delete_time')
            ->find() ?: null;
    }

    /**
     * 解析流程路径（开始 → … → 结束）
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
        $guard   = count($nodes) + 1;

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
                \think\Log::error('[ArchiveBorrowFlow nodeAssigneeIds] 角色展开失败: ' . $e->getMessage());
            }
        }

        return array_values(array_unique(array_filter($userIds)));
    }

    /**
     * 为指定节点生成待办任务
     */
    private static function createTasks($instanceId, array $node, $now)
    {
        $userIds = self::nodeAssigneeIds($node);
        if (empty($userIds)) {
            return 0;
        }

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
     * 流程实例标题
     */
    private static function businessTitle(array $borrow)
    {
        $no   = isset($borrow['archive_no']) ? $borrow['archive_no'] : '';
        $name = isset($borrow['archive_name']) ? $borrow['archive_name'] : '';
        $parts = array_filter([$no, $name]);
        return $parts ? '【档案借阅】' . implode(' / ', $parts)
            : ('档案借阅#' . (isset($borrow['id']) ? $borrow['id'] : ''));
    }
}
