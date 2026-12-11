<?php
namespace app\dms\controller;

use think\Request;
use think\Db;
use app\dms\service\DocAbolishFlowService;
use app\dms\service\ProductionBatchFlowService;

/**
 * 文件废止控制器
 *
 * 需求口径：
 *   1) 左侧菜单「文件废止」→ 右侧展示废止列表，字段：
 *      文件编号、文件名称、文件类型、版本、生效时间、废止时间、状态、操作
 *   2) 右上角「申请文件废止」→ 模态窗口：
 *      文件名称（搜索下拉单选，数据来源 GxP 文档）+ 自动带入的编号/类型/版本/生效时间
 *      + 废止类型（字典表）+ 废止依据 + 废止原因说明 + 发起人 + 发起时间
 *   3) 文件有下级文件时提示「是否需要同步废止」，确定后拆成多条废止一起进同一个流程
 *   4) 提交后状态 = 待审核；审批流程 WF202612030003，每个节点必须电子签名
 *   5) 审批通过后：有签收记录 → 待回收（操作列出现「回收」）；
 *      回收完毕或无签收记录 → 已废止，文件从 GxP 文档列表消失
 *
 * Class DocAbolish
 * @package app\dms\controller
 */
class DocAbolish extends Base
{
    /**
     * 文件废止列表页
     *
     * @return mixed
     */
    public function index()
    {
        return $this->fetch('doc_abolish/index');
    }

    // ========================================================================
    // 列表
    // ========================================================================

    /**
     * 废止列表（分页 + 筛选）
     *
     * GET /dms/doc_abolish/getList
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function getList(Request $request)
    {

        $page  = max(1, (int) $request->param('page', 1, 'intval'));
        $limit = (int) $request->param('limit', 15, 'intval');
        $limit = $limit > 0 && $limit <= 200 ? $limit : 15;

        $keyword    = trim((string) $request->param('keyword', ''));
        $status     = trim((string) $request->param('status', ''));
        $typeCode   = trim((string) $request->param('abolish_type_code', ''));

        $query = Db::name(DocAbolishFlowService::TABLE)
            ->whereNull('delete_time');

        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->where('doc_code', 'like', '%' . $keyword . '%')
                  ->whereOr('doc_name', 'like', '%' . $keyword . '%')
                  ->whereOr('abolish_no', 'like', '%' . $keyword . '%');
            });
        }
        if ($status !== '') {
            $query->where('status', $status);
        }
        if ($typeCode !== '') {
            $query->where('abolish_type_code', $typeCode);
        }

        $total = (int) $query->count();
        $rows  = $query->order('id desc')->page($page, $limit)->select();

        $list = [];
        foreach ($rows ?: [] as $r) {
            $draftId = (int) $r['draft_id'];
            $info    = DocAbolishFlowService::recycleInfo($draftId);

            $list[] = $this->decorate($r, $info);
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => ['list' => $list, 'total' => $total],
        ]);
    }

    /**
     * 行装饰：补充状态文案、回收进度、可执行操作
     *
     * @param array $r
     * @param array $info 回收概览
     * @return array
     */
    private function decorate(array $r, array $info)
    {
        $status = (string) $r['status'];
        $draftId = (int) $r['draft_id'];

        // 该文件当前是否仍在 GxP 列表（已废止的不在）
        $inGxp = $status !== DocAbolishFlowService::STATUS_ABOLISHED;

        return [
            'id'                 => (int) $r['id'],
            'abolish_no'         => (string) $r['abolish_no'],
            'draft_id'           => $draftId,
            'doc_code'           => (string) $r['doc_code'],
            'doc_name'           => (string) $r['doc_name'],
            'doc_type'           => (string) $r['doc_type'],
            'doc_type_text'      => $this->docTypeText((string) $r['doc_type']),
            'doc_version'        => (string) $r['doc_version'],
            'effect_date'        => $r['effect_date'] ? substr((string) $r['effect_date'], 0, 10) : '',
            'abolish_time'       => $r['abolish_time'] ? substr((string) $r['abolish_time'], 0, 16) : '',
            'status'             => $status,
            'status_text'        => isset(DocAbolishFlowService::$statusText[$status])
                ? DocAbolishFlowService::$statusText[$status] : $status,
            'abolish_type_code'  => (string) $r['abolish_type_code'],
            'abolish_type_name'  => (string) $r['abolish_type_name'],
            'abolish_basis'      => (string) $r['abolish_basis'],
            'abolish_reason'     => (string) $r['abolish_reason'],
            'applicant_name'     => (string) $r['applicant_name'],
            'apply_time'         => $r['apply_time'] ? substr((string) $r['apply_time'], 0, 19) : '',
            'sync_child'         => (int) $r['sync_child'],
            'child_count'        => (int) $r['child_count'],
            'current_handler'    => (string) $r['current_handler'],
            'has_sign'           => (int) $r['has_sign'],
            'recycle_total'      => (int) $info['total_count'],
            'recycle_done'       => (int) $info['recycled_count'],
            'recycle_pending'    => (int) $info['pending_count'],
            // 操作列：待回收时才出现「回收」按钮
            'can_recycle'        => $status === DocAbolishFlowService::STATUS_PENDING_RECYCLE && $info['pending_count'] > 0,
            'can_approve'        => false,
            'in_gxp_list'        => $inGxp ? 1 : 0,
            'instance_id'        => (int) $r['workflow_instance_id'],
        ];
    }

    /**
     * 文件类型中文（与文档起草/分类保持一致的口径）
     *
     * @param string $type
     * @return string
     */
    private function docTypeText($type)
    {
        $map = [
            'management' => '管理文件',
            'technical'  => '技术文件',
            'record'     => '记录表单',
            'inspection' => '检验规程',
            'validation' => '验证文件',
            'quality'    => '质量文件',
            'sop'        => '标准操作规程',
        ];
        if ($type === '') {
            return '-';
        }
        return isset($map[$type]) ? $map[$type] : $type;
    }

    // ========================================================================
    // 下拉与联动数据
    // ========================================================================

    /**
     * 废止类型字典（3.7，不含隐藏类型）
     *
     * GET /dms/doc_abolish/getTypes
     *
     * @return \think\response\Json
     */
    public function getTypes()
    {
        $list = DocAbolishFlowService::typeList();
        return json(['code' => 200, 'msg' => 'success', 'data' => $list]);
    }

    /**
     * 可废止文件搜索（搜索下拉单选，数据来自 GxP 文档列表口径）
     *
     * GET /dms/doc_abolish/searchDocs?keyword=&limit=
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function searchDocs(Request $request)
    {
        $keyword = trim((string) $request->param('keyword', ''));
        $limit   = (int) $request->param('limit', 20, 'intval');
        $limit   = $limit > 0 && $limit <= 100 ? $limit : 20;

        $query = Db::name('dms_doc_draft')
            ->where('status', 'effective')
            ->whereNull('delete_time');

        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->where('doc_code', 'like', '%' . $keyword . '%')
                  ->whereOr('doc_name', 'like', '%' . $keyword . '%');
            });
        }

        $rows = $query->field('id, doc_code, doc_name, doc_type, doc_version, expected_effect_date')
            ->order('doc_code asc')
            ->limit($limit)
            ->select();

        // 排除已废止的文件（已废止文件不在 GxP 列表中，自然也不允许再次废止）
        $abolished = array_flip(DocAbolishFlowService::abolishedDocIds());

        $list = [];
        foreach ($rows ?: [] as $d) {
            $id = (int) $d['id'];
            if (isset($abolished[$id])) {
                continue;
            }
            $running = DocAbolishFlowService::runningApplyOfDoc($id);
            $list[] = [
                'id'          => $id,
                'doc_code'    => (string) $d['doc_code'],
                'doc_name'    => (string) $d['doc_name'],
                'doc_type'    => (string) $d['doc_type'],
                'doc_type_text' => $this->docTypeText((string) $d['doc_type']),
                'doc_version' => (string) $d['doc_version'],
                'effect_date' => $d['expected_effect_date'] ? substr((string) $d['expected_effect_date'], 0, 10) : '',
                'label'       => trim(($d['doc_code'] ? $d['doc_code'] . ' ' : '') . $d['doc_name']),
                // 已有进行中的废止申请时禁止再次选择
                'applying'    => $running ? 1 : 0,
                'apply_tip'   => $running ? '已有进行中的废止申请' : '',
            ];
        }

        return json(['code' => 200, 'msg' => 'success', 'data' => $list]);
    }

    /**
     * 选定文件后的联动信息（3.1~3.5 + 3.12 下级文件）
     *
     * GET /dms/doc_abolish/getDocInfo?draft_id=
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function getDocInfo(Request $request)
    {
        $draftId = (int) $request->param('draft_id', 0, 'intval');
        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少文件ID']);
        }

        $doc = DocAbolishFlowService::findEffectiveDoc($draftId);
        if (!$doc) {
            return json(['code' => 404, 'msg' => '文件不存在或未生效（只有已生效文件可以废止）']);
        }

        $children = DocAbolishFlowService::childDocs($draftId);
        $unabolished = DocAbolishFlowService::unabolishedChildren($draftId, []);

        // 下级文件列表补充「是否已废止」信息，供前端勾选
        foreach ($children as &$c) {
            $c['unabolished'] = $c['abolished'] === 1 ? 0 : 1;
        }
        unset($c);

        $running = DocAbolishFlowService::runningApplyOfDoc($draftId);

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'id'           => (int) $doc['id'],
                'doc_code'     => (string) $doc['doc_code'],
                'doc_name'     => (string) $doc['doc_name'],
                'doc_type'     => (string) $doc['doc_type'],
                'doc_type_text'=> $this->docTypeText((string) $doc['doc_type']),
                'doc_version'  => (string) $doc['doc_version'],
                'effect_date'  => $doc['expected_effect_date'] ? substr((string) $doc['expected_effect_date'], 0, 10) : '',
                // 3.10 / 3.11：发起人取当前登录账户，时间取提交时间（前端实时回显，后端落库为准）
                'applicant_name' => $this->getRealname() ?: $this->getUsername(),
                'applicant_id'   => $this->getUserId(),
                'apply_time'     => date('Y-m-d H:i:s'),
                // 3.12：下级文件
                'has_child'    => empty($children) ? 0 : 1,
                'children'     => $children,
                'unabolished_children' => $unabolished,
                'applying'     => $running ? 1 : 0,
                'apply_tip'    => $running ? ('该文件已存在进行中的废止申请（' . $running['abolish_no'] . '）') : '',
            ],
        ]);
    }

    // ========================================================================
    // 提交申请
    // ========================================================================

    /**
     * 提交废止申请（状态：待审核）
     *
     * POST /dms/doc_abolish/submit
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function submit(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $draftId = (int) $request->post('draft_id', 0, 'intval');
        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '请选择需要废止的文件']);
        }

        $typeCode = trim((string) $request->post('abolish_type_code', ''));
        if ($typeCode === '') {
            return json(['code' => 400, 'msg' => '请选择废止类型']);
        }

        $basis  = trim((string) $request->post('abolish_basis', ''));
        if ($basis === '') {
            return json(['code' => 400, 'msg' => '请填写废止依据']);
        }

        $reason = trim((string) $request->post('abolish_reason', ''));
        if ($reason === '') {
            return json(['code' => 400, 'msg' => '请填写废止原因说明']);
        }

        $doc = DocAbolishFlowService::findEffectiveDoc($draftId);
        if (!$doc) {
            return json(['code' => 404, 'msg' => '文件不存在或未生效（只有已生效文件可以废止）']);
        }

        $syncChild = (int) $request->post('sync_child', 0, 'intval') === 1;

        // 勾选「同步废止」时，默认全部下级文件一起废止（也可由前端指定子集）
        // 注意：TP5 的 post($name, $default) 会把默认值当类型过滤器，传 [] 会抛
        // "variable type error：array"，因此这里先取全部 POST 数据再取值
        $allPost  = $request->post();
        $childIds = isset($allPost['child_ids']) ? $allPost['child_ids'] : [];
        if (!is_array($childIds)) {
            $childIds = $childIds === '' ? [] : explode(',', (string) $childIds);
        }
        $childIds = array_values(array_unique(array_filter(array_map('intval', $childIds))));

        if ($syncChild && empty($childIds)) {
            // 未显式指定时，取该文件的全部下级文件
            foreach (DocAbolishFlowService::childDocs($draftId) as $c) {
                if ($c['abolished'] !== 1) {
                    $childIds[] = (int) $c['id'];
                }
            }
        }
        if (!$syncChild) {
            $childIds = [];
        }

        $userId   = (int) $this->getUserId();
        $userName = $this->getRealname() ?: $this->getUsername();

        $result = DocAbolishFlowService::startApply($doc, [
            'sync_child'          => $syncChild,
            'child_ids'           => $childIds,
            'abolish_type_code'   => $typeCode,
            'abolish_type_source' => 'dict',
            'abolish_basis'       => $basis,
            'abolish_reason'      => $reason,
        ], $userId, $userName);

        return json($result);
    }

    // ========================================================================
    // 审批
    // ========================================================================

    /**
     * 取当前用户在某条废止申请上的审批任务（含签名人信息）
     *
     * GET /dms/doc_abolish/getTask?abolish_id=
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function getTask(Request $request)
    {
        $abolishId = (int) $request->param('abolish_id', 0, 'intval');
        if ($abolishId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        DocAbolishFlowService::ensureTables();
        $row = Db::name(DocAbolishFlowService::TABLE)
            ->where('id', $abolishId)
            ->whereNull('delete_time')
            ->find();
        if (!$row) {
            return json(['code' => 404, 'msg' => '废止申请不存在']);
        }

        $userId = (int) $this->getUserId();
        $instanceId = (int) $row['workflow_instance_id'];
        $task = null;
        if ($instanceId > 0) {
            $task = Db::name('workflow_task')
                ->where('instance_id', $instanceId)
                ->where('assignee_id', $userId)
                ->where('status', 'pending')
                ->order('id asc')
                ->find();
        }

        $user = Db::name('tms_user')->where('id', $userId)->find();
        $position = '';
        try {
            $rows = Db::query(
                "SELECT p.position_name FROM els_tms_user_position up
                 LEFT JOIN els_tms_position p ON up.position_id = p.id
                 WHERE up.user_id = ? LIMIT 1",
                [$userId]
            );
            if (!empty($rows) && !empty($rows[0]['position_name'])) {
                $position = $rows[0]['position_name'];
            }
        } catch (\Exception $e) {
            $position = '';
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'abolish' => $this->decorate($row, DocAbolishFlowService::recycleInfo((int) $row['draft_id'])),
                'items'   => DocAbolishFlowService::itemRecycleDetail($abolishId),
                'task'    => $task ? [
                    'id'            => (int) $task['id'],
                    'node_id'       => (int) $task['node_id'],
                    'node_name'     => (string) Db::name('workflow_node')->where('id', (int) $task['node_id'])->value('node_name'),
                    'assignee_name' => (string) $task['assignee_name'],
                    'create_time'   => (string) $task['create_time'],
                ] : null,
                'can_approve' => $task ? true : false,
                'sign_info'   => [
                    'user_id'   => $userId,
                    'username'  => $user ? (string) $user['username'] : '',
                    'real_name' => $user ? (string) $user['real_name'] : '',
                    'position'  => $position,
                ],
                // 审批人需要能像起草审批一样「看到文件内容」：
                // 正文预览、附件清单、被废止文件的完整基础信息与审批进度
                'docs'     => $this->docContents($abolishId),
                'progress' => $this->flowProgress((int) $row['workflow_instance_id']),
            ],
        ]);
    }

    /**
     * 本张废止申请下每份文件的正文/附件信息
     *
     * 审批与起草审批口径一致：起草审批打开的是文件起草页（含正文预览、附件），
     * 因此废止审批也要能看到内容，否则审批人无法判断废止是否合理。
     *
     * @param int $abolishId
     * @return array
     */
    private function docContents($abolishId)
    {
        $items = DocAbolishFlowService::itemRecycleDetail($abolishId);
        $list  = [];

        foreach ($items as $item) {
            $draftId = (int) $item['draft_id'];
            $draft = Db::name('dms_doc_draft')
                ->where('id', $draftId)
                ->whereNull('delete_time')
                ->find();

            $attachments = [];
            $rows = Db::name('dms_doc_draft_attachment')
                ->where('draft_id', $draftId)
                ->whereNull('delete_time')
                ->order('sort_order asc, id asc')
                ->field('id, attachment_name, original_filename, file_extension, file_size, attachment_type')
                ->select();
            foreach ($rows ?: [] as $a) {
                $attachments[] = [
                    'id'                => (int) $a['id'],
                    'name'              => (string) ($a['original_filename'] ?: $a['attachment_name']),
                    'file_extension'    => (string) $a['file_extension'],
                    'file_size'         => (int) $a['file_size'],
                    'attachment_type'   => (string) $a['attachment_type'],
                ];
            }

            // 正文哈希与生效时固化的基线比对，提示内容是否已被变更（§11.70 追溯口径）
            $contentHash = '';
            $approvedHash = '';
            try {
                $content = Db::name('dms_doc_draft_content')->where('draft_id', $draftId)->find();
                if ($content) {
                    $contentHash = (string) ($content['content_hash'] ?: '');
                    $approvedHash = (string) ($content['approved_hash'] ?: '');
                }
            } catch (\Exception $e) {
                // 正文表缺失时不影响审批
            }

            $list[] = [
                'draft_id'      => $draftId,
                'is_main'       => (int) $item['is_main'],
                'doc_code'      => (string) $item['doc_code'],
                'doc_name'      => (string) $item['doc_name'],
                'doc_type'      => (string) $item['doc_type'],
                'doc_type_text' => $this->docTypeText((string) $item['doc_type']),
                'doc_version'   => (string) $item['doc_version'],
                'effect_date'   => (string) $item['effect_date'],
                'item_status'   => (string) $item['item_status'],
                'item_status_text' => $item['item_status_text'],
                'category_name' => $draft ? (string) $draft['category_name'] : '',
                'security_level' => $draft ? (string) $draft['security_level'] : '',
                'drafter_name'  => $draft ? (string) $draft['drafter_name'] : '',
                'drafter_dept_name' => $draft ? (string) $draft['drafter_dept_name'] : '',
                'doc_purpose'   => $draft ? (string) $draft['doc_purpose'] : '',
                'apply_scope'   => $draft ? (string) $draft['apply_scope'] : '',
                'doc_summary'   => $draft ? (string) $draft['doc_summary'] : '',
                // 是否有可预览的正文文件（决定前端是否初始化 Collabora 预览）
                'has_file'      => ($draft && !empty($draft['work_file_path'])) ? 1 : 0,
                'attachments'   => $attachments,
                'content_changed' => ($contentHash !== '' && $approvedHash !== '' && $contentHash !== $approvedHash) ? 1 : 0,
            ];
        }

        return $list;
    }

    /**
     * 流程审批进度（谁在什么时间签署了什么意见）
     *
     * @param int $instanceId
     * @return array
     */
    private function flowProgress($instanceId)
    {
        $instanceId = (int) $instanceId;
        if ($instanceId <= 0) {
            return ['instance' => null, 'nodes' => [], 'logs' => []];
        }

        $instance = Db::name('workflow_instance')
            ->where('id', $instanceId)
            ->field('id, instance_code, status, current_node_id, initiator_name, start_time, end_time')
            ->find();
        if (!$instance) {
            return ['instance' => null, 'nodes' => [], 'logs' => []];
        }

        $path = ProductionBatchFlowService::buildPath((int) Db::name('workflow_instance')
            ->where('id', $instanceId)->value('workflow_id'));

        $tasks = Db::name('workflow_task')
            ->where('instance_id', $instanceId)
            ->order('id asc')
            ->select();

        $taskMap = [];
        foreach ($tasks ?: [] as $t) {
            $taskMap[(int) $t['node_id']][] = $t;
        }

        $nodes = [];
        $currentNodeId = (int) $instance['current_node_id'];
        foreach ($path as $n) {
            if (!in_array($n['node_type'], ['start', 'approval', 'review', 'end'], true)) {
                continue;
            }
            $nodeId = (int) $n['id'];
            $nodeTasks = isset($taskMap[$nodeId]) ? $taskMap[$nodeId] : [];

            $status = 'waiting';
            if ($n['node_type'] === 'start') {
                $status = 'done';
            } elseif ($n['node_type'] === 'end') {
                $status = $instance['status'] === 'completed' ? 'done' : 'waiting';
            } else {
                $hasPending = false;
                $hasRejected = false;
                $hasApproved = false;
                foreach ($nodeTasks as $nt) {
                    if ($nt['status'] === 'pending') { $hasPending = true; }
                    if ($nt['status'] === 'rejected') { $hasRejected = true; }
                    if ($nt['status'] === 'approved') { $hasApproved = true; }
                }
                if ($hasRejected) {
                    $status = 'rejected';
                } elseif ($hasPending && $currentNodeId === $nodeId) {
                    $status = 'current';
                } elseif ($hasApproved) {
                    $status = 'done';
                }
            }

            $handlers = [];
            foreach ($nodeTasks as $nt) {
                $handlers[] = [
                    'task_id'       => (int) $nt['id'],
                    'assignee_name' => (string) $nt['assignee_name'],
                    'status'        => (string) $nt['status'],
                    'status_text'   => $this->taskStatusText((string) $nt['status']),
                    'opinion'       => (string) $nt['opinion'],
                    'start_time'    => (string) $nt['start_time'],
                    'end_time'      => (string) $nt['end_time'],
                ];
            }

            $nodes[] = [
                'node_id'   => $nodeId,
                'node_name' => (string) $n['node_name'],
                'node_type' => (string) $n['node_type'],
                'status'    => $status,
                'status_text' => [
                    'waiting'  => '未开始',
                    'current'  => '审批中',
                    'done'     => '已完成',
                    'rejected' => '已退回',
                ][$status],
                'handlers'  => $handlers,
            ];
        }

        return [
            'instance' => [
                'instance_code'  => (string) $instance['instance_code'],
                'status'         => (string) $instance['status'],
                'initiator_name' => (string) $instance['initiator_name'],
                'start_time'     => (string) $instance['start_time'],
                'end_time'       => (string) $instance['end_time'],
            ],
            'nodes' => $nodes,
            'logs'  => [],
        ];
    }

    /**
     * 审批任务状态中文
     *
     * @param string $status
     * @return string
     */
    private function taskStatusText($status)
    {
        $map = [
            'pending'   => '待处理',
            'approved'  => '已通过',
            'rejected'  => '已退回',
            'cancelled' => '已取消',
        ];
        return isset($map[$status]) ? $map[$status] : $status;
    }

    /**
     * 下载文件附件（审批时查看附件内容）
     *
     * GET /dms/doc_abolish/downloadAttachment?attachment_id=&abolish_id=
     *
     * ⚠️ 业务规则：废止中的文件不允许下载。
     *   废止申请一旦提交，该文件就要进入纸质副本回收环节；若此时仍可下载，
     *   等于一边回收一边继续放出新副本，回收永远收不完，也无法向 GxP 说明
     *   「当前有效副本到底有几份」。因此审批人只能在线预览正文（Collabora 只读），
     *   不能下载原件。接口在此直接拒绝，前端按钮同步置灰，双端一致。
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function downloadAttachment(Request $request)
    {
        return json([
            'code'   => 403,
            'msg'    => '废止中的文件不允许下载，请在「文件正文」页在线预览查看内容',
            'denied' => 'abolishing',
        ]);
    }

    /**
     * 下载前预检（前端点击下载时调用，用于给出准确提示）
     *
     * GET /dms/doc_abolish/checkDownload?attachment_id=&abolish_id=
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function checkDownload(Request $request)
    {
        return json([
            'code'   => 200,
            'msg'    => 'success',
            'data'   => [
                'allow_download' => false,
                'reason'         => '废止中的文件不允许下载，请在「文件正文」页在线预览查看内容',
            ],
        ]);
    }

    /**
     * 审批处理（通过 / 退回），必须携带签名密码
     *
     * POST /dms/doc_abolish/approve
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function approve(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $taskId        = (int) $request->post('task_id', 0, 'intval');
        $action        = trim((string) $request->post('action', ''));
        $opinion       = trim((string) $request->post('opinion', ''));
        $signPassword  = (string) $request->post('sign_password', '');
        $signMeaning   = trim((string) $request->post('sign_meaning', ''));

        if ($taskId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少审批任务ID']);
        }
        if (!in_array($action, ['pass', 'reject'], true)) {
            return json(['code' => 400, 'msg' => '操作类型错误']);
        }
        if ($action === 'reject' && mb_strlen($opinion) < 2) {
            return json(['code' => 400, 'msg' => '退回时必须填写审批意见']);
        }
        if (trim($signPassword) === '') {
            return json([
                'code'      => 400,
                'msg'       => '审批需完成电子签名，请输入签名密码（21 CFR Part 11 §11.200）',
                'need_sign' => true,
            ]);
        }

        $result = DocAbolishFlowService::handleTask(
            $taskId,
            (int) $this->getUserId(),
            $this->getRealname() ?: $this->getUsername(),
            $action,
            $opinion,
            $signPassword
        );

        return json($result);
    }

    // ========================================================================
    // 回收（审批通过后，有签收记录的文件）
    // ========================================================================

    /**
     * 回收概览（含明细与已回收/签收记录）
     *
     * GET /dms/doc_abolish/recycleInfo?abolish_id=&draft_id=
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function recycleInfo(Request $request)
    {
        $abolishId = (int) $request->param('abolish_id', 0, 'intval');
        if ($abolishId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        DocAbolishFlowService::ensureTables();
        $row = Db::name(DocAbolishFlowService::TABLE)
            ->where('id', $abolishId)
            ->whereNull('delete_time')
            ->find();
        if (!$row) {
            return json(['code' => 404, 'msg' => '废止申请不存在']);
        }

        $draftId = (int) $request->param('draft_id', 0, 'intval');
        if ($draftId <= 0) {
            $draftId = (int) $row['draft_id'];
        }

        // 只能回收本申请内的文件
        $items = DocAbolishFlowService::itemRecycleDetail($abolishId);
        $allowed = false;
        foreach ($items as $it) {
            if ($it['draft_id'] === $draftId) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed) {
            return json(['code' => 400, 'msg' => '该文件不属于本次废止申请']);
        }

        $doc = Db::name('dms_doc_draft')
            ->where('id', $draftId)
            ->field('id, doc_code, doc_name, doc_version, doc_type')
            ->find();

        $info = DocAbolishFlowService::recycleInfo($draftId);

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => array_merge($info, [
                'abolish_id'      => $abolishId,
                'abolish_no'      => (string) $row['abolish_no'],
                'status'          => (string) $row['status'],
                'status_text'     => isset(DocAbolishFlowService::$statusText[$row['status']])
                    ? DocAbolishFlowService::$statusText[$row['status']] : $row['status'],
                'record'          => [
                    'id'          => $draftId,
                    'doc_code'    => $doc ? (string) $doc['doc_code'] : (string) $row['doc_code'],
                    'doc_name'    => $doc ? (string) $doc['doc_name'] : (string) $row['doc_name'],
                    'doc_version' => $doc ? (string) $doc['doc_version'] : (string) $row['doc_version'],
                ],
                'items'           => $items,
                'recycle_logs'    => $this->recycleLogs($draftId),
                'sign_logs'       => $this->signLogs($draftId),
            ]),
        ]);
    }

    /**
     * 已签收明细
     *
     * @param int $draftId
     * @return array
     */
    private function signLogs($draftId)
    {
        try {
            $rows = Db::name(DocRecycle::SIGN_LOG_TABLE)
                ->alias('s')
                ->join('els_xdms_signature sig', 's.signature_id = sig.id', 'LEFT')
                ->where('s.draft_id', (int) $draftId)
                ->order('s.id desc')
                ->field('s.id, s.barcode, s.page_no, s.copy_no, s.signer_name, s.sign_time, sig.signature_no')
                ->select();
        } catch (\Exception $e) {
            return [];
        }

        $list = [];
        $seq  = count($rows ?: []);
        foreach ($rows ?: [] as $r) {
            $list[] = [
                'id'           => (int) $r['id'],
                'seq'          => $seq--,
                'page_no'      => (int) $r['page_no'],
                'copy_no'      => (int) $r['copy_no'],
                'signer_name'  => (string) $r['signer_name'],
                'sign_time'    => (string) $r['sign_time'],
                'barcode'      => (string) $r['barcode'],
                'signature_no' => isset($r['signature_no']) ? (string) $r['signature_no'] : '',
            ];
        }
        return $list;
    }

    /**
     * 已回收明细
     *
     * @param int $draftId
     * @return array
     */
    private function recycleLogs($draftId)
    {
        try {
            $rows = Db::name(DocRecycle::RECYCLE_LOG_TABLE)
                ->where('draft_id', (int) $draftId)
                ->order('id desc')
                ->select();
        } catch (\Exception $e) {
            return [];
        }

        $list = [];
        $seq  = count($rows ?: []);
        foreach ($rows ?: [] as $r) {
            $list[] = [
                'id'                => (int) $r['id'],
                'seq'               => $seq--,
                'page_no'           => (int) $r['page_no'],
                'copy_no'           => (int) $r['copy_no'],
                'barcode'           => (string) $r['barcode'],
                'recycle_user_name' => (string) $r['recycle_user_name'],
                'recycle_time'      => (string) $r['recycle_time'],
            ];
        }
        return $list;
    }

    /**
     * 扫码 / 输入条码回收一份（写入 els_dms_doc_recycle_log，
     * 因此回收记录会同步出现在「文件回收」模块中）
     *
     * POST /dms/doc_abolish/recycle { abolish_id, draft_id, barcode }
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function recycle(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $abolishId = (int) $request->post('abolish_id', 0, 'intval');
        $draftId   = (int) $request->post('draft_id', 0, 'intval');
        $barcode   = trim((string) $request->post('barcode', ''));

        if ($abolishId <= 0 || $draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }
        if ($barcode === '') {
            return json(['code' => 400, 'msg' => '请扫码或输入条码 / 页码']);
        }

        DocAbolishFlowService::ensureTables();
        $row = Db::name(DocAbolishFlowService::TABLE)
            ->where('id', $abolishId)
            ->whereNull('delete_time')
            ->find();
        if (!$row) {
            return json(['code' => 404, 'msg' => '废止申请不存在']);
        }
        if ($row['status'] !== DocAbolishFlowService::STATUS_PENDING_RECYCLE) {
            return json(['code' => 400, 'msg' => '当前状态（'
                . (isset(DocAbolishFlowService::$statusText[$row['status']])
                    ? DocAbolishFlowService::$statusText[$row['status']] : $row['status'])
                . '）不允许回收']);
        }

        // 复用文件回收控制器：同一套条码解析、归属校验、防重复回收口径
        $recycleCtrl = new DocRecycle();
        $userId   = (int) $this->getUserId();
        $userName = $this->getRealname() ?: $this->getUsername();

        $method = new \ReflectionMethod($recycleCtrl, 'recycleByBarcode');
        $method->setAccessible(true);
        $result = $method->invoke($recycleCtrl, $draftId, $barcode, $userId, $userName);

        if ((int) $result['code'] !== 200) {
            return json($result);
        }

        // 回收成功后同步废止进度：全部回收完成 → 已废止
        $sync = DocAbolishFlowService::syncRecycleProgress($abolishId, $draftId);

        $after = DocAbolishFlowService::recycleInfo($draftId);
        $result['msg'] = $result['msg'] . ($sync['finished'] ? '；该文件已废止' : '');
        $result['data'] = array_merge(
            isset($result['data']) && is_array($result['data']) ? $result['data'] : [],
            [
                'abolish_finished' => $sync['finished'] ? 1 : 0,
                'sync_msg'         => $sync['msg'],
                'all_done'         => $after['all_done'],
                'pending_count'    => $after['pending_count'],
            ]
        );

        return json($result);
    }
}
