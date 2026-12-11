<?php
namespace app\dms\controller;

use think\Request;
use think\Db;
use app\dms\service\ProductionBatchService;
use app\dms\service\ProductionBatchFlowService;
use app\dms\service\PrintLogService;
use app\dms\service\RecordService;
use app\dms\service\RecordFlowService;
use app\dms\service\RecordPrintFlowService;
use app\dms\service\RecordDocSplitService;
use app\qrs\service\ScanReceiveService;

/**
 * 记录管理控制器
 *
 * 一级菜单「记录管理」下的二级菜单共用本控制器：
 * - 记录管理（record）   ：新版记录台账，替代记录发放/回收/补打三个入口，
 *                          记录创建后按 WF202612020002 审批，通过后待发放
 * - 记录发放（issue）   ：空白记录表单/表格的发放台账
 * - 记录回收（recycle） ：已发放记录的回收登记
 * - 记录补打（reprint） ：记录遗失/损坏后的补打申请与记录
 * - 生产批记录（productionBatch）：按批次创建与审批的生产批记录
 *
 * 数据口径与受控打印（DocPrint）、文件回收（DocRecycle）保持一致：
 * 记录类文档 = 已生效 + 已配置纸质发放份数（paper_dept_list）的文档，
 * 纸质副本台账复用 els_dms_doc_print_log（每打印一份生成一条唯一条形码）。
 *
 * Class RecordManage
 * @package app\dms\controller
 */
class RecordManage extends Base
{
    /** 记录类文档判定：doc_type = record，或分类名包含「记录」 */
    const RECORD_TYPE = 'record';

    /** 电子签名业务类型：记录签收（与批记录的 production_batch_receive 并列） */
    const SIGN_BIZ_RECEIVE = 'record_receive';

    /** 记录签收日志表（与批记录的 dms_production_batch_sign_log 同构、分表存放） */
    const RECORD_SIGN_LOG_TABLE = 'dms_record_sign_log';

    /** 记录回收日志表（与批记录的 dms_production_batch_recycle_log 同构、分表存放） */
    const RECORD_RECYCLE_LOG_TABLE = 'dms_record_recycle_log';

    // ========================================================================
    // 记录发放
    // ========================================================================

    /**
     * 记录发放列表页
     */
    public function issue()
    {
        return $this->fetch('record_issue/index');
    }

    /**
     * 记录发放列表
     * 每条记录对应一个「文档 + 版本」，展示应发份数、已发份数与待发份数
     * GET /dms/record_manage/issueList
     * @param Request $request
     * @return \think\response\Json
     */
    public function issueList(Request $request)
    {
        $keyword = $request->param('keyword', '', 'trim');
        $status  = $request->param('status', '', 'trim');

        $drafts = $this->recordDocQuery($keyword)->select();

        $statusText = [
            'pending'   => '待发放',
            'issued'    => '已发放',
            'completed' => '已发齐',
        ];

        $rows = [];
        foreach ($drafts as $d) {
            $planCopies = $this->planCopies($d['paper_dept_list']);
            if ($planCopies <= 0) {
                continue;
            }

            $issuedCopies = $this->issuedCopies($d['id']);
            $remain       = max(0, $planCopies - $issuedCopies);

            $rowStatus = 'pending';
            if ($issuedCopies > 0) {
                $rowStatus = $remain > 0 ? 'issued' : 'completed';
            }

            if ($status !== '' && $status !== $rowStatus) {
                continue;
            }

            $rows[] = [
                'draft_id'       => $d['id'],
                'doc_code'       => $d['doc_code'] ?: '',
                'doc_name'       => $d['doc_name'] ?: '',
                'doc_version'    => $d['doc_version'] ?: '',
                'category_name'  => $d['category_name'] ?: '',
                'dept_names'     => $this->paperDeptNames($d['paper_dept_list']),
                'plan_copies'    => $planCopies,      // 应发放份数
                'issued_copies'  => $issuedCopies,    // 已发放份数
                'remain_copies'  => $remain,          // 待发放份数
                'status'         => $rowStatus,
                'status_text'    => $statusText[$rowStatus],
                'effective_date' => $d['expected_effect_date'] ?: '',
            ];
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'list'  => $rows,
                'total' => count($rows),
            ],
        ]);
    }

    /**
     * 发放记录（空白记录）
     * 每次发放 N 份，逐份生成唯一条形码并写入纸质副本台账
     * POST /dms/record_manage/issueSave { draft_id, copies }
     * @param Request $request
     * @return \think\response\Json
     */
    public function issueSave(Request $request)
    {
        $draftId = $request->param('draft_id', 0, 'intval');
        $copies  = $request->param('copies', 0, 'intval');

        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录文档']);
        }
        if ($copies <= 0) {
            return json(['code' => 400, 'msg' => '发放份数必须大于 0']);
        }

        $draft = $this->findRecordDoc($draftId);
        if (!$draft) {
            return json(['code' => 404, 'msg' => '记录文档不存在或未生效']);
        }

        $planCopies = $this->planCopies($draft['paper_dept_list']);
        if ($planCopies <= 0) {
            return json(['code' => 400, 'msg' => '该记录未配置纸质发放份数']);
        }

        $issued = $this->issuedCopies($draftId);
        $remain = $planCopies - $issued;
        if ($copies > $remain) {
            return json(['code' => 400, 'msg' => '发放份数不能超过待发放份数（剩余 ' . $remain . ' 份）']);
        }

        $userId   = $this->getUserId();
        $realname = $this->getRealname();
        $now      = date('Y-m-d H:i:s');
        $barcodes = [];

        Db::startTrans();
        try {
            for ($i = 0; $i < $copies; $i++) {
                $logId = Db::name('dms_doc_print_log')->insertGetId([
                    'draft_id'       => $draftId,
                    'doc_code'       => $draft['doc_code'] ?: '',
                    'doc_version'    => $draft['doc_version'] ?: '',
                    'barcode'        => '',
                    'print_user_id'  => $userId,
                    'print_username' => $realname,
                    'print_time'     => $now,
                ]);
                $barcode = 'ELS' . date('Ymd') . str_pad($logId, 8, '0', STR_PAD_LEFT);
                Db::name('dms_doc_print_log')->where('id', $logId)->update(['barcode' => $barcode]);
                $barcodes[] = $barcode;
            }
            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[RecordManage issueSave] 发放台账写入失败: ' . $e->getMessage());
            return json(['code' => 500, 'msg' => '发放失败，请稍后重试']);
        }

        return json([
            'code' => 200,
            'msg'  => '发放成功，共 ' . $copies . ' 份',
            'data' => [
                'draft_id'    => $draftId,
                'copies'      => $copies,
                'barcodes'    => $barcodes,
                'issued_total' => $issued + $copies,
                'remain'      => $remain - $copies,
            ],
        ]);
    }

    // ========================================================================
    // 记录回收
    // ========================================================================

    /**
     * 记录回收列表页
     */
    public function recycle()
    {
        return $this->fetch('record_recycle/index');
    }

    /**
     * 记录回收列表
     * 以纸质副本（条形码）为粒度展示，回收状态暂按台账数据推导
     * GET /dms/record_manage/recycleList
     * @param Request $request
     * @return \think\response\Json
     */
    public function recycleList(Request $request)
    {
        $keyword = $request->param('keyword', '', 'trim');

        $query = Db::name('dms_doc_print_log')->alias('l')
            ->join('dms_doc_draft d', 'l.draft_id = d.id', 'LEFT')
            ->whereNull('d.delete_time')
            ->field('l.id, l.draft_id, l.doc_code, l.doc_version, l.barcode, '
                . 'l.print_username, l.print_time, d.doc_name, d.category_name, d.owner_dept_name');

        if ($keyword !== '') {
            $query->where('l.doc_code|l.barcode|d.doc_name', 'like', '%' . $keyword . '%');
        }

        $logs = $query->order('l.id desc')->select();

        $rows = [];
        foreach ($logs as $l) {
            $rows[] = [
                'id'             => $l['id'],
                'draft_id'       => $l['draft_id'],
                'doc_code'       => $l['doc_code'] ?: '',
                'doc_name'       => $l['doc_name'] ?: '',
                'doc_version'    => $l['doc_version'] ?: '',
                'category_name'  => $l['category_name'] ?: '',
                'barcode'        => $l['barcode'] ?: '',
                'owner_dept_name' => $l['owner_dept_name'] ?: '',
                'print_username' => $l['print_username'] ?: '',
                'issue_time'     => $l['print_time'] ?: '',
                'recycle_status' => 'issued',
                'recycle_status_text' => '待回收',
            ];
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'list'  => $rows,
                'total' => count($rows),
            ],
        ]);
    }

    // ========================================================================
    // 记录补打
    // ========================================================================

    /**
     * 记录补打列表页
     */
    public function reprint()
    {
        return $this->fetch('record_reprint/index');
    }

    /**
     * 记录补打列表
     * 展示可补打的记录文档及其补打台账（当前按纸质副本台账统计）
     * GET /dms/record_manage/reprintList
     * @param Request $request
     * @return \think\response\Json
     */
    public function reprintList(Request $request)
    {
        $keyword = $request->param('keyword', '', 'trim');

        $drafts = $this->recordDocQuery($keyword)->select();

        $rows = [];
        foreach ($drafts as $d) {
            $planCopies = $this->planCopies($d['paper_dept_list']);
            if ($planCopies <= 0) {
                continue;
            }

            $issuedCopies = $this->issuedCopies($d['id']);
            $lastLog = Db::name('dms_doc_print_log')
                ->where('draft_id', $d['id'])
                ->order('id desc')
                ->find();

            $rows[] = [
                'draft_id'      => $d['id'],
                'doc_code'      => $d['doc_code'] ?: '',
                'doc_name'      => $d['doc_name'] ?: '',
                'doc_version'   => $d['doc_version'] ?: '',
                'category_name' => $d['category_name'] ?: '',
                'plan_copies'   => $planCopies,
                'issued_copies' => $issuedCopies,
                'last_print_time'  => $lastLog ? $lastLog['print_time'] : '',
                'last_print_user'  => $lastLog ? $lastLog['print_username'] : '',
            ];
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'list'  => $rows,
                'total' => count($rows),
            ],
        ]);
    }

    /**
     * 记录补打
     * 补打不受原发放份数限制，但必须说明补打原因（遗失/损坏/字迹不清等）
     * POST /dms/record_manage/reprintSave { draft_id, copies, reason }
     * @param Request $request
     * @return \think\response\Json
     */
    public function reprintSave(Request $request)
    {
        $draftId = $request->param('draft_id', 0, 'intval');
        $copies  = $request->param('copies', 0, 'intval');
        $reason  = $request->param('reason', '', 'trim');

        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录文档']);
        }
        if ($copies <= 0) {
            return json(['code' => 400, 'msg' => '补打份数必须大于 0']);
        }
        if (mb_strlen($reason) < 5) {
            return json(['code' => 400, 'msg' => '补打必须说明原因（不少于 5 个字），以便追溯']);
        }

        $draft = $this->findRecordDoc($draftId);
        if (!$draft) {
            return json(['code' => 404, 'msg' => '记录文档不存在或未生效']);
        }

        $userId   = $this->getUserId();
        $realname = $this->getRealname();
        $now      = date('Y-m-d H:i:s');
        $barcodes = [];

        Db::startTrans();
        try {
            for ($i = 0; $i < $copies; $i++) {
                $logId = Db::name('dms_doc_print_log')->insertGetId([
                    'draft_id'       => $draftId,
                    'doc_code'       => $draft['doc_code'] ?: '',
                    'doc_version'    => $draft['doc_version'] ?: '',
                    'barcode'        => '',
                    'print_user_id'  => $userId,
                    'print_username' => $realname,
                    'print_time'     => $now,
                ]);
                // 补打条形码加 RP 段以区别于首次发放，便于追溯
                $barcode = 'ELSRP' . date('Ymd') . str_pad($logId, 8, '0', STR_PAD_LEFT);
                Db::name('dms_doc_print_log')->where('id', $logId)->update(['barcode' => $barcode]);
                $barcodes[] = $barcode;
            }
            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[RecordManage reprintSave] 补打台账写入失败: ' . $e->getMessage());
            return json(['code' => 500, 'msg' => '补打失败，请稍后重试']);
        }

        \think\Log::info('[RecordManage reprint] draft_id=' . $draftId
            . ' copies=' . $copies . ' reason=' . $reason
            . ' user=' . $realname . ' barcodes=' . implode(',', $barcodes));

        return json([
            'code' => 200,
            'msg'  => '补打成功，共 ' . $copies . ' 份',
            'data' => [
                'draft_id' => $draftId,
                'copies'   => $copies,
                'barcodes' => $barcodes,
                'reason'   => $reason,
            ],
        ]);
    }

    // ========================================================================
    // 生产批记录管理
    // ========================================================================

    /**
     * 生产批记录管理列表页
     *
     * 数据口径：els_dms_production_batch_record（由本模块自行创建与维护），
     * 每条记录关联一个 GxP 批记录模板文档，并按 WF202611290001 流程审批。
     */
    public function productionBatch()
    {
        return $this->fetch('record_production_batch/index');
    }

    /**
     * 生产批记录列表
     * GET /dms/record_manage/productionBatchList
     * @param Request $request
     * @return \think\response\Json
     */
    public function productionBatchList(Request $request)
    {
        $result = ProductionBatchService::getList([
            'keyword'   => $request->param('keyword', '', 'trim'),
            'status'    => $request->param('status', '', 'trim'),
            'date_from' => $request->param('date_from', '', 'trim'),
            'date_to'   => $request->param('date_to', '', 'trim'),
            'page'      => $request->param('page', 1, 'intval'),
            'limit'     => $request->param('limit', 20, 'intval'),
        ]);

        // 标记当前用户在这批记录里是否有待办（前端据此显示「审批」按钮）
        // 同时区分创建审核待办与打印申请待办，两者可能同时存在
        $userId = $this->getUserId();
        foreach ($result['list'] as &$row) {
            $row['my_pending_task'] = null;
            $row['my_print_task']   = null;
            $row['my_reprint_task'] = null;

            if ($userId > 0) {
                if ($row['status'] === ProductionBatchFlowService::STATUS_REVIEWING) {
                    $task = ProductionBatchFlowService::myPendingTask($row['id'], $userId);
                    if ($task) {
                        $row['my_pending_task'] = ['id' => (int) $task['id'], 'name' => $task['assignee_name'] ?: ''];
                    }
                }
                if ($row['print_status'] === ProductionBatchFlowService::PRINT_APPLYING) {
                    $ptask = ProductionBatchFlowService::myPendingTask(
                        $row['id'],
                        $userId,
                        ProductionBatchFlowService::BUSINESS_TYPE_PRINT
                    );
                    if ($ptask) {
                        $row['my_print_task'] = ['id' => (int) $ptask['id'], 'name' => $ptask['assignee_name'] ?: ''];
                    }
                }
                if ($row['reprint_status'] === ProductionBatchFlowService::REPRINT_APPLYING) {
                    $rtask = ProductionBatchFlowService::myPendingTask(
                        $row['id'],
                        $userId,
                        ProductionBatchFlowService::BUSINESS_TYPE_REPRINT
                    );
                    if ($rtask) {
                        $row['my_reprint_task'] = ['id' => (int) $rtask['id'], 'name' => $rtask['assignee_name'] ?: ''];
                    }
                }
            }
        }
        unset($row);

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => $result,
        ]);
    }

    /**
     * 生产批记录详情（基本信息 + 审批进度）
     * GET /dms/record_manage/productionBatchDetail?id=
     * @param Request $request
     * @return \think\response\Json
     */
    public function productionBatchDetail(Request $request)
    {
        // 原始参数可能是 "wft_62" 这类非记录ID（例如误把流程任务ID当记录ID传进来），
        // intval 会静默变成 0，只回「缺少记录ID」会让人误以为是漏传参数。
        // 这里区分「未传」与「传了但不合法」，提示更准确。
        $rawId = (string) $request->param('id', '');
        if ($rawId === '') {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }
        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：记录ID不合法（' . $rawId . '）']);
        }

        $record = ProductionBatchService::getDetail($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '生产批记录不存在']);
        }

        // 明细弹窗内的三段流转轨迹：打印记录 / 签收记录 / 回收记录。
        $printLogs   = ProductionBatchService::getPrintLogs($id);
        $signLogs    = ProductionBatchService::getSignLogs($id);
        $recycleLogs = ProductionBatchService::getRecycleLogs($id);

        $progress = ProductionBatchFlowService::progress($id);
        // 打印申请是独立流程，进度单独取，避免与创建审核进度混在一条时间线上
        $printProgress = ProductionBatchFlowService::progress(
            $id,
            ProductionBatchFlowService::BUSINESS_TYPE_PRINT
        );
        // 补打申请同样是独立流程
        $reprintProgress = ProductionBatchFlowService::progress(
            $id,
            ProductionBatchFlowService::BUSINESS_TYPE_REPRINT
        );

        $userId = $this->getUserId();
        $myTask = null;
        if ($record['status'] === ProductionBatchFlowService::STATUS_REVIEWING && $userId > 0) {
            $myTask = ProductionBatchFlowService::myPendingTask($id, $userId);
        }
        $myPrintTask = null;
        if ($record['print_status'] === ProductionBatchFlowService::PRINT_APPLYING && $userId > 0) {
            $myPrintTask = ProductionBatchFlowService::myPendingTask(
                $id,
                $userId,
                ProductionBatchFlowService::BUSINESS_TYPE_PRINT
            );
        }
        $myReprintTask = null;
        if ($record['reprint_status'] === ProductionBatchFlowService::REPRINT_APPLYING && $userId > 0) {
            $myReprintTask = ProductionBatchFlowService::myPendingTask(
                $id,
                $userId,
                ProductionBatchFlowService::BUSINESS_TYPE_REPRINT
            );
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'record'    => $record,
                'progress'  => $progress,
                'print_progress' => $printProgress,
                'reprint_progress' => $reprintProgress,
                'print_logs'  => $printLogs,
                'sign_logs'   => $signLogs,
                'recycle_logs' => $recycleLogs,
                'my_task'   => $myTask ? [
                    'id'   => (int) $myTask['id'],
                    'name' => $myTask['assignee_name'] ?: '',
                ] : null,
                'my_print_task' => $myPrintTask ? [
                    'id'   => (int) $myPrintTask['id'],
                    'name' => $myPrintTask['assignee_name'] ?: '',
                ] : null,
                'my_reprint_task' => $myReprintTask ? [
                    'id'   => (int) $myReprintTask['id'],
                    'name' => $myReprintTask['assignee_name'] ?: '',
                ] : null,
                'can_approve' => $myTask ? true : false,
                'can_approve_print' => $myPrintTask ? true : false,
                'can_approve_reprint' => $myReprintTask ? true : false,
            ],
        ]);
    }

    /**
     * 批记录模板下拉数据源（文档名称或编号搜索）
     * GET /dms/record_manage/productionBatchTemplateOptions?keyword=
     * @param Request $request
     * @return \think\response\Json
     */
    public function productionBatchTemplateOptions(Request $request)
    {
        $keyword = $request->param('keyword', '', 'trim');
        $list    = ProductionBatchService::templateOptions($keyword);

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => ['list' => $list, 'total' => count($list)],
        ]);
    }

    /**
     * 记录发放对象下拉数据源（用户数据）
     * GET /dms/record_manage/productionBatchUserOptions?keyword=
     * @param Request $request
     * @return \think\response\Json
     */
    public function productionBatchUserOptions(Request $request)
    {
        $keyword = $request->param('keyword', '', 'trim');
        $list    = ProductionBatchService::userOptions($keyword);

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => ['list' => $list, 'total' => count($list)],
        ]);
    }

    /**
     * 预览记录编号（选择模板后即时生成，未落库）
     * GET /dms/record_manage/productionBatchGenerateNo?template_id=
     * @param Request $request
     * @return \think\response\Json
     */
    public function productionBatchGenerateNo(Request $request)
    {
        $templateId = $request->param('template_id', 0, 'intval');
        if ($templateId <= 0) {
            return json(['code' => 400, 'msg' => '请先选择批记录模板']);
        }

        $template = ProductionBatchService::findTemplate($templateId);
        if (!$template) {
            return json(['code' => 404, 'msg' => '批记录模板不存在或未生效']);
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'record_no' => ProductionBatchService::generateRecordNo($template['doc_code']),
                'doc_code'  => $template['doc_code'],
            ],
        ]);
    }

    /**
     * 新增/编辑生产批记录
     * POST /dms/record_manage/productionBatchSave
     *   { id(编辑时必传), product_name, product_batch_qty, template_id, batch_no, remark, issue_target_id }
     * @param Request $request
     * @return \think\response\Json
     */
    public function productionBatchSave(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id        = $request->param('id', 0, 'intval');
        // 注意：param() 的 intval 过滤在部分场景仍返回字符串，这里统一强转，
        // 否则下文的严格比较（!== ）会因类型不同而误判为「已换模板」并重算编号。
        $templateId = (int) $request->param('template_id', 0, 'intval');
        $issueTargetId = (int) $request->param('issue_target_id', 0, 'intval');
        $data = [
            'product_name'      => $request->param('product_name', '', 'trim'),
            'product_batch_qty' => $request->param('product_batch_qty', '', 'trim'),
            'template_id'       => $templateId,
            'batch_no'          => $request->param('batch_no', '', 'trim'),
            'remark'            => $request->param('remark', '', 'trim'),
            'issue_target_id'   => $issueTargetId,
        ];

        $errors = ProductionBatchService::validate($data);
        if (!empty($errors)) {
            return json(['code' => 400, 'msg' => implode('；', $errors)]);
        }

        $template = ProductionBatchService::findTemplate($templateId);
        if (!$template) {
            return json(['code' => 404, 'msg' => '批记录模板不存在或未生效']);
        }

        // 记录发放对象（选填）：选了才校验有效性，并按用户表回填姓名冗余字段，
        // 这样列表/详情无需再联表查询即可直接展示发放对象姓名。
        $issueTargetName = '';
        if ($issueTargetId > 0) {
            $issueUser = ProductionBatchService::findUser($issueTargetId);
            if (!$issueUser) {
                return json(['code' => 400, 'msg' => '记录发放对象不存在或已停用']);
            }
            $issueTargetName = $issueUser['real_name'] ?: $issueUser['username'];
        }

        $now    = date('Y-m-d H:i:s');
        $userId = $this->getUserId();
        $name   = $this->getRealname() ?: $this->getUsername();

        // ---------------- 编辑 ----------------
        if ($id > 0) {
            $record = ProductionBatchService::getDetail($id);
            if (!$record) {
                return json(['code' => 404, 'msg' => '生产批记录不存在']);
            }
            // 只有待审核状态可编辑，审核中/已审核的数据不允许改动（GMP 数据完整性）
            if ($record['status'] !== ProductionBatchFlowService::STATUS_PENDING_REVIEW) {
                return json(['code' => 400, 'msg' => '当前状态（' . $record['status_text'] . '）不允许编辑']);
            }

            $update = [
                'product_name'      => $data['product_name'],
                'product_batch_qty' => $data['product_batch_qty'],
                'batch_no'          => $data['batch_no'],
                'remark'            => $data['remark'],
                'issue_target_id'   => $issueTargetId,
                'issue_target_name' => $issueTargetName,
                'update_time'       => $now,
            ];
            // 换模板时记录编号必须同步重算，否则编号与模板编号不再对应
            if ((int) $record['template_id'] !== $templateId) {
                $update['template_id']      = $templateId;
                $update['template_code']    = $template['doc_code'];
                $update['template_name']    = $template['doc_name'];
                $update['template_version'] = $template['doc_version'];
                // 年月沿用记录创建时间所属月份，保证编号段与首次创建口径一致
                $ym = !empty($record['create_time'])
                    ? date('Ym', strtotime($record['create_time']))
                    : date('Ym');
                $update['record_no']        = ProductionBatchService::generateRecordNo($template['doc_code'], $ym);
            }

            Db::name(ProductionBatchService::TABLE)->where('id', $id)->update($update);

            return json([
                'code' => 200,
                'msg'  => '保存成功',
                'data' => ['id' => $id, 'record_no' => isset($update['record_no']) ? $update['record_no'] : $record['record_no']],
            ]);
        }

        // ---------------- 新增 ----------------
        $recordNo = ProductionBatchService::generateRecordNo($template['doc_code']);

        try {
            $newId = Db::name(ProductionBatchService::TABLE)->insertGetId([
                'record_no'         => $recordNo,
                'batch_no'          => $data['batch_no'],
                'product_name'      => $data['product_name'],
                'product_batch_qty' => $data['product_batch_qty'],
                'template_id'       => $templateId,
                'template_code'     => $template['doc_code'],
                'template_name'     => $template['doc_name'],
                'template_version'  => $template['doc_version'],
                'status'            => ProductionBatchFlowService::STATUS_PENDING_REVIEW,
                'remark'            => $data['remark'],
                'issue_target_id'   => $issueTargetId,
                'issue_target_name' => $issueTargetName,
                'create_user_id'    => $userId,
                'create_user_name'  => $name,
                'create_time'       => $now,
                'update_time'       => $now,
            ]);
        } catch (\Exception $e) {
            \think\Log::error('[RecordManage productionBatchSave] ' . $e->getMessage());
            return json(['code' => 500, 'msg' => '创建失败，请稍后重试']);
        }

        return json([
            'code' => 200,
            'msg'  => '创建成功，当前状态：待审核',
            'data' => ['id' => $newId, 'record_no' => $recordNo],
        ]);
    }

    /**
     * 提交审核（发起 WF202611290001 审批流程）
     * POST /dms/record_manage/productionBatchSubmit { id }
     * @param Request $request
     * @return \think\response\Json
     */
    public function productionBatchSubmit(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id = $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        $record = ProductionBatchService::getDetail($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '生产批记录不存在']);
        }
        if ($record['status'] !== ProductionBatchFlowService::STATUS_PENDING_REVIEW) {
            return json(['code' => 400, 'msg' => '当前状态（' . $record['status_text'] . '）不允许提交审核']);
        }

        $result = ProductionBatchFlowService::start(
            $record,
            $this->getUserId(),
            $this->getRealname() ?: $this->getUsername()
        );

        return json($result);
    }

    /**
     * 删除生产批记录（软删除，仅待审核可删）
     * POST /dms/record_manage/productionBatchDelete { id }
     * @param Request $request
     * @return \think\response\Json
     */
    public function productionBatchDelete(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id = $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        $record = ProductionBatchService::getDetail($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '生产批记录不存在']);
        }
        if ($record['status'] !== ProductionBatchFlowService::STATUS_PENDING_REVIEW) {
            return json(['code' => 400,
                'msg' => '当前状态（' . $record['status_text'] . '）不允许删除，GMP 要求已进入审批的记录必须留痕']);
        }

        Db::name(ProductionBatchService::TABLE)->where('id', $id)->update([
            'delete_time' => date('Y-m-d H:i:s'),
        ]);

        return json(['code' => 200, 'msg' => '删除成功']);
    }

    /**
     * 审批处理（通过 / 退回）
     * POST /dms/record_manage/productionBatchApproval { id, action(pass|reject), opinion }
     * @param Request $request
     * @return \think\response\Json
     */
    public function productionBatchApproval(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id      = $request->param('id', 0, 'intval');
        $action  = $request->param('action', '', 'trim');
        $opinion = $request->param('opinion', '', 'trim');
        // 审批对象：review=创建审核（默认） / print=打印申请 / reprint=补打申请
        $flow = $request->param('flow', 'review', 'trim');

        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }
        if (!in_array($action, ['pass', 'reject'], true)) {
            return json(['code' => 400, 'msg' => '操作类型错误']);
        }
        if ($action === 'reject' && mb_strlen($opinion) < 2) {
            return json(['code' => 400, 'msg' => '退回时必须填写原因']);
        }

        $userId = $this->getUserId();
        $businessTypeMap = [
            'print'   => ProductionBatchFlowService::BUSINESS_TYPE_PRINT,
            'reprint' => ProductionBatchFlowService::BUSINESS_TYPE_REPRINT,
        ];
        $businessType = isset($businessTypeMap[$flow])
            ? $businessTypeMap[$flow]
            : ProductionBatchFlowService::BUSINESS_TYPE;

        $task = ProductionBatchFlowService::myPendingTask($id, $userId, $businessType);
        if (!$task) {
            $noTaskMsg = [
                'print'   => '当前没有您需要处理的打印申请审批任务',
                'reprint' => '当前没有您需要处理的补打申请审批任务',
            ];
            return json(['code' => 403, 'msg' => isset($noTaskMsg[$flow])
                ? $noTaskMsg[$flow]
                : '当前没有您需要处理的审批任务']);
        }

        $userName = $this->getRealname() ?: $this->getUsername();

        $result = $action === 'pass'
            ? ProductionBatchFlowService::approve((int) $task['id'], $userId, $userName, $opinion)
            : ProductionBatchFlowService::reject((int) $task['id'], $userId, $userName, $opinion);

        return json($result);
    }

    /**
     * 申请打印：发起打印申请流程（WF202611300001）
     * POST /dms/record_manage/productionBatchApplyPrint { id }
     * @param Request $request
     * @return \think\response\Json
     */
    public function productionBatchApplyPrint(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        $record = ProductionBatchService::getDetail($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '生产批记录不存在']);
        }

        $result = ProductionBatchFlowService::startPrintApply(
            $record,
            $this->getUserId(),
            $this->getRealname() ?: $this->getUsername()
        );

        return json($result);
    }

    /**
     * 申请补打：发起补打申请流程（WF202611300002）
     *
     * 需求要求补打必须指定页码与备注：页码决定重打哪几页，备注解释为什么重打。
     *
     * POST /dms/record_manage/productionBatchApplyReprint { id, pages, remark }
     * @param Request $request
     * @return \think\response\Json
     */
    public function productionBatchApplyReprint(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id     = (int) $request->param('id', 0, 'intval');
        $pages  = $request->param('pages', '', 'trim');
        $remark = $request->param('remark', '', 'trim');

        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        $record = ProductionBatchService::getDetail($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '生产批记录不存在']);
        }

        $result = ProductionBatchFlowService::startReprintApply(
            $record,
            $this->getUserId(),
            $this->getRealname() ?: $this->getUsername(),
            $pages,
            $remark
        );

        return json($result);
    }

    /**
     * 补打页面
     *
     * 与打印页共用渲染服务，区别在于：
     *   - 只输出申请时指定的页码
     *   - 每页页眉贴红色「补打」徽章
     *   - 校验的是 reprint_status 而非 print_status
     *
     * GET /dms/record_manage/productionBatchReprintPage?id={记录ID}
     * @param Request $request
     * @return string|\think\response\Json
     */
    public function productionBatchReprintPage(Request $request)
    {
        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        $record = ProductionBatchService::getDetail($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '生产批记录不存在']);
        }
        if ($record['status'] !== ProductionBatchFlowService::STATUS_PENDING_ISSUE) {
            return json(['code' => 400, 'msg' => '只有「已审核待发放」的记录才能补打']);
        }
        if ($record['reprint_status'] !== ProductionBatchFlowService::REPRINT_AUTHORIZED) {
            return json(['code' => 403, 'msg' => '尚未获得补打授权，请先提交补打申请并等待审批通过']);
        }

        $pages = ProductionBatchFlowService::parsePageRange($record['reprint_pages']);
        if (empty($pages)) {
            return json(['code' => 400, 'msg' => '补打页码为空或格式不正确，请重新申请']);
        }

        $contentHtml = $this->buildRecordContentHtml($record);
        $html = \app\dms\service\PrintPageService::build($record, $contentHtml, [
            'print_time'  => date('Y-m-d H:i:s'),
            'mode'        => 'reprint',
            'pages'       => $pages,
            // 本次补打序号 = 已完成补打次数 + 1，用于生成唯一补打条码 -R{n}
            'reprint_seq' => (int) $record['reprint_total'] + 1,
        ]);

        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /**
     * 完成补打：生成打印记录并重置补打授权
     *
     * 与打印完成一致：先由前端在 window.print() 返回后回调，
     * 服务端再校验 reprint_status 做幂等保护。
     *
     * POST /dms/record_manage/productionBatchFinishReprint { id, page_count, pages }
     * @param Request $request
     * @return \think\response\Json
     */
    public function productionBatchFinishReprint(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id        = (int) $request->param('id', 0, 'intval');
        $pageCount = (int) $request->param('page_count', 0, 'intval');
        $pagesStr  = $request->param('pages', '', 'trim');

        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        // 补打的日志写入、授权消耗、次数累加统一由 PrintLogService 完成：
        // 受控打印模块也能触发同一份批记录的补打，两个入口必须写出同样的记录。
        $result = PrintLogService::finish(
            $id,
            'reprint',
            $pageCount,
            $pagesStr,
            $this->getUserId(),
            $this->getRealname() ?: $this->getUsername()
        );

        return json($result);
    }

    /**
     * 打印页面（服务端渲染完整 A4 打印稿）
     *
     * 需求 4.1~4.4：正文 + 页眉表格 + 每页页脚（页码/条码/打印时间）+ 防伪水印。
     * 只有拿到打印授权（print_status=authorized）才能进入，防止绕过审批直接打印。
     *
     * GET /dms/record_manage/productionBatchPrintPage?id={记录ID}
     * @param Request $request
     * @return string|\think\response\Json
     */
    public function productionBatchPrintPage(Request $request)
    {
        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        $record = ProductionBatchService::getDetail($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '生产批记录不存在']);
        }
        if ($record['status'] !== ProductionBatchFlowService::STATUS_PENDING_ISSUE) {
            return json(['code' => 400, 'msg' => '只有「已审核待发放」的记录才能打印']);
        }
        if ($record['print_status'] !== ProductionBatchFlowService::PRINT_AUTHORIZED) {
            return json(['code' => 403, 'msg' => '尚未获得打印授权，请先提交打印申请并等待审批通过']);
        }

        $contentHtml = $this->buildRecordContentHtml($record);
        $html = \app\dms\service\PrintPageService::build($record, $contentHtml, [
            'print_time' => date('Y-m-d H:i:s'),
        ]);

        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /**
     * 完成打印：生成打印记录，并重置打印授权（需求 5 / 5.1 / 5.2 / 5.3）
     *
     * 为什么由前端回调而不是纯服务端记录：
     * 浏览器打印是异步的，服务端无法感知用户是否真的点了「打印」。
     * 打印页在调用 window.print() 之后回调本接口，语义是「已发起打印动作」；
     * 若用户取消打印对话框，前端不会回调，因此不会产生虚假打印记录。
     *
     * POST /dms/record_manage/productionBatchFinishPrint { id, page_count }
     * @param Request $request
     * @return \think\response\Json
     */
    public function productionBatchFinishPrint(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id        = (int) $request->param('id', 0, 'intval');
        $pageCount = (int) $request->param('page_count', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        // 打印记录写入与授权消耗共用唯一实现，受控打印页调用的是同一段逻辑
        $result = PrintLogService::finish(
            $id,
            'print',
            $pageCount,
            '',
            $this->getUserId(),
            $this->getRealname() ?: $this->getUsername()
        );

        return json($result);
    }

    /**
     * 打印日志列表
     * GET /dms/record_manage/productionBatchPrintLogs?id={记录ID}
     * @param Request $request
     * @return \think\response\Json
     */
    public function productionBatchPrintLogs(Request $request)
    {
        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        $record = ProductionBatchService::getDetail($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '生产批记录不存在']);
        }

        $logs = ProductionBatchService::getPrintLogs($id);

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'list'  => $logs,
                // 总数取实际日志条数：打印与补打分属两个计数器，
                // 只读 print_total 会把「只有补打」的记录统计成 0
                'total' => count($logs),
                'print_total'   => (int) $record['print_total'],
                'reprint_total' => (int) $record['reprint_total'],
                'record' => [
                    'id'        => (int) $record['id'],
                    'record_no' => $record['record_no'],
                    'batch_no'  => $record['batch_no'],
                ],
            ],
        ]);
    }

    /**
     * 取记录正文 HTML（供打印页使用）
     *
     * 数据来源优先级：
     *   1. els_dms_doc_draft_content.content_body（HTML 正文，最忠于原稿排版）
     *   2. docx 工作副本经 PhpWord 转 HTML（无 HTML 正文时的兜底）
     *
     * @param array $record
     * @return string
     */
    private function buildRecordContentHtml(array $record)
    {
        $templateId = (int) (isset($record['template_id']) ? $record['template_id'] : 0);
        if ($templateId <= 0) {
            return '';
        }

        $content = Db::name('dms_doc_draft_content')->where('draft_id', $templateId)->find();
        if ($content && !empty($content['content_body'])) {
            return (string) $content['content_body'];
        }

        $draft = Db::name('dms_doc_draft')->where('id', $templateId)->find();
        if (!$draft || empty($draft['work_file_path'])) {
            return '';
        }

        $fullPath = ROOT_PATH . 'public' . $draft['work_file_path'];
        if (!file_exists($fullPath)) {
            return '';
        }

        try {
            $phpWord = \PhpOffice\PhpWord\IOFactory::load($fullPath);
            $htmlWriter = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'HTML');
            ob_start();
            $htmlWriter->save('php://output');
            $rawHtml = ob_get_clean();
            if (preg_match('/<body[^>]*>(.*?)<\/body>/is', $rawHtml, $matches)) {
                return trim($matches[1]);
            }
            return trim((string) $rawHtml);
        } catch (\Exception $e) {
            \think\Log::warning('[RecordManage buildRecordContentHtml] docx 提取失败: templateId='
                . $templateId . ' error=' . $e->getMessage());
        }

        return '';
    }

    /**
     * 取「记录管理」记录对应的文档正文 HTML（打印页专用）
     *
     * 与 buildRecordContentHtml（生产批记录）的区别在于来源字段：
     *   批记录存的是 template_id，记录管理存的是 doc_id，
     *   二者都指向 els_dms_doc_draft，因此提取逻辑相同、入口不同。
     *
     * 数据来源优先级：
     *   1. els_dms_doc_draft_content.content_body（HTML 正文，最忠于原稿排版）
     *   2. docx 工作副本经 PhpWord 转 HTML（无 HTML 正文时的兜底）
     *
     * @param array $record els_dms_record 行
     * @return string
     */
    private function buildRecordDocContentHtml(array $record)
    {
        $docId = (int) (isset($record['doc_id']) ? $record['doc_id'] : 0);
        if ($docId <= 0) {
            return '';
        }

        $content = Db::name('dms_doc_draft_content')->where('draft_id', $docId)->find();
        if ($content && !empty($content['content_body'])) {
            return (string) $content['content_body'];
        }

        $draft = Db::name('dms_doc_draft')->where('id', $docId)->find();
        if (!$draft || empty($draft['work_file_path'])) {
            return '';
        }

        $fullPath = ROOT_PATH . 'public' . $draft['work_file_path'];
        if (!file_exists($fullPath)) {
            return '';
        }

        try {
            $phpWord = \PhpOffice\PhpWord\IOFactory::load($fullPath);
            $htmlWriter = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'HTML');
            ob_start();
            $htmlWriter->save('php://output');
            $rawHtml = ob_get_clean();
            if (preg_match('/<body[^>]*>(.*?)<\/body>/is', $rawHtml, $matches)) {
                return trim($matches[1]);
            }
            return trim((string) $rawHtml);
        } catch (\Exception $e) {
            \think\Log::warning('[RecordManage buildRecordDocContentHtml] docx 提取失败: docId='
                . $docId . ' error=' . $e->getMessage());
        }

        return '';
    }

    /**
     * 回收概览（是否有签收 / 需回收页数 / 待回收页数 / 已回收页码）
     * GET /dms/record_manage/productionBatchRecycleInfo?id={记录ID}
     * @param Request $request
     * @return \think\response\Json
     */
    public function productionBatchRecycleInfo(Request $request)
    {
        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        $record = ProductionBatchService::getDetail($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '生产批记录不存在']);
        }

        $info = ProductionBatchService::getRecycleInfo($id);
        $logs = ProductionBatchService::getRecycleLogs($id);

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => array_merge($info, [
                'record' => [
                    'id'        => (int) $record['id'],
                    'record_no' => $record['record_no'],
                    'batch_no'  => $record['batch_no'],
                ],
                'recycle_logs' => $logs,
            ]),
        ]);
    }

    /**
     * 逐页回收（扫码/手动输入条码或页码）
     * POST /dms/record_manage/productionBatchRecycle { id, barcode }
     * @param Request $request
     * @return \think\response\Json
     */
    public function productionBatchRecycle(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id      = (int) $request->param('id', 0, 'intval');
        $barcode = trim((string) $request->param('barcode', ''));

        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        $record = ProductionBatchService::getDetail($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '生产批记录不存在']);
        }

        // 回收前提：必须有签收记录
        $info = ProductionBatchService::getRecycleInfo($id);
        if (!$info['has_sign']) {
            return json(['code' => 400, 'msg' => '该文件无签收记录，无法回收']);
        }

        list($pageNo, $reprintSeq, $err) = ProductionBatchService::parseRecyclePageNo($barcode, $id, $record['record_no']);
        if ($err !== '') {
            return json(['code' => 400, 'msg' => $err]);
        }

        $userId   = $this->getUserId();
        $userName = $this->getRealname() ?: $this->getUsername();

        return json(ProductionBatchService::recyclePage($id, $pageNo, $reprintSeq, $userId, $userName));
    }

    // ========================================================================
    // 记录管理（新版台账：记录发放/回收/补打三入口合一）
    // ========================================================================

    /**
     * 记录管理列表页
     */
    public function record()
    {
        return $this->fetch('record_manage/index');
    }

    /**
     * 记录列表
     * GET /dms/record_manage/recordList
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordList(Request $request)
    {
        $result = RecordService::getList([
            'keyword'   => $request->param('keyword', '', 'trim'),
            'status'    => $request->param('status', '', 'trim'),
            'date_from' => $request->param('date_from', '', 'trim'),
            'date_to'   => $request->param('date_to', '', 'trim'),
            'page'      => $request->param('page', 1, 'intval'),
            'limit'     => $request->param('limit', 20, 'intval'),
        ]);

        // 标记当前用户在这批记录里是否有待办审批任务（前端据此显示「审批」按钮）
        $userId = $this->getUserId();
        foreach ($result['list'] as &$row) {
            $row['my_pending_task'] = null;
            if ($userId > 0 && $row['status'] === RecordFlowService::STATUS_REVIEWING) {
                $task = RecordFlowService::myPendingTask($row['id'], $userId);
                if ($task) {
                    $row['my_pending_task'] = [
                        'id'            => (int) $task['id'],
                        'assignee_name' => (string) $task['assignee_name'],
                    ];
                }
            }

            // 打印申请待办：审批人可在本页直接处理打印申请（需求 2 / 3）
            $row['my_print_task'] = null;
            if ($userId > 0 && $row['print_status'] === RecordPrintFlowService::PRINT_APPLYING) {
                $ptask = RecordPrintFlowService::myPendingTask($row['id'], $userId);
                if ($ptask) {
                    $row['my_print_task'] = [
                        'id'            => (int) $ptask['id'],
                        'assignee_name' => (string) $ptask['assignee_name'],
                    ];
                }
            }

            // 补打申请待办：审批人可在本页直接处理补打申请（需求 3）
            $row['my_reprint_task'] = null;
            if ($userId > 0 && $row['reprint_status'] === RecordPrintFlowService::REPRINT_APPLYING) {
                $rtask = RecordPrintFlowService::myPendingReprintTask($row['id'], $userId);
                if ($rtask) {
                    $row['my_reprint_task'] = [
                        'id'            => (int) $rtask['id'],
                        'assignee_name' => (string) $rtask['assignee_name'],
                    ];
                }
            }

            // 已签收件数：列表上的「签收」按钮据此展示进度（签收（3）），
            // 让用户不点进详情也能看出这份记录签了几件、还剩几件没签。
            $row['sign_count'] = Db::name(self::RECORD_SIGN_LOG_TABLE)
                ->where('record_id', (int) $row['id'])
                ->count();

            // 回收进度（需求 007）：列表直接给出「已回收/需回收」，
            // 全部回收完成的记录显示「已回收」完成态，不再引导重复回收。
            $recycleInfo = $this->buildRecycleInfo($row['id']);
            $row['recycle_total']    = $recycleInfo['total_count'];
            $row['recycle_done']     = $recycleInfo['recycled_count'];
            $row['recycle_pending']  = $recycleInfo['pending_count'];
            $row['recycle_all_done'] = $recycleInfo['all_done'];
            $row['has_sign']         = $recycleInfo['has_sign'];
        }
        unset($row);

        return json(['code' => 200, 'msg' => 'success', 'data' => $result]);
    }

    /**
     * 记录名称下拉：GxP 文档中类型为「记录表单」的文档
     * GET /dms/record_manage/recordDocOptions?keyword=
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordDocOptions(Request $request)
    {
        $keyword = $request->param('keyword', '', 'trim');
        $list    = RecordService::docOptions($keyword);

        return json(['code' => 200, 'msg' => 'success', 'data' => $list]);
    }

    /**
     * 记录发放对象下拉数据源（系统用户）
     * GET /dms/record_manage/recordUserOptions?keyword=
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordUserOptions(Request $request)
    {
        $keyword = $request->param('keyword', '', 'trim');
        $list    = RecordService::userOptions($keyword);

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => ['list' => $list, 'total' => count($list)],
        ]);
    }

    /**
     * 记录编号预览（按所选文档实时生成，保存时会重新生成以确保准确）
     * GET /dms/record_manage/recordGenerateNo?doc_id=
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordGenerateNo(Request $request)
    {
        $docId = $request->param('doc_id', 0, 'intval');
        $doc   = RecordService::findDoc($docId);
        if (!$doc) {
            return json(['code' => 404, 'msg' => '所选文档不存在或不是「记录表单」类型']);
        }
        if (trim((string) $doc['doc_code']) === '') {
            return json(['code' => 400, 'msg' => '所选文档未配置文档编号，无法生成记录编号']);
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'record_no'   => RecordService::generateRecordNo($doc['doc_code']),
                'record_name' => (string) $doc['doc_name'],
                'doc_code'    => (string) $doc['doc_code'],
            ],
        ]);
    }

    /**
     * 新增记录
     * POST /dms/record_manage/recordSave
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordSave(Request $request)
    {
        $result = RecordService::create(
            [
                'doc_id'          => $request->param('doc_id', 0, 'intval'),
                'issue_target_id' => (int) $request->param('issue_target_id', 0, 'intval'),
                'issue_target'    => $request->param('issue_target', '', 'trim'),
                'remark'          => $request->param('remark', '', 'trim'),
            ],
            $this->getUserId(),
            $this->getRealname() ?: $this->getUsername()
        );

        return json($result);
    }

    /**
     * 编辑记录（仅待审核状态允许，编号与来源文档不可改）
     * POST /dms/record_manage/recordUpdate
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordUpdate(Request $request)
    {
        $result = RecordService::update(
            $request->param('id', 0, 'intval'),
            [
                'issue_target_id' => (int) $request->param('issue_target_id', 0, 'intval'),
                'issue_target'    => $request->param('issue_target', '', 'trim'),
                'remark'          => $request->param('remark', '', 'trim'),
            ]
        );

        return json($result);
    }

    /**
     * 删除记录（软删除，仅待审核状态允许）
     * POST /dms/record_manage/recordDelete
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordDelete(Request $request)
    {
        return json(RecordService::delete($request->param('id', 0, 'intval')));
    }

    /**
     * 提交审核：发起 WF202612020002 流程，记录状态置为「审核中」
     * POST /dms/record_manage/recordSubmit
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordSubmit(Request $request)
    {
        $id = $request->param('id', 0, 'intval');
        $record = RecordService::getById($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '记录不存在或已删除']);
        }

        $result = RecordFlowService::start(
            $record,
            $this->getUserId(),
            $this->getRealname() ?: $this->getUsername()
        );

        return json($result);
    }

    /**
     * 审批记录（通过 / 退回）
     * POST /dms/record_manage/recordApproval { task_id, action(pass|reject), opinion }
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordApproval(Request $request)
    {
        $taskId  = $request->param('task_id', 0, 'intval');
        $action  = $request->param('action', '', 'trim');
        $opinion = $request->param('opinion', '', 'trim');

        if ($taskId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少审批任务ID']);
        }
        if (!in_array($action, ['pass', 'reject'], true)) {
            return json(['code' => 400, 'msg' => '参数错误：审批动作不合法']);
        }

        $userId   = $this->getUserId();
        $userName = $this->getRealname() ?: $this->getUsername();

        $result = ($action === 'pass')
            ? RecordFlowService::approve($taskId, $userId, $userName, $opinion)
            : RecordFlowService::reject($taskId, $userId, $userName, $opinion);

        return json($result);
    }

    /**
     * 申请打印：发起 WF202612030001 记录打印申请（需求 2）
     *
     * 前置条件是记录已「已审核待发放」，且当前不在申请中/已授权状态，
     * 具体校验全部由 RecordPrintFlowService 完成，控制器只做参数与响应。
     *
     * POST /dms/record_manage/record_apply_print { id }
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordApplyPrint(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        // 记录页页数：申请人填写的是「除封面页与签批页之外的记录页数量」，
        // 服务端只做范围校验，缺省时明确报错而不是默默按 1 页处理
        $recordPages = (int) $request->param('record_pages', 0, 'intval');

        $record = RecordService::getById($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '记录不存在或已删除']);
        }

        $result = RecordPrintFlowService::startPrintApply(
            $record,
            $this->getUserId(),
            $this->getRealname() ?: $this->getUsername(),
            $recordPages
        );

        return json($result);
    }

    /**
     * 申请补打：发起记录补打申请流程（WF202612030002）
     *
     * 需求 2 / 3：补打申请必须在模态窗口里填写「补打页码」与「备注说明」，
     * 页码决定重打哪几页（补打件保留原页码编号），备注说明重打原因（GMP 追溯要求）。
     *
     * 前置条件与参数校验全部由 RecordPrintFlowService 完成，控制器只做收发。
     *
     * POST /dms/record_manage/record_apply_reprint { id, pages, remark }
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordApplyReprint(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        $pages  = $request->param('pages', '', 'trim');
        $remark = $request->param('remark', '', 'trim');

        $record = RecordService::getById($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '记录不存在或已删除']);
        }

        $result = RecordPrintFlowService::startReprintApply(
            $record,
            $this->getUserId(),
            $this->getRealname() ?: $this->getUsername(),
            $pages,
            $remark
        );

        return json($result);
    }

    /**
     * 记录补打页面（需求 4：只展示申请时指定的页码）
     *
     * 需求 4.1~4.4：
     *   4.1 整体展示之前补打申请里登记的页码对应的页面（页码保留原文档编号）
     *   4.2 每页页脚展示 页码 / 条形码 / 打印时间；
     *       补打条码 = 记录打印条码 + R{补打版本}（R1/R2/R3…）
     *   4.3 每页页眉展示红色圆形「补打」徽章
     *   4.4 每页背景加防伪水印，仅打印可见、复印衰减
     *
     * 只有拿到补打授权（reprint_status=authorized）才能进入，
     * 防止绕过审批直接补打。
     *
     * GET /dms/record_manage/record_reprint_page?id={记录ID}
     * @param Request $request
     * @return string|\think\response\Json
     */
    public function recordReprintPage(Request $request)
    {
        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        $record = RecordService::getById($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '记录不存在或已删除']);
        }
        if ($record['status'] !== RecordFlowService::STATUS_PENDING_ISSUE) {
            return json(['code' => 400, 'msg' => '只有「已审核待发放」的记录才能补打']);
        }
        if ($record['reprint_status'] !== RecordPrintFlowService::REPRINT_AUTHORIZED) {
            return json(['code' => 403, 'msg' => '尚未获得补打授权，请先提交补打申请并等待审批通过']);
        }

        // 申请时登记的页码；为空说明数据异常，明确报错而不是打出一份空文档
        $pages = ProductionBatchFlowService::parsePageRange(
            $record['reprint_pages'],
            RecordDocSplitService::MAX_RECORD_PAGES
        );
        if (empty($pages)) {
            return json(['code' => 400, 'msg' => '补打页码为空或格式不正确，请重新提交补打申请']);
        }

        $recordPages = (int) ($record['print_record_pages'] ?: RecordDocSplitService::DEFAULT_RECORD_PAGES);

        $contentHtml = $this->buildRecordDocContentHtml($record);
        $html = \app\dms\service\PrintPageService::build($record, $contentHtml, [
            'print_time'   => date('Y-m-d H:i:s'),
            'biz'          => 'record',
            'mode'         => 'reprint',
            'pages'        => $pages,
            // 补打版本 = 已完成补打次数 + 1（R1 / R2 / R3…），页脚条码据此生成 -R{n}
            'reprint_seq'  => (int) $record['reprint_total'] + 1,
            'record_pages' => $recordPages,
        ]);

        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /**
     * 完成记录补打：生成打印记录，并重置补打授权
     *
     * 需求 5 / 5.1 / 5.2 / 5.3：
     *   · 每次补打完成生成一条打印记录（打印时间 / 申请人 / 打印人）
     *   · 补打授权回到 idle，按钮变回「补打申请」，下次补打需重新申请
     *
     * 由补打页在 window.print() 返回后回调（与打印完全一致的口径）：
     * 用户取消打印对话框时前端不会回调，因此不会产生虚假补打记录。
     *
     * POST /dms/record_manage/record_finish_reprint { id, page_count, pages }
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordFinishReprint(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id        = (int) $request->param('id', 0, 'intval');
        $pageCount = (int) $request->param('page_count', 0, 'intval');
        $pagesStr  = $request->param('pages', '', 'trim');

        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        $result = RecordPrintFlowService::finishReprint(
            $id,
            $pageCount,
            $pagesStr,
            $this->getUserId(),
            $this->getRealname() ?: $this->getUsername()
        );

        return json($result);
    }

    /**
     * 补打申请审批进度
     *
     * GET /dms/record_manage/record_reprint_progress?id=
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordReprintProgress(Request $request)
    {
        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        $record = RecordService::getById($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '记录不存在或已删除']);
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'record'   => RecordService::formatRow($record),
                'progress' => RecordPrintFlowService::reprintProgress($id),
            ],
        ]);
    }

    /**
     * 补打申请审批（通过 / 退回）
     *
     * POST /dms/record_manage/record_reprint_approval { task_id, action(pass|reject), opinion }
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordReprintApproval(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $taskId  = (int) $request->param('task_id', 0, 'intval');
        $action  = $request->param('action', '', 'trim');
        $opinion = $request->param('opinion', '', 'trim');

        if ($taskId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少审批任务ID']);
        }
        if (!in_array($action, ['pass', 'reject'], true)) {
            return json(['code' => 400, 'msg' => '参数错误：审批动作不合法']);
        }
        if ($action === 'reject' && mb_strlen($opinion) < 2) {
            return json(['code' => 400, 'msg' => '退回必须填写原因']);
        }

        $userId   = $this->getUserId();
        $userName = $this->getRealname() ?: $this->getUsername();

        $result = ($action === 'pass')
            ? RecordPrintFlowService::approve($taskId, $userId, $userName, $opinion)
            : RecordPrintFlowService::reject($taskId, $userId, $userName, $opinion);

        return json($result);
    }

    /**
     * 记录打印页面（服务端渲染完整 A4 打印稿）
     *
     * 需求 4.1~4.3 + 记录打印优化：
     *   4.1 整体展示当前记录对应的文件正文；封面 1 页、记录页 N 页、签批 1 页
     *   4.2 每页页脚展示 页码 / 条形码 / 打印时间，条形码规则与受控打印一致
     *   4.3 每页背景带防伪水印（仅打印输出，复印件衰减/丢失）
     *
     * N 取申请打印时填写的「记录页页数」，存在 els_dms_record.print_record_pages。
     * 只有拿到打印授权（print_status=authorized）才能进入，防止绕过审批直接打印。
     *
     * GET /dms/record_manage/record_print_page?id={记录ID}
     * @param Request $request
     * @return string|\think\response\Json
     */
    public function recordPrintPage(Request $request)
    {
        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        $record = RecordService::getById($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '记录不存在或已删除']);
        }
        if ($record['status'] !== RecordFlowService::STATUS_PENDING_ISSUE) {
            return json(['code' => 400, 'msg' => '只有「已审核待发放」的记录才能打印']);
        }
        if ($record['print_status'] !== RecordPrintFlowService::PRINT_AUTHORIZED) {
            return json(['code' => 403, 'msg' => '尚未获得打印授权，请先提交打印申请并等待审批通过']);
        }

        // 申请时填的记录页页数；历史数据没有该字段时退化为 1 页
        $recordPages = (int) ($record['print_record_pages'] ?: RecordDocSplitService::DEFAULT_RECORD_PAGES);

        $contentHtml = $this->buildRecordDocContentHtml($record);
        $html = \app\dms\service\PrintPageService::build($record, $contentHtml, [
            'print_time'   => date('Y-m-d H:i:s'),
            'biz'          => 'record',
            'record_pages' => $recordPages,
        ]);

        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /**
     * 完成记录打印：生成打印记录，并重置打印授权
     *
     * 需求 5 / 5.1 / 5.2 / 5.3：
     *   · 写一条打印记录（打印时间 / 申请人 / 打印人）
     *   · 授权回到 idle，按钮变回「申请打印」，下次打印需重新申请
     *
     * 由打印页在 window.print() 返回后回调：浏览器打印是异步的，
     * 用户取消打印对话框时前端不会回调，因此不会产生虚假打印记录。
     *
     * POST /dms/record_manage/record_finish_print { id, page_count }
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordFinishPrint(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id        = (int) $request->param('id', 0, 'intval');
        $pageCount = (int) $request->param('page_count', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        $result = RecordPrintFlowService::finishPrint(
            $id,
            $pageCount,
            $this->getUserId(),
            $this->getRealname() ?: $this->getUsername()
        );

        return json($result);
    }

    /**
     * 记录打印日志（需求 5：操作列「打印日志」按钮展示打印记录）
     *
     * GET /dms/record_manage/record_print_logs?id={记录ID}
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordPrintLogs(Request $request)
    {
        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        $record = RecordService::getById($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '记录不存在或已删除']);
        }

        $logs = RecordPrintFlowService::printLogs($id);

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'list'  => $logs,
                'total' => count($logs),
                'record' => [
                    'id'          => (int) $record['id'],
                    'record_no'   => $record['record_no'],
                    'record_name' => $record['record_name'],
                ],
                // 打印与补打分属两个计数器：只读 print_total 会把「只有补打」的记录统计成 0
                'print_total'   => (int) $record['print_total'],
                'reprint_total' => (int) $record['reprint_total'],
            ],
        ]);
    }

    /**
     * 记录打印申请审批（通过 / 退回）
     *
     * 复用与创建审核相同的审批入口语义，但走 RecordPrintFlowService，
     * 保证打印授权的授予/回收口径与批记录一致。
     *
     * POST /dms/record_manage/record_print_approval { task_id, action(pass|reject), opinion }
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordPrintApproval(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $taskId  = (int) $request->param('task_id', 0, 'intval');
        $action  = $request->param('action', '', 'trim');
        $opinion = $request->param('opinion', '', 'trim');

        if ($taskId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少审批任务ID']);
        }
        if (!in_array($action, ['pass', 'reject'], true)) {
            return json(['code' => 400, 'msg' => '参数错误：审批动作不合法']);
        }
        if ($action === 'reject' && mb_strlen($opinion) < 2) {
            return json(['code' => 400, 'msg' => '退回必须填写原因']);
        }

        $userId   = $this->getUserId();
        $userName = $this->getRealname() ?: $this->getUsername();

        $result = ($action === 'pass')
            ? RecordPrintFlowService::approve($taskId, $userId, $userName, $opinion)
            : RecordPrintFlowService::reject($taskId, $userId, $userName, $opinion);

        return json($result);
    }

    /**
     * 打印申请审批进度（提交审核进度之外的第二条流程线）
     *
     * GET /dms/record_manage/record_print_progress?id=
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordPrintProgress(Request $request)
    {
        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        $record = RecordService::getById($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '记录不存在或已删除']);
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'record'   => RecordService::formatRow($record),
                'progress' => RecordPrintFlowService::progress($id),
            ],
        ]);
    }

    /**
     * 记录签收 - 扫码/输入条码查询
     *
     * 与 APP 扫码签收（qrs/Scan/scanInfo）走同一个 ScanReceiveService，
     * 只是前置固定了业务归属：本条记录必须属于当前 id 对应的记录，
     * 防止用户在 A 记录的签收弹窗里扫了 B 记录的条码，签收结果串到别的档案上。
     *
     * 条码格式：RC{记录ID}-P{页码}，补打件为 RC{记录ID}-P{页码}-R{补打版本}
     *
     * GET /dms/record_manage/record_sign_scan?id=&barcode=
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordSignScan(Request $request)
    {
        $id      = (int) $request->param('id', 0, 'intval');
        $barcode = trim((string) $request->param('barcode', ''));

        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }
        if ($barcode === '') {
            return json(['code' => 400, 'msg' => '请扫码或输入条码内容']);
        }

        $record = RecordService::getById($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '记录不存在或已删除']);
        }

        $username = $this->getUsername();
        $result = ScanReceiveService::scanInfo($barcode, $username);
        if ($result['code'] !== 200) {
            return json($result);
        }

        // 条码必须指向本条记录：条码前缀是 RC{记录ID}，解析出的 ID 与当前记录不一致时直接拒绝
        $parsed = ScanReceiveService::parseBarcode($barcode);
        if ($parsed['biz'] !== ScanReceiveService::BIZ_RECORD) {
            return json([
                'code' => 400,
                'msg'  => '条码不属于记录管理（记录条码应以 RC 开头），请在对应模块签收',
            ]);
        }
        if ((int) $parsed['record_id'] !== $id) {
            return json([
                'code' => 400,
                'msg'  => '该条码属于其它记录，请在本记录对应的文件上扫码',
            ]);
        }

        // 签收前提：记录必须已审核待发放，且本人是发放对象
        if ($record['status'] !== RecordFlowService::STATUS_PENDING_ISSUE) {
            return json([
                'code' => 400,
                'msg'  => '该记录当前状态为「' . RecordService::statusText($record['status']) . '」，校验通过后方可签收',
            ]);
        }

        return json($result);
    }

    /**
     * 记录签收 - 提交签收（重新认证密码 + 写签名与签收记录）
     *
     * 与 APP 扫码签收（qrs/Scan/signReceive）共用同一实现，
     * 保证 PC 端与移动端的签名口径、防重复规则完全一致。
     *
     * POST /dms/record_manage/record_sign_submit { id, barcode, password }
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordSignSubmit(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id       = (int) $request->param('id', 0, 'intval');
        $barcode  = trim((string) $request->param('barcode', ''));
        $password = (string) $request->param('password', '');

        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }
        if ($barcode === '') {
            return json(['code' => 400, 'msg' => '请扫码或输入条码内容']);
        }
        if ($password === '') {
            return json(['code' => 400, 'msg' => '请输入签名密码']);
        }

        $record = RecordService::getById($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '记录不存在或已删除']);
        }

        // 与扫码查询同一套前置校验：不能绕过界面直接把别的记录签掉
        $parsed = ScanReceiveService::parseBarcode($barcode);
        if ($parsed['biz'] !== ScanReceiveService::BIZ_RECORD) {
            return json(['code' => 400, 'msg' => '条码不属于记录管理（记录条码应以 RC 开头）']);
        }
        if ((int) $parsed['record_id'] !== $id) {
            return json(['code' => 400, 'msg' => '该条码属于其它记录，请在本记录对应的文件上扫码']);
        }

        return json(ScanReceiveService::signReceive($barcode, $this->getUsername(), $password));
    }

    /**
     * 记录回收 - 回收概览（需求 007-1.1 / 1.3 / 2）
     *
     * 回收对象 = 已签收的「件」：签收一条（含补打件）就对应一件要回收的实物。
     * 返回：
     *   total_count      需要扫码回收的件数（= 已签收件数）
     *   recycled_count   已回收件数
     *   pending_count    待回收件数
     *   recycled_pages   已回收页码（需求要展示「已经回收完成的页码」）
     *   pending_pages    待回收页码
     *   all_done         是否全部回收完成（需求 2）
     *   has_sign         是否有签收记录（需求 1.3：无签收记录时只提示，不进入回收）
     *
     * GET /dms/record_manage/record_recycle_info?id=
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordRecycleInfo(Request $request)
    {
        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }

        $record = RecordService::getById($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '记录不存在或已删除']);
        }

        $info = $this->buildRecycleInfo($id);

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => array_merge($info, [
                'record' => [
                    'id'                => (int) $record['id'],
                    'record_no'         => $record['record_no'],
                    'record_name'       => $record['record_name'],
                    'doc_code'          => $record['doc_code'],
                    'issue_target_name' => $record['issue_target_name'],
                ],
                'recycle_logs' => $this->recordRecycleLogs($id),
                'sign_logs'    => $this->recordSignLogs($id),
            ]),
        ]);
    }

    /**
     * 记录回收 - 逐页回收（需求 007-1.2）
     *
     * 扫码枪扫页脚条码，或手动输入条码 / 页码，一次回收一页（一件）。
     * 兼容输入：
     *   1. 纯页码：3 / P3 / P003
     *   2. 记录短条码：RC{记录ID}-P{页码}，如 RC12-P003
     *   3. 补打短条码：RC{记录ID}-P{页码}-R{补打版本}，如 RC12-P003-R2
     *   4. 旧长条码：{记录编号}-P{页码}[-R{n}]
     *
     * POST /dms/record_manage/record_recycle { id, barcode }
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordRecycle(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id      = (int) $request->param('id', 0, 'intval');
        $barcode = trim((string) $request->param('barcode', ''));

        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少记录ID']);
        }
        if ($barcode === '') {
            return json(['code' => 400, 'msg' => '请扫码或输入条码 / 页码']);
        }

        $record = RecordService::getById($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '记录不存在或已删除']);
        }

        // 需求 1.3：没有签收记录就没有可回收的对象，直接拒绝
        $info = $this->buildRecycleInfo($id);
        if (!$info['has_sign']) {
            return json(['code' => 400, 'msg' => '该文件无签收记录，无法回收']);
        }

        list($pageNo, $reprintSeq, $err) = $this->parseRecycleInput($barcode, $id, $record['record_no']);
        if ($err !== '') {
            return json(['code' => 400, 'msg' => $err]);
        }

        $userId   = $this->getUserId();
        $userName = $this->getRealname() ?: $this->getUsername();

        return json($this->recyclePage($id, $record['record_no'], $pageNo, $reprintSeq, $userId, $userName));
    }

    /**
     * 回收概览计算（需求 007 的进度口径）
     *
     * 「件」以签收条码为准：已签收的条码集合 = 需回收件；减去已回收条码 = 待回收件。
     * 这样补打件（条码带 -R{n}）会被当作独立的一件，与原件的回收互不影响。
     *
     * @param int $recordId
     * @return array
     */
    private function buildRecycleInfo($recordId)
    {
        $recordId = (int) $recordId;

        $signBarcodes = $this->safeColumn(self::RECORD_SIGN_LOG_TABLE, $recordId);
        $hasSign = !empty($signBarcodes);

        $recycledBarcodes = $this->safeColumn(self::RECORD_RECYCLE_LOG_TABLE, $recordId);

        // 待回收 = 签收 - 已回收
        $pendingBarcodes = array_values(array_diff($signBarcodes, $recycledBarcodes));

        $totalCount    = count($signBarcodes);
        // 已回收数只统计「签收条码中已回收的」，避免把历史脏数据算进进度
        $recycledCount = count(array_intersect($signBarcodes, $recycledBarcodes));
        $pendingCount  = $totalCount - $recycledCount;

        return [
            'has_sign'          => $hasSign,
            'total_count'       => $totalCount,        // 需要扫码回收的件数
            'recycled_count'    => $recycledCount,     // 已回收件数
            'pending_count'     => $pendingCount,      // 待回收件数
            'recycled_barcodes' => array_values(array_intersect($signBarcodes, $recycledBarcodes)),
            'pending_barcodes'  => $pendingBarcodes,
            // 页码集合：一个页码可能有多件（原件 + 多次补打），这里去重后按页展示
            'recycled_pages'    => $this->barcodesToPages(array_values(array_intersect($signBarcodes, $recycledBarcodes))),
            'pending_pages'     => $this->barcodesToPages($pendingBarcodes),
            'all_done'          => $totalCount > 0 && $recycledCount >= $totalCount,
        ];
    }

    /**
     * 取某记录在某日志表中的全部条码（去重排序）
     *
     * @param string $table
     * @param int    $recordId
     * @return array
     */
    private function safeColumn($table, $recordId)
    {
        try {
            $rows = Db::name($table)->where('record_id', (int) $recordId)->column('barcode');
        } catch (\Exception $e) {
            return [];
        }
        $rows = array_values(array_unique(array_filter(array_map('trim', $rows))));
        sort($rows);
        return $rows;
    }

    /**
     * 条码集合 → 页码集合（去重升序）
     *
     * @param array $barcodes
     * @return array
     */
    private function barcodesToPages(array $barcodes)
    {
        $pages = [];
        foreach ($barcodes as $b) {
            $parsed = $this->parseRecycleInput($b, 0, '');
            if ($parsed[0] > 0) {
                $pages[$parsed[0]] = $parsed[0];
            }
        }
        $pages = array_values($pages);
        sort($pages);
        return $pages;
    }

    /**
     * 解析回收输入（条码或页码），返回 [页码, 补打序号, 错误信息]
     *
     * @param string $input
     * @param int    $recordId 当前记录ID（校验条码归属，传 0 表示只解析不校验）
     * @param string $recordNo 当前记录编号（校验旧长条码归属）
     * @return array [int $pageNo, int $reprintSeq, string $error]
     */
    private function parseRecycleInput($input, $recordId, $recordNo)
    {
        $input = trim((string) $input);
        if ($input === '') {
            return [0, 0, '请扫码或输入条码 / 页码'];
        }

        // 1. 纯页码：3 / P3 / P003（原件）
        if (preg_match('/^P?(\d{1,4})$/i', $input, $m)) {
            return [(int) $m[1], 0, ''];
        }

        // 2. 记录补打短条码：RC{record_id}-P{page}-R{seq}
        if (preg_match('/^RC(\d+)-P(\d+)-R(\d+)$/i', $input, $m)) {
            if ($recordId > 0 && (int) $m[1] !== (int) $recordId) {
                return [0, 0, '条码对应的记录与当前记录不一致'];
            }
            return [(int) $m[2], (int) $m[3], ''];
        }

        // 3. 记录短条码：RC{record_id}-P{page}
        if (preg_match('/^RC(\d+)-P(\d+)$/i', $input, $m)) {
            if ($recordId > 0 && (int) $m[1] !== (int) $recordId) {
                return [0, 0, '条码对应的记录与当前记录不一致'];
            }
            return [(int) $m[2], 0, ''];
        }

        // 4. 记录无页码：RC{record_id}
        if (preg_match('/^RC(\d+)$/i', $input, $m)) {
            if ($recordId > 0 && (int) $m[1] !== (int) $recordId) {
                return [0, 0, '条码对应的记录与当前记录不一致'];
            }
            return [1, 0, ''];
        }

        // 5. 批记录条码：明确提示，避免用户在记录管理里扫批记录的条码
        if (preg_match('/^PB\d+-P\d+/i', $input)) {
            return [0, 0, '该条码属于生产批记录，请在对应模块回收'];
        }

        // 6. 补打旧长条码：{record_no}-P{page}-R{seq}
        if (preg_match('/^(.*)-P(\d+)-R(\d+)$/', $input, $m)) {
            $no = trim($m[1]);
            if ($recordNo !== '' && $no !== '' && $no !== (string) $recordNo) {
                return [0, 0, '条码对应的记录与当前记录不一致'];
            }
            return [(int) $m[2], (int) $m[3], ''];
        }

        // 7. 旧长条码：{record_no}-P{page}
        if (preg_match('/^(.*)-P(\d+)$/', $input, $m)) {
            $no = trim($m[1]);
            if ($recordNo !== '' && $no !== '' && $no !== (string) $recordNo) {
                return [0, 0, '条码对应的记录与当前记录不一致'];
            }
            return [(int) $m[2], 0, ''];
        }

        return [0, 0, '无法识别的条码格式，请输入页码（如 3 / P003）或扫码'];
    }

    /**
     * 规范回收条码：RC{record_id}-P{page}[-R{seq}]
     *
     * @param int $recordId
     * @param int $pageNo
     * @param int $reprintSeq
     * @return string
     */
    private function normalizeRecycleBarcode($recordId, $pageNo, $reprintSeq = 0)
    {
        $b = 'RC' . (int) $recordId . '-P' . str_pad((string) (int) $pageNo, 3, '0', STR_PAD_LEFT);
        if ((int) $reprintSeq > 0) {
            $b .= '-R' . (int) $reprintSeq;
        }
        return $b;
    }

    /**
     * 逐页回收：校验（已签收 + 未回收）后写入回收记录
     *
     * @param int    $recordId
     * @param string $recordNo
     * @param int    $pageNo
     * @param int    $reprintSeq
     * @param int    $userId
     * @param string $userName
     * @return array ['code'=>, 'msg'=>, 'data'=>]
     */
    private function recyclePage($recordId, $recordNo, $pageNo, $reprintSeq, $userId, $userName)
    {
        $recordId   = (int) $recordId;
        $pageNo     = (int) $pageNo;
        $reprintSeq = (int) $reprintSeq;
        if ($recordId <= 0 || $pageNo <= 0) {
            return ['code' => 400, 'msg' => '参数错误：页码无效'];
        }

        // 规范条码用于判重与留痕；同时兼容历史签收记录里可能存的旧长条码
        $normBarcode   = $this->normalizeRecycleBarcode($recordId, $pageNo, $reprintSeq);
        $legacyBarcode = $recordNo . '-P' . str_pad((string) $pageNo, 3, '0', STR_PAD_LEFT)
            . ($reprintSeq > 0 ? '-R' . $reprintSeq : '');

        // 校验已签收：只能回收「已经签收到手上」的实物
        $signed = Db::name(self::RECORD_SIGN_LOG_TABLE)
            ->where('record_id', $recordId)
            ->where(function ($q) use ($normBarcode, $legacyBarcode) {
                $q->where('barcode', $normBarcode)->whereOr('barcode', $legacyBarcode);
            })
            ->find();
        if (!$signed) {
            return ['code' => 400, 'msg' => '该条码尚未签收，无法回收'];
        }

        // 防重复回收：同一条码只回收一次（补打件条码不同，可分别回收）
        $exist = Db::name(self::RECORD_RECYCLE_LOG_TABLE)
            ->where('record_id', $recordId)
            ->where('barcode', $normBarcode)
            ->find();
        if ($exist) {
            return ['code' => 400, 'msg' => '该条码对应的件已回收，请勿重复回收'];
        }

        $now = date('Y-m-d H:i:s');
        try {
            Db::name(self::RECORD_RECYCLE_LOG_TABLE)->insert([
                'record_id'         => $recordId,
                'record_no'         => (string) $recordNo,
                'page_no'           => $pageNo,
                'barcode'           => $normBarcode,
                'recycle_user_id'   => (int) $userId,
                'recycle_user_name' => (string) $userName,
                'recycle_time'      => $now,
                'create_time'       => $now,
            ]);
        } catch (\Exception $e) {
            // 唯一键兜底：并发下两个窗口同时回收同一条码时，后到的那个会在这里被拦下
            return ['code' => 400, 'msg' => '该条码对应的件已回收，请勿重复回收'];
        }

        $info = $this->buildRecycleInfo($recordId);

        // 全部回收完成时回写记录主表的回收状态，便于列表侧判断（不作为唯一真相）
        if ($info['all_done']) {
            try {
                Db::name(RecordService::TABLE)->where('id', $recordId)->update([
                    'recycle_status' => 'done',
                    'update_time'    => $now,
                ]);
            } catch (\Exception $e) {
                // 主状态回写失败不影响已落库的回收记录
            }
        }

        return [
            'code' => 200,
            'msg'  => '第 ' . $pageNo . ' 页' . ($reprintSeq > 0 ? '（补打 ' . $reprintSeq . '）' : '') . '回收成功',
            'data' => [
                'page_no'        => $pageNo,
                'reprint_seq'    => $reprintSeq,
                'barcode'        => $normBarcode,
                'total_count'    => $info['total_count'],
                'recycled_count' => $info['recycled_count'],
                'pending_count'  => $info['pending_count'],
                'recycled_pages' => $info['recycled_pages'],
                'pending_pages'  => $info['pending_pages'],
                'all_done'       => $info['all_done'],
            ],
        ];
    }

    /**
     * 记录详情（详情弹窗展示）
     *
     * 展示口径与「生产批记录明细」弹窗（productionBatchDetail）保持一致：
     *   基本信息 + 打印记录 + 签收记录 + 回收记录 + 打印/补打申请进度 + 创建审核进度 + 待办标记
     * 三条流程（WF202612020002 创建审核 / WF202612030001 打印申请 / WF202612030002 补打申请）
     * 各自独立取进度，避免混在同一条时间线上。
     *
     * 返回字段保持向后兼容：record / progress 仍然存在，新增字段均为增量追加。
     *
     * GET /dms/record_manage/recordProgress?id=
     * @param Request $request
     * @return \think\response\Json
     */
    public function recordProgress(Request $request)
    {
        $id = $request->param('id', 0, 'intval');
        $record = RecordService::getById($id);
        if (!$record) {
            return json(['code' => 404, 'msg' => '记录不存在或已删除']);
        }

        // 1) 基本信息（formatRow 会补齐状态文案、打印/补打授权文案与按钮裁决）
        $row = RecordService::formatRow($record);

        // 2) 三段流转轨迹：打印记录 / 签收记录 / 回收记录
        $printLogs   = RecordPrintFlowService::printLogs($id);
        $signLogs    = $this->recordSignLogs($id);
        $recycleLogs = $this->recordRecycleLogs($id);

        // 3) 三条独立流程的进度
        $progress = RecordFlowService::progress($id);
        $printProgress = RecordPrintFlowService::progress($id);
        $reprintProgress = RecordPrintFlowService::reprintProgress($id);

        // 4) 当前用户在三套流程上的待办
        $userId         = $this->getUserId();
        $myTask         = null;
        $myPrintTask    = null;
        $myReprintTask  = null;
        if ($userId > 0) {
            if ($row['status'] === RecordFlowService::STATUS_REVIEWING) {
                $myTask = RecordFlowService::myPendingTask($id, $userId);
            }
            if ($row['print_status'] === RecordPrintFlowService::PRINT_APPLYING) {
                $myPrintTask = RecordPrintFlowService::myPendingTask($id, $userId);
            }
            if ($row['reprint_status'] === RecordPrintFlowService::REPRINT_APPLYING) {
                $myReprintTask = RecordPrintFlowService::myPendingReprintTask($id, $userId);
            }
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'record'           => $row,
                'progress'         => $progress,
                'print_progress'   => $printProgress,
                'reprint_progress' => $reprintProgress,
                'print_logs'       => $printLogs,
                'sign_logs'        => $signLogs,
                'recycle_logs'     => $recycleLogs,
                'my_task'          => $myTask ? [
                    'id'            => (int) $myTask['id'],
                    'assignee_name' => (string) $myTask['assignee_name'],
                ] : null,
                'my_print_task'    => $myPrintTask ? [
                    'id'            => (int) $myPrintTask['id'],
                    'assignee_name' => (string) $myPrintTask['assignee_name'],
                ] : null,
                'my_reprint_task'  => $myReprintTask ? [
                    'id'            => (int) $myReprintTask['id'],
                    'assignee_name' => (string) $myReprintTask['assignee_name'],
                ] : null,
                'can_approve'         => $myTask ? true : false,
                'can_approve_print'   => $myPrintTask ? true : false,
                'can_approve_reprint' => $myReprintTask ? true : false,
            ],
        ]);
    }

    /**
     * 记录签收记录（与生产批记录明细的「签收记录」分节同口径）
     *
     * 数据来源：els_dms_record_sign_log（APP 扫码 / 输入条码签收后写入），
     * 左联 els_xdms_signature 带出电子签名编号，便于追溯。
     * 与批记录的 els_dms_production_batch_sign_log 同构、分表存放，
     * 由条码前缀区分（记录管理 RC / 生产批记录 PB），互不串档。
     * 展示口径：时间倒序，最新一次在最前，序号按次数递减。
     *
     * @param int $recordId
     * @return array
     */
    private function recordSignLogs($recordId)
    {
        try {
            $rows = Db::name(self::RECORD_SIGN_LOG_TABLE)
                ->alias('s')
                ->join('xdms_signature sig', 's.signature_id = sig.id', 'LEFT')
                ->where('s.record_id', (int) $recordId)
                ->order('s.id desc')
                ->field('s.id, s.record_no, s.barcode, s.page_no, s.signer_name, s.sign_time, sig.signature_no')
                ->select();
        } catch (\Exception $e) {
            // 签收日志表尚未初始化时不应拖垮整个详情弹窗
            return [];
        }

        $list = [];
        $seq  = count($rows);
        foreach ($rows as $r) {
            $list[] = [
                'id'           => (int) $r['id'],
                'seq'          => $seq--,
                'page_no'      => (int) $r['page_no'],
                'signer_name'  => $r['signer_name'] ?: '',
                'sign_time'    => $r['sign_time'] ?: '',
                'barcode'      => $r['barcode'] ?: '',
                'signature_no' => isset($r['signature_no']) ? (string) $r['signature_no'] : '',
            ];
        }
        return $list;
    }

    /**
     * 记录回收记录（与生产批记录明细的「回收记录」分节同口径）
     *
     * 数据来源：els_dms_record_recycle_log（扫码/输入条码逐页回收后写入）。
     * 与批记录的 els_dms_production_batch_recycle_log 同构、分表存放。
     * 展示口径：时间倒序，最新一次在最前，序号按次数递减。
     *
     * @param int $recordId
     * @return array
     */
    private function recordRecycleLogs($recordId)
    {
        try {
            $rows = Db::name(self::RECORD_RECYCLE_LOG_TABLE)
                ->where('record_id', (int) $recordId)
                ->order('id desc')
                ->select();
        } catch (\Exception $e) {
            return [];
        }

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

    // ========================================================================
    // 内部辅助
    // ========================================================================

    /**
     * 记录类文档基础查询（已生效 + 已配置纸质发放）
     * @param string $keyword
     * @return \think\db\Query
     */
    private function recordDocQuery($keyword = '')
    {
        $query = Db::name('dms_doc_draft')
            ->where('status', 'effective')
            ->whereNull('delete_time')
            ->whereNotNull('paper_dept_list')
            ->where('paper_dept_list', '<>', '')
            ->where('paper_dept_list', '<>', '[]')
            ->field('id, doc_code, doc_name, doc_version, category_name, '
                . 'paper_dept_list, expected_effect_date, owner_dept_name');

        if ($keyword !== '') {
            $query->where('doc_code|doc_name|doc_version', 'like', '%' . $keyword . '%');
        }

        return $query->order('id desc');
    }

    /**
     * 按主键取记录类文档（已生效）
     * @param int $draftId
     * @return array|null
     */
    private function findRecordDoc($draftId)
    {
        return Db::name('dms_doc_draft')
            ->where('id', $draftId)
            ->where('status', 'effective')
            ->whereNull('delete_time')
            ->find();
    }

    /**
     * 解析拟发份数（paper_dept_list 中各部门份数之和）
     * @param string $paperDeptList JSON 串
     * @return int
     */
    private function planCopies($paperDeptList)
    {
        $total = 0;
        $list  = json_decode((string) $paperDeptList, true);
        if (is_array($list)) {
            foreach ($list as $item) {
                if (!empty($item['dept_id'])) {
                    $total += isset($item['copies']) ? intval($item['copies']) : 0;
                }
            }
        }
        return $total;
    }

    /**
     * 已发放份数（按纸质副本台账计数）
     * @param int $draftId
     * @return int
     */
    private function issuedCopies($draftId)
    {
        return (int) Db::name('dms_doc_print_log')->where('draft_id', $draftId)->count();
    }

    /**
     * 纸质发放部门名称串（用于列表展示）
     * @param string $paperDeptList JSON 串
     * @return string
     */
    private function paperDeptNames($paperDeptList)
    {
        $list = json_decode((string) $paperDeptList, true);
        if (!is_array($list) || !$list) {
            return '';
        }

        $deptIds = [];
        foreach ($list as $item) {
            if (!empty($item['dept_id'])) {
                $deptIds[] = intval($item['dept_id']);
            }
        }
        if (!$deptIds) {
            return '';
        }

        $names = Db::name('department')
            ->whereIn('id', $deptIds)
            ->column('department_name');
        return $names ? implode('、', $names) : '';
    }
}
