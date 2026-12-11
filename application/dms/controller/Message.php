<?php
namespace app\dms\controller;

use think\Request;
use think\Db;
use app\dms\model\DocApprovalTaskModel;

/**
 * 顶部消息模块控制器
 *
 * 承载顶部铃铛的「审批提醒」与「系统消息」两块内容：
 *   - 审批提醒：当前账号待处理的审批任务（els_dms_doc_approval_task 中 status=pending 且 handler_id 命中当前用户）
 *     点击某项时把该任务的 remind_read 置为 1，使角标数字 -1，但审批业务状态仍保持 pending。
 *   - 系统消息：els_xdms_notification 中非审批类的站内通知，点击后置为已读。
 *
 * 两套用户 ID 体系兼容逻辑与 DocDraft::getHandlerIds() 保持一致，避免出现
 * 「审批页能审批、顶部却提醒不到」的不一致。
 */
class Message extends Base
{
    /** 审批类通知类型（这些不计入「系统消息」） */
    private static $approvalNotifyTypes = ['approve', 'todo'];

    /**
     * 获取当前用户所有可能的 handler_id（兼容 els_tms_user 与 els_user 两套 ID 体系）
     * 逻辑与 DocDraft::getHandlerIds() 保持一致。
     *
     * @return array
     */
    private function getHandlerIds()
    {
        $currentUserId = $this->getUserId();
        $handlerIds = [$currentUserId];

        // 正向：els_tms_user → els_user（按 username 交叉查找）
        $tmsUser = Db::name('tms_user')->where('id', $currentUserId)->field('username')->find();
        if ($tmsUser && !empty($tmsUser['username'])) {
            $elsUser = Db::name('user')->where('username', $tmsUser['username'])->field('id')->find();
            if ($elsUser && !in_array($elsUser['id'], $handlerIds)) {
                $handlerIds[] = $elsUser['id'];
            }
        }

        // 反向：els_user → els_tms_user
        $elsUserReverse = Db::name('user')->where('id', $currentUserId)->field('username')->find();
        if ($elsUserReverse && !empty($elsUserReverse['username'])) {
            $tmsUserReverse = Db::name('tms_user')->where('username', $elsUserReverse['username'])->field('id')->find();
            if ($tmsUserReverse && !in_array($tmsUserReverse['id'], $handlerIds)) {
                $handlerIds[] = $tmsUserReverse['id'];
            }
        }

        return array_values(array_unique(array_filter(array_map('intval', $handlerIds))));
    }

    /**
     * 查询「当前真正轮到我」的待审批任务
     *
     * 只取 node_order 等于该草稿当前最小 pending 节点顺序的任务：
     * 否则会把人还没轮到的后续节点也提醒出来，点进去却审批不了。
     *
     * @param bool $onlyUnread 是否只取未读提醒
     * @return array
     */
    private function queryMyPendingTasks($onlyUnread = false)
    {
        $handlerIds = $this->getHandlerIds();
        if (empty($handlerIds)) {
            return [];
        }

        $rows = Db::name('dms_doc_approval_task')
            ->alias('t')
            ->join('els_dms_doc_draft d', 't.draft_id = d.id AND d.delete_time IS NULL', 'LEFT')
            ->whereIn('t.handler_id', $handlerIds)
            ->where('t.status', 'pending')
            ->where('d.status', 'in', ['pending_review', 'reviewing'])
            ->field('t.*, d.doc_name, d.doc_version, d.status AS draft_status, d.drafter_name, d.category_name, d.create_time AS draft_create_time')
            ->order('t.create_time asc, t.id asc')
            ->select();

        if (empty($rows)) {
            return [];
        }

        // 计算每个草稿当前真正待处理的最小 node_order
        $draftIds = array_values(array_unique(array_column($rows, 'draft_id')));
        $firstOrderMap = [];
        $firstRows = Db::name('dms_doc_approval_task')
            ->whereIn('draft_id', $draftIds)
            ->where('status', 'pending')
            ->field('draft_id, MIN(node_order) AS min_order')
            ->group('draft_id')
            ->select();
        foreach ($firstRows as $fr) {
            $firstOrderMap[(int) $fr['draft_id']] = (int) $fr['min_order'];
        }

        $nodeTypeMap = DocApprovalTaskModel::$nodeTypeMap;
        $list = [];
        foreach ($rows as $r) {
            $draftId = (int) $r['draft_id'];
            // 未轮到自己的节点不提醒
            if (isset($firstOrderMap[$draftId]) && $firstOrderMap[$draftId] !== (int) $r['node_order']) {
                continue;
            }
            if ($onlyUnread && (int) $r['remind_read'] === 1) {
                continue;
            }

            $nodeType = isset($r['node_type']) ? $r['node_type'] : 'review';
            $list[] = [
                'id'             => (int) $r['id'],
                'draft_id'       => $draftId,
                'doc_code'       => $r['doc_code'],
                'doc_name'       => $r['doc_name'] ?: ('草稿#' . $draftId),
                'doc_version'    => $r['doc_version'],
                'node_name'      => $r['node_name'],
                'node_type'      => $nodeType,
                'node_type_text' => isset($nodeTypeMap[$nodeType]) ? $nodeTypeMap[$nodeType] : $nodeType,
                'deadline'       => $r['deadline'],
                'drafter_name'   => $r['drafter_name'],
                'category_name'  => $r['category_name'],
                'is_read'        => (int) $r['remind_read'],
                'create_time'    => $r['create_time'],
                'submit_time'    => $r['draft_create_time'],
                // 点击直接跳转到对应审批界面（起草页即审批界面，can_approve 时展示通过/驳回按钮）
                'link_url'       => '/dms/doc_draft/draft?id=' . $draftId,
                'overdue'        => (!empty($r['deadline']) && strtotime($r['deadline']) < time()) ? 1 : 0,
            ];
        }

        return $list;
    }

    /**
     * 查询当前用户的「文件外部分享」待审批任务
     *
     * 分享流程（WF202612020001）与批记录、受控打印共用同一套流程引擎表，
     * 但业务对象是 GxP 已生效文档（els_dms_doc_draft），因此单独取数。
     * 同样只保留轮到当前节点的任务，避免出现「点进去却审批不了」的幽灵提醒。
     *
     * @return array
     */
    private function queryMyDocShareTasks()
    {
        $userId = $this->getUserId();
        if ($userId <= 0) {
            return [];
        }

        $rows = Db::name('workflow_task')
            ->alias('t')
            ->join('els_workflow_instance i', 't.instance_id = i.id')
            ->join('els_workflow_node n', 't.node_id = n.id', 'LEFT')
            ->join('els_dms_doc_draft d', 'i.business_id = d.id', 'LEFT')
            ->where('t.assignee_id', $userId)
            ->where('t.status', 'pending')
            ->where('i.status', 'in', ['pending', 'running'])
            ->whereRaw('i.current_node_id = t.node_id')
            ->where('i.business_type', 'dms_doc_share')
            ->field('t.id, t.instance_id, t.node_id, t.assignee_id, t.remind_read, t.create_time, '
                . 'i.instance_code, i.business_id, i.business_title, i.initiator_name, i.start_time, '
                . 'n.node_name, d.id AS draft_id, d.doc_code, d.doc_name, d.doc_version')
            ->order('t.create_time asc, t.id asc')
            ->select();
        if (empty($rows)) {
            return [];
        }

        $list = [];
        foreach ($rows as $r) {
            $docId = (int) $r['business_id'];
            $list[] = [
                // wft_ 前缀与其他流程任务一致，前端据此路由到 workflow_task
                'id'             => 'wft_' . (int) $r['id'],
                'task_id'        => (int) $r['id'],
                'task_type'      => 'doc_share',
                'draft_id'       => $docId,
                'record_id'      => 0,
                'doc_code'       => $r['doc_code'] ?: '',
                'doc_name'       => $r['doc_name'] ?: ('文档#' . $docId),
                'doc_version'    => $r['doc_version'] ?: '',
                'node_name'      => $r['node_name'] ?: '审批',
                'node_type'      => 'doc_share',
                'node_type_text' => '文件外部分享',
                'deadline'       => '',
                'drafter_name'   => $r['initiator_name'] ?: '',
                'category_name'  => '文件外部分享',
                'is_read'        => (int) $r['remind_read'],
                'create_time'    => $r['create_time'],
                'submit_time'    => $r['start_time'],
                'summary'        => '申请对外分享：' . ($r['business_title'] ?: ''),
                'link_url'       => '/dms/gxp_document/detail?id=' . $docId,
                'overdue'        => 0,
            ];
        }

        return $list;
    }

    /**
     * 查询当前用户的生产批记录待审批任务
     *
     * 生产批记录的审批任务由通用流程引擎生成，存放在 els_workflow_task，
     * 与 DMS 文档审批任务（els_dms_doc_approval_task）是两套表，因此需单独取数。
     *
     * 只保留「轮到当前节点」的任务：流程引擎按节点逐个建任务，若某人同时在
     * 多个后续节点出现，未流转到的节点也会是 pending，直接提醒会让人点进去
     * 却无权处理。这里以 instance.current_node_id 为准做过滤。
     *
     * 同时按记录状态收口：创建审核只提示 status=reviewing 的记录，
     * 打印申请只提示 print_status=applying 的记录，
     * 避免记录已退回/已完成但任务残留时出现幽灵提醒。
     *
     * @return array
     */
    private function queryMyProductionBatchTasks()
    {
        $userId = $this->getUserId();
        if ($userId <= 0) {
            return [];
        }
        // 三类业务共用同一张记录表，但业务状态字段不同：
        // 创建审核看 r.status，打印申请看 r.print_status，补打申请看 r.reprint_status，
        // 因此分开查询再合并，避免用 OR 写出语义混乱的条件。
        $base = function () use ($userId) {
            return Db::name('workflow_task')
                ->alias('t')
                ->join('els_workflow_instance i', 't.instance_id = i.id')
                ->join('els_workflow_node n', 't.node_id = n.id', 'LEFT')
                ->join('els_dms_production_batch_record r', 'i.business_id = r.id', 'LEFT')
                ->where('t.assignee_id', $userId)
                ->where('t.status', 'pending')
                ->where('i.status', 'in', ['pending', 'running'])
                ->whereRaw('i.current_node_id = t.node_id')
                ->whereNull('r.delete_time');
        };

        $fields = 't.id, t.instance_id, t.node_id, t.assignee_id, t.remind_read, t.create_time, '
            . 'i.instance_code, i.business_type, i.business_id, i.business_title, i.initiator_name, i.start_time, '
            . 'n.node_name, '
            . 'r.record_no, r.batch_no, r.product_name, r.status AS record_status, r.print_status, r.reprint_status, r.reprint_pages';

        // 1) 创建审核待办
        $reviewRows = $base()
            ->where('i.business_type', 'dms_production_batch')
            ->where('r.status', 'reviewing')
            ->field($fields)
            ->select();

        // 2) 打印申请待办
        $printRows = $base()
            ->where('i.business_type', 'dms_production_batch_print')
            ->where('r.print_status', 'applying')
            ->field($fields)
            ->select();

        // 3) 补打申请待办
        $reprintRows = $base()
            ->where('i.business_type', 'dms_production_batch_reprint')
            ->where('r.reprint_status', 'applying')
            ->field($fields)
            ->select();

        $rows = array_merge($reviewRows ?: [], $printRows ?: [], $reprintRows ?: []);

        // 同一实例内按创建时间排序，保证列表顺序稳定
        usort($rows, function ($a, $b) {
            $t1 = strtotime((string) $a['create_time']);
            $t2 = strtotime((string) $b['create_time']);
            if ($t1 === $t2) {
                return (int) $a['id'] - (int) $b['id'];
            }
            return $t1 - $t2;
        });

        $list = [];
        foreach ($rows as $r) {
            $isPrint   = ($r['business_type'] === 'dms_production_batch_print');
            $isReprint = ($r['business_type'] === 'dms_production_batch_reprint');

            if ($isReprint) {
                $taskType  = 'production_batch_reprint';
                $typeText  = '补打申请';
                $nodeType  = 'record_reprint';
                $category  = '生产批记录补打';
            } elseif ($isPrint) {
                $taskType  = 'production_batch_print';
                $typeText  = '打印申请';
                $nodeType  = 'record_print';
                $category  = '生产批记录打印';
            } else {
                $taskType  = 'production_batch';
                $typeText  = '生产批记录';
                $nodeType  = 'record';
                $category  = '生产批记录';
            }

            // 摘要行：打印/补打申请额外带上页码，审批人据此判断是否合理
            $summary = $r['batch_no'] ? ('生产批号：' . $r['batch_no']) : '';
            if ($isReprint && !empty($r['reprint_pages'])) {
                $summary .= ($summary ? ' · ' : '') . '补打页码：' . $r['reprint_pages'];
            }

            $list[] = [
                // 用 wft_ 前缀区分两套任务表的自增主键，避免与文档审批任务 id 撞号
                'id'             => 'wft_' . (int) $r['id'],
                'task_id'        => (int) $r['id'],
                'task_type'      => $taskType,
                'draft_id'       => 0,
                'record_id'      => (int) $r['business_id'],
                'doc_code'       => $r['record_no'] ?: '',
                // 标题用产品名称，编号放描述行，避免编号重复出现两次
                'doc_name'       => $r['product_name'] ?: ($r['record_no'] ?: ('生产批记录#' . (int) $r['business_id'])),
                'doc_version'    => '',
                'node_name'      => $r['node_name'] ?: '审批',
                'node_type'      => $nodeType,
                // 三类申请要能一眼区分，否则审批人不知道批的是什么
                'node_type_text' => $typeText,
                'deadline'       => '',
                'drafter_name'   => $r['initiator_name'] ?: '',
                'category_name'  => $category,
                'is_read'        => (int) $r['remind_read'],
                'create_time'    => $r['create_time'],
                'submit_time'    => $r['start_time'],
                'summary'        => $summary,
                'link_url'       => '/dms/record_manage/production_batch?record_id=' . (int) $r['business_id'],
                'overdue'        => 0,
            ];
        }

        return $list;
    }

    /**
     * 查询当前用户的「文件废止」待审批任务
     *
     * 废止流程（WF202612030003）同样走通用流程引擎，业务类型为 dms_doc_abolish，
     * 业务表是 els_dms_doc_abolish（不是 els_dms_doc_draft），因此单独取数。
     * 只保留轮到当前节点的任务，避免出现「点进去却审批不了」的幽灵提醒。
     *
     * @return array
     */
    private function queryMyDocAbolishTasks()
    {
        $userId = $this->getUserId();
        if ($userId <= 0) {
            return [];
        }

        try {
            $rows = Db::name('workflow_task')
                ->alias('t')
                ->join('els_workflow_instance i', 't.instance_id = i.id')
                ->join('els_workflow_node n', 't.node_id = n.id', 'LEFT')
                ->join('els_dms_doc_abolish a', 'i.business_id = a.id', 'LEFT')
                ->where('t.assignee_id', $userId)
                ->where('t.status', 'pending')
                ->where('i.status', 'in', ['pending', 'running'])
                ->whereRaw('i.current_node_id = t.node_id')
                ->where('i.business_type', 'dms_doc_abolish')
                ->field('t.id, t.instance_id, t.node_id, t.assignee_id, t.remind_read, t.create_time, '
                    . 'i.instance_code, i.business_id, i.initiator_name, i.start_time, '
                    . 'n.node_name, a.abolish_no, a.draft_id, a.doc_code, a.doc_name, a.doc_version, '
                    . 'a.abolish_type_name, a.status AS abolish_status')
                ->order('t.create_time asc, t.id asc')
                ->select();
        } catch (\Exception $e) {
            return [];
        }

        $list = [];
        foreach ($rows ?: [] as $r) {
            $list[] = [
                'id'             => 'wft_' . (int) $r['id'],
                'task_id'        => (int) $r['id'],
                'task_type'      => 'doc_abolish',
                'draft_id'       => (int) $r['draft_id'],
                'record_id'      => 0,
                'abolish_id'     => (int) $r['business_id'],
                'doc_code'       => $r['doc_code'] ?: '',
                'doc_name'       => $r['doc_name'] ?: ('废止申请#' . (int) $r['business_id']),
                'doc_version'    => $r['doc_version'] ?: '',
                'node_name'      => $r['node_name'] ?: '审批',
                'node_type'      => 'doc_abolish',
                'node_type_text' => '文件废止',
                'deadline'       => '',
                'drafter_name'   => $r['initiator_name'] ?: '',
                'category_name'  => '文件废止',
                'is_read'        => (int) $r['remind_read'],
                'create_time'    => $r['create_time'],
                'submit_time'    => $r['start_time'],
                'summary'        => '废止单号：' . $r['abolish_no'] . ' · 废止类型：' . ($r['abolish_type_name'] ?: '-'),
                'link_url'       => '/dms/doc_abolish/index?abolish_id=' . (int) $r['business_id'],
                'overdue'        => 0,
            ];
        }

        return $list;
    }

    /**
     * 统计当前未读审批提醒数
     *
     * 含 DMS 文档审批、生产批记录审批、外部分享与文件废止四类待办。
     *
     * @return int
     */
    private function countUnreadApprovals()
    {
        $n = 0;
        foreach ($this->queryMyPendingTasks(false) as $a) {
            if ((int) $a['is_read'] === 0) {
                $n++;
            }
        }
        foreach ($this->queryMyProductionBatchTasks() as $a) {
            if ((int) $a['is_read'] === 0) {
                $n++;
            }
        }
        foreach ($this->queryMyDocShareTasks() as $a) {
            if ((int) $a['is_read'] === 0) {
                $n++;
            }
        }
        foreach ($this->queryMyDocAbolishTasks() as $a) {
            if ((int) $a['is_read'] === 0) {
                $n++;
            }
        }
        return $n;
    }

    /**
     * 构造「非审批类站内消息」查询
     *
     * 单独抽方法是为了让「未读数」和「列表」各自拿到一个全新的 Query 对象：
     * TP5.0 下 clone Query 会复制绑定参数，执行时报
     * "SQLSTATE[HY093]: Invalid parameter number: no parameters were bound"。
     *
     * @param int $userId
     * @return \think\db\Query
     */
    private function buildSystemQuery($userId)
    {
        return Db::name('xdms_notification')
            ->where('user_id', (int) $userId)
            ->where('channel', 'site')
            ->where(function ($q) {
                $q->whereNotIn('notify_type', self::$approvalNotifyTypes)
                  ->whereOr('notify_type', null);
            });
    }

    /**
     * 顶部铃铛聚合数据
     * GET /dms/message/summary
     *
     * 返回：
     *   approval_count  待审批条数（未读）
     *   system_count    未读系统消息条数
     *   total_count     角标总数
     *   approvals       审批提醒列表（最多 20 条，未读优先）
     *   systems         系统消息列表（最多 20 条）
     *
     * @return \think\response\Json
     */
    public function summary()
    {
        // === 审批提醒（DMS 文档审批 + 生产批记录审批） ===
        $allApprovals = array_merge(
            $this->queryMyPendingTasks(false),
            $this->queryMyProductionBatchTasks(),
            $this->queryMyDocShareTasks(),
            $this->queryMyDocAbolishTasks()
        );
        $approvalUnread = 0;
        foreach ($allApprovals as $a) {
            if ((int) $a['is_read'] === 0) {
                $approvalUnread++;
            }
        }
        // 未读优先，再按提交时间倒序
        usort($allApprovals, function ($x, $y) {
            if ($x['is_read'] !== $y['is_read']) {
                return $x['is_read'] - $y['is_read'];
            }
            return strcmp((string) $y['create_time'], (string) $x['create_time']);
        });
        $approvals = array_slice($allApprovals, 0, 20);

        // === 系统消息 ===
        $userId = $this->getUserId();
        $systemUnread = $this->buildSystemQuery($userId)->where('is_read', 0)->count();
        $systems = $this->buildSystemQuery($userId)
            ->order('is_read asc, priority desc, id desc')
            ->limit(20)
            ->field('id, notify_type, title, content, link_url, is_read, priority, create_time')
            ->select();
        foreach ($systems as &$s) {
            $s['is_read'] = (int) $s['is_read'];
            $s['create_time_text'] = $s['create_time'] ? date('m-d H:i', strtotime($s['create_time'])) : '';
        }
        unset($s);

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'approval_count' => $approvalUnread,
                'system_count'   => (int) $systemUnread,
                'total_count'    => $approvalUnread + (int) $systemUnread,
                'approvals'      => $approvals,
                'systems'        => $systems,
                'user_id'        => $userId,
                'real_name'      => $this->getRealname(),
            ],
        ]);
    }

    /**
     * 标记单条审批提醒为已读（点击后角标 -1）
     * POST /dms/message/readApproval
     *
     * 只改 remind_read，不动审批业务状态——避免「看一眼就把待办看没了」。
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function readApproval(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        // 前端可能传 "wft_123"（生产批记录）或纯数字（DMS 文档审批），
        // 两种任务分属不同表，需分别处理。
        $rawTaskId = (string) $request->post('task_id', '');
        $isWorkflowTask = strpos($rawTaskId, 'wft_') === 0;
        $taskId = (int) ($isWorkflowTask ? substr($rawTaskId, 4) : $rawTaskId);

        if ($taskId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        if ($isWorkflowTask) {
            return $this->readWorkflowTask($taskId);
        }

        $task = Db::name('dms_doc_approval_task')->where('id', $taskId)->find();
        if (!$task) {
            return json(['code' => 404, 'msg' => '提醒不存在']);
        }

        // 只能标记自己的提醒
        $handlerIds = $this->getHandlerIds();
        if (!in_array((int) $task['handler_id'], $handlerIds)) {
            return json(['code' => 403, 'msg' => '无权操作他人的提醒']);
        }

        if ((int) $task['remind_read'] === 0) {
            Db::name('dms_doc_approval_task')->where('id', $taskId)->update([
                'remind_read'      => 1,
                'remind_read_time' => date('Y-m-d H:i:s'),
            ]);
        }

        // 返回最新未读数，前端以服务端数字为准，避免本地减计算出偏差
        return json([
            'code' => 200,
            'msg'  => '已标记为已读',
            'data' => [
                'approval_count' => $this->countUnreadApprovals(),
                'link_url'       => '/dms/doc_draft/draft?id=' . (int) $task['draft_id'],
                'draft_id'       => (int) $task['draft_id'],
            ],
        ]);
    }

    /**
     * 标记一条生产批记录审批提醒为已读
     *
     * 与文档审批一致：只改 remind_read，不动任务状态，
     * 避免「看一眼就把待办看没了」。
     *
     * @param int $taskId els_workflow_task.id
     * @return \think\response\Json
     */
    private function readWorkflowTask($taskId)
    {
        $task = Db::name('workflow_task')->where('id', $taskId)->find();
        if (!$task) {
            return json(['code' => 404, 'msg' => '提醒不存在']);
        }

        if ((int) $task['assignee_id'] !== (int) $this->getUserId()) {
            return json(['code' => 403, 'msg' => '无权操作他人的提醒']);
        }

        if ((int) $task['remind_read'] === 0) {
            Db::name('workflow_task')->where('id', $taskId)->update([
                'remind_read'      => 1,
                'remind_read_time' => date('Y-m-d H:i:s'),
            ]);
        }

        // 取业务ID用于跳转；非生产批记录的流程任务不提供跳转
        $instance = Db::name('workflow_instance')->where('id', (int) $task['instance_id'])->find();
        $linkUrl = '';
        if ($instance && $instance['business_type'] === 'dms_production_batch') {
            $linkUrl = '/dms/record_manage/production_batch?record_id=' . (int) $instance['business_id'];
        } elseif ($instance && $instance['business_type'] === 'dms_doc_share') {
            // 分享审批回到文档详情页，页头会显示审批按钮
            $linkUrl = '/dms/gxp_document/detail?id=' . (int) $instance['business_id'];
        } elseif ($instance && $instance['business_type'] === 'dms_doc_abolish') {
            // 废止审批回到文件废止列表
            $linkUrl = '/dms/doc_abolish/index?abolish_id=' . (int) $instance['business_id'];
        }

        return json([
            'code' => 200,
            'msg'  => '已标记为已读',
            'data' => [
                'approval_count' => $this->countUnreadApprovals(),
                'link_url'       => $linkUrl,
            ],
        ]);
    }

    /**
     * 全部审批提醒标记为已读
     * POST /dms/message/readAllApprovals
     *
     * @return \think\response\Json
     */
    public function readAllApprovals()
    {
        if (!$this->request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $ids = [];
        foreach ($this->queryMyPendingTasks(false) as $a) {
            if ((int) $a['is_read'] === 0) {
                $ids[] = (int) $a['id'];
            }
        }

        if (!empty($ids)) {
            Db::name('dms_doc_approval_task')->whereIn('id', $ids)->update([
                'remind_read'      => 1,
                'remind_read_time' => date('Y-m-d H:i:s'),
            ]);
        }

        // 生产批记录审批提醒同样要清掉，否则「全部已读」后角标不会归零
        $wfIds = [];
        foreach ($this->queryMyProductionBatchTasks() as $a) {
            if ((int) $a['is_read'] === 0 && !empty($a['task_id'])) {
                $wfIds[] = (int) $a['task_id'];
            }
        }
        // 外部分享 / 文件废止的流程任务也属于同一张 workflow_task 表
        foreach (array_merge($this->queryMyDocShareTasks(), $this->queryMyDocAbolishTasks()) as $a) {
            if ((int) $a['is_read'] === 0 && !empty($a['task_id'])) {
                $wfIds[] = (int) $a['task_id'];
            }
        }
        $wfIds = array_values(array_unique($wfIds));
        if (!empty($wfIds)) {
            Db::name('workflow_task')->whereIn('id', $wfIds)->update([
                'remind_read'      => 1,
                'remind_read_time' => date('Y-m-d H:i:s'),
            ]);
        }

        $total = count($ids) + count($wfIds);

        return json([
            'code' => 200,
            'msg'  => '已全部标记为已读（' . $total . ' 条）',
            'data' => ['approval_count' => 0, 'cleared' => $total],
        ]);
    }

    /**
     * 标记单条系统消息为已读
     * POST /dms/message/readSystem
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function readSystem(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id = $request->post('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $row = Db::name('xdms_notification')->where('id', $id)->find();
        if (!$row) {
            return json(['code' => 404, 'msg' => '消息不存在']);
        }
        if ((int) $row['user_id'] !== (int) $this->getUserId()) {
            return json(['code' => 403, 'msg' => '无权操作他人的消息']);
        }

        Db::name('xdms_notification')->where('id', $id)->update([
            'is_read'   => 1,
            'read_time' => date('Y-m-d H:i:s'),
        ]);

        $unread = $this->buildSystemQuery($this->getUserId())->where('is_read', 0)->count();

        return json([
            'code' => 200,
            'msg'  => '已标记为已读',
            'data' => ['system_count' => (int) $unread, 'link_url' => $row['link_url']],
        ]);
    }

    /**
     * 全部系统消息标记为已读
     * POST /dms/message/readAllSystems
     *
     * @return \think\response\Json
     */
    public function readAllSystems()
    {
        if (!$this->request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $count = $this->buildSystemQuery($this->getUserId())->where('is_read', 0)->count();

        $this->buildSystemQuery($this->getUserId())->where('is_read', 0)
            ->update(['is_read' => 1, 'read_time' => date('Y-m-d H:i:s')]);

        return json([
            'code' => 200,
            'msg'  => '已全部标记为已读（' . (int) $count . ' 条）',
            'data' => ['system_count' => 0, 'cleared' => (int) $count],
        ]);
    }
}
