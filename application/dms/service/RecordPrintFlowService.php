<?php
namespace app\dms\service;

use think\Db;

/**
 * 记录管理 · 打印 / 补打申请审批流服务
 *
 * 需求对应（记录打印 005 + 记录补打 006）：
 *   打印：
 *     2. 申请打印 → 发起打印申请流程，流程编号 WF202612030001
 *     3. 审批通过后，「申请打印」按钮变成「打印」
 *     5.1 打印完成后按钮重置为「申请打印」
 *     5.2 每次打印完成，再次打印需要重新申请
 *     5.3 每次打印完成生成一条打印记录（打印时间 / 申请人 / 打印人）
 *   补打：
 *     1. 记录状态为「已审核待发放」时，操作列出现「补打申请」
 *     2. 补打申请需填写补打页码与备注说明
 *     3. 提交后发起补打申请流程，流程编号 WF202612030002
 *     4. 审批通过，「补打申请」按钮变成「补打」
 *     5. 补打完成生成打印记录，并重置为「补打申请」；再次补打需重新申请
 *
 * 与生产批记录的关系：
 *   状态机、审批引擎、授权消耗口径完全照搬 ProductionBatchFlowService，
 *   只有「业务类型」和「流程编号」不同，因此三条链路互不干扰：
 *     · business_type = dms_record_print / dms_record_reprint
 *       （批记录是 dms_production_batch_print / dms_production_batch_reprint）
 *     · workflow_code  = WF202612030001 / WF202612030002
 *       （批记录是 WF202611300001 / WF202611300002）
 *
 * 打印与补打的授权相互独立、互不消耗：
 *   打完整份后仍可能因某页污损需要补打，反之补打也不影响整份打印的申请。
 *
 * 状态机（两套完全对称，便于使用者只记一套）：
 *   idle（待申请） --申请--> applying（申请中） --全部通过--> authorized（可执行）
 *   authorized --执行完成--> idle            （需求 5.1 / 5.2：做完即重置，需重新申请）
 *   applying   --退回-->      idle            （申请被退回，可重新发起）
 *
 * Class RecordPrintFlowService
 * @package app\dms\service
 */
class RecordPrintFlowService
{
    /** 打印申请流程编号（需求指定） */
    const DEFAULT_PRINT_WORKFLOW_CODE = 'WF202612030001';

    /** 补打申请流程编号（需求指定） */
    const DEFAULT_REPRINT_WORKFLOW_CODE = 'WF202612030002';

    /** 流程业务类型（与批记录的 dms_production_batch_* 区分） */
    const BUSINESS_TYPE_PRINT   = 'dms_record_print';
    const BUSINESS_TYPE_REPRINT = 'dms_record_reprint';

    /** 打印授权状态 */
    const PRINT_IDLE       = 'idle';       // 待申请（含打印完成后的重置态）
    const PRINT_APPLYING   = 'applying';   // 打印申请审批中
    const PRINT_AUTHORIZED = 'authorized'; // 审批通过，可打印

    /** 补打授权状态（与打印授权相互独立，互不消耗） */
    const REPRINT_IDLE       = 'idle';
    const REPRINT_APPLYING   = 'applying';
    const REPRINT_AUTHORIZED = 'authorized';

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

    /**
     * 打印授权状态文案
     *
     * @param string $status
     * @return string
     */
    public static function printStatusText($status)
    {
        $map = self::$printStatusText;
        return isset($map[$status]) ? $map[$status] : self::PRINT_IDLE;
    }

    /**
     * 补打授权状态文案
     *
     * @param string $status
     * @return string
     */
    public static function reprintStatusText($status)
    {
        $map = self::$reprintStatusText;
        return isset($map[$status]) ? $map[$status] : self::REPRINT_IDLE;
    }

    /**
     * 本服务涉及的全部流程业务类型
     *
     * @return array
     */
    public static function businessTypes()
    {
        return [self::BUSINESS_TYPE_PRINT, self::BUSINESS_TYPE_REPRINT];
    }

    // ========================================================================
    // 申请
    // ========================================================================

    /**
     * 发起记录打印申请（WF202612030001）
     *
     * 前置条件：
     *   · 记录必须是「已审核待发放」——审核未通过的记录不具备打印效力
     *   · 当前不处于申请中 / 已授权（避免重复申请或重复授权）
     *
     * 记录页页数（$recordPages）是申请人填写的「除封面页与签批页之外的记录页数量」，
     * 例如填 10 表示打印时封面 1 页 + 记录页 10 页 + 签批 1 页。该值随申请一起落库，
     * 审批通过后打印页据此输出，避免「申请多少页」与「实际打印多少页」对不上。
     *
     * @param array  $record      记录行（需含 id / record_no / record_name / status / print_status）
     * @param int    $userId      发起人ID
     * @param string $userName    发起人姓名
     * @param int    $recordPages 记录页页数（不含封面与签批）
     * @return array ['code'=>int,'msg'=>string,'data'=>array]
     */
    public static function startPrintApply(array $record, $userId, $userName, $recordPages = 0)
    {
        $recordId = isset($record['id']) ? (int) $record['id'] : 0;
        if ($recordId <= 0) {
            return ['code' => 400, 'msg' => '参数错误：缺少记录ID'];
        }

        if ($record['status'] !== RecordFlowService::STATUS_PENDING_ISSUE) {
            return ['code' => 400, 'msg' => '只有「已审核待发放」的记录才能申请打印'];
        }

        // 页数必填：缺省不能靠「默认 1 页」蒙混过去，否则打印出来的份数不是申请人要的
        $pages = (int) $recordPages;
        if ($pages < 1) {
            return ['code' => 400, 'msg' => '请填写需要打印的记录页页数（不含封面页与签批页）'];
        }
        if ($pages > RecordDocSplitService::MAX_RECORD_PAGES) {
            return ['code' => 400, 'msg' => '记录页页数不能超过 '
                . RecordDocSplitService::MAX_RECORD_PAGES . ' 页'];
        }

        $printStatus = isset($record['print_status']) && $record['print_status'] !== ''
            ? $record['print_status'] : self::PRINT_IDLE;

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
            'print',
            ['record_pages' => $pages]
        );
    }

    /**
     * 发起记录补打申请（WF202612030002）
     *
     * 需求 2 / 3：补打必须指定页码与备注说明——
     *   页码决定重打哪几页（补打件保留原文档页码，不能从 1 重新编号），
     *   备注解释为什么重打（GMP 追溯要求）。
     *
     * @param array  $record   记录行
     * @param int    $userId   发起人ID
     * @param string $userName 发起人姓名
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

        // 需求 1：只有「已审核待发放」的记录才出现补打入口，服务端同样守住这条线
        if ($record['status'] !== RecordFlowService::STATUS_PENDING_ISSUE) {
            return ['code' => 400, 'msg' => '只有「已审核待发放」的记录才能申请补打'];
        }

        $pageText = trim((string) $pages);
        if ($pageText === '') {
            return ['code' => 400, 'msg' => '请填写需要补打的页码'];
        }
        $parsed = ProductionBatchFlowService::parsePageRange(
            $pageText,
            RecordDocSplitService::MAX_RECORD_PAGES
        );
        if (empty($parsed)) {
            return ['code' => 400, 'msg' => '页码格式不正确，请填写如 2,5,7-9 的形式'];
        }

        $remark = trim((string) $remark);
        if (mb_strlen($remark, 'UTF-8') < 2) {
            return ['code' => 400, 'msg' => '请填写补打备注说明（不少于 2 个字）'];
        }
        if (mb_strlen($remark, 'UTF-8') > 500) {
            return ['code' => 400, 'msg' => '补打备注不能超过 500 个字符'];
        }

        $reprintStatus = isset($record['reprint_status']) && $record['reprint_status'] !== ''
            ? $record['reprint_status'] : self::REPRINT_IDLE;

        if ($reprintStatus === self::REPRINT_APPLYING) {
            return ['code' => 400, 'msg' => '该记录已有补打申请正在审批中，请等待审批完成'];
        }
        if ($reprintStatus === self::REPRINT_AUTHORIZED) {
            return ['code' => 400, 'msg' => '该记录已获得补打授权，可直接补打'];
        }

        // 页码超出已打印的总页数时直接拦下：否则补打页会输出空白，
        // 而使用者以为补打成功。总页数 = 记录页 + 封面(1) + 签批(1)。
        $totalPages = self::totalPagesOf($record);
        $overflow = array_values(array_filter($parsed, function ($p) use ($totalPages) {
            return (int) $p > $totalPages;
        }));
        if (!empty($overflow)) {
            return ['code' => 400,
                'msg' => '补打页码 ' . implode(',', $overflow) . ' 超出该记录的总页数（共 '
                    . $totalPages . ' 页）'];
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
                'reprint_remark' => $remark,
            ]
        );
    }

    /**
     * 记录的总页数 = 记录页 N + 封面(有则 1) + 签批(有则 1)
     *
     * 补打页码校验要用到它，避免申请人填了根本不存在页码。
     * 取不到正文时按「记录页 + 2」的最保守口径估算。
     *
     * @param array $record
     * @return int
     */
    public static function totalPagesOf(array $record)
    {
        $recordPages = RecordDocSplitService::normalizePages(
            isset($record['print_record_pages']) ? $record['print_record_pages'] : 0
        );

        return $recordPages + 2;
    }

    /**
     * 通用流程启动（打印 / 补打共用）
     *
     * @param array  $record       业务数据
     * @param int    $userId
     * @param string $userName
     * @param string $flowCode     流程编号
     * @param string $businessType 业务类型
     * @param string $scene        print=打印申请 / reprint=补打申请
     * @param array  $extra        record_pages / reprint_pages / reprint_remark
     * @return array
     */
    private static function startFlow(
        array $record,
        $userId,
        $userName,
        $flowCode,
        $businessType,
        $scene,
        array $extra = []
    ) {
        $recordId = (int) $record['id'];
        $isReprint = ($scene === 'reprint');

        // 1. 定位流程定义（必须已发布）
        $workflow = self::findWorkflow($flowCode);
        if (!$workflow) {
            return ['code' => 404, 'msg' => '审批流程 ' . $flowCode . ' 不存在，请联系管理员'];
        }
        if ((int) $workflow['status'] !== 1) {
            return ['code' => 400, 'msg' => '审批流程「' . $workflow['workflow_name'] . '」未发布或已停用'];
        }

        $version = Db::name('workflow_version')
            ->where('workflow_id', (int) $workflow['id'])
            ->where('is_current', 1)
            ->find();

        // 2. 解析审批节点
        $path = RecordFlowService::buildPath((int) $workflow['id']);
        $approvalNodes = array_values(array_filter($path, function ($n) {
            return in_array($n['node_type'], ['approval', 'review'], true);
        }));
        if (empty($approvalNodes)) {
            return ['code' => 400, 'msg' => '审批流程中未配置审批节点'];
        }

        $firstAssignees = self::nodeAssigneeIds($approvalNodes[0]);
        if (empty($firstAssignees)) {
            return ['code' => 400,
                'msg' => '流程首节点「' . $approvalNodes[0]['node_name'] . '」未配置审批人员，请先在流程管理中完善'];
        }

        $now  = date('Y-m-d H:i:s');
        $code = 'IN' . date('YmdHis') . str_pad((string) mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);

        Db::startTrans();
        try {
            // 3. 创建流程实例
            $instanceId = Db::name('workflow_instance')->insertGetId([
                'instance_code'   => $code,
                'workflow_id'     => (int) $workflow['id'],
                'version_id'      => $version ? (int) $version['id'] : 0,
                'business_type'   => $businessType,
                'business_id'     => $recordId,
                'business_title'  => ($isReprint ? '【记录补打申请】' : '【记录打印申请】')
                    . self::businessTitle($record),
                'initiator_id'    => (int) $userId,
                'initiator_name'  => (string) $userName,
                'status'          => 'running',
                'current_node_id' => (int) $approvalNodes[0]['id'],
                'start_time'      => $now,
                'create_time'     => $now,
                'update_time'     => $now,
            ]);

            // 4. 仅为第一个审批节点生成待办
            self::createTasks($instanceId, $approvalNodes[0], $now);

            // 5. 写启动日志
            $logRemark = $isReprint
                ? ('记录申请补打（第 ' . (isset($extra['reprint_pages']) ? $extra['reprint_pages'] : '')
                    . ' 页）：' . (isset($record['record_no']) ? $record['record_no'] : '')
                    . '；原因：' . (isset($extra['reprint_remark']) ? $extra['reprint_remark'] : ''))
                : ('记录申请打印：' . (isset($record['record_no']) ? $record['record_no'] : '')
                    . '（记录页 ' . (isset($extra['record_pages']) ? (int) $extra['record_pages'] : 0)
                    . ' 页，另含封面 1 页、签批 1 页）');

            Db::name('workflow_log')->insert([
                'instance_id'   => $instanceId,
                'node_name'     => $approvalNodes[0]['node_name'],
                'action'        => 'start',
                'operator_id'   => (int) $userId,
                'operator_name' => (string) $userName,
                'remark'        => $logRemark,
                'create_time'   => $now,
            ]);

            // 6. 回写业务数据：不动主状态 status，只改对应的授权状态
            if ($isReprint) {
                Db::name(RecordService::TABLE)->where('id', $recordId)->update([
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
                Db::name(RecordService::TABLE)->where('id', $recordId)->update([
                    'print_status'               => self::PRINT_APPLYING,
                    'print_record_pages'         => isset($extra['record_pages']) ? (int) $extra['record_pages'] : 0,
                    'print_apply_user_id'        => (int) $userId,
                    'print_apply_user_name'      => (string) $userName,
                    'print_apply_time'           => $now,
                    'print_workflow_instance_id' => $instanceId,
                    'update_time'                => $now,
                ]);
            }

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[RecordPrintFlow startFlow] ' . $e->getMessage());
            return ['code' => 500, 'msg' => ($isReprint ? '发起补打申请失败：' : '发起打印申请失败：')
                . $e->getMessage()];
        }

        return [
            'code' => 200,
            'msg'  => $isReprint ? '已提交补打申请，等待审批' : '已提交打印申请，等待审批',
            'data' => [
                'instance_id'   => $instanceId,
                'instance_code' => $code,
                'first_node'    => $approvalNodes[0]['node_name'],
                'record_pages'  => $isReprint ? 0 : (isset($extra['record_pages']) ? (int) $extra['record_pages'] : 0),
                'reprint_pages' => $isReprint ? (isset($extra['reprint_pages']) ? $extra['reprint_pages'] : '') : '',
            ],
        ];
    }

    // ========================================================================
    // 审批处理
    // ========================================================================

    /**
     * 审批通过（打印申请与补打申请共用）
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
     * 审批退回（授权回到待申请，可重新发起）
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

        $now       = date('Y-m-d H:i:s');
        $recordId  = (int) $instance['business_id'];
        $isReprint = ($instance['business_type'] === self::BUSINESS_TYPE_REPRINT);

        Db::startTrans();
        try {
            Db::name('workflow_task')->where('id', (int) $taskId)->update([
                'status'   => 'rejected',
                'opinion'  => $opinion,
                'end_time' => $now,
            ]);

            // 同实例其余待办一并取消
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
                'remark'        => ($isReprint ? '补打申请退回：' : '打印申请退回：') . $opinion,
                'create_time'   => $now,
            ]);

            // 授权回到待申请，记录本身的状态不受影响；
            // 页码/备注保留，便于申请人修正后重新提交
            if ($isReprint) {
                Db::name(RecordService::TABLE)->where('id', $recordId)->update([
                    'reprint_status'   => self::REPRINT_IDLE,
                    'reprint_returned' => 1,
                    'update_time'      => $now,
                ]);
            } else {
                Db::name(RecordService::TABLE)->where('id', $recordId)->update([
                    'print_status'   => self::PRINT_IDLE,
                    'print_returned' => 1,
                    'update_time'    => $now,
                ]);
            }

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[RecordPrintFlow reject] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '退回失败：' . $e->getMessage()];
        }

        return ['code' => 200,
            'msg' => $isReprint ? '补打申请已退回，可重新发起申请' : '打印申请已退回，可重新发起申请'];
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

        $path = RecordFlowService::buildPath((int) $instance['workflow_id']);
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
                \think\Log::error('[RecordPrintFlow advance] ' . $e->getMessage());
                return ['code' => 500, 'msg' => '流程流转失败：' . $e->getMessage()];
            }

            return ['code' => 200, 'msg' => '审批通过，已流转至「' . $next['node_name'] . '」'];
        }

        // 所有节点通过 → 完成
        return self::complete($instanceId, $userId, $userName);
    }

    /**
     * 完成流程：授予打印 / 补打授权
     *
     * 需求 3（补打）：审批通过后「补打申请」按钮变成「补打」。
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

        $now       = date('Y-m-d H:i:s');
        $recordId  = (int) $instance['business_id'];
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
                'remark'        => $isReprint
                    ? '补打申请审批全部完成，已获得补打授权'
                    : '打印申请审批全部完成，已获得打印授权',
                'create_time'   => $now,
            ]);

            if ($isReprint) {
                Db::name(RecordService::TABLE)->where('id', $recordId)->update([
                    'reprint_status' => self::REPRINT_AUTHORIZED,
                    'update_time'    => $now,
                ]);
            } else {
                Db::name(RecordService::TABLE)->where('id', $recordId)->update([
                    'print_status' => self::PRINT_AUTHORIZED,
                    'update_time'  => $now,
                ]);
            }

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[RecordPrintFlow complete] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '流程完成处理失败：' . $e->getMessage()];
        }

        return ['code' => 200,
            'msg' => $isReprint ? '补打申请已通过，现在可以补打' : '打印申请已通过，现在可以打印'];
    }

    // ========================================================================
    // 打印 / 补打完成
    // ========================================================================

    /**
     * 完成打印：生成打印记录 + 重置打印授权
     *
     * 需求 5 / 5.1 / 5.2 / 5.3：
     *   · 每打印一次生成一条打印记录（打印时间 / 申请人 / 打印人）
     *   · 打印完成后授权立刻回到 idle，按钮变回「申请打印」，下次打印必须重新申请
     *
     * 并发安全：消耗授权用「带条件更新 + 检查影响行数」，
     * 两个窗口同时点打印时只有一个能成功，避免重复生成打印记录。
     *
     * @param int    $recordId   记录ID
     * @param int    $pageCount  本次实际输出页数
     * @param int    $userId     实际执行打印的用户ID
     * @param string $userName   实际执行打印的用户姓名
     * @return array
     */
    public static function finishPrint($recordId, $pageCount, $userId, $userName)
    {
        $recordId = (int) $recordId;
        $record   = RecordService::getById($recordId);
        if (!$record) {
            return ['code' => 404, 'msg' => '记录不存在或已删除'];
        }

        if ($record['print_status'] !== self::PRINT_AUTHORIZED) {
            return ['code' => 400, 'msg' => '当前不具备打印授权，可能已完成打印，请刷新后查看'];
        }

        $now       = date('Y-m-d H:i:s');
        $pageCount = ((int) $pageCount > 0) ? (int) $pageCount : 1;
        // 主条码取第 1 页，与页脚条码同构，扫描后可定位到该记录的档案
        $barcode   = BarcodeService::recordPageBarcodeText($record['id'], 1);

        Db::startTrans();
        try {
            // 条件更新消耗授权：影响行数为 0 说明已被其它窗口消耗
            $affected = Db::name(RecordService::TABLE)
                ->where('id', $recordId)
                ->where('print_status', self::PRINT_AUTHORIZED)
                ->update([
                    'print_status' => self::PRINT_IDLE,
                    'print_total'  => Db::raw('print_total + 1'),
                    'update_time'  => $now,
                ]);
            if ((int) $affected <= 0) {
                Db::rollback();
                return ['code' => 400, 'msg' => '打印授权已被消耗，请刷新后查看'];
            }

            Db::name('dms_record_print_log')->insert([
                'record_id'    => $recordId,
                'record_no'    => $record['record_no'],
                'record_name'  => $record['record_name'],
                'print_type'   => 'print',
                'barcode'      => $barcode,
                'page_count'   => $pageCount,
                // 本次申请时填写的记录页页数，便于日志里核对「申请 10 页、实际打 12 页」
                'record_pages' => (int) ($record['print_record_pages'] ?: 0),
                'page_range'   => '',
                'remark'       => '',
                'print_time'   => $now,
                // 申请人是发起打印申请的人，打印人是实际执行打印的人，
                // 二者可能不同，必须分开留痕（需求 5.3）
                'apply_user_id'   => (int) ($record['print_apply_user_id'] ?: 0),
                'apply_user_name' => (string) ($record['print_apply_user_name'] ?: ''),
                'print_user_id'   => (int) $userId,
                'print_user_name' => (string) $userName,
                'print_workflow_instance_id' => (int) ($record['print_workflow_instance_id'] ?: 0),
                'create_time'  => $now,
            ]);

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[RecordPrintFlow finishPrint] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '打印记录写入失败：' . $e->getMessage()];
        }

        return [
            'code' => 200,
            'msg'  => '打印完成，已生成打印记录',
            'data' => [
                'print_time' => $now,
                'page_count' => $pageCount,
                'barcode'    => $barcode,
            ],
        ];
    }

    /**
     * 完成补打：生成打印记录 + 重置补打授权（需求 5 / 5.1 / 5.2 / 5.3）
     *
     * 与 finishPrint 对称，区别只有三点：
     *   · 校验并消耗的是 reprint_status
     *   · 记录补打页码（页码决定这次补打了原件的哪几页）
     *   · 主条码带 -R{seq}，seq = 补打前累计补打次数 + 1（需求 4.2 的补打版本号）
     *
     * @param int    $recordId   记录ID
     * @param int    $pageCount  本次实际输出页数
     * @param string $pagesExpr  本次实际补打的页码表达式（前端回传）
     * @param int    $userId     实际执行补打的用户ID
     * @param string $userName   实际执行补打的用户姓名
     * @return array
     */
    public static function finishReprint($recordId, $pageCount, $pagesExpr, $userId, $userName)
    {
        $recordId = (int) $recordId;
        $record   = RecordService::getById($recordId);
        if (!$record) {
            return ['code' => 404, 'msg' => '记录不存在或已删除'];
        }

        if ($record['reprint_status'] !== self::REPRINT_AUTHORIZED) {
            return ['code' => 400, 'msg' => '当前不具备补打授权，可能已完成补打，请刷新后查看'];
        }

        // 优先用前端回传的实际输出页码；缺失时回退到申请时登记的页码
        $actualPages = ProductionBatchFlowService::parsePageRange($pagesExpr);
        if (empty($actualPages)) {
            $actualPages = ProductionBatchFlowService::parsePageRange($record['reprint_pages']);
        }
        if (empty($actualPages)) {
            return ['code' => 400, 'msg' => '补打页码为空，无法生成补打记录'];
        }

        $pageRange = ProductionBatchFlowService::formatPageRange($actualPages);
        $pageCount = ((int) $pageCount > 0) ? (int) $pageCount : count($actualPages);

        $now = date('Y-m-d H:i:s');
        // 补打版本号：本次是第几次补打（R1 / R2 / R3…），与页脚条码的 -R{n} 保持一致
        $reprintSeq = (int) $record['reprint_total'] + 1;
        $barcode    = BarcodeService::recordReprintPageBarcodeText(
            $record['id'],
            $actualPages[0],
            $reprintSeq
        );

        Db::startTrans();
        try {
            $affected = Db::name(RecordService::TABLE)
                ->where('id', $recordId)
                ->where('reprint_status', self::REPRINT_AUTHORIZED)
                ->update([
                    // 需求 5.1：补打完成即重置为 idle，按钮变回「补打申请」
                    'reprint_status' => self::REPRINT_IDLE,
                    'reprint_total'  => Db::raw('reprint_total + 1'),
                    'update_time'    => $now,
                ]);
            if ((int) $affected <= 0) {
                Db::rollback();
                return ['code' => 400, 'msg' => '补打授权已被消耗，请刷新后查看'];
            }

            Db::name('dms_record_print_log')->insert([
                'record_id'    => $recordId,
                'record_no'    => $record['record_no'],
                'record_name'  => $record['record_name'],
                'print_type'   => 'reprint',
                'barcode'      => $barcode,
                'page_count'   => $pageCount,
                'record_pages' => (int) ($record['print_record_pages'] ?: 0),
                'page_range'   => $pageRange,
                'remark'       => (string) ($record['reprint_remark'] ?: ''),
                'print_time'   => $now,
                'apply_user_id'   => (int) ($record['reprint_apply_user_id'] ?: 0),
                'apply_user_name' => (string) ($record['reprint_apply_user_name'] ?: ''),
                'print_user_id'   => (int) $userId,
                'print_user_name' => (string) $userName,
                'print_workflow_instance_id' => (int) ($record['reprint_workflow_instance_id'] ?: 0),
                'create_time'  => $now,
            ]);

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[RecordPrintFlow finishReprint] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '补打记录写入失败：' . $e->getMessage()];
        }

        return [
            'code' => 200,
            'msg'  => '补打完成，已生成打印记录；再次补打需重新申请',
            'data' => [
                'print_time'   => $now,
                'page_count'   => $pageCount,
                'page_range'   => $pageRange,
                'reprint_seq'  => $reprintSeq,
                'barcode'      => $barcode,
            ],
        ];
    }

    /**
     * 打印记录列表（需求 5：打印日志中展示打印记录）
     *
     * 整份打印与补打共用一张日志表，用 print_type 区分；
     * 补打行额外带页码与备注，便于追溯"补打了哪几页、为什么补打"。
     *
     * @param int $recordId
     * @return array
     */
    public static function printLogs($recordId)
    {
        $rows = Db::name('dms_record_print_log')
            ->where('record_id', (int) $recordId)
            ->order('id desc')
            ->select();

        $list = [];
        $seq  = count($rows);
        foreach ($rows as $r) {
            $type = ($r['print_type'] === 'reprint') ? 'reprint' : 'print';
            $list[] = [
                'id'              => (int) $r['id'],
                'seq'             => $seq--,
                'print_type'      => $type,
                'print_type_text' => ($type === 'reprint') ? '补打' : '打印',
                'record_no'       => (string) $r['record_no'],
                'barcode'         => (string) $r['barcode'],
                'page_count'      => (int) $r['page_count'],
                'record_pages'    => (int) $r['record_pages'],
                'page_range'      => isset($r['page_range']) ? (string) $r['page_range'] : '',
                'remark'          => isset($r['remark']) ? (string) $r['remark'] : '',
                'print_time'      => (string) $r['print_time'],
                'apply_user_name' => (string) $r['apply_user_name'],
                'print_user_name' => (string) $r['print_user_name'],
            ];
        }

        return $list;
    }

    // ========================================================================
    // 查询
    // ========================================================================

    /**
     * 当前用户在某记录上的打印申请待办
     *
     * @param int $recordId
     * @param int $userId
     * @return array|null
     */
    public static function myPendingTask($recordId, $userId)
    {
        return self::myPendingTaskByType($recordId, $userId, self::BUSINESS_TYPE_PRINT);
    }

    /**
     * 当前用户在某记录上的补打申请待办
     *
     * @param int $recordId
     * @param int $userId
     * @return array|null
     */
    public static function myPendingReprintTask($recordId, $userId)
    {
        return self::myPendingTaskByType($recordId, $userId, self::BUSINESS_TYPE_REPRINT);
    }

    /**
     * 按业务类型取当前用户的待办任务
     *
     * @param int    $recordId
     * @param int    $userId
     * @param string $businessType
     * @return array|null
     */
    private static function myPendingTaskByType($recordId, $userId, $businessType)
    {
        $recordId = (int) $recordId;
        $userId   = (int) $userId;
        if ($recordId <= 0 || $userId <= 0) {
            return null;
        }

        return Db::name('workflow_task')
            ->alias('t')
            ->join('els_workflow_instance i', 't.instance_id = i.id', 'INNER')
            ->where('i.business_type', $businessType)
            ->where('i.business_id', $recordId)
            ->where('i.status', 'running')
            ->where('t.assignee_id', $userId)
            ->where('t.status', 'pending')
            ->field('t.id, t.node_id, t.assignee_name, i.id AS instance_id')
            ->order('t.id asc')
            ->find();
    }

    /**
     * 记录当前运行中的打印申请实例
     *
     * @param int $recordId
     * @return array|null
     */
    public static function runningInstance($recordId)
    {
        return Db::name('workflow_instance')
            ->where('business_type', self::BUSINESS_TYPE_PRINT)
            ->where('business_id', (int) $recordId)
            ->where('status', 'running')
            ->order('id desc')
            ->find() ?: null;
    }

    /**
     * 记录当前运行中的补打申请实例
     *
     * @param int $recordId
     * @return array|null
     */
    public static function runningReprintInstance($recordId)
    {
        return Db::name('workflow_instance')
            ->where('business_type', self::BUSINESS_TYPE_REPRINT)
            ->where('business_id', (int) $recordId)
            ->where('status', 'running')
            ->order('id desc')
            ->find() ?: null;
    }

    /**
     * 打印申请审批进度
     *
     * @param int $recordId
     * @return array
     */
    public static function progress($recordId)
    {
        return self::progressByType($recordId, self::BUSINESS_TYPE_PRINT);
    }

    /**
     * 补打申请审批进度
     *
     * @param int $recordId
     * @return array
     */
    public static function reprintProgress($recordId)
    {
        return self::progressByType($recordId, self::BUSINESS_TYPE_REPRINT);
    }

    /**
     * 按业务类型取审批进度
     *
     * 返回结构对齐「生产批记录明细」弹窗：
     *   instance { instance_code, status, initiator_name, start_time, end_time }
     *   nodes    [ { node_id, node_name, node_key, status, tasks[] } ]
     *   logs     [ ... ]（向后兼容保留）
     *
     * 节点时间线复用 RecordFlowService::approvalNodes 的出度路径算法，
     * 保证打印申请 / 补打申请与创建审核三条流程展示口径完全一致。
     *
     * @param int    $recordId
     * @param string $businessType
     * @return array
     */
    private static function progressByType($recordId, $businessType)
    {
        $instance = Db::name('workflow_instance')
            ->where('business_type', $businessType)
            ->where('business_id', (int) $recordId)
            ->where('status', 'running')
            ->order('id desc')
            ->find();

        if (!$instance) {
            $instance = Db::name('workflow_instance')
                ->where('business_type', $businessType)
                ->where('business_id', (int) $recordId)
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

        // ===== 节点时间线 =====
        $nodes = [];
        $path  = RecordFlowService::approvalNodes((int) $instance['workflow_id']);
        if ($path) {
            $tasks = Db::name('workflow_task')
                ->where('instance_id', (int) $instance['id'])
                ->order('id asc')
                ->select();

            $taskByNode = [];
            foreach ($tasks as $t) {
                $taskByNode[(int) $t['node_id']][] = $t;
            }

            $currentNodeId = isset($instance['current_node_id']) ? (int) $instance['current_node_id'] : 0;
            foreach ($path as $n) {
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
                        'assignee_name' => $t['assignee_name'] ?: '—',
                        'status'        => $t['status'],
                        'status_text'   => RecordFlowService::$taskStatusText[$t['status']]
                            ?? $t['status'],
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
                'id'          => (int) $instance['id'],
                'code'        => $instance['instance_code'],
                'instance_code' => $instance['instance_code'],
                'status'      => $instance['status'],
                'status_text' => RecordFlowService::instanceStatusText($instance['status']),
                'initiator_name' => isset($instance['initiator_name']) ? (string) $instance['initiator_name'] : '',
                'start_time'  => $instance['start_time'],
                'end_time'    => $instance['end_time'],
            ],
            'nodes' => $nodes,
            'logs'  => $logs,
        ];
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
     * 解析节点处理人ID列表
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
                \think\Log::error('[RecordPrintFlow nodeAssigneeIds] 角色展开失败: ' . $e->getMessage());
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
