<?php
namespace app\dms\service;

use think\Db;

/**
 * 受控打印审批流服务（打印申请 / 补打申请）
 *
 * 定位：
 *   受控打印页（/dms/doc_print/index）与生产批记录页共用同一套审批引擎与同一套流程编号，
 *   这里只做「非批记录的普通受控文件」在打印/补打申请上的业务读写。
 *
 * 为什么复用批记录的流程结构：
 *   需求要求两个模块的打印、补打数据互通。数据互通的前提是流程口径一致——
 *   同一份申请、同一组审批人、同一套「通过=授权、退回=清理授权」规则。
 *   因此这里直接沿用 ProductionBatchFlowService 的：
 *     · 流程编号 WF202611300001（打印申请）/ WF202611300002（补打申请）
 *     · business_type = dms_doc_print / dms_doc_print_reprint（与批记录区分）
 *     · business_id   = 文档ID（els_dms_doc_draft.id）
 *     · 授权状态机    idle → applying → authorized →（打印完成回到 idle）
 *
 * 唯一扩展点：文档打印是「份次」授权的（一次申请可打印 N 份），
 * 因此记录里保存本次授权的份数与已打印份数；第 N 份打完授权自然用完。
 *
 * 【表访问约定 · 很重要】
 *   本表 els_dms_doc_print_state 的主键是 id，业务键是 doc_id。
 *   Db::name() 会按模型推断主键，把 where('doc_id', x) 误当成主键条件，
 *   实际执行成 WHERE id = x，静默写错行；Db::table() 又不会自动补 els_ 前缀。
 *   因此本服务统一走 table()，所有条件一律用 doc_id —— 见 table() 方法。
 *
 * Class DocPrintFlowService
 * @package app\dms\service
 */
class DocPrintFlowService
{
    /** 授权状态表名（不含前缀） */
    const TABLE = 'dms_doc_print_state';

    /** 业务类型：文档打印申请 */
    const BUSINESS_TYPE_PRINT = 'dms_doc_print';

    /** 业务类型：文档补打申请 */
    const BUSINESS_TYPE_REPRINT = 'dms_doc_print_reprint';

    /** 打印授权状态 */
    const PRINT_IDLE       = 'idle';
    const PRINT_APPLYING   = 'applying';
    const PRINT_AUTHORIZED = 'authorized';

    /** 补打授权状态（与打印授权相互独立） */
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
     * 授权状态表查询对象（带 els_ 前缀）
     *
     * 统一入口，避免上面注释里说的问题再被踩一次。
     *
     * @return \think\db\Query
     */
    private static function table()
    {
        return Db::table(ProductionBatchService::prefix(self::TABLE));
    }

    // ========================================================================
    // 申请
    // ========================================================================

    /**
     * 申请打印：发起 WF202611300001，按申请的份数授权
     *
     * @param array  $draft    文档行（需含 id / doc_code / doc_name / doc_version / paper_dept_list）
     * @param int    $copies   本次申请打印的份数
     * @param int    $userId
     * @param string $userName
     * @return array ['code'=>int,'msg'=>string,'data'=>array]
     */
    public static function startPrintApply(array $draft, $copies, $userId, $userName)
    {
        $docId = isset($draft['id']) ? (int) $draft['id'] : 0;
        if ($docId <= 0) {
            return ['code' => 400, 'msg' => '参数错误：缺少文档ID'];
        }

        $copies = (int) $copies;
        if ($copies <= 0) {
            return ['code' => 400, 'msg' => '请填写申请打印的份数（大于 0 的整数）'];
        }

        $state = self::state($docId);
        if ($state[0] === self::PRINT_APPLYING) {
            return ['code' => 400, 'msg' => '该文件已有打印申请正在审批中，请等待审批完成'];
        }
        if ($state[0] === self::PRINT_AUTHORIZED) {
            return [
                'code' => 400,
                'msg'  => '该文件已获得打印授权（剩余 ' . $state[1] . ' 份可打印），可直接打印',
            ];
        }

        return self::startFlow(
            $draft,
            $userId,
            $userName,
            ProductionBatchFlowService::DEFAULT_PRINT_WORKFLOW_CODE,
            self::BUSINESS_TYPE_PRINT,
            'print',
            [
                'apply_copies' => $copies,
                'apply_pages'  => '',
                'apply_remark' => '',
            ]
        );
    }

    /**
     * 申请补打：发起 WF202611300002，必须指定页码与原因
     *
     * @param array  $draft
     * @param string $pages  页码表达式，如 "2,5,7-9"
     * @param string $remark 补打原因
     * @param int    $userId
     * @param string $userName
     * @return array
     */
    public static function startReprintApply(array $draft, $pages, $remark, $userId, $userName)
    {
        $docId = isset($draft['id']) ? (int) $draft['id'] : 0;
        if ($docId <= 0) {
            return ['code' => 400, 'msg' => '参数错误：缺少文档ID'];
        }

        $pageText = trim((string) $pages);
        if ($pageText === '') {
            return ['code' => 400, 'msg' => '请填写需要补打的页码'];
        }
        $parsed = ProductionBatchFlowService::parsePageRange($pageText);
        if (empty($parsed)) {
            return ['code' => 400, 'msg' => '页码格式不正确，请填写如 2,5,7-9 的形式'];
        }
        if (mb_strlen(trim((string) $remark)) < 2) {
            return ['code' => 400, 'msg' => '请填写补打原因（不少于 2 个字）'];
        }

        $state = self::reprintState($docId);
        if ($state[0] === self::REPRINT_APPLYING) {
            return ['code' => 400, 'msg' => '该文件已有补打申请正在审批中，请等待审批完成'];
        }
        if ($state[0] === self::REPRINT_AUTHORIZED) {
            return ['code' => 400, 'msg' => '该文件已获得补打授权，可直接补打'];
        }

        return self::startFlow(
            $draft,
            $userId,
            $userName,
            ProductionBatchFlowService::DEFAULT_REPRINT_WORKFLOW_CODE,
            self::BUSINESS_TYPE_REPRINT,
            'reprint',
            [
                'apply_copies' => 1,
                'apply_pages'  => implode(',', $parsed),
                'apply_remark' => trim((string) $remark),
            ]
        );
    }

    /**
     * 通用流程启动
     *
     * @param array  $draft
     * @param int    $userId
     * @param string $userName
     * @param string $flowCode
     * @param string $businessType
     * @param string $scene  print|reprint
     * @param array  $extra  申请附带的份数/页码/原因
     * @return array
     */
    private static function startFlow(array $draft, $userId, $userName, $flowCode, $businessType, $scene, array $extra)
    {
        $docId = (int) $draft['id'];

        $workflow = ProductionBatchFlowService::findWorkflow($flowCode);
        if (!$workflow) {
            return ['code' => 404, 'msg' => '审批流程 ' . $flowCode . ' 不存在，请联系管理员'];
        }
        if ((int) $workflow['status'] !== 1) {
            return ['code' => 400, 'msg' => '审批流程「' . $workflow['workflow_name'] . '」未发布或已停用'];
        }

        $version = Db::name('workflow_version')
            ->where('workflow_id', $workflow['id'])
            ->where('is_current', 1)
            ->find();

        $path = ProductionBatchFlowService::buildPath((int) $workflow['id']);
        $approvalNodes = array_values(array_filter($path, function ($n) {
            return in_array($n['node_type'], ['approval', 'review'], true);
        }));
        if (empty($approvalNodes)) {
            return ['code' => 400, 'msg' => '审批流程中未配置审批节点'];
        }

        $firstNode = $approvalNodes[0];
        if (empty(ProductionBatchFlowService::assigneeIdsOf($firstNode))) {
            return ['code' => 400,
                'msg' => '流程首节点「' . $firstNode['node_name'] . '」未配置审批人员，请先在流程管理中完善'];
        }

        $now  = date('Y-m-d H:i:s');
        $code = 'IN' . date('YmdHis') . str_pad((string) mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);
        $isReprint = ($scene === 'reprint');

        // 实例标题加前缀，审批人在待办里能一眼分辨是什么事
        $titlePrefix = $isReprint ? '【文件补打申请】' : '【文件打印申请】';
        $title = $titlePrefix
            . (isset($draft['doc_code']) && $draft['doc_code'] !== '' ? $draft['doc_code'] . ' ' : '')
            . (isset($draft['doc_name']) ? $draft['doc_name'] : '')
            . ($isReprint ? '' : (' · 申请 ' . (int) $extra['apply_copies'] . ' 份'));

        // 授权状态行必须先生成：否则下面的 UPDATE 作用在 0 行上，静默不生效
        self::row($docId);

        Db::startTrans();
        try {
            $instanceId = Db::name('workflow_instance')->insertGetId([
                'instance_code'  => $code,
                'workflow_id'    => (int) $workflow['id'],
                'version_id'     => $version ? (int) $version['id'] : 0,
                'business_type'  => $businessType,
                'business_id'    => $docId,
                'business_title' => $title,
                'initiator_id'   => (int) $userId,
                'initiator_name' => (string) $userName,
                'status'         => 'running',
                'current_node_id' => (int) $firstNode['id'],
                'start_time'     => $now,
                'create_time'    => $now,
                'update_time'    => $now,
            ]);

            // 只为第一个审批节点生成待办（后续节点在 approve/advance 中生成）
            $assignees = ProductionBatchFlowService::assigneeIdsOf($firstNode);
            $nameMap = [];
            if ($assignees) {
                $users = Db::name('tms_user')->whereIn('id', $assignees)->field('id, real_name, username')->select();
                foreach ($users as $u) {
                    $nameMap[(int) $u['id']] = $u['real_name'] ?: $u['username'];
                }
            }
            foreach ($assignees as $uid) {
                Db::name('workflow_task')->insert([
                    'instance_id'   => $instanceId,
                    'node_id'       => (int) $firstNode['id'],
                    'task_type'     => 'approval',
                    'assignee_id'   => (int) $uid,
                    'assignee_name' => isset($nameMap[$uid]) ? $nameMap[$uid] : '',
                    'status'        => 'pending',
                    'start_time'    => $now,
                    'create_time'   => $now,
                ]);
            }

            Db::name('workflow_log')->insert([
                'instance_id'   => $instanceId,
                'node_name'     => $firstNode['node_name'],
                'action'        => 'start',
                'operator_id'   => (int) $userId,
                'operator_name' => (string) $userName,
                'remark'        => $isReprint
                    ? ('文件申请补打（第 ' . $extra['apply_pages'] . ' 页）：' . (isset($draft['doc_code']) ? $draft['doc_code'] : ''))
                    : ('文件申请打印 ' . (int) $extra['apply_copies'] . ' 份：' . (isset($draft['doc_code']) ? $draft['doc_code'] : '')),
                'create_time'   => $now,
            ]);

            // 回写文档的授权状态（条件用业务键 doc_id，不能用主键 id）
            if ($isReprint) {
                self::table()->where('doc_id', $docId)->update([
                    'reprint_status'               => self::REPRINT_APPLYING,
                    'reprint_pages'                => $extra['apply_pages'],
                    'reprint_remark'               => $extra['apply_remark'],
                    'reprint_apply_user_id'        => (int) $userId,
                    'reprint_apply_user_name'      => (string) $userName,
                    'reprint_apply_time'           => $now,
                    'reprint_workflow_instance_id' => $instanceId,
                    'update_time'                  => $now,
                ]);
            } else {
                self::table()->where('doc_id', $docId)->update([
                    'print_status'               => self::PRINT_APPLYING,
                    'print_apply_copies'         => (int) $extra['apply_copies'],
                    'print_authorized_copies'    => 0,
                    'print_printed_copies'       => 0,
                    'print_apply_user_id'        => (int) $userId,
                    'print_apply_user_name'      => (string) $userName,
                    'print_apply_time'           => $now,
                    'print_workflow_instance_id' => $instanceId,
                    'print_returned'             => 0,
                    'update_time'                => $now,
                ]);
            }

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[DocPrintFlowService startFlow] ' . $e->getMessage());
            return ['code' => 500, 'msg' => ($isReprint ? '发起补打申请失败：' : '发起打印申请失败：') . $e->getMessage()];
        }

        return [
            'code' => 200,
            'msg'  => $isReprint ? '已提交补打申请，等待审批' : '已提交打印申请，等待审批',
            'data' => [
                'instance_id'   => $instanceId,
                'instance_code' => $code,
                'first_node'    => $firstNode['node_name'],
            ],
        ];
    }

    // ========================================================================
    // 审批结果回写
    // ========================================================================

    /**
     * 流程全部通过：授予打印/补打授权
     *
     * @param int    $docId
     * @param string $businessType
     * @return bool
     */
    public static function grant($docId, $businessType)
    {
        $docId = (int) $docId;
        $now   = date('Y-m-d H:i:s');

        if ($businessType === self::BUSINESS_TYPE_PRINT) {
            // 授权份数 = 申请时填写的份数；已打印份数从 0 开始累计
            $row = self::table()->where('doc_id', $docId)->find();
            if (!$row) {
                return false;
            }
            $copies = (int) $row['print_apply_copies'];
            if ($copies <= 0) {
                $copies = 1;
            }
            $affected = self::table()->where('doc_id', $docId)->update([
                'print_status'            => self::PRINT_AUTHORIZED,
                'print_authorized_copies' => $copies,
                'print_printed_copies'    => 0,
                'update_time'             => $now,
            ]);
            return (int) $affected > 0;
        }

        if ($businessType === self::BUSINESS_TYPE_REPRINT) {
            $affected = self::table()->where('doc_id', $docId)->update([
                'reprint_status' => self::REPRINT_AUTHORIZED,
                'update_time'    => $now,
            ]);
            return (int) $affected > 0;
        }

        return false;
    }

    /**
     * 流程被退回：清理授权状态（记录留痕，可重新申请）
     *
     * @param int    $docId
     * @param string $businessType
     * @return bool
     */
    public static function revoke($docId, $businessType)
    {
        $docId = (int) $docId;
        $now   = date('Y-m-d H:i:s');

        if ($businessType === self::BUSINESS_TYPE_PRINT) {
            // 退回标记为 1，列表据此提示「上次打印申请被退回」
            $affected = self::table()->where('doc_id', $docId)->update([
                'print_status'            => self::PRINT_IDLE,
                'print_authorized_copies' => 0,
                'print_printed_copies'    => 0,
                'print_returned'          => 1,
                'update_time'             => $now,
            ]);
            return (int) $affected > 0;
        }

        if ($businessType === self::BUSINESS_TYPE_REPRINT) {
            $affected = self::table()->where('doc_id', $docId)->update([
                'reprint_status'   => self::REPRINT_IDLE,
                'reprint_returned' => 1,
                'update_time'      => $now,
            ]);
            return (int) $affected > 0;
        }

        return false;
    }

    // ========================================================================
    // 查询
    // ========================================================================

    /**
     * 读打印授权状态 [status, 剩余可打印份数, 授权份数, 本次授权已打印份数]
     *
     * @param int $docId
     * @return array
     */
    public static function state($docId)
    {
        $row = self::row($docId);
        $status = $row['print_status'] ?: self::PRINT_IDLE;
        $authorized = (int) $row['print_authorized_copies'];
        $printed    = (int) $row['print_printed_copies'];
        $remain     = $status === self::PRINT_AUTHORIZED ? max(0, $authorized - $printed) : 0;

        return [$status, $remain, $authorized, $printed];
    }

    /**
     * 读补打授权状态 [status, 页码表达式, 原因]
     *
     * @param int $docId
     * @return array
     */
    public static function reprintState($docId)
    {
        $row = self::row($docId);
        return [
            $row['reprint_status'] ?: self::REPRINT_IDLE,
            (string) ($row['reprint_pages'] ?: ''),
            (string) ($row['reprint_remark'] ?: ''),
        ];
    }

    /**
     * 消耗打印份次：打印 N 份后累加已打印数，用完即回到 idle
     *
     * 用条件更新保证并发下份次不会被重复扣减。
     *
     * @param int $docId
     * @param int $copies
     * @return bool 是否扣减成功
     */
    public static function consumeCopies($docId, $copies)
    {
        $docId  = (int) $docId;
        $copies = max(1, (int) $copies);
        $row    = self::row($docId);
        $now    = date('Y-m-d H:i:s');

        $authorized = (int) $row['print_authorized_copies'];
        $printed    = (int) $row['print_printed_copies'];
        if ($row['print_status'] !== self::PRINT_AUTHORIZED) {
            return false;
        }
        if ($printed + $copies > $authorized) {
            return false;
        }

        $newPrinted = $printed + $copies;
        $data = [
            'print_printed_copies' => $newPrinted,
            'update_time'          => $now,
        ];
        if ($newPrinted >= $authorized) {
            // 授权份次已用完：回到待申请，下次打印必须重新申请
            $data['print_status'] = self::PRINT_IDLE;
        }

        $affected = self::table()
            ->where('doc_id', $docId)
            ->where('print_printed_copies', $printed)
            ->where('print_status', self::PRINT_AUTHORIZED)
            ->update($data);

        return (int) $affected > 0;
    }

    /**
     * 补打完成后重置授权
     *
     * @param int $docId
     * @return bool
     */
    public static function consumeReprint($docId)
    {
        $affected = self::table()
            ->where('doc_id', (int) $docId)
            ->where('reprint_status', self::REPRINT_AUTHORIZED)
            ->update([
                'reprint_status' => self::REPRINT_IDLE,
                'update_time'    => date('Y-m-d H:i:s'),
            ]);
        return (int) $affected > 0;
    }

    /**
     * 确保授权表存在（首次部署/未执行 SQL 时自动建表，避免功能直接不可用）
     *
     * @return void
     */
    public static function ensureTable()
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        try {
            Db::execute('CREATE TABLE IF NOT EXISTS `' . self::tableName() . '` ('
                . '`id` int(10) unsigned NOT NULL AUTO_INCREMENT COMMENT \'主键ID\','
                . '`doc_id` int(10) unsigned NOT NULL COMMENT \'文档ID(els_dms_doc_draft.id)\','
                . '`print_status` varchar(20) NOT NULL DEFAULT \'idle\' COMMENT \'打印授权状态(idle/applying/authorized)\','
                . '`print_apply_copies` int(10) unsigned NOT NULL DEFAULT \'0\' COMMENT \'本次申请打印份数\','
                . '`print_authorized_copies` int(10) unsigned NOT NULL DEFAULT \'0\' COMMENT \'本次授权可打印份数\','
                . '`print_printed_copies` int(10) unsigned NOT NULL DEFAULT \'0\' COMMENT \'本次授权已打印份数\','
                . '`print_apply_user_id` int(10) unsigned NOT NULL DEFAULT \'0\' COMMENT \'打印申请人ID\','
                . '`print_apply_user_name` varchar(50) NOT NULL DEFAULT \'\' COMMENT \'打印申请人姓名\','
                . '`print_apply_time` datetime DEFAULT NULL COMMENT \'打印申请时间\','
                . '`print_workflow_instance_id` int(10) unsigned NOT NULL DEFAULT \'0\' COMMENT \'打印申请流程实例ID\','
                . '`print_returned` tinyint(1) NOT NULL DEFAULT \'0\' COMMENT \'打印申请是否曾被退回\','
                . '`reprint_status` varchar(20) NOT NULL DEFAULT \'idle\' COMMENT \'补打授权状态(idle/applying/authorized)\','
                . '`reprint_pages` varchar(500) NOT NULL DEFAULT \'\' COMMENT \'补打页码表达式\','
                . '`reprint_remark` varchar(500) NOT NULL DEFAULT \'\' COMMENT \'补打原因\','
                . '`reprint_apply_user_id` int(10) unsigned NOT NULL DEFAULT \'0\' COMMENT \'补打申请人ID\','
                . '`reprint_apply_user_name` varchar(50) NOT NULL DEFAULT \'\' COMMENT \'补打申请人姓名\','
                . '`reprint_apply_time` datetime DEFAULT NULL COMMENT \'补打申请时间\','
                . '`reprint_workflow_instance_id` int(10) unsigned NOT NULL DEFAULT \'0\' COMMENT \'补打申请流程实例ID\','
                . '`reprint_total` int(10) unsigned NOT NULL DEFAULT \'0\' COMMENT \'累计补打次数\','
                . '`reprint_returned` tinyint(1) NOT NULL DEFAULT \'0\' COMMENT \'补打申请是否曾被退回\','
                . '`create_time` datetime DEFAULT NULL COMMENT \'创建时间\','
                . '`update_time` datetime DEFAULT NULL COMMENT \'更新时间\','
                . 'PRIMARY KEY (`id`),'
                . 'UNIQUE KEY `uk_doc_id` (`doc_id`)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT=\'受控文件打印授权状态\'');
        } catch (\Exception $e) {
            \think\Log::error('[DocPrintFlowService ensureTable] ' . $e->getMessage());
        }
    }

    /**
     * 带前缀的表名
     *
     * @return string
     */
    public static function tableName()
    {
        return ProductionBatchService::prefix(self::TABLE);
    }

    /**
     * 取（必要时创建）某文档的授权状态行
     *
     * 注意：创建后必须重新读取，不能直接返回插入用的数组，
     * 否则 print_status 会是刚写的默认值而不是库里的真实值。
     *
     * @param int $docId
     * @return array
     */
    public static function row($docId)
    {
        $docId = (int) $docId;
        self::ensureTable();

        $row = self::table()->where('doc_id', $docId)->find();
        if ($row) {
            return $row;
        }

        $now = date('Y-m-d H:i:s');
        try {
            self::table()->insert([
                'doc_id'         => $docId,
                'print_status'   => self::PRINT_IDLE,
                'reprint_status' => self::REPRINT_IDLE,
                'create_time'    => $now,
                'update_time'    => $now,
            ]);
        } catch (\Exception $e) {
            // 并发插入撞唯一键时忽略，下面重新读取即可
            \think\Log::warning('[DocPrintFlowService row] ' . $e->getMessage());
        }

        $row = self::table()->where('doc_id', $docId)->find();
        if ($row) {
            return $row;
        }

        // 极端兜底：建表/插入都失败时返回默认态，保证列表不因缺行而报错
        return [
            'doc_id'                  => $docId,
            'print_status'            => self::PRINT_IDLE,
            'print_apply_copies'      => 0,
            'print_authorized_copies' => 0,
            'print_printed_copies'    => 0,
            'print_apply_user_id'     => 0,
            'print_apply_user_name'   => '',
            'print_apply_time'        => null,
            'print_workflow_instance_id' => 0,
            'print_returned'          => 0,
            'reprint_status'          => self::REPRINT_IDLE,
            'reprint_pages'           => '',
            'reprint_remark'          => '',
            'reprint_total'           => 0,
            'reprint_returned'        => 0,
        ];
    }

    /**
     * 批量取多个文档的授权状态（列表页用，避免逐行查询）
     *
     * @param array $docIds
     * @return array [doc_id => row]
     */
    public static function rows(array $docIds)
    {
        $docIds = array_values(array_filter(array_map('intval', $docIds)));
        if (empty($docIds)) {
            return [];
        }
        self::ensureTable();

        $rows = self::table()->whereIn('doc_id', $docIds)->select();
        $map = [];
        foreach ($rows as $r) {
            $map[(int) $r['doc_id']] = $r;
        }
        return $map;
    }

    /**
     * 取文档当前运行中的流程实例
     *
     * @param int    $docId
     * @param string $businessType
     * @return array|null
     */
    public static function runningInstance($docId, $businessType)
    {
        return Db::name('workflow_instance')
            ->where('business_type', $businessType)
            ->where('business_id', (int) $docId)
            ->whereIn('status', ['pending', 'running'])
            ->order('id desc')
            ->find() ?: null;
    }

    /**
     * 取当前用户在某文档上的待办任务
     *
     * @param int    $docId
     * @param int    $userId
     * @param string $businessType
     * @return array|null
     */
    public static function myPendingTask($docId, $userId, $businessType)
    {
        $instance = self::runningInstance($docId, $businessType);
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
     * 按任务ID处理审批（通过/退回），支持文档与批记录两类业务
     *
     * 为什么放在这里：受控打印页合并了批记录的打印任务，
     * 审批入口必须能在同一页里同时处理两种业务类型，
     * 而 ProductionBatchFlowService 的 approve/reject 绑定了批记录的业务类型判断。
     *
     * @param int    $taskId
     * @param int    $userId
     * @param string $userName
     * @param string $action   pass|reject
     * @param string $opinion
     * @return array
     */
    public static function handleTask($taskId, $userId, $userName, $action, $opinion = '')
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
        if (!$instance) {
            return ['code' => 404, 'msg' => '流程实例不存在'];
        }

        $businessType = $instance['business_type'];

        // 批记录：交给批记录自身服务处理（状态回写口径一致）
        if (in_array($businessType, [
            ProductionBatchFlowService::BUSINESS_TYPE_PRINT,
            ProductionBatchFlowService::BUSINESS_TYPE_REPRINT,
        ], true)) {
            return $action === 'pass'
                ? ProductionBatchFlowService::approve((int) $taskId, $userId, $userName, $opinion)
                : ProductionBatchFlowService::reject((int) $taskId, $userId, $userName, $opinion);
        }

        // 文档：本服务处理
        if (!in_array($businessType, [self::BUSINESS_TYPE_PRINT, self::BUSINESS_TYPE_REPRINT], true)) {
            return ['code' => 400, 'msg' => '该任务不属于受控打印业务'];
        }

        $docId    = (int) $instance['business_id'];
        $node     = Db::name('workflow_node')->where('id', (int) $task['node_id'])->find();
        $nodeName = $node ? $node['node_name'] : '';
        $now      = date('Y-m-d H:i:s');
        $isPrint  = ($businessType === self::BUSINESS_TYPE_PRINT);

        if ($action === 'reject' && mb_strlen(trim($opinion)) < 2) {
            return ['code' => 400, 'msg' => '退回必须填写原因'];
        }

        Db::startTrans();
        try {
            if ($action === 'reject') {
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

                Db::name('workflow_instance')->where('id', (int) $task['instance_id'])->update([
                    'status'      => 'rejected',
                    'end_time'    => $now,
                    'update_time' => $now,
                ]);

                Db::name('workflow_log')->insert([
                    'instance_id'   => (int) $task['instance_id'],
                    'task_id'       => (int) $taskId,
                    'node_name'     => $nodeName,
                    'action'        => 'reject',
                    'operator_id'   => (int) $userId,
                    'operator_name' => (string) $userName,
                    'remark'        => ($isPrint ? '打印申请退回：' : '补打申请退回：') . $opinion,
                    'create_time'   => $now,
                ]);

                self::revoke($docId, $businessType);

                Db::commit();

                return ['code' => 200, 'msg' => $isPrint
                    ? '打印申请已退回，可重新发起申请'
                    : '补打申请已退回，可重新发起申请'];
            }

            Db::name('workflow_task')->where('id', (int) $taskId)->update([
                'status'   => 'approved',
                'opinion'  => $opinion ?: '同意',
                'end_time' => $now,
            ]);

            Db::name('workflow_log')->insert([
                'instance_id'   => (int) $task['instance_id'],
                'task_id'       => (int) $taskId,
                'node_name'     => $nodeName,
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
            \think\Log::error('[DocPrintFlowService handleTask] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '审批失败：' . $e->getMessage()];
        }

        if ($remain > 0) {
            return ['code' => 200, 'msg' => '审批通过，等待同节点其他审批人处理'];
        }

        return self::advance((int) $task['instance_id'], (int) $task['node_id'], $userId, $userName);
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

        $path = ProductionBatchFlowService::buildPath((int) $instance['workflow_id']);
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

        $now          = date('Y-m-d H:i:s');
        $businessType = $instance['business_type'];
        $docId        = (int) $instance['business_id'];
        $isReprint    = ($businessType === self::BUSINESS_TYPE_REPRINT);

        // 向后找下一个有处理人的节点（无人节点的跳过，避免流程卡死）
        for ($i = $currentIndex + 1; $i < count($approvalNodes); $i++) {
            $next = $approvalNodes[$i];
            $assignees = ProductionBatchFlowService::assigneeIdsOf($next);
            if (empty($assignees)) {
                continue;
            }

            $nameMap = [];
            $users = Db::name('tms_user')->whereIn('id', $assignees)->field('id, real_name, username')->select();
            foreach ($users as $u) {
                $nameMap[(int) $u['id']] = $u['real_name'] ?: $u['username'];
            }

            Db::startTrans();
            try {
                foreach ($assignees as $uid) {
                    Db::name('workflow_task')->insert([
                        'instance_id'   => (int) $instanceId,
                        'node_id'       => (int) $next['id'],
                        'task_type'     => 'approval',
                        'assignee_id'   => (int) $uid,
                        'assignee_name' => isset($nameMap[$uid]) ? $nameMap[$uid] : '',
                        'status'        => 'pending',
                        'start_time'    => $now,
                        'create_time'   => $now,
                    ]);
                }

                Db::name('workflow_instance')->where('id', (int) $instanceId)->update([
                    'current_node_id' => (int) $next['id'],
                    'update_time'     => $now,
                ]);

                Db::name('workflow_log')->insert([
                    'instance_id'   => (int) $instanceId,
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
                \think\Log::error('[DocPrintFlowService advance] ' . $e->getMessage());
                return ['code' => 500, 'msg' => '流程流转失败：' . $e->getMessage()];
            }

            return ['code' => 200, 'msg' => '审批通过，已流转至「' . $next['node_name'] . '」'];
        }

        // 所有节点通过 → 完成
        Db::startTrans();
        try {
            Db::name('workflow_instance')->where('id', (int) $instanceId)->update([
                'status'      => 'completed',
                'end_time'    => $now,
                'update_time' => $now,
            ]);

            $granted = self::grant($docId, $businessType);

            // 授权写不进去必须让整条流程回滚并明确报错，
            // 否则会出现「流程显示已完成、但列表里没有可打印任务」的静默失败
            if (!$granted) {
                throw new \Exception('打印授权状态写入失败（文档ID ' . $docId . '），请联系管理员');
            }

            Db::name('workflow_log')->insert([
                'instance_id'   => (int) $instanceId,
                'action'        => 'complete',
                'operator_id'   => (int) $userId,
                'operator_name' => (string) $userName,
                'remark'        => $isReprint
                    ? '补打申请审批全部完成，已获得补打授权'
                    : '打印申请审批全部完成，已获得打印授权',
                'create_time'   => $now,
            ]);

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[DocPrintFlowService complete] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '流程完成处理失败：' . $e->getMessage()];
        }

        return ['code' => 200, 'msg' => $isReprint
            ? '补打申请已通过，现在可以在受控打印中执行补打'
            : '打印申请已通过，现在可以在受控打印中执行打印'];
    }
}
