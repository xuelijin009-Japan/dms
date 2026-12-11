<?php
namespace app\dms\service;

use think\Db;

/**
 * 生产批记录审批流服务
 *
 * 复用流程引擎的通用数据表：
 *   els_workflow_definition / els_workflow_version / els_workflow_node /
 *   els_workflow_connection / els_workflow_instance / els_workflow_task / els_workflow_log
 *
 * 业务侧仅关心两件事：
 *   1) 提交审核时按指定流程编号（默认 WF202611290001）发起实例，并把记录置为「审核中」
 *   2) 每个节点处理完后回写记录状态：全部通过 → 已审核待发放；退回开始节点 → 待审核
 *
 * 与 bas 模块 WorkflowEngine 的差异：本服务不依赖 *_approval_config 业务配置表，
 * 节点处理人直接读取 els_workflow_node.config 中的 assignees（发布时已固化），
 * 因此不会因其它模块的配置缺失而出现「审批节点未配置审批人员」。
 *
 * Class ProductionBatchFlowService
 * @package app\dms\service
 */
class ProductionBatchFlowService
{
    /** 生产批记录默认审批流程编号 */
    const DEFAULT_WORKFLOW_CODE = 'WF202611290001';

    /** 业务类型标识 */
    const BUSINESS_TYPE = 'dms_production_batch';

    /** 打印申请业务类型（与创建审核区分，两者共用流程引擎但互不干扰） */
    const BUSINESS_TYPE_PRINT = 'dms_production_batch_print';

    /** 补打申请业务类型 */
    const BUSINESS_TYPE_REPRINT = 'dms_production_batch_reprint';

    /** 打印申请默认流程编号 */
    const DEFAULT_PRINT_WORKFLOW_CODE = 'WF202611300001';

    /** 补打申请默认流程编号 */
    const DEFAULT_REPRINT_WORKFLOW_CODE = 'WF202611300002';

    /** 批记录申请打印/补打时默认的任务处理人角色（记录管理岗），实例创建时固化到 config.assignees */
    const DEFAULT_ISSUE_ROLE_ID = 1;

    /** 批记录申请打印/补打时默认的任务处理人角色名（角色缺失时按名称查找） */
    const DEFAULT_ISSUE_ROLE_NAME = '记录管理岗';

    /** 记录状态 */
    const STATUS_PENDING_REVIEW = 'pending_review'; // 待审核
    const STATUS_REVIEWING      = 'reviewing';      // 审核中
    const STATUS_PENDING_ISSUE  = 'pending_issue';  // 已审核待发放

    /** 打印授权状态 */
    const PRINT_IDLE         = 'idle';       // 可申请（含打印完成后的重置态）
    const PRINT_APPLYING     = 'applying';   // 打印申请审批中
    const PRINT_AUTHORIZED   = 'authorized'; // 审批通过，可打印

    /** 补打授权状态（与打印授权相互独立，互不消耗） */
    const REPRINT_IDLE         = 'idle';
    const REPRINT_APPLYING     = 'applying';
    const REPRINT_AUTHORIZED   = 'authorized';

    /** 打印授权状态中文 */
    public static $printStatusText = [
        self::PRINT_IDLE       => '待申请',
        self::PRINT_APPLYING   => '打印申请中',
        self::PRINT_AUTHORIZED => '可打印',
    ];

    /** 补打授权状态中文 */
    public static $reprintStatusText = [
        self::REPRINT_IDLE       => '待申请',
        self::REPRINT_APPLYING   => '补打申请中',
        self::REPRINT_AUTHORIZED => '可补打',
    ];

    /** 状态中文映射 */
    public static $statusText = [
        self::STATUS_PENDING_REVIEW => '待审核',
        self::STATUS_REVIEWING      => '审核中',
        self::STATUS_PENDING_ISSUE  => '已审核待发放',
    ];

    /** 任务状态中文 */
    public static $taskStatusText = [
        'pending'   => '待处理',
        'approved'  => '已通过',
        'rejected'  => '已退回',
        'cancelled' => '已取消',
    ];

    // ========================================================================
    // 流程启动
    // ========================================================================

    /**
     * 发起生产批记录的审批流程
     *
     * @param array  $record   记录数据（需含 id / record_no / batch_no / product_name）
     * @param int    $userId   发起人ID
     * @param string $userName 发起人姓名
     * @param string $flowCode 流程编号，默认 WF202611290001
     * @return array ['code'=>int,'msg'=>string,'data'=>array]
     */
    public static function start(array $record, $userId, $userName, $flowCode = self::DEFAULT_WORKFLOW_CODE)
    {
        return self::startFlow($record, $userId, $userName, $flowCode, self::BUSINESS_TYPE, 'review');
    }

    /**
     * 发起生产批记录的「打印申请」流程（WF202611300001）
     *
     * 与创建审核流程共用同一套引擎与实例表，仅 business_type 不同，
     * 因此两条链路的待办、进度、审计互不干扰。
     *
     * @param array  $record
     * @param int    $userId
     * @param string $userName
     * @return array
     */
    public static function startPrintApply(array $record, $userId, $userName)
    {
        $recordId = isset($record['id']) ? (int) $record['id'] : 0;
        if ($recordId <= 0) {
            return ['code' => 400, 'msg' => '参数错误：缺少记录ID'];
        }
        // 只有已审核待发放的记录才允许申请打印：未审核的数据本身不具备打印效力
        if (isset($record['status']) && $record['status'] !== self::STATUS_PENDING_ISSUE) {
            return ['code' => 400, 'msg' => '只有「已审核待发放」的记录才能申请打印'];
        }
        $printStatus = isset($record['print_status']) ? $record['print_status'] : self::PRINT_IDLE;
        if ($printStatus === self::PRINT_APPLYING) {
            return ['code' => 400, 'msg' => '该记录已有打印申请正在审批中，请等待审批完成'];
        }
        if ($printStatus === self::PRINT_AUTHORIZED) {
            return ['code' => 400, 'msg' => '该记录已获得打印授权，可直接打印'];
        }

        return self::startFlow(
            $record,
            $userId,
            $userName,
            self::DEFAULT_PRINT_WORKFLOW_CODE,
            self::BUSINESS_TYPE_PRINT,
            'print'
        );
    }

    /**
     * 发起生产批记录的「补打申请」流程（WF202611300002）
     *
     * 补打与整份打印是两条独立流程：
     *   - 授权状态分别存在 reprint_status / print_status，互不消耗
     *   - 补打必须指定页码与备注，便于追溯"为什么重打这几页"
     *
     * @param array  $record
     * @param int    $userId
     * @param string $userName
     * @param string $pages    页码表达式，如 "2,5,7-9"
     * @param string $remark   补打备注说明
     * @return array
     */
    public static function startReprintApply(array $record, $userId, $userName, $pages, $remark)
    {
        $recordId = isset($record['id']) ? (int) $record['id'] : 0;
        if ($recordId <= 0) {
            return ['code' => 400, 'msg' => '参数错误：缺少记录ID'];
        }
        if (isset($record['status']) && $record['status'] !== self::STATUS_PENDING_ISSUE) {
            return ['code' => 400, 'msg' => '只有「已审核待发放」的记录才能申请补打'];
        }

        // 页码与备注是补打申请的必要信息，缺失就无法界定重打范围与原因
        $pageText = trim((string) $pages);
        if ($pageText === '') {
            return ['code' => 400, 'msg' => '请填写需要补打的页码'];
        }
        $parsed = self::parsePageRange($pageText);
        if (empty($parsed)) {
            return ['code' => 400, 'msg' => '页码格式不正确，请填写如 2,5,7-9 的形式'];
        }
        if (mb_strlen(trim((string) $remark)) < 2) {
            return ['code' => 400, 'msg' => '请填写补打备注说明（不少于 2 个字）'];
        }

        $reprintStatus = isset($record['reprint_status']) ? $record['reprint_status'] : self::REPRINT_IDLE;
        if ($reprintStatus === self::REPRINT_APPLYING) {
            return ['code' => 400, 'msg' => '该记录已有补打申请正在审批中，请等待审批完成'];
        }
        if ($reprintStatus === self::REPRINT_AUTHORIZED) {
            return ['code' => 400, 'msg' => '该记录已获得补打授权，可直接补打'];
        }

        return self::startFlow(
            $record,
            $userId,
            $userName,
            self::DEFAULT_REPRINT_WORKFLOW_CODE,
            self::BUSINESS_TYPE_REPRINT,
            'reprint',
            [
                'reprint_pages'  => implode(',', $parsed),
                'reprint_remark' => trim((string) $remark),
            ]
        );
    }

    /**
     * 解析页码表达式为去重升序的页码数组
     *
     * 支持 "1,3,5" 与 "7-9" 混写；非法片段直接忽略，
     * 由调用方根据返回是否为空来判断输入是否有效。
     *
     * @param string $expr
     * @param int    $maxPage 上限，超出部分丢弃（防止 1-999999 这类输入）
     * @return array 形如 [1,3,7,8,9]
     */
    public static function parsePageRange($expr, $maxPage = 999)
    {
        $expr = (string) $expr;
        // 兼容中文逗号/顿号/空格分隔
        $expr = str_replace(['，', '、', '；', ';', ' '], ',', $expr);
        $parts = array_filter(explode(',', $expr), function ($v) {
            return trim($v) !== '';
        });

        $pages = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if (preg_match('/^(\d+)\s*-\s*(\d+)$/', $part, $m)) {
                $from = (int) $m[1];
                $to   = (int) $m[2];
                if ($from > $to) {
                    // 容忍 "9-7" 这种倒序写法
                    $tmp = $from; $from = $to; $to = $tmp;
                }
                if ($from < 1) { $from = 1; }
                if ($to > $maxPage) { $to = $maxPage; }
                for ($i = $from; $i <= $to; $i++) {
                    $pages[$i] = $i;
                }
            } elseif (preg_match('/^\d+$/', $part)) {
                $n = (int) $part;
                if ($n >= 1 && $n <= $maxPage) {
                    $pages[$n] = $n;
                }
            }
            // 其它非法片段直接忽略
        }

        $pages = array_values($pages);
        sort($pages);
        return $pages;
    }

    /**
     * 页码数组转可读表达式（连续区间折叠为 a-b）
     *
     * @param array $pages 已排序页码
     * @return string 如 "1,3,7-9"
     */
    public static function formatPageRange(array $pages)
    {
        $pages = array_values(array_unique(array_map('intval', $pages)));
        sort($pages);
        if (empty($pages)) {
            return '';
        }

        $out = [];
        $start = $pages[0];
        $prev  = $pages[0];
        for ($i = 1; $i < count($pages); $i++) {
            $cur = $pages[$i];
            if ($cur === $prev + 1) {
                $prev = $cur;
                continue;
            }
            $out[] = ($start === $prev) ? (string) $start : ($start . '-' . $prev);
            $start = $cur;
            $prev  = $cur;
        }
        $out[] = ($start === $prev) ? (string) $start : ($start . '-' . $prev);

        return implode(',', $out);
    }

    /**
     * 通用流程启动
     *
     * @param array  $record     业务数据
     * @param int    $userId
     * @param string $userName
     * @param string $flowCode   流程编号
     * @param string $businessType 业务类型
     * @param string $scene      review=创建审核 / print=打印申请
     * @return array
     */
    private static function startFlow(array $record, $userId, $userName, $flowCode, $businessType, $scene, array $extra = [])
    {
        $recordId = isset($record['id']) ? (int) $record['id'] : 0;
        if ($recordId <= 0) {
            return ['code' => 400, 'msg' => '参数错误：缺少记录ID'];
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
            ->where('workflow_id', $workflow['id'])
            ->where('is_current', 1)
            ->find();

        // 3. 解析流程路径（开始 → 审批节点… → 结束）
        $path = self::buildPath($workflow['id']);
        $approvalNodes = array_values(array_filter($path, function ($n) {
            return in_array($n['node_type'], ['approval', 'review'], true);
        }));
        if (empty($approvalNodes)) {
            return ['code' => 400, 'msg' => '审批流程中未配置审批节点'];
        }

        // 4. 校验首个节点必须有人可处理，否则提交后无人可批。
        //    打印/补打申请的审批人就是「记录发放的执行人」，这里统一落到记录管理岗，
        //    避免流程模板未配置人员时申请一提交就卡死。
        $isApplyFlow = ($scene === 'print' || $scene === 'reprint');
        if ($isApplyFlow) {
            $approvalNodes[0] = self::withIssueRoleAssignee($approvalNodes[0]);
        }
        $firstAssignees = self::nodeAssigneeIds($approvalNodes[0]);
        if (empty($firstAssignees)) {
            return ['code' => 400,
                'msg' => '流程首节点「' . $approvalNodes[0]['node_name'] . '」未配置审批人员，请先在流程管理中完善'];
        }

        $now  = date('Y-m-d H:i:s');
        $code = 'IN' . date('YmdHis') . str_pad((string) mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);
        $isPrint   = ($scene === 'print');
        $isReprint = ($scene === 'reprint');

        // 实例标题加前缀，审批人在待办里能一眼分辨是什么事
        $titlePrefix = $isPrint ? '【打印申请】' : ($isReprint ? '【补打申请】' : '');

        Db::startTrans();
        try {
            // 5. 创建流程实例
            $instanceId = Db::name('workflow_instance')->insertGetId([
                'instance_code'  => $code,
                'workflow_id'    => (int) $workflow['id'],
                'version_id'     => $version ? (int) $version['id'] : 0,
                'business_type'  => $businessType,
                'business_id'    => $recordId,
                'business_title' => $titlePrefix . self::businessTitle($record),
                'initiator_id'   => (int) $userId,
                'initiator_name' => (string) $userName,
                'status'         => 'running',
                'current_node_id' => (int) $approvalNodes[0]['id'],
                'start_time'     => $now,
                'create_time'    => $now,
                'update_time'    => $now,
            ]);

            // 6. 仅为第一个审批节点生成待办
            self::createTasks($instanceId, $approvalNodes[0], $now);

            // 7. 写启动日志
            $remarkPrefix = $isPrint ? '生产批记录申请打印：'
                : ($isReprint ? '生产批记录申请补打（第 ' . (isset($extra['reprint_pages']) ? $extra['reprint_pages'] : '') . ' 页）：'
                    : '生产批记录提交审核：');
            Db::name('workflow_log')->insert([
                'instance_id'   => $instanceId,
                'node_name'     => $approvalNodes[0]['node_name'],
                'action'        => 'start',
                'operator_id'   => (int) $userId,
                'operator_name' => (string) $userName,
                'remark'        => $remarkPrefix
                    . (isset($record['record_no']) ? $record['record_no'] : ''),
                'create_time'   => $now,
            ]);

            // 8. 回写业务数据
            if ($isPrint) {
                // 打印申请不动主状态 status，只改打印授权 print_status
                Db::name('dms_production_batch_record')->where('id', $recordId)->update([
                    'print_status'               => self::PRINT_APPLYING,
                    'print_apply_user_id'        => (int) $userId,
                    'print_apply_user_name'      => (string) $userName,
                    'print_apply_time'           => $now,
                    'print_workflow_instance_id' => $instanceId,
                    'update_time'                => $now,
                ]);
            } elseif ($isReprint) {
                // 补打申请同样只改自己的 reprint_status，与打印授权互不干扰
                Db::name('dms_production_batch_record')->where('id', $recordId)->update([
                    'reprint_status'               => self::REPRINT_APPLYING,
                    'reprint_pages'                => isset($extra['reprint_pages']) ? $extra['reprint_pages'] : '',
                    'reprint_remark'               => isset($extra['reprint_remark']) ? $extra['reprint_remark'] : '',
                    'reprint_apply_user_id'        => (int) $userId,
                    'reprint_apply_user_name'      => (string) $userName,
                    'reprint_apply_time'           => $now,
                    'reprint_workflow_instance_id' => $instanceId,
                    'update_time'                  => $now,
                ]);
            } else {
                Db::name('dms_production_batch_record')->where('id', $recordId)->update([
                    'status'               => self::STATUS_REVIEWING,
                    'workflow_id'          => (int) $workflow['id'],
                    'workflow_instance_id' => $instanceId,
                    'submit_time'          => $now,
                    'update_time'          => $now,
                ]);
            }

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[ProductionBatchFlow startFlow] ' . $e->getMessage());
            $failPrefix = $isPrint ? '发起打印申请失败：' : ($isReprint ? '发起补打申请失败：' : '发起审批失败：');
            return ['code' => 500, 'msg' => $failPrefix . $e->getMessage()];
        }

        $okMsg = $isPrint ? '已提交打印申请，等待审批'
            : ($isReprint ? '已提交补打申请，等待审批' : '已提交审核');

        return [
            'code' => 200,
            'msg'  => $okMsg,
            'data' => [
                'instance_id'   => $instanceId,
                'instance_code' => $code,
                'first_node'    => $approvalNodes[0]['node_name'],
            ],
        ];
    }

    // ========================================================================
    // 审批处理
    // ========================================================================

    /**
     * 审批通过（当前节点全部任务完成后自动流转到下一节点）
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
        if (!$instance || !in_array($instance['business_type'], self::businessTypes(), true)) {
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
     * 审批退回（回到开始节点 → 记录回到「待审核」，发起人可修改后重新提交）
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
        if (!$instance || !in_array($instance['business_type'], self::businessTypes(), true)) {
            return ['code' => 404, 'msg' => '流程实例不存在'];
        }
        $node = Db::name('workflow_node')->where('id', (int) $task['node_id'])->find();

        $now      = date('Y-m-d H:i:s');
        $recordId = (int) $instance['business_id'];
        $isPrint   = ($instance['business_type'] === self::BUSINESS_TYPE_PRINT);
        $isReprint = ($instance['business_type'] === self::BUSINESS_TYPE_REPRINT);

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

            // 实例结束（本次审批作废，重新提交时会新建实例，历史留痕）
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
                'remark'        => ($isPrint ? '打印申请退回：' : ($isReprint ? '补打申请退回：' : '退回开始节点：')) . $opinion,
                'create_time'   => $now,
            ]);

            if ($isPrint) {
                // 打印申请被退回：仅清除打印授权状态，主业务状态保持不变
                Db::name('dms_production_batch_record')->where('id', $recordId)->update([
                    'print_status' => self::PRINT_IDLE,
                    'update_time'  => $now,
                ]);
            } elseif ($isReprint) {
                // 补打申请被退回：清补打授权，页码/备注保留便于重新提交时参考
                Db::name('dms_production_batch_record')->where('id', $recordId)->update([
                    'reprint_status' => self::REPRINT_IDLE,
                    'update_time'    => $now,
                ]);
            } else {
                // 创建审核被退回：记录回到「待审核」
                Db::name('dms_production_batch_record')->where('id', $recordId)->update([
                    'status'      => self::STATUS_PENDING_REVIEW,
                    'update_time' => $now,
                ]);
            }

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[ProductionBatchFlow reject] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '退回失败：' . $e->getMessage()];
        }

        if ($isPrint) {
            return ['code' => 200, 'msg' => '打印申请已退回，可重新发起申请'];
        }
        if ($isReprint) {
            return ['code' => 200, 'msg' => '补打申请已退回，可重新发起申请'];
        }
        return ['code' => 200, 'msg' => '已退回，记录状态变更为待审核'];
    }

    /**
     * 流转到下一审批节点；无下一节点则整条流程完成
     *
     * @param int $instanceId
     * @param int $currentNodeId
     * @param int $userId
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

        // 向后找下一个有处理人的节点（无人节点的跳过，避免流程卡死）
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
                \think\Log::error('[ProductionBatchFlow advance] ' . $e->getMessage());
                return ['code' => 500, 'msg' => '流程流转失败：' . $e->getMessage()];
            }

            return ['code' => 200, 'msg' => '审批通过，已流转至「' . $next['node_name'] . '」'];
        }

        // 所有节点通过 → 完成
        return self::complete($instanceId, $userId, $userName);
    }

    /**
     * 完成流程：实例置 completed，记录置「已审核待发放」
     *
     * @param int $instanceId
     * @param int $userId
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
        $isPrint   = ($instance['business_type'] === self::BUSINESS_TYPE_PRINT);
        $isReprint = ($instance['business_type'] === self::BUSINESS_TYPE_REPRINT);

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
                'remark'        => $isPrint
                    ? '打印申请审批全部完成，已获得打印授权'
                    : ($isReprint
                        ? '补打申请审批全部完成，已获得补打授权'
                        : '审批流程全部完成，记录状态变更为已审核待发放'),
                'create_time'   => $now,
            ]);

            if ($isPrint) {
                // 打印申请通过：授予打印资格，主业务状态保持不变
                Db::name('dms_production_batch_record')->where('id', $recordId)->update([
                    'print_status' => self::PRINT_AUTHORIZED,
                    'update_time'  => $now,
                ]);
            } elseif ($isReprint) {
                // 补打申请通过：授予补打资格，页码沿用申请时填写的值
                Db::name('dms_production_batch_record')->where('id', $recordId)->update([
                    'reprint_status' => self::REPRINT_AUTHORIZED,
                    'update_time'    => $now,
                ]);
            } else {
                Db::name('dms_production_batch_record')->where('id', $recordId)->update([
                    'status'      => self::STATUS_PENDING_ISSUE,
                    'audit_time'  => $now,
                    'update_time' => $now,
                ]);
            }

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[ProductionBatchFlow complete] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '流程完成处理失败：' . $e->getMessage()];
        }

        if ($isPrint) {
            return ['code' => 200, 'msg' => '打印申请已通过，现在可以打印'];
        }
        if ($isReprint) {
            return ['code' => 200, 'msg' => '补打申请已通过，现在可以补打'];
        }
        return ['code' => 200, 'msg' => '审批流程全部完成，记录状态已变更为已审核待发放'];
    }

    // ========================================================================
    // 查询
    // ========================================================================

    /**
     * 本服务管理的全部业务类型（创建审核 + 打印申请 + 补打申请）
     *
     * @return array
     */
    private static function businessTypes()
    {
        return [self::BUSINESS_TYPE, self::BUSINESS_TYPE_PRINT, self::BUSINESS_TYPE_REPRINT];
    }

    /**
     * 取当前用户在某记录上的待办任务
     *
     * @param int    $recordId
     * @param int    $userId
     * @param string $businessType 默认取创建审核；打印申请传 BUSINESS_TYPE_PRINT
     * @return array|null
     */
    public static function myPendingTask($recordId, $userId, $businessType = self::BUSINESS_TYPE)
    {
        $instance = self::runningInstance($recordId, $businessType);
        if (!$instance) {
            return null;
        }
        $task = Db::name('workflow_task')
            ->where('instance_id', (int) $instance['id'])
            ->where('assignee_id', (int) $userId)
            ->where('status', 'pending')
            ->order('id asc')
            ->find();
        return $task ?: null;
    }

    /**
     * 取记录当前运行中的流程实例
     *
     * @param int    $recordId
     * @param string $businessType
     * @return array|null
     */
    public static function runningInstance($recordId, $businessType = self::BUSINESS_TYPE)
    {
        return Db::name('workflow_instance')
            ->where('business_type', $businessType)
            ->where('business_id', (int) $recordId)
            ->whereIn('status', ['pending', 'running'])
            ->order('id desc')
            ->find() ?: null;
    }

    /**
     * 取记录最近的流程实例（含已完成/已退回，用于展示历史进度）
     *
     * @param int    $recordId
     * @param string $businessType
     * @return array|null
     */
    public static function latestInstance($recordId, $businessType = self::BUSINESS_TYPE)
    {
        return Db::name('workflow_instance')
            ->where('business_type', $businessType)
            ->where('business_id', (int) $recordId)
            ->order('id desc')
            ->find() ?: null;
    }

    /**
     * 审批进度（节点时间线）
     *
     * 展示口径：以流程定义的完整审批节点为主线，未到达的节点显示「待审批」，
     * 这样即便流程已退回，发起人也能看到整条流程还剩几步。
     *
     * @param int    $recordId
     * @param string $businessType
     * @return array
     */
    public static function progress($recordId, $businessType = self::BUSINESS_TYPE)
    {
        $instance = self::latestInstance($recordId, $businessType);
        if (!$instance) {
            return ['instance' => null, 'nodes' => [], 'logs' => []];
        }

        $path = self::buildPath((int) $instance['workflow_id']);
        $approvalNodes = array_values(array_filter($path, function ($n) {
            return in_array($n['node_type'], ['approval', 'review'], true);
        }));

        $tasks = Db::name('workflow_task')
            ->where('instance_id', (int) $instance['id'])
            ->order('id asc')
            ->select();

        $taskByNode = [];
        foreach ($tasks as $t) {
            $taskByNode[(int) $t['node_id']][] = $t;
        }

        $nodes = [];
        foreach ($approvalNodes as $n) {
            $nodeTasks = isset($taskByNode[(int) $n['id']]) ? $taskByNode[(int) $n['id']] : [];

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
                    $status = ((int) $instance['current_node_id'] === (int) $n['id']) ? 'processing' : 'waiting';
                }
            }

            $taskList = [];
            foreach ($nodeTasks as $t) {
                $taskList[] = [
                    'id'            => (int) $t['id'],
                    'assignee_id'   => (int) $t['assignee_id'],
                    'assignee_name' => $t['assignee_name'] ?: '—',
                    'status'        => $t['status'],
                    'status_text'   => isset(self::$taskStatusText[$t['status']])
                        ? self::$taskStatusText[$t['status']] : $t['status'],
                    'opinion'       => $t['opinion'] ?: '',
                    'end_time'      => $t['end_time'] ?: '',
                ];
            }

            $nodes[] = [
                'node_id'     => (int) $n['id'],
                'node_name'   => $n['node_name'],
                'node_key'    => $n['node_key'],
                'status'      => $status,
                'tasks'       => $taskList,
            ];
        }

        $logs = Db::name('workflow_log')
            ->where('instance_id', (int) $instance['id'])
            ->order('id asc')
            ->select();

        return [
            'instance' => [
                'id'             => (int) $instance['id'],
                'instance_code'  => $instance['instance_code'],
                'status'         => $instance['status'],
                'initiator_name' => $instance['initiator_name'],
                'start_time'     => $instance['start_time'],
                'end_time'       => $instance['end_time'],
            ],
            'nodes' => $nodes,
            'logs'  => $logs,
        ];
    }

    // ========================================================================
    // 内部辅助
    // ========================================================================

    /**
     * 按流程编号取流程定义
     *
     * 供受控打印（DocPrintFlowService）复用同一套流程引擎，避免重复 SQL。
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
     * 取节点当前的处理人ID列表（公开包装，供受控打印判断「谁能审批」）
     *
     * @param array $node els_workflow_node 行
     * @return array
     */
    public static function assigneeIdsOf(array $node)
    {
        return self::nodeAssigneeIds($node);
    }

    /**
     * 取某流程首个人工审批节点的处理人列表
     *
     * 受控打印列表用它判断当前用户是否为「待打印任务的处理人」：
     * 审批人是流程发起即固化的，后续改了流程模板也不影响已发起的实例，
     * 所以这里读的是定义本身，属于「新建实例时会分配给谁」的口径。
     *
     * @param string $flowCode
     * @return array 用户ID列表
     */
    public static function firstNodeAssigneeIds($flowCode)
    {
        $workflow = self::findWorkflow($flowCode);
        if (!$workflow) {
            return [];
        }
        $path = self::buildPath((int) $workflow['id']);
        foreach ($path as $n) {
            if (in_array($n['node_type'], ['approval', 'review'], true)) {
                return self::nodeAssigneeIds($n);
            }
        }
        return [];
    }

    /**
     * 构建从开始节点出发的流程路径（深度优先，逐条连线推进）
     *
     * 与 bas 引擎的 BFS 相比，此处取「首条可达支路」即可满足线性审批链；
     * 遇到条件分支时按连线 sort_order 优先，保证结果稳定可预期。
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
                \think\Log::error('[ProductionBatchFlow nodeAssigneeIds] 角色展开失败: ' . $e->getMessage());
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
     * 流程实例标题（用于列表/通知展示）
     *
     * @param array $record
     * @return string
     */
    private static function businessTitle(array $record)
    {
        $no    = isset($record['record_no']) ? $record['record_no'] : '';
        $batch = isset($record['batch_no']) ? $record['batch_no'] : '';
        $name  = isset($record['product_name']) ? $record['product_name'] : '';
        $parts = array_filter([$no, $batch, $name]);
        return $parts ? implode(' / ', $parts) : ('生产批记录#' . (isset($record['id']) ? $record['id'] : ''));
    }
}
