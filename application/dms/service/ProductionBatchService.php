<?php
namespace app\dms\service;

use think\Db;

/**
 * 生产批记录业务服务
 *
 * 承载列表、模板下拉、编号生成、增删改等纯业务逻辑，
 * 控制器只做参数校验与响应封装，便于后续在别处复用。
 *
 * Class ProductionBatchService
 * @package app\dms\service
 */
class ProductionBatchService
{
    /** 记录表名（不含前缀） */
    const TABLE = 'dms_production_batch_record';

    /**
     * 拼接带前缀的表名
     *
     * 为什么需要：本项目的表名一律带 els_ 前缀，Db::name() 会自动补前缀，
     * 但 Doc::name() 会按模型推断主键，遇到「业务键不是主键」的表（如 doc_id）会被误判。
     * 这类表只能走 Db::table() 并用真实表名，因此统一由这里补前缀。
     *
     * @param string $table 不含前缀的表名
     * @return string
     */
    public static function prefix($table)
    {
        $prefix = config('database.prefix');
        return ($prefix ? $prefix : '') . $table;
    }

    /**
     * 记录编号：所选批记录模板文档编号 + YYYYMM + 4 位流水号
     *
     * 流水号在每个「模板编号 + 年月」维度内独立递增，从 0001 开始。
     * 采用表内最大流水号 +1 的方式，并按 10000 取模以兼容极端情况。
     *
     * @param string $docCode 模板文档编号
     * @param string $yearMonth 年月，格式 YYYYMM；不传取当前月
     * @return string
     */
    public static function generateRecordNo($docCode, $yearMonth = '')
    {
        $docCode = trim((string) $docCode);
        if ($yearMonth === '') {
            $yearMonth = date('Ym');
        }

        $prefix = $docCode . $yearMonth;

        // 取同前缀下最大记录编号，按其流水段 +1
        $maxNo = Db::name(self::TABLE)
            ->where('record_no', 'like', $prefix . '%')
            ->order('record_no desc')
            ->value('record_no');

        $serial = 1;
        if ($maxNo && strpos($maxNo, $prefix) === 0) {
            $tail = substr($maxNo, strlen($prefix));
            if ($tail !== '' && ctype_digit($tail)) {
                $serial = (int) $tail + 1;
            }
        }

        // 极端情况下（并发/历史脏数据）顺延到第一个未被占用的号
        for ($i = 0; $i < 10000; $i++) {
            $candidate = $prefix . str_pad((string) ($serial + $i), 4, '0', STR_PAD_LEFT);
            $exists = Db::name(self::TABLE)->where('record_no', $candidate)->count();
            if (!$exists) {
                return $candidate;
            }
        }

        return $prefix . str_pad((string) mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);
    }

    /**
     * 批记录模板下拉数据源
     *
     * 数据口径：GxP 文档中「批记录」类文档 —— 已生效、未删除，且分类为
     * 「批生产记录模板 / 批包装记录模板」或文档类型为 record。
     *
     * @param string $keyword 按文档名称或编号模糊搜索
     * @param int    $limit
     * @return array
     */
    public static function templateOptions($keyword = '', $limit = 200)
    {
        $query = Db::name('dms_doc_draft')
            ->where('status', 'effective')
            ->whereNull('delete_time')
            ->where('doc_code', '<>', '')
            ->where(function ($q) {
                $q->where('doc_type', 'record')
                  ->whereOr('category_name', 'like', '%批记录%')
                  ->whereOr('category_name', 'like', '%批生产记录%')
                  ->whereOr('category_name', 'like', '%批包装记录%')
                  ->whereOr('doc_name', 'like', '%批记录%');
            });

        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->where('doc_name', 'like', '%' . $keyword . '%')
                  ->whereOr('doc_code', 'like', '%' . $keyword . '%');
            });
        }

        $rows = $query
            ->field('id, doc_code, doc_name, doc_version, category_name, doc_type, expected_effect_date')
            ->order('update_time desc, id desc')
            ->limit($limit)
            ->select();

        $list = [];
        foreach ($rows as $r) {
            $list[] = [
                'id'            => (int) $r['id'],
                'doc_code'      => $r['doc_code'],
                'doc_name'      => $r['doc_name'],
                'doc_version'   => $r['doc_version'],
                'category_name' => $r['category_name'] ?: '',
                'label'         => $r['doc_code'] . ' ' . $r['doc_name'],
            ];
        }
        return $list;
    }

    /**
     * 取单条模板（校验存在且已生效）
     *
     * @param int $templateId
     * @return array|null
     */
    public static function findTemplate($templateId)
    {
        return Db::name('dms_doc_draft')
            ->where('id', (int) $templateId)
            ->where('status', 'effective')
            ->whereNull('delete_time')
            ->find() ?: null;
    }

    /**
     * 记录发放对象下拉数据源（用户数据）
     *
     * 数据口径：els_tms_user 中启用（status=1）且未删除（is_deleted=0）的用户，
     * 关联 els_department 带出部门名称，便于同名用户区分。
     * 与 DMS 模块内审批流人员选择（DocCategory::getUserList）口径保持一致。
     *
     * @param string $keyword 按姓名 / 用户名 / 部门名模糊搜索
     * @param int    $limit
     * @return array
     */
    public static function userOptions($keyword = '', $limit = 100)
    {
        $query = Db::name('tms_user')
            ->alias('u')
            ->join('els_department d', 'u.department_id = d.id', 'LEFT')
            ->where('u.status', 1)
            ->where('u.is_deleted', 0);

        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->where('u.real_name', 'like', '%' . $keyword . '%')
                  ->whereOr('u.username', 'like', '%' . $keyword . '%')
                  ->whereOr('d.department_name', 'like', '%' . $keyword . '%');
            });
        }

        $rows = $query
            ->field('u.id, u.real_name, u.username, u.department_id, d.department_name')
            ->order('d.department_name asc, u.id asc')
            ->limit($limit)
            ->select();

        $list = [];
        foreach ($rows as $r) {
            $name = $r['real_name'] ?: $r['username'];
            $list[] = [
                'id'              => (int) $r['id'],
                'real_name'       => $r['real_name'] ?: '',
                'username'        => $r['username'] ?: '',
                'department_id'   => (int) $r['department_id'],
                'department_name' => $r['department_name'] ?: '',
                'label'           => $name,
            ];
        }
        return $list;
    }

    /**
     * 取单个发放对象用户（校验存在且启用）
     *
     * @param int $userId
     * @return array|null
     */
    public static function findUser($userId)
    {
        $row = Db::name('tms_user')
            ->where('id', (int) $userId)
            ->where('status', 1)
            ->where('is_deleted', 0)
            ->field('id, real_name, username')
            ->find();
        return $row ?: null;
    }

    /**
     * 分页查询生产批记录列表
     *
     * @param array $params keyword/status/date_from/date_to/page/limit
     * @return array ['list'=>[], 'total'=>int]
     */
    public static function getList(array $params = [])
    {
        $page   = isset($params['page']) ? max(1, (int) $params['page']) : 1;
        $limit  = isset($params['limit']) ? max(1, (int) $params['limit']) : 20;

        // 统计总数与取列表必须各自持有独立的查询对象。
        // ThinkPHP 5 中同一个 Query 实例执行 count() 后再 select()，
        // 内部的 buildSql 缓存会导致过滤条件丢失（实测 status 过滤时
        // total=1 却返回了全部记录），因此这里用闭包分别构造。
        $buildQuery = function () use ($params) {
            $query = Db::name(self::TABLE)->whereNull('delete_time');

            if (!empty($params['keyword'])) {
                $kw = trim($params['keyword']);
                $query->where(function ($q) use ($kw) {
                    $q->where('record_no', 'like', '%' . $kw . '%')
                      ->whereOr('batch_no', 'like', '%' . $kw . '%')
                      ->whereOr('product_name', 'like', '%' . $kw . '%')
                      ->whereOr('template_name', 'like', '%' . $kw . '%')
                      ->whereOr('create_user_name', 'like', '%' . $kw . '%');
                });
            }

            if (!empty($params['status'])) {
                $query->where('status', $params['status']);
            }

            if (!empty($params['date_from'])) {
                $query->where('create_time', '>=', $params['date_from'] . ' 00:00:00');
            }
            if (!empty($params['date_to'])) {
                $query->where('create_time', '<=', $params['date_to'] . ' 23:59:59');
            }

            return $query;
        };

        $total = (int) $buildQuery()->count();
        $rows  = $buildQuery()->order('id desc')
            ->page($page, $limit)
            ->select();

        $statusText = ProductionBatchFlowService::$statusText;
        $printStatusText = ProductionBatchFlowService::$printStatusText;
        $reprintStatusText = ProductionBatchFlowService::$reprintStatusText;
        $list = [];
        foreach ($rows as $r) {
            $status = $r['status'];
            $printStatus = $r['print_status'] ?: ProductionBatchFlowService::PRINT_IDLE;
            $reprintStatus = $r['reprint_status'] ?: ProductionBatchFlowService::REPRINT_IDLE;

            // 操作按钮可见性统一由后端裁定：
            // - 主状态控制 提交审核/编辑/删除
            // - 打印授权状态控制 申请打印/打印
            // - 补打授权状态控制 补打申请/补打（与打印授权互相独立）
            // - 只要审批全部通过（已审核待发放）就有打印日志可看
            $canPrintArea = ($status === ProductionBatchFlowService::STATUS_PENDING_ISSUE);

            $list[] = [
                'id'              => (int) $r['id'],
                'record_no'       => $r['record_no'],
                'batch_no'        => $r['batch_no'],
                'product_name'    => $r['product_name'],
                'product_batch_qty' => $r['product_batch_qty'],
                'template_id'     => (int) $r['template_id'],
                'template_code'   => $r['template_code'],
                'template_name'   => $r['template_name'],
                'template_version' => $r['template_version'],
                'status'          => $status,
                'status_text'     => isset($statusText[$status]) ? $statusText[$status] : $status,
                'print_status'    => $printStatus,
                'print_status_text' => isset($printStatusText[$printStatus]) ? $printStatusText[$printStatus] : $printStatus,
                'print_total'     => (int) $r['print_total'],
                'reprint_status'  => $reprintStatus,
                'reprint_status_text' => isset($reprintStatusText[$reprintStatus]) ? $reprintStatusText[$reprintStatus] : $reprintStatus,
                'reprint_pages'   => $r['reprint_pages'] ?: '',
                'reprint_remark'  => $r['reprint_remark'] ?: '',
                'reprint_total'   => (int) $r['reprint_total'],
                'reprint_apply_time' => $r['reprint_apply_time'] ?: '',
                'reprint_apply_user_name' => $r['reprint_apply_user_name'] ?: '',
                'create_user_name' => $r['create_user_name'],
                'create_time'     => $r['create_time'] ?: '',
                'submit_time'     => $r['submit_time'] ?: '',
                'audit_time'      => $r['audit_time'] ?: '',
                'print_apply_time' => $r['print_apply_time'] ?: '',
                'print_apply_user_name' => $r['print_apply_user_name'] ?: '',
                'remark'          => $r['remark'] ?: '',
                'issue_target_id' => (int) $r['issue_target_id'],
                'issue_target_name' => $r['issue_target_name'] ?: '',
                'can_submit'      => $status === ProductionBatchFlowService::STATUS_PENDING_REVIEW,
                'can_edit'        => $status === ProductionBatchFlowService::STATUS_PENDING_REVIEW,
                'can_delete'      => $status === ProductionBatchFlowService::STATUS_PENDING_REVIEW,
                // 已审核待发放 且 未申请/未授权时显示「申请打印」
                'can_apply_print' => $canPrintArea && $printStatus === ProductionBatchFlowService::PRINT_IDLE,
                // 已获得打印授权时显示「打印」
                'can_print'       => $canPrintArea && $printStatus === ProductionBatchFlowService::PRINT_AUTHORIZED,
                // 打印申请审批中：展示状态，不提供操作
                'print_applying'  => $canPrintArea && $printStatus === ProductionBatchFlowService::PRINT_APPLYING,
                // 补打：已审核待发放 + 补打状态决定按钮
                'can_apply_reprint' => $canPrintArea && $reprintStatus === ProductionBatchFlowService::REPRINT_IDLE,
                'can_reprint'       => $canPrintArea && $reprintStatus === ProductionBatchFlowService::REPRINT_AUTHORIZED,
                'reprint_applying'  => $canPrintArea && $reprintStatus === ProductionBatchFlowService::REPRINT_APPLYING,
                // 待打印任务处理人：审批已通过的打印/补打申请，处理人就该去执行打印。
                // 与受控打印列表的任务判定保持一致（同一套「处理人 = 首节点审批人」口径）。
                'print_task_pending'   => $canPrintArea
                    && $printStatus === ProductionBatchFlowService::PRINT_AUTHORIZED,
                'reprint_task_pending' => $canPrintArea
                    && $reprintStatus === ProductionBatchFlowService::REPRINT_AUTHORIZED,
                'print_returned'  => !empty($r['print_returned']) ? 1 : 0,
                'reprint_returned' => !empty($r['reprint_returned']) ? 1 : 0,
                'can_recycle'     => $canPrintArea,
                // 有打印或补打历史才显示「打印日志」
                'can_view_print_log' => ((int) $r['print_total'] > 0 || (int) $r['reprint_total'] > 0),
            ];
        }

        // 待打印/待补打任务的处理人姓名整批只查一次，避免逐行打库
        $taskHandler = self::taskHandlerNames(true);
        foreach ($list as &$item) {
            $item['print_task_handler']   = $item['print_task_pending'] ? $taskHandler : '';
            $item['reprint_task_handler'] = $item['reprint_task_pending'] ? $taskHandler : '';
        }
        unset($item);

        return ['list' => $list, 'total' => $total];
    }

    /**
     * 待打印/待补打任务的处理人姓名串（用于列表提示「谁去打印」）
     *
     * @param bool $enabled 是否处于待执行状态
     * @return string
     */
    private static function taskHandlerNames($enabled)
    {
        if (!$enabled) {
            return '';
        }
        // 每次列表请求最多查一次，结果在本请求内复用（静态变量只在同一次 PHP 请求内有效）
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        $cache = '';
        $ids = ProductionBatchFlowService::firstNodeAssigneeIds(
            ProductionBatchFlowService::DEFAULT_PRINT_WORKFLOW_CODE
        );
        if (empty($ids)) {
            $ids = ProductionBatchFlowService::firstNodeAssigneeIds(
                ProductionBatchFlowService::DEFAULT_REPRINT_WORKFLOW_CODE
            );
        }
        if ($ids) {
            $names = Db::name('tms_user')->whereIn('id', $ids)->column('real_name');
            $cache = implode('、', array_filter(array_map('strval', $names ?: [])));
        }
        return $cache;
    }

    /**
     * 详情
     *
     * @param int $id
     * @return array|null
     */
    public static function getDetail($id)
    {
        $row = Db::name(self::TABLE)
            ->where('id', (int) $id)
            ->whereNull('delete_time')
            ->find();
        if (!$row) {
            return null;
        }

        $statusText = ProductionBatchFlowService::$statusText;
        $printStatusText = ProductionBatchFlowService::$printStatusText;
        $reprintStatusText = ProductionBatchFlowService::$reprintStatusText;
        $row['status_text'] = isset($statusText[$row['status']]) ? $statusText[$row['status']] : $row['status'];
        $printStatus = $row['print_status'] ?: ProductionBatchFlowService::PRINT_IDLE;
        $row['print_status'] = $printStatus;
        $row['print_status_text'] = isset($printStatusText[$printStatus]) ? $printStatusText[$printStatus] : $printStatus;
        $reprintStatus = $row['reprint_status'] ?: ProductionBatchFlowService::REPRINT_IDLE;
        $row['reprint_status'] = $reprintStatus;
        $row['reprint_status_text'] = isset($reprintStatusText[$reprintStatus]) ? $reprintStatusText[$reprintStatus] : $reprintStatus;
        $row['id']              = (int) $row['id'];
        $row['template_id']     = (int) $row['template_id'];
        $row['issue_target_id'] = (int) $row['issue_target_id'];
        $row['workflow_id']     = (int) $row['workflow_id'];
        $row['workflow_instance_id'] = (int) $row['workflow_instance_id'];
        $row['print_workflow_instance_id'] = (int) $row['print_workflow_instance_id'];
        $row['reprint_workflow_instance_id'] = (int) $row['reprint_workflow_instance_id'];
        $row['print_total']     = (int) $row['print_total'];
        $row['reprint_total']   = (int) $row['reprint_total'];
        return $row;
    }

    /**
     * 打印记录列表（按记录ID）
     *
     * 展示口径：时间倒序，最新一次在最前。
     * 整份打印与补打共用一张日志表，用 print_type 区分。
     *
     * @param int $recordId
     * @return array
     */
    public static function getPrintLogs($recordId)
    {
        $rows = Db::name('dms_production_batch_print_log')
            ->where('record_id', (int) $recordId)
            ->order('id desc')
            ->select();

        $list = [];
        $seq = count($rows);
        foreach ($rows as $r) {
            $type = $r['print_type'] ?: 'print';
            $list[] = [
                'id'              => (int) $r['id'],
                'seq'             => $seq--,        // 第几次打印（倒序展示时依然按次数递减）
                'print_type'      => $type,
                'print_type_text' => $type === 'reprint' ? '补打' : '打印',
                'page_range'      => $r['page_range'] ?: '',
                'remark'          => $r['remark'] ?: '',
                'barcode'         => $r['barcode'] ?: '',
                'page_count'      => (int) $r['page_count'],
                'print_time'      => $r['print_time'] ?: '',
                'apply_user_name' => $r['apply_user_name'] ?: '',
                'print_user_name' => $r['print_user_name'] ?: '',
            ];
        }
        return $list;
    }

    /**
     * 签收记录列表（按记录ID）
     *
     * 数据来源：els_dms_production_batch_sign_log（扫码签收写入），
     * 左联 els_xdms_signature 带出电子签名编号，便于追溯。
     * 展示口径：时间倒序，最新一次在最前。
     *
     * @param int $recordId
     * @return array
     */
    public static function getSignLogs($recordId)
    {
        $rows = Db::name('dms_production_batch_sign_log')
            ->alias('s')
            ->join('els_xdms_signature sig', 's.signature_id = sig.id', 'LEFT')
            ->where('s.record_id', (int) $recordId)
            ->order('s.id desc')
            ->field('s.id, s.record_no, s.barcode, s.page_no, s.signer_name, s.sign_time, sig.signature_no')
            ->select();

        $list = [];
        $seq  = count($rows);
        foreach ($rows as $r) {
            $list[] = [
                'id'           => (int) $r['id'],
                'seq'          => $seq--,        // 第几次签收（倒序展示时依然按次数递减）
                'page_no'      => (int) $r['page_no'],
                'signer_name'  => $r['signer_name'] ?: '',
                'sign_time'    => $r['sign_time'] ?: '',
                'barcode'      => $r['barcode'] ?: '',
                'signature_no' => $r['signature_no'] ?: '',
            ];
        }
        return $list;
    }

    /**
     * 回收记录列表（按记录ID）
     *
     * @param int $recordId
     * @return array
     */
    public static function getRecycleLogs($recordId)
    {
        $rows = Db::name('dms_production_batch_recycle_log')
            ->where('record_id', (int) $recordId)
            ->order('id desc')
            ->select();

        $list = [];
        $seq  = count($rows);
        foreach ($rows as $r) {
            $list[] = [
                'id'                => (int) $r['id'],
                'seq'               => $seq--,
                'page_no'           => (int) $r['page_no'],
                'barcode'           => $r['barcode'] ?: '',
                'recycle_user_name' => $r['recycle_user_name'] ?: '',
                'recycle_time'      => $r['recycle_time'] ?: '',
            ];
        }
        return $list;
    }

    /**
     * 回收概览（是否有签收 / 需回收页数 / 待回收页数 / 已回收页码）
     *
     * @param int $recordId
     * @return array
     */
    public static function getRecycleInfo($recordId)
    {
        $recordId = (int) $recordId;

        // 签收的条码集合 = 需回收的「件」（补打件签收后也是独立的一件）
        $signBarcodes = Db::name('dms_production_batch_sign_log')
            ->where('record_id', $recordId)
            ->column('barcode');
        $signBarcodes = array_values(array_unique(array_filter(array_map('trim', $signBarcodes))));
        sort($signBarcodes);
        $hasSign = !empty($signBarcodes);

        // 已回收的条码集合
        $recycledBarcodes = Db::name('dms_production_batch_recycle_log')
            ->where('record_id', $recordId)
            ->column('barcode');
        $recycledBarcodes = array_values(array_unique(array_filter(array_map('trim', $recycledBarcodes))));
        sort($recycledBarcodes);

        // 待回收 = 签收 - 已回收
        $pendingBarcodes = array_values(array_diff($signBarcodes, $recycledBarcodes));

        $totalCount    = count($signBarcodes);
        // 已回收数按「签收条码中已回收的」计，避免把未签收的脏数据计入进度
        $recycledCount = count(array_intersect($signBarcodes, $recycledBarcodes));
        $pendingCount  = $totalCount - $recycledCount;

        return [
            'has_sign'          => $hasSign,
            'total_count'       => $totalCount,        // 需回收件数（已签收条码数）
            'recycled_barcodes' => $recycledBarcodes,  // 已回收条码（含可能的未签收脏数据）
            'pending_barcodes'  => $pendingBarcodes,   // 待回收条码
            'recycled_count'    => $recycledCount,     // 签收件中已回收数
            'pending_count'     => $pendingCount,      // 签收件中待回收数
            'all_done'          => $totalCount > 0 && $recycledCount >= $totalCount,
        ];
    }

    /**
     * 规范回收条码：PB{record_id}-P{page}[-R{seq}]
     *
     * 补打件的条码带 -R{seq}，与原件的 PB..-P.. 不同，可独立回收。
     * 回收记录统一存本规范格式，便于判重与进度统计。
     *
     * @param int $recordId
     * @param int $pageNo
     * @param int $reprintSeq 补打序号（0 表示原件）
     * @return string
     */
    public static function normalizeRecycleBarcode($recordId, $pageNo, $reprintSeq = 0)
    {
        $b = 'PB' . (int) $recordId . '-P' . str_pad((string) (int) $pageNo, 3, '0', STR_PAD_LEFT);
        if ((int) $reprintSeq > 0) {
            $b .= '-R' . (int) $reprintSeq;
        }
        return $b;
    }

    /**
     * 解析回收输入（条码或页码），返回 [页码, 补打序号, 错误信息]
     *
     * 兼容输入：
     *   1. 纯页码：3 / P3 / P003（默认原件，补打序号 0）
     *   2. 新短条码：PB{record_id}-P{page}，如 PB2-P003
     *   3. 补打新短条码：PB{record_id}-P{page}-R{seq}，如 PB2-P003-R2
     *   4. 旧长条码：{record_no}-P{page}，如 DOC-2026...-P003
     *   5. 补打旧长条码：{record_no}-P{page}-R{seq}
     *
     * @param string $input    输入内容
     * @param int    $recordId 当前记录ID（校验条码归属）
     * @param string $recordNo 当前记录编号（校验条码归属）
     * @return array [int $pageNo, int $reprintSeq, string $error]
     */
    public static function parseRecyclePageNo($input, $recordId, $recordNo)
    {
        $input = trim((string) $input);
        if ($input === '') {
            return [0, 0, '请输入条码或页码'];
        }

        // 1. 纯页码：3 / P3 / P003（原件）
        if (preg_match('/^P?(\d{1,4})$/i', $input, $m)) {
            return [(int) $m[1], 0, ''];
        }

        // 2. 补打新短条码：PB{record_id}-P{page}-R{seq}
        if (preg_match('/^PB(\d+)-P(\d+)-R(\d+)$/i', $input, $m)) {
            if ((int) $m[1] !== (int) $recordId) {
                return [0, 0, '条码对应的记录与当前记录不一致'];
            }
            return [(int) $m[2], (int) $m[3], ''];
        }

        // 3. 新短条码：PB{record_id}-P{page}
        if (preg_match('/^PB(\d+)-P(\d+)$/i', $input, $m)) {
            if ((int) $m[1] !== (int) $recordId) {
                return [0, 0, '条码对应的记录与当前记录不一致'];
            }
            return [(int) $m[2], 0, ''];
        }

        // 4. 补打旧长条码：{record_no}-P{page}-R{seq}
        if (preg_match('/^(.*)-P(\d+)-R(\d+)$/', $input, $m)) {
            $no = trim($m[1]);
            if ($no !== '' && $no !== (string) $recordNo) {
                return [0, 0, '条码对应的记录与当前记录不一致'];
            }
            return [(int) $m[2], (int) $m[3], ''];
        }

        // 5. 旧长条码：{record_no}-P{page}
        if (preg_match('/^(.*)-P(\d+)$/', $input, $m)) {
            $no = trim($m[1]);
            if ($no !== '' && $no !== (string) $recordNo) {
                return [0, 0, '条码对应的记录与当前记录不一致'];
            }
            return [(int) $m[2], 0, ''];
        }

        return [0, 0, '无法识别的条码格式'];
    }

    /**
     * 逐件回收：校验（已签收 + 未回收）并按条码写入回收记录
     *
     * @param int    $recordId   记录ID
     * @param int    $pageNo     页码
     * @param int    $reprintSeq 补打序号（0 表示原件）
     * @param int    $userId     回收人ID
     * @param string $userName   回收人姓名
     * @return array ['code'=>, 'msg'=>, 'data'=>]
     */
    public static function recyclePage($recordId, $pageNo, $reprintSeq, $userId, $userName)
    {
        $recordId   = (int) $recordId;
        $pageNo     = (int) $pageNo;
        $reprintSeq = (int) $reprintSeq;
        if ($recordId <= 0 || $pageNo <= 0) {
            return ['code' => 400, 'msg' => '参数错误：页码无效'];
        }

        $record = self::getDetail($recordId);
        if (!$record) {
            return ['code' => 404, 'msg' => '生产批记录不存在'];
        }

        // 规范条码（统一 PB 格式），用于判重与留痕
        $normBarcode = self::normalizeRecycleBarcode($recordId, $pageNo, $reprintSeq);

        // 校验已签收：该条码必须已签收（兼容新短码 PB… 与旧长码 {no}-P… 两种存法）
        $legacyBarcode = $record['record_no'] . '-P' . str_pad((string) $pageNo, 3, '0', STR_PAD_LEFT)
            . ($reprintSeq > 0 ? '-R' . $reprintSeq : '');
        $signed = Db::name('dms_production_batch_sign_log')
            ->where('record_id', $recordId)
            ->where(function ($q) use ($normBarcode, $legacyBarcode) {
                $q->where('barcode', $normBarcode)->whereOr('barcode', $legacyBarcode);
            })
            ->find();
        if (!$signed) {
            return ['code' => 400, 'msg' => '该条码尚未签收，无法回收'];
        }

        // 防重复回收：同一条码只回收一次（补打件与原件的条码不同，可分别回收）
        $exist = Db::name('dms_production_batch_recycle_log')
            ->where('record_id', $recordId)
            ->where('barcode', $normBarcode)
            ->find();
        if ($exist) {
            return ['code' => 400, 'msg' => '该条码对应的件已回收，请勿重复回收'];
        }

        $now = date('Y-m-d H:i:s');
        Db::name('dms_production_batch_recycle_log')->insert([
            'record_id'         => $recordId,
            'record_no'         => $record['record_no'],
            'page_no'           => $pageNo,
            'barcode'           => $normBarcode,
            'recycle_user_id'   => (int) $userId,
            'recycle_user_name' => $userName,
            'recycle_time'      => $now,
            'create_time'       => $now,
        ]);

        $info = self::getRecycleInfo($recordId);

        return [
            'code' => 200,
            'msg'  => '第 ' . $pageNo . ' 页' . ($reprintSeq > 0 ? '（补打 ' . $reprintSeq . '）' : '') . '回收成功',
            'data' => [
                'page_no'        => $pageNo,
                'reprint_seq'    => $reprintSeq,
                'barcode'        => $normBarcode,
                'recycled_count' => $info['recycled_count'],
                'pending_count'  => $info['pending_count'],
                'all_done'       => $info['all_done'],
            ],
        ];
    }

    /**
     * 校验新增/编辑入参
     *
     * @param array $data
     * @return array 错误信息列表，空数组表示通过
     */
    public static function validate(array $data)
    {
        $errors = [];

        if (trim((string) (isset($data['product_name']) ? $data['product_name'] : '')) === '') {
            $errors[] = '产品名称/规格不能为空';
        }
        if (trim((string) (isset($data['product_batch_qty']) ? $data['product_batch_qty'] : '')) === '') {
            $errors[] = '产品批量不能为空';
        }
        if (empty($data['template_id'])) {
            $errors[] = '请选择批记录模板';
        }
        if (trim((string) (isset($data['batch_no']) ? $data['batch_no'] : '')) === '') {
            $errors[] = '生产批号不能为空';
        }

        return $errors;
    }
}
