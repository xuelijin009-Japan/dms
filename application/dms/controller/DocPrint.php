<?php
namespace app\dms\controller;

use think\Request;
use think\Db;
use app\dms\service\DocPrintFlowService;
use app\dms\service\ProductionBatchFlowService;
use app\dms\service\ProductionBatchService;
use app\dms\service\PrintLogService;
use app\dms\service\DocShareFlowService;
use app\dms\service\RecordService;
use app\dms\service\RecordFlowService;
use app\dms\service\RecordPrintFlowService;

/**
 * 受控打印控制器
 *
 * 定位：全公司受控纸质件的「唯一打印入口」。这里的待打印任务是三类数据的汇总：
 *   1. 文档受控打印——已生效、配置了纸质发放份数的文档（与文件分发同源），
 *      经「打印申请 → 审批通过」后进入待打印队列；
 *   2. 生产批记录打印——批记录管理里申请的整份打印，审批通过后同样落在本页；
 *   3. 生产批记录补打——批记录管理里申请的补打，审批通过后同样落在本页。
 *
 * 数据互通的做法（不是同步两份数据，而是共用同一份数据）：
 *   · 批记录任务的读取、打印页、完成回写全部走 ProductionBatchService /
 *     PrintLogService / PrintPageService，与批记录管理模块操作的是同一张表、
 *     同一个授权字段、同一份打印日志；
 *   · 文档任务的授权状态存 els_dms_doc_print_state，审批流程与批记录共用
 *     WF202611300001（打印申请）/ WF202611300002（补打申请）；
 *   · 因此在任何一侧打印完，另一侧的授权状态、打印日志、待打印队列会同时变化。
 *
 * 条形码与生产批记录保持一致（同一套规则、同一位置）：
 *   · 规则：Code128-B（BarcodeService），每页一个条码，
 *           批记录 PB{记录ID}-P{页码}[-R{补打序号}]，
 *           文档   ELS-{文档ID}-P{页码}-C{份次}（补打为 -R{补打序号}）；
 *   · 位置：每页页脚正中间，左侧「页码：n / N」、右侧「打印时间」；
 *   · 版式：A4、同一组页边距、同一套分页与绘码脚本（PrintPageService / DocPrintPageService）。
 *
 * Class DocPrint
 * @package app\dms\controller
 */
class DocPrint extends Base
{
    /** 待打印任务类型 */
    const TASK_DOC_PRINT     = 'doc_print';
    const TASK_DOC_REPRINT   = 'doc_reprint';
    const TASK_RECORD_PRINT  = 'record_print';
    const TASK_RECORD_REPRINT = 'record_reprint';
    /** 记录管理（005）的打印任务：与批记录是两套独立业务，需分别标注 */
    const TASK_RECORD_MGMT_PRINT = 'record_mgmt_print';

    public static $taskTypeText = [
        self::TASK_DOC_PRINT      => '文档打印',
        self::TASK_DOC_REPRINT    => '文档补打',
        self::TASK_RECORD_PRINT   => '批记录打印',
        self::TASK_RECORD_REPRINT => '批记录补打',
        self::TASK_RECORD_MGMT_PRINT => '记录打印',
    ];

    // ========================================================================
    // 页面
    // ========================================================================

    /**
     * 受控打印列表页
     */
    public function index()
    {
        return $this->fetch('doc_print/index');
    }

    // ========================================================================
    // 列表
    // ========================================================================

    /**
     * 受控打印列表
     *
     * 返回两部分：
     *   tasks       待打印任务（已获授权、等待打印/补打）
     *   docs        文档受控打印台账（含可申请、申请中、可打印、已打印份数）
     *   applying    审批中的申请（当前用户是审批人时可在此直接审批）
     *
     * GET /dms/doc_print/getList?keyword=&task_type=
     * @param Request $request
     * @return \think\response\Json
     */
    public function getList(Request $request)
    {
        $keyword  = $request->param('keyword', '', 'trim');
        $taskType = $request->param('task_type', '', 'trim');

        $userId = $this->getUserId();
        $now    = date('Y-m-d H:i:s');

        $tasks   = array_merge(
            $this->buildDocTasks($keyword, $userId),
            $this->buildRecordTasks($keyword, $userId),
            $this->buildRecordMgmtTasks($keyword)
        );

        if ($taskType !== '') {
            $tasks = array_values(array_filter($tasks, function ($t) use ($taskType) {
                return $t['task_type'] === $taskType;
            }));
        }

        // 待打印在前，同类型按时间倒序
        usort($tasks, function ($a, $b) {
            return strcmp((string) $b['auth_time'], (string) $a['auth_time']);
        });

        $docs     = $this->buildDocLedger($keyword, $userId);
        $applying = $this->buildApplyingTasks($keyword, $userId);

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'tasks'     => $tasks,
                'docs'      => $docs,
                'applying'  => $applying,
                'server_time' => $now,
                'stats'     => [
                    'task_total'    => count($tasks),
                    'doc_task'      => count(array_filter($tasks, function ($t) {
                        return in_array($t['task_type'], [self::TASK_DOC_PRINT, self::TASK_DOC_REPRINT], true);
                    })),
                    'record_task'   => count(array_filter($tasks, function ($t) {
                        return in_array($t['task_type'], [self::TASK_RECORD_PRINT, self::TASK_RECORD_REPRINT], true);
                    })),
                    'applying_total' => count($applying),
                ],
            ],
        ]);
    }

    /**
     * 文档受控打印台账 / 可申请列表
     *
     * 数据口径：已生效 + 未删除 + 配置了纸质发放份数（paper_dept_list）的文档，
     * 与文件分发的口径保持一致。
     *
     * @param string $keyword
     * @param int    $userId
     * @return array
     */
    private function buildDocLedger($keyword, $userId)
    {
        $query = Db::name('dms_doc_draft')
            ->where('status', 'effective')
            ->whereNull('delete_time')
            ->whereNotNull('paper_dept_list')
            ->where('paper_dept_list', '<>', '')
            ->where('paper_dept_list', '<>', '[]');

        if ($keyword !== '') {
            $query->where('doc_code|doc_name|doc_version', 'like', '%' . $keyword . '%');
        }

        $drafts = $query->order('id desc')
            ->field('id, doc_code, doc_name, doc_version, category_name, paper_dept_list')
            ->select();

        if (empty($drafts)) {
            return [];
        }

        $docIds = array_map(function ($d) {
            return (int) $d['id'];
        }, $drafts);

        // 打印台账（每打印一份一行，条形码唯一）：用于统计已打印份数
        $printedMap = [];
        $logRows = Db::name('dms_doc_print_log')
            ->whereIn('draft_id', $docIds)
            ->field('draft_id, count(*) as cnt')
            ->group('draft_id')
            ->select();
        foreach ($logRows as $r) {
            $printedMap[(int) $r['draft_id']] = (int) $r['cnt'];
        }

        // 授权状态：一次取齐，避免逐行查询
        $stateMap = DocPrintFlowService::rows($docIds);

        $rows = [];
        foreach ($drafts as $d) {
            $docId = (int) $d['id'];

            // 拟发份数 = 所有分发部门份数之和
            $planCopies = 0;
            $list = json_decode($d['paper_dept_list'], true);
            if (is_array($list)) {
                foreach ($list as $item) {
                    if (!empty($item['dept_id'])) {
                        $planCopies += isset($item['copies']) ? intval($item['copies']) : 0;
                    }
                }
            }
            if ($planCopies <= 0) {
                continue;
            }

            $state = isset($stateMap[$docId]) ? $stateMap[$docId] : [];
            $printStatus   = !empty($state['print_status']) ? $state['print_status'] : DocPrintFlowService::PRINT_IDLE;
            $reprintStatus = !empty($state['reprint_status']) ? $state['reprint_status'] : DocPrintFlowService::REPRINT_IDLE;

            $printed    = isset($printedMap[$docId]) ? $printedMap[$docId] : 0;
            $authorized = (int) (isset($state['print_authorized_copies']) ? $state['print_authorized_copies'] : 0);
            $printedInAuth = (int) (isset($state['print_printed_copies']) ? $state['print_printed_copies'] : 0);
            $authRemain = ($printStatus === DocPrintFlowService::PRINT_AUTHORIZED)
                ? max(0, $authorized - $printedInAuth) : 0;

            $rows[] = [
                'doc_id'            => $docId,
                'doc_code'          => $d['doc_code'] ?: '',
                'doc_name'          => $d['doc_name'] ?: '',
                'doc_version'       => $d['doc_version'] ?: '',
                'category_name'     => $d['category_name'] ?: '',
                'plan_copies'       => $planCopies,               // 拟发放份数
                'printed_copies'    => $printed,                  // 已打印份数（台账口径）
                'remain_copies'     => max(0, $planCopies - $printed),
                'print_status'      => $printStatus,
                'print_status_text' => isset(DocPrintFlowService::$printStatusText[$printStatus])
                    ? DocPrintFlowService::$printStatusText[$printStatus] : $printStatus,
                'apply_copies'      => (int) (isset($state['print_apply_copies']) ? $state['print_apply_copies'] : 0),
                'authorized_copies' => $authorized,
                'auth_remain'       => $authRemain,               // 本次授权剩余可打印份数
                'print_apply_user_name' => isset($state['print_apply_user_name']) ? $state['print_apply_user_name'] : '',
                'print_apply_time'  => isset($state['print_apply_time']) ? $state['print_apply_time'] : '',
                'print_returned'    => (int) (isset($state['print_returned']) ? $state['print_returned'] : 0),
                'reprint_status'    => $reprintStatus,
                'reprint_status_text' => isset(DocPrintFlowService::$reprintStatusText[$reprintStatus])
                    ? DocPrintFlowService::$reprintStatusText[$reprintStatus] : $reprintStatus,
                'reprint_pages'     => isset($state['reprint_pages']) ? $state['reprint_pages'] : '',
                'reprint_remark'    => isset($state['reprint_remark']) ? $state['reprint_remark'] : '',
                'reprint_total'     => (int) (isset($state['reprint_total']) ? $state['reprint_total'] : 0),
                'reprint_returned'  => (int) (isset($state['reprint_returned']) ? $state['reprint_returned'] : 0),
                // 按钮可见性由后端裁定，前端不自行判断状态机
                'can_apply_print'   => $printStatus === DocPrintFlowService::PRINT_IDLE,
                'can_print'         => $printStatus === DocPrintFlowService::PRINT_AUTHORIZED && $authRemain > 0,
                'print_applying'    => $printStatus === DocPrintFlowService::PRINT_APPLYING,
                'can_apply_reprint' => $reprintStatus === DocPrintFlowService::REPRINT_IDLE && $printed > 0,
                'can_reprint'       => $reprintStatus === DocPrintFlowService::REPRINT_AUTHORIZED,
                'reprint_applying'  => $reprintStatus === DocPrintFlowService::REPRINT_APPLYING,
            ];
        }

        return $rows;
    }

    /**
     * 待打印任务：文档（打印授权已通过、尚有剩余份次）
     *
     * @param string $keyword
     * @param int    $userId
     * @return array
     */
    private function buildDocTasks($keyword, $userId)
    {
        $ledger = $this->buildDocLedger($keyword, $userId);
        $rows   = [];

        foreach ($ledger as $doc) {
            if ($doc['can_print']) {
                $rows[] = [
                    'task_id'      => 'doc-print-' . $doc['doc_id'],
                    'task_type'    => self::TASK_DOC_PRINT,
                    'task_type_text' => self::$taskTypeText[self::TASK_DOC_PRINT],
                    'obj_id'       => $doc['doc_id'],
                    'doc_code'     => $doc['doc_code'],
                    'doc_name'     => $doc['doc_name'],
                    'doc_version'  => $doc['doc_version'],
                    'category_name' => $doc['category_name'],
                    'extra_info'   => '本次授权 ' . $doc['authorized_copies'] . ' 份，剩余 '
                        . $doc['auth_remain'] . ' 份可打印',
                    'apply_user_name' => $doc['print_apply_user_name'],
                    'auth_time'    => $doc['print_apply_time'],
                    'print_url'    => '/dms/doc_print/print_page?doc_id=' . $doc['doc_id']
                        . '&copies=' . $doc['auth_remain'],
                    'copies'       => $doc['auth_remain'],
                    'pages'        => '',
                    'handler'      => '',
                ];
            }
            if ($doc['can_reprint']) {
                $rows[] = [
                    'task_id'      => 'doc-reprint-' . $doc['doc_id'],
                    'task_type'    => self::TASK_DOC_REPRINT,
                    'task_type_text' => self::$taskTypeText[self::TASK_DOC_REPRINT],
                    'obj_id'       => $doc['doc_id'],
                    'doc_code'     => $doc['doc_code'],
                    'doc_name'     => $doc['doc_name'],
                    'doc_version'  => $doc['doc_version'],
                    'category_name' => $doc['category_name'],
                    'extra_info'   => '补打页码：' . ($doc['reprint_pages'] ?: '—')
                        . ($doc['reprint_remark'] !== '' ? ('；原因：' . $doc['reprint_remark']) : ''),
                    'apply_user_name' => '',
                    'auth_time'    => '',
                    'print_url'    => '/dms/doc_print/reprint_page?doc_id=' . $doc['doc_id'],
                    'copies'       => 1,
                    'pages'        => $doc['reprint_pages'],
                    'handler'      => '',
                ];
            }
        }

        return $rows;
    }

    /**
     * 待打印任务：生产批记录（整份打印 + 补打）
     *
     * 与批记录管理模块读的是同一张表与同一组授权字段，
     * 因此在这里打印完，批记录管理页的按钮状态会同步变化。
     *
     * @param string $keyword
     * @param int    $userId
     * @return array
     */
    private function buildRecordTasks($keyword, $userId)
    {
        $query = Db::name(ProductionBatchService::TABLE)
            ->whereNull('delete_time')
            ->where('status', ProductionBatchFlowService::STATUS_PENDING_ISSUE)
            ->where(function ($q) {
                $q->where('print_status', ProductionBatchFlowService::PRINT_AUTHORIZED)
                  ->whereOr('reprint_status', ProductionBatchFlowService::REPRINT_AUTHORIZED);
            });

        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->where('record_no', 'like', '%' . $keyword . '%')
                  ->whereOr('batch_no', 'like', '%' . $keyword . '%')
                  ->whereOr('product_name', 'like', '%' . $keyword . '%')
                  ->whereOr('template_name', 'like', '%' . $keyword . '%');
            });
        }

        $records = $query->order('id desc')->limit(500)->select();
        if (empty($records)) {
            return [];
        }

        $rows = [];
        foreach ($records as $r) {
            $base = [
                'obj_id'        => (int) $r['id'],
                'doc_code'      => $r['record_no'] ?: '',
                'doc_name'      => $r['product_name'] ?: '',
                'doc_version'   => '',
                'category_name' => $r['template_name'] ?: '生产批记录',
                'batch_no'      => $r['batch_no'] ?: '',
            ];

            if ($r['print_status'] === ProductionBatchFlowService::PRINT_AUTHORIZED) {
                $rows[] = array_merge($base, [
                    'task_id'      => 'record-print-' . (int) $r['id'],
                    'task_type'    => self::TASK_RECORD_PRINT,
                    'task_type_text' => self::$taskTypeText[self::TASK_RECORD_PRINT],
                    'extra_info'   => '批号：' . ($r['batch_no'] ?: '—')
                        . '；已打印 ' . (int) $r['print_total'] . ' 次',
                    'apply_user_name' => $r['print_apply_user_name'] ?: '',
                    'auth_time'    => $r['print_apply_time'] ?: '',
                    'print_url'    => '/dms/record_manage/production_batch_print_page?id=' . (int) $r['id'],
                    'copies'       => 1,
                    'pages'        => '',
                    'handler'      => '',
                ]);
            }

            if ($r['reprint_status'] === ProductionBatchFlowService::REPRINT_AUTHORIZED) {
                $rows[] = array_merge($base, [
                    'task_id'      => 'record-reprint-' . (int) $r['id'],
                    'task_type'    => self::TASK_RECORD_REPRINT,
                    'task_type_text' => self::$taskTypeText[self::TASK_RECORD_REPRINT],
                    'extra_info'   => '补打页码：' . ($r['reprint_pages'] ?: '—')
                        . ($r['reprint_remark'] ? ('；原因：' . $r['reprint_remark']) : ''),
                    'apply_user_name' => $r['reprint_apply_user_name'] ?: '',
                    'auth_time'    => $r['reprint_apply_time'] ?: '',
                    'print_url'    => '/dms/record_manage/production_batch_reprint_page?id=' . (int) $r['id'],
                    'copies'       => 1,
                    'pages'        => $r['reprint_pages'] ?: '',
                    'handler'      => '',
                ]);
            }
        }

        return $rows;
    }

    /**
     * 待打印任务：记录管理（005）的记录
     *
     * 需求 3：打印申请审批通过后，记录要同时出现在受控打印的待打印任务中。
     *
     * 数据互通的做法与批记录一致——不是同步一份副本，而是直接读同一张
     * els_dms_record 表、同一个 print_status 字段：
     *   · 在本页打印完，记录管理页的按钮会立刻变回「申请打印」；
     *   · 在记录管理页申请/审批，本页任务也会同步出现或消失。
     *
     * @param string $keyword
     * @return array
     */
    private function buildRecordMgmtTasks($keyword)
    {
        $query = Db::name(RecordService::TABLE)
            ->whereNull('delete_time')
            ->where('status', RecordFlowService::STATUS_PENDING_ISSUE)
            ->where('print_status', RecordPrintFlowService::PRINT_AUTHORIZED);

        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->where('record_no', 'like', '%' . $keyword . '%')
                  ->whereOr('record_name', 'like', '%' . $keyword . '%')
                  ->whereOr('issue_target', 'like', '%' . $keyword . '%');
            });
        }

        $records = $query->order('id desc')->limit(500)->select();
        if (empty($records)) {
            return [];
        }

        $rows = [];
        foreach ($records as $r) {
            $rows[] = [
                'task_id'      => 'record-mgmt-print-' . (int) $r['id'],
                'task_type'    => self::TASK_RECORD_MGMT_PRINT,
                'task_type_text' => self::$taskTypeText[self::TASK_RECORD_MGMT_PRINT],
                'obj_id'       => (int) $r['id'],
                'doc_code'     => $r['record_no'] ?: '',
                'doc_name'     => $r['record_name'] ?: '',
                'doc_version'  => $r['doc_version'] ?: '',
                'category_name' => $r['category_name'] ?: '记录',
                'batch_no'     => '',
                'extra_info'   => '发放对象：' . ($r['issue_target_name'] ?: ($r['issue_target'] ?: '—'))
                    . '；已打印 ' . (int) $r['print_total'] . ' 次',
                'apply_user_name' => $r['print_apply_user_name'] ?: '',
                'auth_time'    => $r['print_apply_time'] ?: '',
                'print_url'    => '/dms/record_manage/record_print_page?id=' . (int) $r['id'],
                'copies'       => 1,
                'pages'        => '',
                'handler'      => '',
            ];
        }

        return $rows;
    }

    /**
     * 审批中的申请（当前用户为审批人时可直接处理）
     *
     * 覆盖文档与批记录的打印/补打申请，保证在受控打印页就能完成审批，
     * 不必先跳回批记录管理页。
     *
     * @param string $keyword
     * @param int    $userId
     * @return array
     */
    private function buildApplyingTasks($keyword, $userId)
    {
        if ($userId <= 0) {
            return [];
        }

        $types = [
            DocPrintFlowService::BUSINESS_TYPE_PRINT,
            DocPrintFlowService::BUSINESS_TYPE_REPRINT,
            ProductionBatchFlowService::BUSINESS_TYPE_PRINT,
            ProductionBatchFlowService::BUSINESS_TYPE_REPRINT,
            RecordPrintFlowService::BUSINESS_TYPE_PRINT,
        ];

        $instances = Db::name('workflow_instance')
            ->whereIn('business_type', $types)
            ->whereIn('status', ['pending', 'running'])
            ->order('id desc')
            ->limit(300)
            ->select();
        if (empty($instances)) {
            return [];
        }

        // 只保留当前用户有待办的实例
        $instanceIds = array_map(function ($i) {
            return (int) $i['id'];
        }, $instances);
        $myTasks = Db::name('workflow_task')
            ->whereIn('instance_id', $instanceIds)
            ->where('assignee_id', (int) $userId)
            ->where('status', 'pending')
            ->select();
        if (empty($myTasks)) {
            return [];
        }

        $taskByInstance = [];
        foreach ($myTasks as $t) {
            $taskByInstance[(int) $t['instance_id']] = $t;
        }

        $docIds = [];
        $recordIds = [];
        $mgmtIds = [];
        foreach ($instances as $ins) {
            if (!isset($taskByInstance[(int) $ins['id']])) {
                continue;
            }
            if (in_array($ins['business_type'], [DocPrintFlowService::BUSINESS_TYPE_PRINT, DocPrintFlowService::BUSINESS_TYPE_REPRINT], true)) {
                $docIds[] = (int) $ins['business_id'];
            } elseif ($ins['business_type'] === RecordPrintFlowService::BUSINESS_TYPE_PRINT) {
                $mgmtIds[] = (int) $ins['business_id'];
            } else {
                $recordIds[] = (int) $ins['business_id'];
            }
        }

        $docMap = [];
        if ($docIds) {
            $rows = Db::name('dms_doc_draft')->whereIn('id', $docIds)->field('id, doc_code, doc_name, doc_version')->select();
            foreach ($rows as $r) {
                $docMap[(int) $r['id']] = $r;
            }
        }
        $recordMap = [];
        if ($recordIds) {
            $rows = Db::name(ProductionBatchService::TABLE)->whereIn('id', $recordIds)
                ->field('id, record_no, product_name, batch_no')->select();
            foreach ($rows as $r) {
                $recordMap[(int) $r['id']] = $r;
            }
        }
        // 记录管理的记录：字段名与批记录不同，单独取一份映射
        $mgmtMap = [];
        if ($mgmtIds) {
            $rows = Db::name(RecordService::TABLE)->whereIn('id', $mgmtIds)
                ->field('id, record_no, record_name')->select();
            foreach ($rows as $r) {
                $mgmtMap[(int) $r['id']] = $r;
            }
        }

        $flowText = [
            DocPrintFlowService::BUSINESS_TYPE_PRINT      => '文档打印申请',
            DocPrintFlowService::BUSINESS_TYPE_REPRINT    => '文档补打申请',
            ProductionBatchFlowService::BUSINESS_TYPE_PRINT   => '批记录打印申请',
            ProductionBatchFlowService::BUSINESS_TYPE_REPRINT => '批记录补打申请',
            RecordPrintFlowService::BUSINESS_TYPE_PRINT   => '记录打印申请',
        ];

        $rows = [];
        foreach ($instances as $ins) {
            $tid = (int) $ins['id'];
            if (!isset($taskByInstance[$tid])) {
                continue;
            }
            $task = $taskByInstance[$tid];
            $bizId = (int) $ins['business_id'];
            $isDoc = isset($docMap[$bizId]);
            $isMgmt = (!$isDoc && isset($mgmtMap[$bizId]));
            $obj = $isDoc
                ? $docMap[$bizId]
                : ($isMgmt ? $mgmtMap[$bizId] : (isset($recordMap[$bizId]) ? $recordMap[$bizId] : null));
            if (!$obj) {
                continue;
            }

            if ($isDoc) {
                $code = $obj['doc_code'] ?: '';
                $name = $obj['doc_name'] ?: '';
            } elseif ($isMgmt) {
                $code = $obj['record_no'] ?: '';
                $name = $obj['record_name'] ?: '';
            } else {
                $code = $obj['record_no'] ?: '';
                $name = $obj['product_name'] ?: '';
            }

            if ($keyword !== ''
                && stripos($code, $keyword) === false
                && stripos($name, $keyword) === false) {
                continue;
            }

            $rows[] = [
                'task_id'      => (int) $task['id'],
                'instance_id'  => $tid,
                'business_type' => $ins['business_type'],
                'flow_text'    => isset($flowText[$ins['business_type']]) ? $flowText[$ins['business_type']] : '',
                'obj_id'       => $bizId,
                'doc_code'     => $code,
                'doc_name'     => $name,
                'business_title' => $ins['business_title'] ?: '',
                'initiator_name' => $ins['initiator_name'] ?: '',
                'start_time'   => $ins['start_time'] ?: '',
                'is_doc'       => $isDoc ? 1 : 0,
            ];
        }

        return $rows;
    }

    // ========================================================================
    // 文档：申请 / 打印页 / 补打
    // ========================================================================

    /**
     * 申请文档打印（WF202611300001）
     * POST /dms/doc_print/apply_print { doc_id, copies }
     * @param Request $request
     * @return \think\response\Json
     */
    public function applyPrint(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $docId  = (int) $request->param('doc_id', 0, 'intval');
        $copies = (int) $request->param('copies', 0, 'intval');

        if ($docId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少文档ID']);
        }
        if ($copies <= 0) {
            return json(['code' => 400, 'msg' => '请填写申请打印的份数']);
        }

        $draft = $this->findEffectiveDoc($docId);
        if (!$draft) {
            return json(['code' => 404, 'msg' => '文档不存在或未生效']);
        }

        $planCopies = $this->planCopies($draft['paper_dept_list']);
        if ($planCopies <= 0) {
            return json(['code' => 400, 'msg' => '该文档未配置纸质发放份数']);
        }

        $printed = (int) Db::name('dms_doc_print_log')->where('draft_id', $docId)->count();
        if ($copies > max(0, $planCopies - $printed)) {
            return json(['code' => 400, 'msg' => '申请份数不能超过剩余可打印份数（剩余 '
                . max(0, $planCopies - $printed) . ' 份）']);
        }

        $result = DocPrintFlowService::startPrintApply(
            $draft,
            $copies,
            $this->getUserId(),
            $this->getRealname() ?: $this->getUsername()
        );

        return json($result);
    }

    /**
     * 申请文档补打（WF202611300002）
     * POST /dms/doc_print/apply_reprint { doc_id, pages, remark }
     * @param Request $request
     * @return \think\response\Json
     */
    public function applyReprint(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $docId  = (int) $request->param('doc_id', 0, 'intval');
        $pages  = $request->param('pages', '', 'trim');
        $remark = $request->param('remark', '', 'trim');

        if ($docId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少文档ID']);
        }

        $draft = $this->findEffectiveDoc($docId);
        if (!$draft) {
            return json(['code' => 404, 'msg' => '文档不存在或未生效']);
        }

        // 补打的前提是这份文件确实打印过，否则应走正常打印申请
        $printed = (int) Db::name('dms_doc_print_log')->where('draft_id', $docId)->count();
        if ($printed <= 0) {
            return json(['code' => 400, 'msg' => '该文件尚未打印过，请先申请打印']);
        }

        $result = DocPrintFlowService::startReprintApply(
            $draft,
            $pages,
            $remark,
            $this->getUserId(),
            $this->getRealname() ?: $this->getUsername()
        );

        return json($result);
    }

    /**
     * 文档受控打印页面（服务端渲染 A4 打印稿）
     *
     * 与生产批记录打印页同一套版式与条码规则：每页页脚中间一个 Code128 条码，
     * 条码文本 ELS-{文档ID}-P{页码}-C{份次}。
     *
     * GET /dms/doc_print/print_page?doc_id=&copies=
     * @param Request $request
     * @return string|\think\response\Json
     */
    public function printPage(Request $request)
    {
        $docId  = (int) $request->param('doc_id', 0, 'intval');
        $copies = (int) $request->param('copies', 0, 'intval');

        if ($docId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少文档ID']);
        }

        $draft = $this->findEffectiveDoc($docId);
        if (!$draft) {
            return json(['code' => 404, 'msg' => '文档不存在或未生效']);
        }

        list($status, $remain, $authorized, $printedInAuth) = DocPrintFlowService::state($docId);
        if ($status !== DocPrintFlowService::PRINT_AUTHORIZED) {
            return json(['code' => 403, 'msg' => '尚未获得打印授权，请先提交打印申请并等待审批通过']);
        }
        if ($remain <= 0) {
            return json(['code' => 400, 'msg' => '本次授权的打印份次已用完，请重新申请打印']);
        }
        if ($copies <= 0 || $copies > $remain) {
            $copies = $remain;
        }

        // 份次编号接着「本次授权已打印份数」往后排，
        // 即本次授权打印的第 1~N 份在整份授权里是第 (printedInAuth+1)~(printedInAuth+N) 份
        $copyFrom = $printedInAuth + 1;

        $barcodes = [];
        for ($i = 0; $i < $copies; $i++) {
            $barcodes[] = \app\dms\service\BarcodeService::docPageBarcodeText($docId, 1, $copyFrom + $i);
        }

        $contentHtml = $this->getDocContentHtml($docId);
        $html = \app\dms\service\DocPrintPageService::build($draft, $contentHtml, [
            'print_time' => date('Y-m-d H:i:s'),
            'mode'       => 'print',
            'copies'     => $copies,
            'copy_from'  => $copyFrom,
            'barcodes'   => $barcodes,
        ]);

        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /**
     * 文档受控补打页面
     *
     * 与打印页共用渲染服务，区别在于：只输出申请时指定的页码、每页页眉贴「补打」徽章、
     * 条码带 -R{补打序号}。
     *
     * GET /dms/doc_print/reprint_page?doc_id=
     * @param Request $request
     * @return string|\think\response\Json
     */
    public function reprintPage(Request $request)
    {
        $docId = (int) $request->param('doc_id', 0, 'intval');
        if ($docId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少文档ID']);
        }

        $draft = $this->findEffectiveDoc($docId);
        if (!$draft) {
            return json(['code' => 404, 'msg' => '文档不存在或未生效']);
        }

        list($reprintStatus, $pagesExpr) = DocPrintFlowService::reprintState($docId);
        if ($reprintStatus !== DocPrintFlowService::REPRINT_AUTHORIZED) {
            return json(['code' => 403, 'msg' => '尚未获得补打授权，请先提交补打申请并等待审批通过']);
        }

        $pages = ProductionBatchFlowService::parsePageRange($pagesExpr);
        if (empty($pages)) {
            return json(['code' => 400, 'msg' => '补打页码为空或格式不正确，请重新申请']);
        }

        $state = DocPrintFlowService::row($docId);
        $reprintSeq = (int) $state['reprint_total'] + 1;

        $contentHtml = $this->getDocContentHtml($docId);
        $html = \app\dms\service\DocPrintPageService::build($draft, $contentHtml, [
            'print_time'  => date('Y-m-d H:i:s'),
            'mode'        => 'reprint',
            'pages'       => $pages,
            'reprint_seq' => $reprintSeq,
        ]);

        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    /**
     * 完成文档打印：写台账 + 扣减份次
     *
     * 顺序与批记录一致：打印页在 window.print() 返回后回调本接口，
     * 用户取消打印时不会产生台账记录。
     *
     * POST /dms/doc_print/finish_print { doc_id, page_count, copies }
     * @param Request $request
     * @return \think\response\Json
     */
    public function finishPrint(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $docId     = (int) $request->param('doc_id', 0, 'intval');
        $pageCount = (int) $request->param('page_count', 0, 'intval');
        $copies    = (int) $request->param('copies', 0, 'intval');

        if ($docId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少文档ID']);
        }

        $draft = $this->findEffectiveDoc($docId);
        if (!$draft) {
            return json(['code' => 404, 'msg' => '文档不存在或未生效']);
        }

        list($status, $remain) = DocPrintFlowService::state($docId);
        if ($status !== DocPrintFlowService::PRINT_AUTHORIZED || $remain <= 0) {
            return json(['code' => 400, 'msg' => '当前不具备打印授权，可能已完成打印，请刷新后查看']);
        }

        // 本次实际打印份数：既不能超过剩余授权份次，也不能超过本次打印页打开时的份数
        if ($copies <= 0 || $copies > $remain) {
            $copies = $remain;
        }
        $pageCount = $pageCount > 0 ? $pageCount : 1;

        $userId   = $this->getUserId();
        $userName = $this->getRealname() ?: $this->getUsername();
        $now      = date('Y-m-d H:i:s');

        $state = DocPrintFlowService::row($docId);
        $copyFrom = (int) $state['print_printed_copies'] + 1;

        Db::startTrans();
        try {
            // 先扣份次，扣不动说明并发下已被其他窗口用掉，直接回滚避免重复台账
            if (!DocPrintFlowService::consumeCopies($docId, $copies)) {
                Db::rollback();
                return json(['code' => 400, 'msg' => '打印授权份次已被使用，请刷新后查看']);
            }

            $barcodes = [];
            for ($i = 0; $i < $copies; $i++) {
                $copyNo   = $copyFrom + $i;
                $barcodes[] = \app\dms\service\BarcodeService::docPageBarcodeText($docId, 1, $copyNo);

                // 每一份一行台账，条码为主码（第 1 页 + 份次），与页脚条码同构，扫得到
                Db::name('dms_doc_print_log')->insert([
                    'draft_id'       => $docId,
                    'doc_code'       => $draft['doc_code'] ?: '',
                    'doc_version'    => $draft['doc_version'] ?: '',
                    'barcode'        => $barcodes[$i],
                    'print_user_id'  => $userId,
                    'print_username' => $userName,
                    'print_time'     => $now,
                ]);
            }

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[DocPrint finishPrint] 打印台账写入失败: ' . $e->getMessage());
            return json(['code' => 500, 'msg' => '打印失败，请稍后重试']);
        }

        $left = DocPrintFlowService::state($docId);

        return json([
            'code' => 200,
            'msg'  => '打印完成，已生成打印记录',
            'data' => [
                'doc_id'     => $docId,
                'doc_code'   => $draft['doc_code'] ?: '',
                'copies'     => $copies,
                'page_count' => $pageCount,
                'barcodes'   => $barcodes,
                'print_time' => $now,
                'auth_remain' => $left[1],
            ],
        ]);
    }

    /**
     * 完成文档补打：写台账 + 重置补打授权
     *
     * POST /dms/doc_print/finish_reprint { doc_id, page_count, pages }
     * @param Request $request
     * @return \think\response\Json
     */
    public function finishReprint(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $docId     = (int) $request->param('doc_id', 0, 'intval');
        $pageCount = (int) $request->param('page_count', 0, 'intval');
        $pagesStr  = $request->param('pages', '', 'trim');

        if ($docId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少文档ID']);
        }

        $draft = $this->findEffectiveDoc($docId);
        if (!$draft) {
            return json(['code' => 404, 'msg' => '文档不存在或未生效']);
        }

        list($reprintStatus, $pagesExpr) = DocPrintFlowService::reprintState($docId);
        if ($reprintStatus !== DocPrintFlowService::REPRINT_AUTHORIZED) {
            return json(['code' => 400, 'msg' => '当前不具备补打授权，可能已完成补打，请刷新后查看']);
        }

        // 优先用前端回传的实际输出页码；缺失时回退到申请时的页码
        $actualPages = ProductionBatchFlowService::parsePageRange($pagesStr);
        if (empty($actualPages)) {
            $actualPages = ProductionBatchFlowService::parsePageRange($pagesExpr);
        }
        $pageRange = ProductionBatchFlowService::formatPageRange($actualPages);
        $pageCount = $pageCount > 0 ? $pageCount : count($actualPages);
        if ($pageCount <= 0) {
            $pageCount = 1;
        }

        $firstPage = !empty($actualPages) ? $actualPages[0] : 1;

        $userId   = $this->getUserId();
        $userName = $this->getRealname() ?: $this->getUsername();
        $now      = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            if (!DocPrintFlowService::consumeReprint($docId)) {
                Db::rollback();
                return json(['code' => 400, 'msg' => '补打授权已被消耗，请刷新后查看']);
            }

            $state = DocPrintFlowService::row($docId);
            $reprintSeq = (int) $state['reprint_total'] + 1;
            $barcode = \app\dms\service\BarcodeService::docReprintPageBarcodeText($docId, $firstPage, $reprintSeq);

            // 补打台账同样记一份，条码与补打页一致，便于扫码回收/追溯
            Db::name('dms_doc_print_log')->insert([
                'draft_id'       => $docId,
                'doc_code'       => $draft['doc_code'] ?: '',
                'doc_version'    => $draft['doc_version'] ?: '',
                'barcode'        => $barcode,
                'print_user_id'  => $userId,
                'print_username' => $userName,
                'print_time'     => $now,
            ]);

            // 注意用 Db::table 而非 Db::name：本表主键是 id，doc_id 是业务键，
            // Db::name 会按模型推断主键，where('doc_id') 会被误判成主键条件；
            // Db::table 又不会自动补 els_ 前缀，因此表名要带前缀。
            Db::table(ProductionBatchService::prefix(DocPrintFlowService::TABLE))
                ->where('doc_id', $docId)
                ->update([
                    'reprint_total' => Db::raw('reprint_total + 1'),
                    'update_time'   => $now,
                ]);
            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[DocPrint finishReprint] ' . $e->getMessage());
            return json(['code' => 500, 'msg' => '补打记录写入失败：' . $e->getMessage()]);
        }

        return json([
            'code' => 200,
            'msg'  => '补打完成，已生成打印记录',
            'data' => [
                'doc_id'     => $docId,
                'page_count' => $pageCount,
                'page_range' => $pageRange,
                'barcode'    => $barcode,
                'print_time' => $now,
            ],
        ]);
    }

    // ========================================================================
    // 审批 / 打印日志
    // ========================================================================

    /**
     * 审批处理（文档与批记录的打印/补打申请同一入口）
     * POST /dms/doc_print/approval { task_id, action(pass|reject), opinion }
     * @param Request $request
     * @return \think\response\Json
     */
    public function approval(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $taskId  = (int) $request->param('task_id', 0, 'intval');
        $action  = $request->param('action', '', 'trim');
        $opinion = $request->param('opinion', '', 'trim');

        if ($taskId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少任务ID']);
        }
        if (!in_array($action, ['pass', 'reject'], true)) {
            return json(['code' => 400, 'msg' => '操作类型错误']);
        }
        if ($action === 'reject' && mb_strlen($opinion) < 2) {
            return json(['code' => 400, 'msg' => '退回时必须填写原因']);
        }

        $userId   = $this->getUserId();
        $userName = $this->getRealname() ?: $this->getUsername();

        // 记录管理的打印申请是独立业务类型（dms_record_print），
        // 必须先于通用入口分流，否则会被 DocPrintFlowService 判为「非受控打印业务」
        $task = Db::name('workflow_task')->where('id', (int) $taskId)->find();
        if ($task) {
            $taskInstance = Db::name('workflow_instance')->where('id', (int) $task['instance_id'])->find();
            if ($taskInstance && $taskInstance['business_type'] === RecordPrintFlowService::BUSINESS_TYPE_PRINT) {
                $result = ($action === 'pass')
                    ? RecordPrintFlowService::approve($taskId, $userId, $userName, $opinion)
                    : RecordPrintFlowService::reject($taskId, $userId, $userName, $opinion);
                return json($result);
            }
        }

        $result = DocPrintFlowService::handleTask(
            $taskId,
            $userId,
            $userName,
            $action,
            $opinion
        );

        // 打印/补打任务由 DocPrintFlowService 处理；分享任务由 DocShareFlowService 处理。
        // 两者共用 els_workflow_task，所以这里按业务类型分流，保证「待办」入口能审批分享申请。
        if (isset($result['code']) && (int) $result['code'] === 400
            && strpos((string) $result['msg'], '受控打印业务') !== false) {
            $task = Db::name('workflow_task')->where('id', (int) $taskId)->find();
            if ($task) {
                $instance = Db::name('workflow_instance')->where('id', (int) $task['instance_id'])->find();
                if ($instance && $instance['business_type'] === DocShareFlowService::BUSINESS_TYPE_SHARE) {
                    $result = DocShareFlowService::handleTask(
                        $taskId,
                        $this->getUserId(),
                        $this->getRealname() ?: $this->getUsername(),
                        $action,
                        $opinion
                    );
                }
            }
        }

        return json($result);
    }

    /**
     * 打印日志（文档按台账、批记录按打印记录）
     * GET /dms/doc_print/print_logs?type=doc|record&id=
     * @param Request $request
     * @return \think\response\Json
     */
    public function printLogs(Request $request)
    {
        $type = $request->param('type', 'doc', 'trim');
        $id   = (int) $request->param('id', 0, 'intval');

        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少ID']);
        }

        if ($type === 'record_mgmt') {
            // 记录管理的打印日志，与记录管理页「打印日志」按钮读同一张表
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
                    'title' => $record['record_no'] . ' / ' . $record['record_name'],
                ],
            ]);
        }

        if ($type === 'record') {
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
                    'title' => $record['record_no'] . ' / ' . $record['batch_no'],
                ],
            ]);
        }

        $draft = $this->findEffectiveDoc($id);
        if (!$draft) {
            return json(['code' => 404, 'msg' => '文档不存在或未生效']);
        }

        $rows = Db::name('dms_doc_print_log')
            ->where('draft_id', $id)
            ->order('id desc')
            ->select();

        $list = [];
        $seq  = count($rows);
        foreach ($rows as $r) {
            $list[] = [
                'id'              => (int) $r['id'],
                'seq'             => $seq--,
                'print_type_text' => (strpos((string) $r['barcode'], '-R') !== false) ? '补打' : '打印',
                'barcode'         => $r['barcode'] ?: '',
                'print_user_name' => $r['print_username'] ?: '',
                'print_time'      => $r['print_time'] ?: '',
                'doc_version'     => $r['doc_version'] ?: '',
            ];
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'list'  => $list,
                'title' => $draft['doc_code'] . ' ' . $draft['doc_name'],
            ],
        ]);
    }

    // ========================================================================
    // 内部辅助
    // ========================================================================

    /**
     * 按主键取已生效文档
     * @param int $docId
     * @return array|null
     */
    private function findEffectiveDoc($docId)
    {
        $row = Db::name('dms_doc_draft')
            ->where('id', (int) $docId)
            ->where('status', 'effective')
            ->whereNull('delete_time')
            ->find() ?: null;

        // 废止流程中的文件不再允许打印/补打：打印等于继续产出纸质副本，
        // 与「废止后回收纸质副本」直接冲突，必须一并拦住
        if ($row && \app\dms\service\DocAbolishFlowService::isDocFrozen((int) $row['id'])) {
            return null;
        }

        return $row;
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
     * 获取文档正文 HTML（优先 content_body，为空时从 docx 工作副本提取）
     * @param int $docId 文档ID
     * @return string
     */
    private function getDocContentHtml($docId)
    {
        $content = Db::name('dms_doc_draft_content')->where('draft_id', $docId)->find();
        if ($content && !empty($content['content_body'])) {
            return $content['content_body'];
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

            // 说明：不能用 preg_match('/<body[^>]*>(.*?)<\/body>/is', ...) 取正文。
            // 带内嵌图片的 docx 转出的 HTML 可达数 MB（本文件约 4.6MB），该模式末尾是
            // .*? 加闭合标签，回溯量会超过 pcre.backtrack_limit（默认 1,000,000），
            // 匹配直接返回 false（preg_last_error=PREG_BACKTRACK_LIMIT_ERROR），
            // 于是旧实现静默走到 return ''，打印页只剩页眉与页脚——即「文档只剩一页」。
            // 改为纯字符串定位截取，不受 PCRE 回溯限制影响。
            $bodyHtml = self::extractBodyHtml($rawHtml);
            if (trim($bodyHtml) !== '') {
                return trim($bodyHtml);
            }
        } catch (\Exception $e) {
            \think\Log::warning('[DocPrint getDocContentHtml] docx 提取失败: docId=' . $docId . ' error=' . $e->getMessage());
        }

        return '';
    }

    /**
     * 从完整 HTML 中取出 <body> 内部内容（不依赖正则，避免大文档触发 PCRE 回溯上限）
     *
     * @param string $html
     * @return string
     */
    private static function extractBodyHtml($html)
    {
        $html = (string) $html;
        if ($html === '') {
            return '';
        }

        // 定位 <body ...> 结束的 '>'
        $bodyStart = false;
        if (preg_match('/<body\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
            $bodyStart = $m[0][1] + strlen($m[0][0]);
        } else {
            $pos = stripos($html, '<body');
            if ($pos !== false) {
                $gt = strpos($html, '>', $pos);
                $bodyStart = ($gt !== false) ? $gt + 1 : 0;
            }
        }

        // 定位最后一个 </body>
        $bodyEnd = strripos($html, '</body>');

        if ($bodyStart !== false && $bodyStart > 0 && $bodyEnd !== false && $bodyEnd >= $bodyStart) {
            return substr($html, $bodyStart, $bodyEnd - $bodyStart);
        }

        // 没有 body 标签时，至少去掉 <head>…</head> 与 <html> 外壳
        $headEnd = strripos($html, '</head>');
        if ($headEnd !== false) {
            $html = substr($html, $headEnd + strlen('</head>'));
        }
        $html = str_ireplace(['<html>', '</html>', '<body>', '</body>'], '', $html);

        return $html;
    }
}
