<?php
namespace app\dms\service;

use think\Db;

/**
 * 文件废止业务服务
 *
 * 需求链路（文件失效 / 废止）：
 *   1) 「文件废止」列表 → 点击「申请文件废止」→ 搜索下拉选择 GxP 已生效文件，
 *      自动带入 文件编号 / 文件类型 / 版本 / 生效时间；
 *   2) 选择废止类型（字典表 els_dms_doc_abolish_type），填写废止依据与原因说明，
 *      若被选文件存在下级文件，弹出「是否同步废止」，确定后拆成多个废止文件，
 *      一起提交到同一个审批流程（WF202612030003），共用审批流；
 *   3) 提交后状态 = 待审核；每个节点审批都必须完成电子签名（复用 DmsSignService）；
 *   4) 审批全部通过后：
 *        · 原文件存在签收记录 → 状态 = 待回收，操作列出现「回收」按钮，
 *          扫码/输入条码逐份回收，回收记录同步写入 els_dms_doc_recycle_log
 *          （因此在「文件回收」模块中同样可见）；
 *        · 全部回收完成 / 原文件无签收记录 → 状态 = 已废止，文件从 GxP 文档列表消失。
 *
 * 关键约束：
 *   · 下级有文件没有废止时，该文件不允许废止（提交时会校验）；
 *   · 隐藏的废止类型（文件升版 / 复审结论）不入字典表，由 abolish_type_source=hidden 标记，
 *     后续由其它流程（修订升版、定期复审）关联写入。
 *
 * 表访问约定：
 *   Db::name() 会按模型推断把 where('draft_id', x) 当主键条件处理，
 *   因此全部走 table() 并在条件里显式写字段名。
 *
 * Class DocAbolishFlowService
 * @package app\dms\service
 */
class DocAbolishFlowService
{
    /** 废止申请主表（不含前缀） */
    const TABLE = 'dms_doc_abolish';

    /** 废止明细表（不含前缀） */
    const TABLE_ITEM = 'dms_doc_abolish_item';

    /** 废止类型字典表（不含前缀） */
    const TABLE_TYPE = 'dms_doc_abolish_type';

    /** 文件废止审批流程编号 */
    const WORKFLOW_CODE = 'WF202612030003';

    /** 业务流程类型（els_workflow_instance.business_type） */
    const BUSINESS_TYPE = 'dms_doc_abolish';

    /** 电子签名业务类型：废止审批通过 */
    const SIGN_BIZ_PASS = 'document_abolish_approve';

    /** 电子签名业务类型：废止审批退回 */
    const SIGN_BIZ_REJECT = 'document_abolish_reject';

    /** 状态：待审核 */
    const STATUS_PENDING = 'pending';
    /** 状态：审核中 */
    const STATUS_REVIEWING = 'reviewing';
    /** 状态：待回收 */
    const STATUS_PENDING_RECYCLE = 'pending_recycle';
    /** 状态：已废止 */
    const STATUS_ABOLISHED = 'abolished';
    /** 状态：已退回 */
    const STATUS_REJECTED = 'rejected';
    /** 状态：已撤回 */
    const STATUS_WITHDRAWN = 'withdrawn';

    /** 状态中文 */
    public static $statusText = [
        self::STATUS_PENDING         => '待审核',
        self::STATUS_REVIEWING       => '审核中',
        self::STATUS_PENDING_RECYCLE => '待回收',
        self::STATUS_ABOLISHED       => '已废止',
        self::STATUS_REJECTED        => '已退回',
        self::STATUS_WITHDRAWN       => '已撤回',
    ];

    /** 废止明细表状态中文 */
    public static $itemStatusText = [
        'pending'         => '待审核',
        self::STATUS_PENDING_RECYCLE => '待回收',
        self::STATUS_ABOLISHED       => '已废止',
        self::STATUS_REJECTED        => '已退回',
    ];

    /**
     * 隐藏的废止类型（3.7.1）
     *
     * 这两个类型不写入字典表，由其它流程关联写入，此处用标记位固化口径，
     * 保证历史数据仍能正确展示中文名。
     */
    public static $hiddenTypes = [
        'DOC_UPGRADE'   => '文件升版',
        'REVIEW_RESULT' => '复审结论',
    ];

    /**
     * 完整表名（含 els_ 前缀）
     *
     * 说明：ThinkPHP 5 的 Db::table() 与 Db::name() 不同，**不会**自动补表前缀，
     * 传 dms_doc_abolish 会直接查 dms_doc_abolish 而报「表不存在」。
     * 因此这里统一拼成完整表名，供 Db::table() 使用。
     *
     * @param string $table 不含前缀的表名
     * @return string
     */
    public static function tn($table)
    {
        return self::fullName($table);
    }

    /**
     * 真实完整表名
     *
     * @param string $table
     * @return string
     */
    public static function fullName($table)
    {
        $prefix = \think\Config::get('database.prefix');
        if (!$prefix) {
            $prefix = 'els_';
        }
        return $prefix . $table;
    }
    /** 主表查询对象（Db::name 会自动补 els_ 前缀） */
    private static function table()
    {
        return Db::name(self::TABLE);
    }

    /** 明细表查询对象 */
    private static function itemTable()
    {
        return Db::name(self::TABLE_ITEM);
    }

    // ========================================================================
    // 基础数据
    // ========================================================================

    /**
     * 确保业务表存在（首次部署未执行 SQL 时自动建表，避免功能直接不可用）
     *
     * @return void
     */
    public static function ensureTables()
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        try {
            Db::execute('CREATE TABLE IF NOT EXISTS `' . self::fullName(self::TABLE_TYPE) . '` ('
                . '`id` int(10) unsigned NOT NULL AUTO_INCREMENT,'
                . '`type_code` varchar(50) NOT NULL DEFAULT \'\' COMMENT \'类型编码\','
                . '`type_name` varchar(100) NOT NULL DEFAULT \'\' COMMENT \'类型名称\','
                . '`sort_order` int(11) NOT NULL DEFAULT \'0\','
                . '`status` tinyint(1) NOT NULL DEFAULT \'1\','
                . '`is_hidden` tinyint(1) NOT NULL DEFAULT \'0\','
                . '`remark` varchar(500) DEFAULT NULL,'
                . '`create_time` datetime DEFAULT NULL,'
                . '`update_time` datetime DEFAULT NULL,'
                . '`delete_time` datetime DEFAULT NULL,'
                . 'PRIMARY KEY (`id`), UNIQUE KEY `uk_type_code` (`type_code`), KEY `idx_status` (`status`)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT=\'文件废止类型字典表\'');

            Db::execute('CREATE TABLE IF NOT EXISTS `' . self::fullName(self::TABLE) . '` ('
                . '`id` int(10) unsigned NOT NULL AUTO_INCREMENT,'
                . '`abolish_no` varchar(50) NOT NULL DEFAULT \'\','
                . '`draft_id` int(10) unsigned NOT NULL DEFAULT \'0\','
                . '`doc_code` varchar(80) NOT NULL DEFAULT \'\','
                . '`doc_name` varchar(200) NOT NULL DEFAULT \'\','
                . '`doc_type` varchar(50) NOT NULL DEFAULT \'\','
                . '`doc_version` varchar(20) NOT NULL DEFAULT \'\','
                . '`effect_date` date DEFAULT NULL,'
                . '`abolish_type_code` varchar(50) NOT NULL DEFAULT \'\','
                . '`abolish_type_name` varchar(100) NOT NULL DEFAULT \'\','
                . '`abolish_type_source` varchar(20) NOT NULL DEFAULT \'dict\','
                . '`abolish_basis` varchar(500) NOT NULL DEFAULT \'\','
                . '`abolish_reason` text,'
                . '`applicant_id` int(10) unsigned NOT NULL DEFAULT \'0\','
                . '`applicant_name` varchar(50) NOT NULL DEFAULT \'\','
                . '`apply_time` datetime DEFAULT NULL,'
                . '`sync_child` tinyint(1) NOT NULL DEFAULT \'0\','
                . '`child_count` int(11) NOT NULL DEFAULT \'0\','
                . '`status` varchar(20) NOT NULL DEFAULT \'pending\','
                . '`workflow_instance_id` int(10) unsigned NOT NULL DEFAULT \'0\','
                . '`current_handler` varchar(100) DEFAULT NULL,'
                . '`has_sign` tinyint(1) NOT NULL DEFAULT \'0\','
                . '`recycle_total` int(11) NOT NULL DEFAULT \'0\','
                . '`recycle_done` int(11) NOT NULL DEFAULT \'0\','
                . '`recycle_finished_time` datetime DEFAULT NULL,'
                . '`abolish_time` datetime DEFAULT NULL,'
                . '`review_time` datetime DEFAULT NULL,'
                . '`delete_time` datetime DEFAULT NULL,'
                . '`create_time` datetime DEFAULT NULL,'
                . '`update_time` datetime DEFAULT NULL,'
                . 'PRIMARY KEY (`id`), UNIQUE KEY `uk_abolish_no` (`abolish_no`),'
                . 'KEY `idx_draft` (`draft_id`), KEY `idx_status` (`status`), KEY `idx_instance` (`workflow_instance_id`)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT=\'文件废止申请主表\'');

            Db::execute('CREATE TABLE IF NOT EXISTS `' . self::fullName(self::TABLE_ITEM) . '` ('
                . '`id` int(10) unsigned NOT NULL AUTO_INCREMENT,'
                . '`abolish_id` int(10) unsigned NOT NULL DEFAULT \'0\','
                . '`draft_id` int(10) unsigned NOT NULL DEFAULT \'0\','
                . '`doc_code` varchar(80) NOT NULL DEFAULT \'\','
                . '`doc_name` varchar(200) NOT NULL DEFAULT \'\','
                . '`doc_type` varchar(50) NOT NULL DEFAULT \'\','
                . '`doc_version` varchar(20) NOT NULL DEFAULT \'\','
                . '`effect_date` date DEFAULT NULL,'
                . '`is_main` tinyint(1) NOT NULL DEFAULT \'0\','
                . '`sign_total` int(11) NOT NULL DEFAULT \'0\','
                . '`recycle_done` int(11) NOT NULL DEFAULT \'0\','
                . '`item_status` varchar(20) NOT NULL DEFAULT \'pending\','
                . '`abolish_time` datetime DEFAULT NULL,'
                . '`create_time` datetime DEFAULT NULL,'
                . '`update_time` datetime DEFAULT NULL,'
                . 'PRIMARY KEY (`id`), UNIQUE KEY `uk_abolish_draft` (`abolish_id`, `draft_id`), KEY `idx_draft` (`draft_id`)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT=\'文件废止明细表\'');
        } catch (\Exception $e) {
            \think\Log::error('[DocAbolishFlowService ensureTables] ' . $e->getMessage());
        }
    }

    /**
     * 废止类型字典（下拉数据源，不含隐藏类型）
     *
     * @return array
     */
    public static function typeList()
    {
        self::ensureTables();
        try {
            $rows = Db::name(self::TABLE_TYPE)
                ->where('status', 1)
                ->where('is_hidden', 0)
                ->whereNull('delete_time')
                ->order('sort_order asc, id asc')
                ->field('id, type_code, type_name')
                ->select();
        } catch (\Exception $e) {
            return [];
        }
        return $rows ?: [];
    }

    /**
     * 废止类型编码 → 名称（含隐藏类型）
     *
     * @param string $code
     * @return string
     */
    public static function typeName($code)
    {
        $code = (string) $code;
        if ($code === '') {
            return '';
        }
        if (isset(self::$hiddenTypes[$code])) {
            return self::$hiddenTypes[$code];
        }
        self::ensureTables();
        try {
            $name = Db::name(self::TABLE_TYPE)->where('type_code', $code)->value('type_name');
            if ($name) {
                return (string) $name;
            }
        } catch (\Exception $e) {
            // 表缺失时回落到编码本身
        }
        return $code;
    }

    // ========================================================================
    // 文档与下级文件
    // ========================================================================

    /**
     * 取已生效文档（可废止候选）
     *
     * @param int $draftId
     * @return array|null
     */
    public static function findEffectiveDoc($draftId)
    {
        $row = Db::name('dms_doc_draft')
            ->where('id', (int) $draftId)
            ->where('status', 'effective')
            ->whereNull('delete_time')
            ->find();
        return $row ?: null;
    }

    /**
     * 该文件是否已有进行中的废止申请
     *
     * @param int $draftId
     * @return array|null
     */
    public static function runningApplyOfDoc($draftId)
    {
        self::ensureTables();
        $row = self::table()
            ->where('draft_id', (int) $draftId)
            ->whereIn('status', [self::STATUS_PENDING, self::STATUS_REVIEWING, self::STATUS_PENDING_RECYCLE])
            ->whereNull('delete_time')
            ->order('id desc')
            ->find();
        return $row ?: null;
    }

    /**
     * 文件的全部下级文件（父子关系可能是单向存储的，必须双向判定）
     *
     * 判定口径与 GxpmDocumentModel::getRelatedGraphData 保持一致：
     *   · 本文件把对方记为 child（下级）          → 对方是下级
     *   · 对方把本文件记为 parent（上级）         → 对方是下级
     *
     * @param int $draftId
     * @return array 已生效的下级文件列表
     */
    public static function childDocs($draftId)
    {
        $draftId = (int) $draftId;
        if ($draftId <= 0) {
            return [];
        }

        try {
            $forward = Db::name('dms_doc_draft_related')
                ->where('draft_id', $draftId)
                ->where('relate_level', 'child')
                ->column('related_doc_id');
            $reverse = Db::name('dms_doc_draft_related')
                ->where('related_doc_id', $draftId)
                ->where('relate_level', 'parent')
                ->column('draft_id');
        } catch (\Exception $e) {
            return [];
        }

        $ids = array_values(array_unique(array_filter(array_map('intval',
            array_merge($forward ?: [], $reverse ?: [])))));
        $ids = array_values(array_diff($ids, [$draftId]));
        if (empty($ids)) {
            return [];
        }

        $docs = Db::name('dms_doc_draft')
            ->whereIn('id', $ids)
            ->where('status', 'effective')
            ->whereNull('delete_time')
            ->field('id, doc_code, doc_name, doc_type, doc_version, expected_effect_date')
            ->select();

        $list = [];
        foreach ($docs as $d) {
            $list[] = [
                'id'           => (int) $d['id'],
                'doc_code'     => (string) $d['doc_code'],
                'doc_name'     => (string) $d['doc_name'],
                'doc_type'     => (string) $d['doc_type'],
                'doc_version'  => (string) $d['doc_version'],
                'effect_date'  => $d['expected_effect_date'] ? substr((string) $d['expected_effect_date'], 0, 10) : '',
                'abolished'    => self::isDocAbolished((int) $d['id']) ? 1 : 0,
                'running_abolish' => self::runningApplyOfDoc((int) $d['id']) ? 1 : 0,
            ];
        }
        return $list;
    }

    /**
     * 文件是否处于「已废止 / 废止流程进行中」状态（下载与预览的统一准入判定）
     *
     * 为什么要把「进行中」也算进来：
     *   废止申请一旦提交，该文件的纸质副本就要被回收，此时如果还能继续下载，
     *   就等于一边回收一边放出新副本，回收永远收不完，GxP 上也说不清。
     *   因此提交废止后即冻结下载，直到流程结束（已废止为永久冻结）。
     *
     * @param int $draftId
     * @return bool
     */
    public static function isDocFrozen($draftId)
    {
        $draftId = (int) $draftId;
        if ($draftId <= 0) {
            return false;
        }
        self::ensureTables();
        try {
            $cnt = self::table()
                ->where('draft_id', $draftId)
                ->whereIn('status', [self::STATUS_PENDING, self::STATUS_REVIEWING,
                    self::STATUS_PENDING_RECYCLE, self::STATUS_ABOLISHED])
                ->whereNull('delete_time')
                ->count();
            return $cnt > 0;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * 批量判定文件是否已冻结（避免逐条查库）
     *
     * @param array $draftIds
     * @return array 冻结的文件ID集合
     */
    public static function frozenDocIdMap(array $draftIds)
    {
        $draftIds = array_values(array_unique(array_filter(array_map('intval', $draftIds))));
        if (empty($draftIds)) {
            return [];
        }
        self::ensureTables();
        try {
            $rows = self::table()
                ->whereIn('draft_id', $draftIds)
                ->whereIn('status', [self::STATUS_PENDING, self::STATUS_REVIEWING,
                    self::STATUS_PENDING_RECYCLE, self::STATUS_ABOLISHED])
                ->whereNull('delete_time')
                ->column('draft_id');
        } catch (\Exception $e) {
            return [];
        }
        $map = [];
        foreach ($rows ?: [] as $id) {
            $map[(int) $id] = true;
        }
        return $map;
    }

    /**
     * 文件是否已正式废止（已废止状态）
     *
     * @param int $draftId
     * @return bool
     */
    public static function isDocAbolished($draftId)
    {
        self::ensureTables();
        try {
            $row = self::table()
                ->where('draft_id', (int) $draftId)
                ->where('status', self::STATUS_ABOLISHED)
                ->whereNull('delete_time')
                ->find();
            return $row ? true : false;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * 取全部「已废止 / 废止流程中」的文件ID集合
     *
     * GxP 文档列表用它把已废止文件从列表中剔除。
     *
     * @return array
     */
    public static function abolishedDocIds()
    {
        self::ensureTables();
        try {
            $rows = self::table()
                ->where('status', self::STATUS_ABOLISHED)
                ->whereNull('delete_time')
                ->column('draft_id');
            return array_values(array_unique(array_filter(array_map('intval', $rows ?: []))));
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * 该文件尚未废止的「下级文件」列表（用于提交前的强制校验）
     *
     * 需求 3.12：下级有文件没有废止时，该文件不允许废止。
     * 「已废止」的口径 = 已存在一条已废止的申请，或正在本次申请中一并废止。
     *
     * @param int   $draftId
     * @param array $willAbolish 本次一并废止的文件ID（通常 = 主文件 + 选中的下级）
     * @return array 未废止的下级文件
     */
    public static function unabolishedChildren($draftId, array $willAbolish = [])
    {
        $willAbolish = array_map('intval', $willAbolish);
        $pending = [];
        foreach (self::childDocs($draftId) as $c) {
            $cid = (int) $c['id'];
            if (in_array($cid, $willAbolish, true)) {
                continue;
            }
            if ($c['abolished'] === 1) {
                continue;
            }
            $pending[] = $c;
        }
        return $pending;
    }

    // ========================================================================
    // 发起废止申请
    // ========================================================================

    /**
     * 发起文件废止申请（含同步废止下级文件）
     *
     * 事务里做三件事：
     *   1) 写废止主表（一条申请，一份文件）
     *   2) 写废止明细表（主文件 + 同步废止的下级文件）
     *   3) 创建流程实例与首节点待办
     * 下游文件与主文件共用同一个流程实例，因此「审批流相同」。
     *
     * @param array  $mainDoc   主文件行（dms_doc_draft）
     * @param array  $opt       sync_child / child_ids / abolish_type_code / abolish_basis /
     *                          abolish_reason / abolish_type_source
     * @param int    $userId
     * @param string $userName
     * @return array ['code'=>int,'msg'=>string,'data'=>array]
     */
    public static function startApply(array $mainDoc, array $opt, $userId, $userName)
    {
        self::ensureTables();

        $mainId = (int) $mainDoc['id'];

        // ---------- 1. 重复校验 ----------
        $running = self::runningApplyOfDoc($mainId);
        if ($running) {
            return ['code' => 400, 'msg' => '该文件已存在进行中的废止申请（'
                . ($running['abolish_no'] ?: ('#' . $running['id'])) . '，状态：'
                . (isset(self::$statusText[$running['status']]) ? self::$statusText[$running['status']] : $running['status'])
                . '），请勿重复申请'];
        }

        // ---------- 2. 废止类型 ----------
        $typeCode   = isset($opt['abolish_type_code']) ? trim((string) $opt['abolish_type_code']) : '';
        $typeSource = isset($opt['abolish_type_source']) ? trim((string) $opt['abolish_type_source']) : 'dict';
        if ($typeCode === '') {
            return ['code' => 400, 'msg' => '请选择废止类型'];
        }
        if ($typeSource === 'hidden') {
            if (!isset(self::$hiddenTypes[$typeCode])) {
                return ['code' => 400, 'msg' => '废止类型不合法'];
            }
            $typeName = self::$hiddenTypes[$typeCode];
        } else {
            $typeRow = Db::name(self::TABLE_TYPE)
                ->where('type_code', $typeCode)
                ->where('status', 1)
                ->where('is_hidden', 0)
                ->find();
            if (!$typeRow) {
                return ['code' => 400, 'msg' => '废止类型不存在或已停用，请重新选择'];
            }
            $typeName = (string) $typeRow['type_name'];
        }

        // ---------- 3. 同步废止的下级文件 ----------
        $syncChild = !empty($opt['sync_child']);
        $childIds  = [];
        if ($syncChild && !empty($opt['child_ids']) && is_array($opt['child_ids'])) {
            $childIds = array_values(array_unique(array_filter(array_map('intval', $opt['child_ids']))));
        }

        $childDocs = [];
        if (!empty($childIds)) {
            $rows = Db::name('dms_doc_draft')
                ->whereIn('id', $childIds)
                ->where('status', 'effective')
                ->whereNull('delete_time')
                ->field('id, doc_code, doc_name, doc_type, doc_version, expected_effect_date')
                ->select();
            $found = [];
            foreach ($rows as $r) {
                $found[(int) $r['id']] = $r;
            }
            foreach ($childIds as $cid) {
                if (!isset($found[$cid])) {
                    return ['code' => 400, 'msg' => '待同步废止的下级文件（ID ' . $cid . '）不存在或未生效'];
                }
                $childDocs[] = $found[$cid];
            }
        }

        // 需求 3.12：下级有文件没有废止时，该文件不允许废止
        $willAbolish = array_merge([$mainId], $childIds);
        $unabolished = self::unabolishedChildren($mainId, $willAbolish);
        if (!empty($unabolished)) {
            $names = [];
            foreach ($unabolished as $u) {
                $names[] = ($u['doc_code'] ? $u['doc_code'] . ' ' : '') . $u['doc_name'];
            }
            return [
                'code' => 400,
                'msg'  => '该文件存在尚未废止的下级文件（' . implode('、', $names)
                    . '），下级文件未全部废止时不允许废止该文件，请勾选「同步废止下级文件」',
                'data' => ['unabolished_children' => $unabolished],
            ];
        }

        // ---------- 4. 流程定义与首节点 ----------
        $workflow = ProductionBatchFlowService::findWorkflow(self::WORKFLOW_CODE);
        if (!$workflow) {
            return ['code' => 404, 'msg' => '审批流程 ' . self::WORKFLOW_CODE . ' 不存在，请联系管理员'];
        }
        if ((int) $workflow['status'] !== 1) {
            return ['code' => 400, 'msg' => '审批流程「' . $workflow['workflow_name'] . '」未发布或已停用'];
        }
        $version = Db::name('workflow_version')
            ->where('workflow_id', (int) $workflow['id'])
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
        $firstAssignees = ProductionBatchFlowService::assigneeIdsOf($firstNode);
        if (empty($firstAssignees)) {
            return ['code' => 400,
                'msg' => '流程首节点「' . $firstNode['node_name'] . '」未配置审批人员，请先在流程管理中完善'];
        }

        $now   = date('Y-m-d H:i:s');
        $basis = isset($opt['abolish_basis']) ? trim((string) $opt['abolish_basis']) : '';
        $reason = isset($opt['abolish_reason']) ? trim((string) $opt['abolish_reason']) : '';

        $createdIds = [];

        Db::startTrans();
        try {
            // 4.1 主表
            $abolishNo = 'AB' . date('YmdHis') . str_pad((string) mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);
            $abolishId = (int) self::table()->insertGetId([
                'abolish_no'          => $abolishNo,
                'draft_id'            => $mainId,
                'doc_code'            => (string) $mainDoc['doc_code'],
                'doc_name'            => (string) $mainDoc['doc_name'],
                'doc_type'            => (string) $mainDoc['doc_type'],
                'doc_version'         => (string) $mainDoc['doc_version'],
                'effect_date'         => $mainDoc['expected_effect_date'] ?: null,
                'abolish_type_code'   => $typeCode,
                'abolish_type_name'   => $typeName,
                'abolish_type_source' => $typeSource === 'hidden' ? 'hidden' : 'dict',
                'abolish_basis'       => mb_substr($basis, 0, 500),
                'abolish_reason'      => $reason,
                'applicant_id'        => (int) $userId,
                'applicant_name'      => (string) $userName,
                'apply_time'          => $now,
                'sync_child'          => $syncChild ? 1 : 0,
                'child_count'         => count($childDocs),
                'status'              => self::STATUS_PENDING,
                'workflow_instance_id'=> 0,
                'current_handler'     => $firstNode['node_name'],
                'create_time'         => $now,
                'update_time'         => $now,
            ]);
            $createdIds[] = $abolishId;

            // 4.2 明细：主文件 + 下级文件
            $items = array_merge([$mainDoc], $childDocs);
            $isMainFirst = true;
            foreach ($items as $doc) {
                self::itemTable()->insert([
                    'abolish_id'   => $abolishId,
                    'draft_id'     => (int) $doc['id'],
                    'doc_code'     => (string) $doc['doc_code'],
                    'doc_name'     => (string) $doc['doc_name'],
                    'doc_type'     => (string) $doc['doc_type'],
                    'doc_version'  => (string) $doc['doc_version'],
                    'effect_date'  => $doc['expected_effect_date'] ?: null,
                    'is_main'      => $isMainFirst ? 1 : 0,
                    'item_status'  => 'pending',
                    'create_time'  => $now,
                    'update_time'  => $now,
                ]);
                $isMainFirst = false;
            }

            // 4.3 流程实例（主文件一份实例，下级文件共用）
            $title = '【文件废止申请】' . ($mainDoc['doc_code'] ? $mainDoc['doc_code'] . ' ' : '') . $mainDoc['doc_name']
                . (count($childDocs) > 0 ? '（同步废止 ' . count($childDocs) . ' 份下级文件）' : '');
            $instanceCode = 'ABW' . date('YmdHis') . str_pad((string) mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);

            $instanceId = (int) Db::name('workflow_instance')->insertGetId([
                'instance_code'   => $instanceCode,
                'workflow_id'     => (int) $workflow['id'],
                'version_id'      => $version ? (int) $version['id'] : 0,
                'business_type'   => self::BUSINESS_TYPE,
                'business_id'     => $abolishId,
                'business_title'  => mb_substr($title, 0, 200),
                'initiator_id'    => (int) $userId,
                'initiator_name'  => (string) $userName,
                'status'          => 'running',
                'current_node_id' => (int) $firstNode['id'],
                'start_time'      => $now,
                'create_time'     => $now,
                'update_time'     => $now,
            ]);

            $nameMap = [];
            $users = Db::name('tms_user')->whereIn('id', $firstAssignees)->field('id, real_name, username')->select();
            foreach ($users as $u) {
                $nameMap[(int) $u['id']] = $u['real_name'] ?: $u['username'];
            }
            foreach ($firstAssignees as $uid) {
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
                'remark'        => '发起文件废止申请：' . $mainDoc['doc_code'] . ' ' . $mainDoc['doc_name']
                    . '，废止类型：' . $typeName
                    . (count($childDocs) > 0 ? '，同步废止 ' . count($childDocs) . ' 份下级文件' : ''),
                'create_time'   => $now,
            ]);

            self::table()->where('id', $abolishId)->update([
                'workflow_instance_id' => $instanceId,
                'update_time'          => $now,
            ]);

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[DocAbolishFlowService startApply] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '发起废止申请失败：' . $e->getMessage()];
        }

        // 审计留痕（起草审计表按 draft_id 维度记录，便于在文件审计中看到废止动作）
        try {
            $auditIds = array_merge([$mainId], $childIds);
            foreach ($auditIds as $did) {
                \app\dms\model\DocDraftAuditModel::addLog(
                    $did, 'submit_abolish', '发起文件废止申请：' . $abolishNo,
                    json_encode(['status' => 'effective'], JSON_UNESCAPED_UNICODE),
                    json_encode(['status' => 'abolish_pending'], JSON_UNESCAPED_UNICODE),
                    '废止类型：' . $typeName, $userId, $userName, $mainDoc['doc_code'], $mainDoc['doc_version']
                );
            }
        } catch (\Exception $e) {
            \think\Log::warning('[DocAbolishFlowService startApply] 审计写入失败: ' . $e->getMessage());
        }

        return [
            'code' => 200,
            'msg'  => '废止申请已提交，等待审核（状态：待审核）',
            'data' => [
                'abolish_id'    => $abolishId,
                'abolish_no'    => $abolishNo,
                'instance_id'   => $instanceId,
                'instance_code' => $instanceCode,
                'first_node'    => $firstNode['node_name'],
                'status'        => self::STATUS_PENDING,
                'status_text'   => self::$statusText[self::STATUS_PENDING],
                'child_count'   => count($childDocs),
            ],
        ];
    }

    // ========================================================================
    // 审批处理
    // ========================================================================

    /**
     * 处理一条废止审批任务
     *
     * 签名在前、状态流转在后：密码错误不产生任何业务副作用
     * （与 DocDraft::handleApproval 保持同一合规口径）。
     *
     * @param int    $taskId
     * @param int    $userId
     * @param string $userName
     * @param string $action   pass|reject
     * @param string $opinion
     * @param string $password 签名密码
     * @return array
     */
    public static function handleTask($taskId, $userId, $userName, $action, $opinion = '', $password = '')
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
            return ['code' => 400, 'msg' => '该任务不属于文件废止业务'];
        }
        // 只有当流程走到本节点时才允许处理，避免「点进去审批不了」
        if ((int) $instance['current_node_id'] !== (int) $task['node_id']) {
            return ['code' => 400, 'msg' => '流程尚未流转到该节点，请等待前置节点完成审批'];
        }

        $abolish = self::table()->where('id', (int) $instance['business_id'])->find();
        if (!$abolish) {
            return ['code' => 404, 'msg' => '废止申请不存在'];
        }

        if ($action === 'reject' && mb_strlen(trim($opinion)) < 2) {
            return ['code' => 400, 'msg' => '退回必须填写原因'];
        }

        // ---------- 电子签名（每个节点都必须签名） ----------
        if (trim((string) $password) === '') {
            return ['code' => 400, 'msg' => '审批需完成电子签名，请输入签名密码', 'need_sign' => true];
        }
        $sign = self::signApproval($abolish, $action, $opinion, (string) $password, (int) $taskId);
        if (!is_array($sign) || (int) $sign['code'] !== 200) {
            return [
                'code'      => isset($sign['code']) ? $sign['code'] : 400,
                'msg'       => isset($sign['msg']) ? $sign['msg'] : '电子签名失败，审批未执行',
                'need_sign' => true,
            ];
        }
        $sig = $sign['data'];

        $node     = Db::name('workflow_node')->where('id', (int) $task['node_id'])->find();
        $nodeName = $node ? $node['node_name'] : '';
        $now      = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            if ($action === 'reject') {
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
                    'node_name'     => $nodeName,
                    'action'        => 'reject',
                    'operator_id'   => (int) $userId,
                    'operator_name' => (string) $userName,
                    'remark'        => '废止申请退回：' . $opinion . '（签名编号 ' . $sig['signature_no'] . '）',
                    'create_time'   => $now,
                ]);

                self::table()->where('id', (int) $abolish['id'])->update([
                    'status'          => self::STATUS_REJECTED,
                    'current_handler' => '',
                    'update_time'     => $now,
                ]);
                self::itemTable()->where('abolish_id', (int) $abolish['id'])->update([
                    'item_status' => self::STATUS_REJECTED,
                    'update_time' => $now,
                ]);

                Db::commit();
            } else {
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
                    'remark'        => ($opinion ?: '审批通过') . '（签名编号 ' . $sig['signature_no'] . '）',
                    'create_time'   => $now,
                ]);

                // 流程进入「审核中」（首节点通过后即不再是待审核）
                self::table()->where('id', (int) $abolish['id'])->update([
                    'status'      => self::STATUS_REVIEWING,
                    'update_time' => $now,
                ]);

                $remain = Db::name('workflow_task')
                    ->where('instance_id', (int) $task['instance_id'])
                    ->where('node_id', (int) $task['node_id'])
                    ->where('status', 'pending')
                    ->count();

                Db::commit();
            }
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[DocAbolishFlowService handleTask] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '审批失败：' . $e->getMessage()];
        }

        if ($action === 'reject') {
            return ['code' => 200, 'msg' => '废止申请已退回，可修改后重新发起'];
        }

        if ($remain > 0) {
            return ['code' => 200, 'msg' => '审批通过，等待同节点其他审批人处理（签名编号 ' . $sig['signature_no'] . '）'];
        }

        return self::advance((int) $task['instance_id'], (int) $task['node_id'], $userId, $userName);
    }

    /**
     * 流转到下一审批节点；无下一节点则整条流程完成（触发废止生效）
     *
     * @param int    $instanceId
     * @param int    $currentNodeId
     * @param int    $userId
     * @param string $userName
     * @return array
     */
    public static function advance($instanceId, $currentNodeId, $userId = 0, $userName = '')
    {
        $instance = Db::name('workflow_instance')->where('id', (int) $instanceId)->find();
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

        $now       = date('Y-m-d H:i:s');
        $abolishId = (int) $instance['business_id'];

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

                self::table()->where('id', $abolishId)->update([
                    'current_handler' => $next['node_name'],
                    'update_time'     => $now,
                ]);

                Db::commit();
            } catch (\Exception $e) {
                Db::rollback();
                \think\Log::error('[DocAbolishFlowService advance] ' . $e->getMessage());
                return ['code' => 500, 'msg' => '流程流转失败：' . $e->getMessage()];
            }

            return ['code' => 200, 'msg' => '审批通过，已流转至「' . $next['node_name'] . '」'];
        }

        // 所有节点通过 → 完成：落地废止结果
        return self::complete($instanceId, $userId, $userName);
    }

    /**
     * 流程全部通过：按是否有签收记录决定「待回收」还是「已废止」
     *
     * @param int    $instanceId
     * @param int    $userId
     * @param string $userName
     * @return array
     */
    public static function complete($instanceId, $userId = 0, $userName = '')
    {
        $instance = Db::name('workflow_instance')->where('id', (int) $instanceId)->find();
        if (!$instance) {
            return ['code' => 404, 'msg' => '流程实例不存在'];
        }
        $abolishId = (int) $instance['business_id'];
        $abolish   = self::table()->where('id', $abolishId)->find();
        if (!$abolish) {
            return ['code' => 404, 'msg' => '废止申请不存在'];
        }

        $now = date('Y-m-d H:i:s');

        $result = self::applyAbolishOnPass($abolishId);

        Db::startTrans();
        try {
            Db::name('workflow_instance')->where('id', (int) $instanceId)->update([
                'status'      => 'completed',
                'end_time'    => $now,
                'update_time' => $now,
            ]);

            Db::name('workflow_log')->insert([
                'instance_id'   => (int) $instanceId,
                'action'        => 'complete',
                'operator_id'   => (int) $userId,
                'operator_name' => (string) $userName,
                'remark'        => $result['msg'],
                'create_time'   => $now,
            ]);

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[DocAbolishFlowService complete] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '流程完成处理失败：' . $e->getMessage()];
        }

        return [
            'code' => 200,
            'msg'  => $result['msg'],
            'data' => [
                'status'      => $result['status'],
                'status_text' => isset(self::$statusText[$result['status']]) ? self::$statusText[$result['status']] : $result['status'],
            ],
        ];
    }

    /**
     * 审批通过后的业务落地
     *
     * 逐份文件判断：
     *   · 有签收记录且在本次废止前尚未回收完毕 → 待回收（回收完成后转已废止）
     *   · 无签收记录 / 已全部回收               → 直接已废止
     *
     * 「从 GxP 文档列表消失」依赖 els_dms_doc_abolish.status = abolished，
     * GxP 列表查询时按该表剔除，因此这里只负责把状态落准。
     *
     * @param int $abolishId
     * @return array ['status'=>string,'msg'=>string,'has_sign'=>int]
     */
    public static function applyAbolishOnPass($abolishId)
    {
        $abolishId = (int) $abolishId;
        $abolish   = self::table()->where('id', $abolishId)->find();
        if (!$abolish) {
            return ['status' => '', 'msg' => '废止申请不存在', 'has_sign' => 0];
        }

        $now   = date('Y-m-d H:i:s');
        $items = self::itemTable()->where('abolish_id', $abolishId)->order('is_main desc, id asc')->select();

        $totalAll   = 0;
        $doneAll    = 0;
        $pendingCnt = 0;
        $hasSignAny = 0;

        Db::startTrans();
        try {
            foreach ($items as $item) {
                $docId = (int) $item['draft_id'];
                $info  = self::recycleInfo($docId);
                $total = (int) $info['total_count'];
                $done  = (int) $info['recycled_count'];
                $pending = (int) $info['pending_count'];

                if ($total > 0) {
                    $hasSignAny = 1;
                }

                $totalAll += $total;
                $doneAll  += min($done, $total);

                if ($pending > 0) {
                    // 还有未回收的纸质副本 → 待回收
                    $pendingCnt++;
                    self::itemTable()->where('id', (int) $item['id'])->update([
                        'sign_total'   => $total,
                        'recycle_done' => $done,
                        'item_status'  => self::STATUS_PENDING_RECYCLE,
                        'update_time'  => $now,
                    ]);
                } else {
                    // 无签收记录，或签收副本已全部回收 → 直接废止
                    self::itemTable()->where('id', (int) $item['id'])->update([
                        'sign_total'   => $total,
                        'recycle_done' => $done,
                        'item_status'  => self::STATUS_ABOLISHED,
                        'abolish_time' => $now,
                        'update_time'  => $now,
                    ]);
                }
            }

            $status = $pendingCnt > 0 ? self::STATUS_PENDING_RECYCLE : self::STATUS_ABOLISHED;

            self::table()->where('id', $abolishId)->update([
                'status'          => $status,
                'current_handler' => '',
                'has_sign'        => $hasSignAny,
                'recycle_total'   => $totalAll,
                'recycle_done'    => $doneAll,
                'review_time'     => $now,
                'abolish_time'    => $status === self::STATUS_ABOLISHED ? $now : null,
                'update_time'     => $now,
            ]);

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[DocAbolishFlowService applyAbolishOnPass] ' . $e->getMessage());
            return ['status' => '', 'msg' => '废止结果写入失败：' . $e->getMessage(), 'has_sign' => 0];
        }

        if ($status === self::STATUS_ABOLISHED) {
            self::notifyApplicant($abolish, '文件废止已完成',
                '您的废止申请 ' . $abolish['abolish_no'] . '（' . $abolish['doc_code'] . ' ' . $abolish['doc_name']
                . '）审批已通过，且无需回收纸质副本，文件已废止并从 GxP 文档列表移除。');
            return [
                'status'   => $status,
                'msg'      => '审批全部通过：该文件无待回收的签收副本，已直接废止（状态：已废止）',
                'has_sign' => $hasSignAny,
            ];
        }

        self::notifyApplicant($abolish, '文件废止待回收',
            '您的废止申请 ' . $abolish['abolish_no'] . '（' . $abolish['doc_code'] . ' ' . $abolish['doc_name']
            . '）审批已通过，但原文件存在签收记录，请到「文件废止」模块点击「回收」完成纸质副本回收，'
            . '全部回收后文件将自动转为已废止。');

        return [
            'status'   => $status,
            'msg'      => '审批全部通过：原文件存在签收记录，状态已转为「待回收」，请完成纸质副本回收',
            'has_sign' => $hasSignAny,
        ];
    }

    // ========================================================================
    // 电子签名
    // ========================================================================

    /**
     * 废止审批电子签名（复用 els_xdms_signature，保证全系统验签口径一致）
     *
     * @param array  $abolish  废止申请行
     * @param string $action   pass|reject
     * @param string $opinion
     * @param string $password
     * @param int    $taskId
     * @return array
     */
    public static function signApproval(array $abolish, $action, $opinion, $password, $taskId = 0)
    {
        $userId = (int) (\think\Session::get('dms_user_id') ?: \think\Session::get('qrs_user_id') ?: 0);
        if ($userId <= 0) {
            return ['code' => 401, 'msg' => '未获取到签名人身份，请重新登录后再签名'];
        }

        $user = Db::name('tms_user')->where('id', $userId)->find();
        if (!$user) {
            return ['code' => 401, 'msg' => '签名人账号不存在'];
        }
        // §11.200 重新认证：签名必须重新输入密码，不得复用登录态
        if (!DmsSignService::checkPassword($password, $user['password'])) {
            return ['code' => 401, 'msg' => '签名密码错误，签名失败'];
        }

        $meaning = $action === 'pass' ? '废止审批-同意' : '废止审批-退回';
        $now     = date('Y-m-d H:i:s');

        // §11.70 内容哈希：绑定本次废止申请的关键要素，被篡改即可识别
        $contentHash = hash('sha256', implode('|', [
            (string) $abolish['abolish_no'],
            (string) $abolish['doc_code'],
            (string) $abolish['doc_version'],
            (string) $abolish['abolish_type_code'],
            (string) $abolish['abolish_reason'],
        ]));

        $manifest = [
            'signature_version' => '1.0',
            'biz_type'          => $action === 'pass' ? self::SIGN_BIZ_PASS : self::SIGN_BIZ_REJECT,
            'biz_id'            => (int) $abolish['id'],
            'task_id'           => (int) $taskId,
            'abolish_no'        => (string) $abolish['abolish_no'],
            'doc_code'          => (string) $abolish['doc_code'],
            'doc_name'          => (string) $abolish['doc_name'],
            'doc_version'       => (string) $abolish['doc_version'],
            'signer_id'         => $userId,
            'signer_account'    => $user['username'],
            'signer_name'       => $user['real_name'] ?: $user['username'],
            'meaning'           => $meaning,
            'opinion_hash'      => $opinion === '' ? '' : hash('sha256', $opinion),
            'auth_method'       => 'password',
            'content_hash'      => $contentHash,
            'algorithm'         => 'HMAC-SHA256',
            'sign_time'         => $now,
            'ip'                => self::clientIp(),
            'compliance'        => '21 CFR Part 11 / GMP',
        ];
        $manifestJson   = json_encode($manifest, JSON_UNESCAPED_UNICODE);
        $signatureValue = hash_hmac('sha256', $manifestJson . '|' . $contentHash,
            DmsSignService::SIGN_SALT . '|user:' . $userId);
        $signatureNo    = 'SIG' . date('YmdHis') . str_pad((string) mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);

        try {
            $signatureId = (int) Db::name('xdms_signature')->insertGetId([
                'signature_no'    => $signatureNo,
                'biz_type'        => $manifest['biz_type'],
                'biz_id'          => (int) $abolish['id'],
                'document_id'     => null,
                'version_id'      => null,
                'version_no'      => (string) $abolish['doc_version'],
                'signer_id'       => $userId,
                'signer_name'     => $manifest['signer_name'],
                'signer_title'    => null,
                'meaning'         => $meaning,
                'auth_method'     => 'password',
                'cert_no'         => null,
                'content_hash'    => $contentHash,
                'signature_value' => $signatureValue,
                'algorithm'       => 'HMAC-SHA256',
                'timestamp_token' => null,
                'manifest'        => $manifestJson,
                'ip'              => self::clientIp(),
                'device'          => mb_substr(isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '', 0, 200),
                'status'          => 1,
                'verify_result'   => 1,
                'verify_time'     => $now,
                'sign_time'       => $now,
                'create_time'     => $now,
            ]);
        } catch (\Exception $e) {
            \think\Log::error('[DocAbolishFlowService signApproval] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '电子签名写入失败：' . $e->getMessage()];
        }

        return [
            'code' => 200,
            'msg'  => '电子签名成功',
            'data' => [
                'signature_id' => $signatureId,
                'signature_no' => $signatureNo,
                'signer_name'  => $manifest['signer_name'],
                'meaning'      => $meaning,
                'sign_time'    => $now,
                'content_hash' => $contentHash,
            ],
        ];
    }

    // ========================================================================
    // 回收（复用文件回收口径）
    // ========================================================================

    /**
     * 回收概览：以「已签收的条码」为回收对象集合
     *
     * 与 DocRecycle::buildRecycleInfo 保持完全一致的口径（dms_doc_sign_log / dms_doc_recycle_log）
     * 保证「文件废止」与「文件回收」两个模块看到的是同一份进度。
     *
     * @param int $draftId
     * @return array
     */
    public static function recycleInfo($draftId)
    {
        $draftId = (int) $draftId;

        $signed = self::safeColumn('dms_doc_sign_log', $draftId);
        $recycled = self::safeColumn('dms_doc_recycle_log', $draftId);

        $total    = count($signed);
        $doneList = array_values(array_intersect($signed, $recycled));
        $done     = count($doneList);

        return [
            'has_sign'       => $total > 0,
            'total_count'    => $total,
            'recycled_count' => $done,
            'pending_count'  => $total - $done,
            'all_done'       => $total > 0 && $done >= $total,
            'recycled_barcodes' => $doneList,
            'pending_barcodes'  => array_values(array_diff($signed, $recycled)),
        ];
    }

    /**
     * 取某表某文件下的条码集合
     *
     * @param string $table
     * @param int    $draftId
     * @return array
     */
    private static function safeColumn($table, $draftId)
    {
        try {
            $rows = Db::name($table)->where('draft_id', (int) $draftId)->column('barcode');
        } catch (\Exception $e) {
            return [];
        }
        $rows = array_values(array_unique(array_filter(array_map('trim', $rows ?: []))));
        sort($rows);
        return $rows;
    }

    /**
     * 回收明细：逐份文件的回收进度
     *
     * @param int $abolishId
     * @return array
     */
    public static function itemRecycleDetail($abolishId)
    {
        $items = self::itemTable()->where('abolish_id', (int) $abolishId)->order('is_main desc, id asc')->select();
        $list  = [];
        foreach ($items as $item) {
            $info = self::recycleInfo((int) $item['draft_id']);
            $list[] = [
                'id'             => (int) $item['id'],
                'draft_id'       => (int) $item['draft_id'],
                'doc_code'       => (string) $item['doc_code'],
                'doc_name'       => (string) $item['doc_name'],
                'doc_type'       => (string) $item['doc_type'],
                'doc_version'    => (string) $item['doc_version'],
                'effect_date'    => $item['effect_date'] ? substr((string) $item['effect_date'], 0, 10) : '',
                'is_main'        => (int) $item['is_main'],
                'item_status'    => (string) $item['item_status'],
                'item_status_text' => isset(self::$itemStatusText[$item['item_status']])
                    ? self::$itemStatusText[$item['item_status']] : $item['item_status'],
                'sign_total'     => $info['total_count'],
                'recycle_done'   => $info['recycled_count'],
                'pending_count'  => $info['pending_count'],
                'all_done'       => $info['all_done'],
                'abolish_time'   => $item['abolish_time'] ?: '',
            ];
        }
        return $list;
    }

    /**
     * 某文件在废止流程中的回收进度同步（回收完成后自动转已废止）
     *
     * @param int $abolishId
     * @param int $draftId
     * @return array ['finished'=>bool,'msg'=>string]
     */
    public static function syncRecycleProgress($abolishId, $draftId)
    {
        $abolishId = (int) $abolishId;
        $draftId   = (int) $draftId;
        $now       = date('Y-m-d H:i:s');

        $info = self::recycleInfo($draftId);

        self::itemTable()
            ->where('abolish_id', $abolishId)
            ->where('draft_id', $draftId)
            ->update([
                'sign_total'   => (int) $info['total_count'],
                'recycle_done' => (int) $info['recycled_count'],
                'update_time'  => $now,
            ]);

        if ($info['pending_count'] > 0) {
            self::itemTable()
                ->where('abolish_id', $abolishId)
                ->where('draft_id', $draftId)
                ->whereNotIn('item_status', [self::STATUS_ABOLISHED])
                ->update(['item_status' => self::STATUS_PENDING_RECYCLE, 'update_time' => $now]);
            return ['finished' => false, 'msg' => ''];
        }

        // 该文件已回收完毕 → 已废止
        self::itemTable()
            ->where('abolish_id', $abolishId)
            ->where('draft_id', $draftId)
            ->update([
                'item_status'  => self::STATUS_ABOLISHED,
                'abolish_time' => $now,
                'update_time'  => $now,
            ]);

        // 汇总整张申请：所有文件都废止了才算整体已完成
        $items = self::itemTable()->where('abolish_id', $abolishId)->select();
        $totalAll = 0;
        $doneAll  = 0;
        $pending  = 0;
        foreach ($items as $it) {
            $i = self::recycleInfo((int) $it['draft_id']);
            $totalAll += (int) $i['total_count'];
            $doneAll  += (int) $i['recycled_count'];
            if ($it['item_status'] !== self::STATUS_ABOLISHED) {
                $pending++;
            }
        }

        $abolish = self::table()->where('id', $abolishId)->find();
        if (!$abolish) {
            return ['finished' => false, 'msg' => ''];
        }

        if ($pending === 0) {
            self::table()->where('id', $abolishId)->update([
                'status'                => self::STATUS_ABOLISHED,
                'recycle_total'         => $totalAll,
                'recycle_done'          => $doneAll,
                'recycle_finished_time' => $now,
                'abolish_time'          => $now,
                'update_time'           => $now,
            ]);
            self::notifyApplicant($abolish, '文件废止已完成',
                '废止申请 ' . $abolish['abolish_no'] . '（' . $abolish['doc_code'] . ' ' . $abolish['doc_name']
                . '）的纸质副本已全部回收，文件状态已转为「已废止」，并从 GxP 文档列表移除。');
            return ['finished' => true, 'msg' => '全部回收完成，文件已废止'];
        }

        self::table()->where('id', $abolishId)->update([
            'recycle_total' => $totalAll,
            'recycle_done'  => $doneAll,
            'update_time'   => $now,
        ]);
        return ['finished' => false, 'msg' => '该文件已回收完成，但同批还有其它文件未回收完成'];
    }

    // ========================================================================
    // 工具
    // ========================================================================

    /**
     * 站内通知申请人（复用 els_xdms_notification）
     *
     * @param array  $abolish
     * @param string $title
     * @param string $content
     * @return void
     */
    private static function notifyApplicant(array $abolish, $title, $content)
    {
        try {
            Db::name('xdms_notification')->insert([
                'user_id'     => (int) $abolish['applicant_id'],
                'user_name'   => (string) $abolish['applicant_name'],
                'notify_type' => 'system',
                'title'       => $title,
                'content'     => $content,
                'biz_type'    => self::BUSINESS_TYPE,
                'biz_id'      => (int) $abolish['id'],
                'link_url'    => '/dms/doc_abolish/index',
                'is_read'     => 0,
                'priority'    => 'normal',
                'channel'     => 'site',
                'send_status' => 'sent',
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Exception $e) {
            \think\Log::warning('[DocAbolishFlowService notify] ' . $e->getMessage());
        }
    }

    /**
     * 客户端 IP
     *
     * @return string
     */
    private static function clientIp()
    {
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            return trim($parts[0]);
        }
        return isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
    }
}
