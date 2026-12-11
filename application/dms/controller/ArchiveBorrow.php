<?php
namespace app\dms\controller;

use think\Request;
use think\Db;
use app\dms\service\ArchiveBorrowFlowService;

/**
 * 档案管理 —— 档案借阅
 *
 * 业务口径：
 *   · 借阅对象为「纸质档案」（els_dms_archive_file 手工登记，状态为在库）；
 *   · 一次借阅申请对应一份档案：申请时填写档案名称（搜索下拉）、
 *     档案编号（选中名称后自动带出）、借阅时间（开始/结束日期）；
 *   · 借阅人为当前登录账户姓名（模态框内不展示，落库留痕）；
 *   · 申请创建后进入 WF202612090001「档案借阅流程」审批，默认「待审核」，
 *     审批全部通过后变更为「已审核」；
 *   · 状态机：待审核 → 已审核 →（发放）→ 待归还 →（归还）→ 已归还；
 *     待归还且超过借阅结束时间 → 展示「超时未还」（派生状态）；
 *   · 发放后对应档案状态变更为「已出借」，归还后恢复「在库」。
 *
 * Class ArchiveBorrow
 * @package app\dms\controller
 */
class ArchiveBorrow extends Base
{
    /** 借阅表 */
    const BORROW_TABLE = 'dms_archive_borrow';

    /** 档案表 */
    const FILE_TABLE = 'dms_archive_file';

    /** 文件归档记录表（文件回收模块写入，按份存储） */
    const ARCHIVE_LOG_TABLE = 'dms_doc_archive_log';

    /** 文件纸质副本销毁日志 */
    const DESTROY_LOG_TABLE = 'dms_doc_destroy_log';

    /**
     * 档案借阅页面
     */
    public function index()
    {
        return $this->fetch('archive_borrow/index');
    }

    /**
     * 借阅列表
     *
     * 列表字段：档案编号、档案名称、借阅人、借阅时间、状态、申请时间、归还时间、操作
     *
     * GET /dms/archive_borrow/getList?keyword=&status=
     * @param Request $request
     * @return \think\response\Json
     */
    public function getList(Request $request)
    {
        $keyword = trim((string) $request->param('keyword', ''));
        $status  = trim((string) $request->param('status', ''));

        $query = Db::name(self::BORROW_TABLE);
        if ($keyword !== '') {
            $query->where('archive_no|archive_name|borrower_name', 'like', '%' . $keyword . '%');
        }
        if ($status !== '' && $status !== ArchiveBorrowFlowService::STATUS_OVERDUE) {
            $query->where('status', $status);
        }

        $rows = $query->order('id desc')->select();

        $userId = (int) $this->getUserId();
        $now    = date('Y-m-d H:i:s');

        // 待审核/审核中状态下，当前用户是否有待办（用于「审批」入口）
        $pendingIds = [];
        foreach ($rows ?: [] as $r) {
            $s = (string) $r['status'];
            if ($s === ArchiveBorrowFlowService::STATUS_PENDING_REVIEW) {
                $pendingIds[] = (int) $r['id'];
            }
        }

        $myTaskMap = [];
        if ($userId > 0 && !empty($pendingIds)) {
            $tasks = Db::name('workflow_task')
                ->alias('t')
                ->join('els_workflow_instance i', 't.instance_id = i.id', 'INNER')
                ->where('i.business_type', ArchiveBorrowFlowService::BUSINESS_TYPE)
                ->whereIn('i.business_id', $pendingIds)
                ->where('i.status', 'running')
                ->where('t.assignee_id', $userId)
                ->where('t.status', 'pending')
                ->field('i.business_id, t.id')
                ->order('t.id asc')
                ->select();
            foreach ($tasks ?: [] as $t) {
                $bid = (int) $t['business_id'];
                if (!isset($myTaskMap[$bid])) {
                    $myTaskMap[$bid] = (int) $t['id'];
                }
            }
        }

        $list = [];
        foreach ($rows ?: [] as $r) {
            $id          = (int) $r['id'];
            $borrowStatus = (string) $r['status'];
            $endTime     = (string) $r['borrow_end_time'];
            $isOverdue   = ($borrowStatus === ArchiveBorrowFlowService::STATUS_PENDING_RETURN
                && $endTime !== '' && $endTime !== '0000-00-00 00:00:00' && $endTime < $now);

            // 超时未还：派生状态，落库仍为待归还
            $displayStatus = $isOverdue ? ArchiveBorrowFlowService::STATUS_OVERDUE : $borrowStatus;

            // 超时筛选（前端 status=overdue 时后端已无法用 where 命中，这里二次过滤）
            if ($status === ArchiveBorrowFlowService::STATUS_OVERDUE && !$isOverdue) {
                continue;
            }

            $list[] = [
                'id'               => $id,
                'archive_id'       => (int) $r['archive_id'],
                'archive_source'   => isset($r['archive_source']) ? (string) $r['archive_source'] : 'manual',
                'source_text'      => (isset($r['archive_source']) && $r['archive_source'] === 'doc') ? '文件归档' : '纸质档案',
                'archive_no'       => (string) $r['archive_no'],
                'archive_name'     => (string) $r['archive_name'],
                'borrower_name'    => (string) $r['borrower_name'],
                'borrow_start_time'=> (string) $r['borrow_start_time'],
                'borrow_end_time'  => $endTime,
                'borrow_time_text' => $this->borrowTimeText((string) $r['borrow_start_time'], $endTime),
                'status'           => $displayStatus,
                'status_text'      => ArchiveBorrowFlowService::statusText($borrowStatus, $isOverdue),
                'is_overdue'       => $isOverdue ? 1 : 0,
                'apply_time'       => (string) $r['apply_time'],
                'return_time'      => (string) ($r['return_time'] ?: ''),
                'workflow_instance_id' => (int) $r['workflow_instance_id'],
                // 操作裁决
                'can_approve'      => isset($myTaskMap[$id]) ? 1 : 0,
                'my_task_id'       => isset($myTaskMap[$id]) ? $myTaskMap[$id] : 0,
                'can_issue'        => ($borrowStatus === ArchiveBorrowFlowService::STATUS_APPROVED) ? 1 : 0,
                'can_return'       => ($borrowStatus === ArchiveBorrowFlowService::STATUS_PENDING_RETURN) ? 1 : 0,
            ];
        }

        return json(['code' => 200, 'msg' => 'success', 'data' => $list]);
    }

    /**
     * 可借阅档案下拉数据源（纸质档案 + 文件归档档案，状态「在库」）
     *
     * 两类数据源：
     *   · manual：档案管理中手工登记的纸质档案（els_dms_archive_file，status=in_stock）；
     *   · doc：文件回收模块归档进档案盒的纸质副本（els_dms_doc_archive_log 按 draft_id
     *     聚合），未销毁且未被借出的视为「在库」。
     *
     * GET /dms/archive_borrow/archives?keyword=
     * @param Request $request
     * @return \think\response\Json
     */
    public function archives(Request $request)
    {
        $keyword = trim((string) $request->param('keyword', ''));

        $list = [];

        // ---------- 手工登记的纸质档案（在库） ----------
        $manualQuery = Db::name(self::FILE_TABLE)
            ->where('status', ArchiveBorrowFlowService::FILE_IN_STOCK);
        if ($keyword !== '') {
            $manualQuery->where('archive_no|archive_name', 'like', '%' . $keyword . '%');
        }
        $manualRows = $manualQuery->order('id desc')->field('id, archive_no, archive_name, box_id')->select();
        foreach ($manualRows ?: [] as $r) {
            $list[] = [
                'source'       => 'manual',
                'source_text'  => '纸质档案',
                'id'           => (int) $r['id'],
                'archive_no'   => (string) $r['archive_no'],
                'archive_name' => (string) $r['archive_name'],
                'box_id'       => (int) $r['box_id'],
            ];
        }

        // ---------- 文件归档档案（在库：未销毁、未被借出） ----------
        foreach ($this->docArchiveOptions($keyword) as $item) {
            $list[] = $item;
        }

        return json(['code' => 200, 'msg' => 'success', 'data' => $list]);
    }

    /**
     * 可借阅的「文件归档」档案候选（按 draft_id 聚合，排除已销毁与占用中）
     *
     * @param string $keyword
     * @return array
     */
    private function docArchiveOptions($keyword)
    {
        try {
            $logs = Db::name(self::ARCHIVE_LOG_TABLE)
                ->order('id asc')
                ->field('draft_id, doc_code, doc_name, box_id')
                ->select();
        } catch (\Exception $e) {
            return [];
        }

        $destroyedSet = [];
        try {
            $destroyedIds = Db::name(self::DESTROY_LOG_TABLE)->column('draft_id');
            $destroyedSet = array_flip(array_map('intval', $destroyedIds ?: []));
        } catch (\Exception $e) {
            $destroyedSet = [];
        }

        // 占用中（待审核/已审核/待归还）的 doc draft_id，不可重复借阅
        $activeSet = array_flip(ArchiveBorrowFlowService::activeDocDraftIds());

        $map = [];
        foreach ($logs ?: [] as $r) {
            $did = (int) $r['draft_id'];
            if (isset($destroyedSet[$did]) || isset($activeSet[$did]) || isset($map[$did])) {
                continue;
            }
            $map[$did] = [
                'source'       => 'doc',
                'source_text'  => '文件归档',
                'id'           => $did,
                'archive_no'   => (string) $r['doc_code'],
                'archive_name' => (string) $r['doc_name'],
                'box_id'       => (int) $r['box_id'],
            ];
        }

        $list = array_values($map);
        if ($keyword !== '') {
            $list = array_values(array_filter($list, function ($a) use ($keyword) {
                return mb_stripos($a['archive_no'] . ' ' . $a['archive_name'], $keyword) !== false;
            }));
        }
        return $list;
    }

    /**
     * 申请借阅（创建借阅记录 + 发起 WF202612090001 审批）
     *
     * POST /dms/archive_borrow/apply { archive_source(manual|doc), archive_id, borrow_start_time, borrow_end_time }
     * @param Request $request
     * @return \think\response\Json
     */
    public function apply(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $archiveSource = trim((string) $request->param('archive_source', 'manual'));
        if (!in_array($archiveSource, ['manual', 'doc'], true)) {
            $archiveSource = 'manual';
        }
        $archiveId = (int) $request->param('archive_id', 0, 'intval');
        $startRaw  = trim((string) $request->param('borrow_start_time', ''));
        $endRaw    = trim((string) $request->param('borrow_end_time', ''));

        if ($archiveId <= 0) {
            return json(['code' => 400, 'msg' => '请选择要借阅的档案']);
        }

        // 借阅时间：均为必填日期
        if ($startRaw === '' || $endRaw === '') {
            return json(['code' => 400, 'msg' => '请填写借阅开始时间与结束时间']);
        }
        if (!$this->isValidDate($startRaw) || !$this->isValidDate($endRaw)) {
            return json(['code' => 400, 'msg' => '借阅时间格式应为 YYYY-MM-DD']);
        }
        if ($startRaw > $endRaw) {
            return json(['code' => 400, 'msg' => '借阅结束时间不能早于开始时间']);
        }

        // ---------- 定位档案并校验「在库」（区分来源） ----------
        if ($archiveSource === 'manual') {
            $archive = Db::name(self::FILE_TABLE)->where('id', $archiveId)->find();
            if (!$archive) {
                return json(['code' => 404, 'msg' => '所选档案不存在或已删除']);
            }
            if ($archive['status'] === 'destroyed') {
                return json(['code' => 400, 'msg' => '该档案已销毁，无法借阅']);
            }
            if ($archive['status'] === ArchiveBorrowFlowService::FILE_BORROWED) {
                return json(['code' => 400, 'msg' => '该档案已出借，暂不可借阅']);
            }
            $archiveNo   = (string) $archive['archive_no'];
            $archiveName = (string) $archive['archive_name'];
        } else {
            $log = Db::name(self::ARCHIVE_LOG_TABLE)
                ->where('draft_id', $archiveId)
                ->order('id asc')
                ->find();
            if (!$log) {
                return json(['code' => 404, 'msg' => '所选归档档案不存在或已被移除']);
            }
            if (Db::name(self::DESTROY_LOG_TABLE)->where('draft_id', $archiveId)->count()) {
                return json(['code' => 400, 'msg' => '该档案已销毁，无法借阅']);
            }
            $archiveNo   = (string) $log['doc_code'];
            $archiveName = (string) $log['doc_name'];
        }

        // 同一档案不允许存在进行中的借阅（待审核/已审核/待归还均视为占用）
        $active = Db::name(self::BORROW_TABLE)
            ->where('archive_source', $archiveSource)
            ->where('archive_id', $archiveId)
            ->whereIn('status', [
                ArchiveBorrowFlowService::STATUS_PENDING_REVIEW,
                ArchiveBorrowFlowService::STATUS_APPROVED,
                ArchiveBorrowFlowService::STATUS_PENDING_RETURN,
            ])
            ->count();
        if ($active > 0) {
            return json(['code' => 400, 'msg' => '该档案已有进行中的借阅申请，请勿重复申请']);
        }

        $now      = date('Y-m-d H:i:s');
        $userId   = (int) $this->getUserId();
        $userName = (string) ($this->getRealname() ?: $this->getUsername());

        $startTime = $startRaw . ' 00:00:00';
        $endTime   = $endRaw . ' 23:59:59';

        Db::startTrans();
        try {
            $borrowId = Db::name(self::BORROW_TABLE)->insertGetId([
                'archive_id'        => $archiveId,
                'archive_source'    => $archiveSource,
                'archive_no'        => $archiveNo,
                'archive_name'      => $archiveName,
                'borrower_id'       => $userId,
                'borrower_name'     => $userName,
                'borrow_start_time' => $startTime,
                'borrow_end_time'   => $endTime,
                'status'            => ArchiveBorrowFlowService::STATUS_PENDING_REVIEW,
                'apply_time'        => $now,
                'return_time'       => null,
                'workflow_id'       => 0,
                'workflow_instance_id' => 0,
                'create_user_id'    => $userId,
                'create_user_name'  => $userName,
                'create_time'       => $now,
                'update_time'       => $now,
            ]);

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            return json(['code' => 500, 'msg' => '申请借阅失败：' . $e->getMessage()]);
        }

        // 发起审批流程（流程发起失败不影响借阅记录落库，但需明确告知）
        $borrow = [
            'id'           => $borrowId,
            'archive_no'   => $archiveNo,
            'archive_name' => $archiveName,
        ];
        $flowResult = ArchiveBorrowFlowService::start($borrow, $userId, $userName);

        return json([
            'code' => 200,
            'msg'  => '申请借阅成功，已提交审批',
            'data' => [
                'id'            => (int) $borrowId,
                'status'        => ArchiveBorrowFlowService::STATUS_PENDING_REVIEW,
                'status_text'   => '待审核',
                'flow_msg'      => isset($flowResult['msg']) ? $flowResult['msg'] : '',
                'flow_code'     => isset($flowResult['code']) ? $flowResult['code'] : 0,
            ],
        ]);
    }

    /**
     * 借阅详情（含审批进度，供「审批 / 查看进度」弹窗）
     *
     * GET /dms/archive_borrow/progress?id=
     * @param Request $request
     * @return \think\response\Json
     */
    public function progress(Request $request)
    {
        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少借阅ID']);
        }

        $row = Db::name(self::BORROW_TABLE)->where('id', $id)->find();
        if (!$row) {
            return json(['code' => 404, 'msg' => '借阅记录不存在']);
        }

        $now = date('Y-m-d H:i:s');
        $endTime     = (string) $row['borrow_end_time'];
        $borrowStatus = (string) $row['status'];
        $isOverdue   = ($borrowStatus === ArchiveBorrowFlowService::STATUS_PENDING_RETURN
            && $endTime !== '' && $endTime !== '0000-00-00 00:00:00' && $endTime < $now);

        $progress = ArchiveBorrowFlowService::progress($id);

        $userId = (int) $this->getUserId();
        $myTask = null;
        if ($userId > 0 && $borrowStatus === ArchiveBorrowFlowService::STATUS_PENDING_REVIEW) {
            $myTask = ArchiveBorrowFlowService::myPendingTask($id, $userId);
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'borrow' => [
                    'id'               => (int) $row['id'],
                    'archive_no'       => (string) $row['archive_no'],
                    'archive_name'     => (string) $row['archive_name'],
                    'borrower_name'    => (string) $row['borrower_name'],
                    'borrow_start_time'=> (string) $row['borrow_start_time'],
                    'borrow_end_time'  => $endTime,
                    'borrow_time_text' => $this->borrowTimeText((string) $row['borrow_start_time'], $endTime),
                    'status'           => $isOverdue ? ArchiveBorrowFlowService::STATUS_OVERDUE : $borrowStatus,
                    'status_text'      => ArchiveBorrowFlowService::statusText($borrowStatus, $isOverdue),
                    'apply_time'       => (string) $row['apply_time'],
                    'return_time'      => (string) ($row['return_time'] ?: ''),
                    'issue_user_name'  => (string) ($row['issue_user_name'] ?: ''),
                    'issue_time'       => (string) ($row['issue_time'] ?: ''),
                    'return_user_name' => (string) ($row['return_user_name'] ?: ''),
                ],
                'progress' => $progress,
                'my_task'  => $myTask ? [
                    'id'            => (int) $myTask['id'],
                    'assignee_name' => (string) $myTask['assignee_name'],
                ] : null,
                'can_approve' => $myTask ? true : false,
            ],
        ]);
    }

    /**
     * 审批处理（通过 / 退回）
     *
     * POST /dms/archive_borrow/approval { task_id, action(pass|reject), opinion }
     * @param Request $request
     * @return \think\response\Json
     */
    public function approval(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $taskId  = (int) $request->param('task_id', 0, 'intval');
        $action  = trim((string) $request->param('action', ''));
        $opinion = trim((string) $request->param('opinion', ''));

        if ($taskId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少审批任务ID']);
        }
        if (!in_array($action, ['pass', 'reject'], true)) {
            return json(['code' => 400, 'msg' => '参数错误：审批动作不合法']);
        }

        $userId   = (int) $this->getUserId();
        $userName = (string) ($this->getRealname() ?: $this->getUsername());

        $result = ($action === 'pass')
            ? ArchiveBorrowFlowService::approve($taskId, $userId, $userName, $opinion)
            : ArchiveBorrowFlowService::reject($taskId, $userId, $userName, $opinion);

        return json($result);
    }

    /**
     * 发放档案（二次确认后，借阅状态 → 待归还，档案状态 → 已出借）
     *
     * POST /dms/archive_borrow/issue { id }
     * @param Request $request
     * @return \think\response\Json
     */
    public function issue(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少借阅ID']);
        }

        $row = Db::name(self::BORROW_TABLE)->where('id', $id)->find();
        if (!$row) {
            return json(['code' => 404, 'msg' => '借阅记录不存在']);
        }
        if ($row['status'] !== ArchiveBorrowFlowService::STATUS_APPROVED) {
            return json(['code' => 400, 'msg' => '只有「已审核」的借阅申请才能发放']);
        }

        $now      = date('Y-m-d H:i:s');
        $userId   = (int) $this->getUserId();
        $userName = (string) ($this->getRealname() ?: $this->getUsername());

        Db::startTrans();
        try {
            Db::name(self::BORROW_TABLE)->where('id', $id)->update([
                'status'         => ArchiveBorrowFlowService::STATUS_PENDING_RETURN,
                'issue_user_id'  => $userId,
                'issue_user_name'=> $userName,
                'issue_time'     => $now,
                'update_time'    => $now,
            ]);

            // 对应档案状态 → 已出借
            // 仅「手工纸质档案」写回 file 表；「文件归档」档案没有独立 status 字段，
            // 其「已出借」状态由借阅表（status=pending_return）派生。
            if (($row['archive_source'] ?? 'manual') === 'manual') {
                Db::name(self::FILE_TABLE)->where('id', (int) $row['archive_id'])->update([
                    'status'      => ArchiveBorrowFlowService::FILE_BORROWED,
                    'update_time' => $now,
                    'update_user_name' => $userName,
                ]);
            }

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            return json(['code' => 500, 'msg' => '发放失败：' . $e->getMessage()]);
        }

        return json([
            'code' => 200,
            'msg'  => '发放成功，借阅状态变更为「待归还」',
            'data' => [
                'status'      => ArchiveBorrowFlowService::STATUS_PENDING_RETURN,
                'status_text' => '待归还',
            ],
        ]);
    }

    /**
     * 归还档案（二次确认后，借阅状态 → 已归还，档案状态 → 在库）
     *
     * POST /dms/archive_borrow/returnArchive { id }
     * @param Request $request
     * @return \think\response\Json
     */
    public function returnArchive(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少借阅ID']);
        }

        $row = Db::name(self::BORROW_TABLE)->where('id', $id)->find();
        if (!$row) {
            return json(['code' => 404, 'msg' => '借阅记录不存在']);
        }
        if ($row['status'] !== ArchiveBorrowFlowService::STATUS_PENDING_RETURN) {
            return json(['code' => 400, 'msg' => '只有「待归还」（含超时未还）的借阅才能归还']);
        }

        $now      = date('Y-m-d H:i:s');
        $userId   = (int) $this->getUserId();
        $userName = (string) ($this->getRealname() ?: $this->getUsername());

        Db::startTrans();
        try {
            Db::name(self::BORROW_TABLE)->where('id', $id)->update([
                'status'          => ArchiveBorrowFlowService::STATUS_RETURNED,
                'return_time'     => $now,
                'return_user_id'  => $userId,
                'return_user_name'=> $userName,
                'update_time'     => $now,
            ]);

            // 对应档案状态 → 在库（仅手工纸质档案写回 file 表）
            if (($row['archive_source'] ?? 'manual') === 'manual') {
                Db::name(self::FILE_TABLE)->where('id', (int) $row['archive_id'])->update([
                    'status'      => ArchiveBorrowFlowService::FILE_IN_STOCK,
                    'update_time' => $now,
                    'update_user_name' => $userName,
                ]);
            }

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            return json(['code' => 500, 'msg' => '归还失败：' . $e->getMessage()]);
        }

        return json([
            'code' => 200,
            'msg'  => '归还成功，借阅状态变更为「已归还」',
            'data' => [
                'status'      => ArchiveBorrowFlowService::STATUS_RETURNED,
                'status_text' => '已归还',
                'return_time' => $now,
            ],
        ]);
    }

    /**
     * 借阅时间展示串（开始 ~ 结束，取到日期）
     *
     * @param string $start
     * @param string $end
     * @return string
     */
    private function borrowTimeText($start, $end)
    {
        $s = $this->datePart($start);
        $e = $this->datePart($end);
        if ($s === '' && $e === '') {
            return '';
        }
        if ($s === '') {
            return '至 ' . $e;
        }
        if ($e === '') {
            return $s . ' 起';
        }
        return $s . ' ~ ' . $e;
    }

    /**
     * 取日期部分
     */
    private function datePart($datetime)
    {
        $datetime = trim((string) $datetime);
        if ($datetime === '' || $datetime === '0000-00-00 00:00:00') {
            return '';
        }
        return substr($datetime, 0, 10);
    }

    /**
     * 校验 YYYY-MM-DD 日期
     */
    private function isValidDate($date)
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return false;
        }
        list($y, $m, $d) = array_map('intval', explode('-', $date));
        return checkdate($m, $d, $y);
    }
}
