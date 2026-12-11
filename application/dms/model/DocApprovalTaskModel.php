<?php
namespace app\dms\model;

use think\Model;

/**
 * 审批任务模型
 * Class DocApprovalTaskModel
 * @package app\dms\model
 */
class DocApprovalTaskModel extends Model
{
    // 设置当前模型对应的完整数据表名称
    protected $table = 'els_dms_doc_approval_task';

    // 自动写入时间戳
    protected $autoWriteTimestamp = 'datetime';

    // 创建时间字段
    protected $createTime = 'create_time';

    // 更新时间字段
    protected $updateTime = 'update_time';

    // 时间格式
    protected $dateFormat = 'Y-m-d H:i:s';

    // 字段类型转换
    protected $type = [
        'id' => 'integer',
        'draft_id' => 'integer',
        'node_order' => 'integer',
        'handler_id' => 'integer',
        'allow_return' => 'integer',
        'allow_countersign' => 'integer',
        'allow_withdraw' => 'integer',
    ];

    // 节点类型映射
    public static $nodeTypeMap = [
        'draft' => '起草',
        'review' => '审核',
        'countersign' => '会签',
        'qa_review' => 'QA审核',
        'approve' => '批准',
        'training' => '培训确认',
        'effect' => '生效',
    ];

    // 任务状态映射
    public static $taskStatusMap = [
        'pending' => '待处理',
        'passed' => '已通过',
        'rejected' => '已驳回',
        'withdrawn' => '已撤回',
    ];

    /**
     * 根据审批流程配置生成审批任务
     * @param int $draftId 草稿ID
     * @param string $docCode 文件编号
     * @param array $approvalFlow 审批流程配置
     * @param int $drafterId 起草人ID
     * @param string $drafterName 起草人姓名
     * @return bool
     */
    public function generateTasks($draftId, $docCode, $approvalFlow, $drafterId = 0, $drafterName = '')
    {
        $nodes = null;

        // 如果传入了自定义审批流程（JSON 结构含 nodes 数组），优先使用
        if (!empty($approvalFlow) && isset($approvalFlow['nodes']) && is_array($approvalFlow['nodes'])) {
            $flowNodes = $approvalFlow['nodes'];
            // 过滤掉被禁用的节点
            $enabledNodes = array_filter($flowNodes, function ($n) {
                return !isset($n['enabled']) || $n['enabled'] !== false;
            });

            if (!empty($enabledNodes)) {
                $nodes = [];
                $order = 1;

                // 批量查询用户姓名（避免每个 handler_id 单独查库）
                $allHandlerIds = [];
                foreach ($enabledNodes as $fn) {
                    if (!empty($fn['handler_ids'])) {
                        $ids = is_string($fn['handler_ids']) ? explode(',', $fn['handler_ids']) : [$fn['handler_ids']];
                        foreach ($ids as $hid) {
                            $hid = intval(trim($hid));
                            if ($hid > 0) $allHandlerIds[$hid] = true;
                        }
                    }
                }
                $userNames = [];
                if (!empty($allHandlerIds)) {
                    // 优先查 tms_user（处理人下拉框数据源）
                    $userRows = \think\Db::name('tms_user')
                        ->whereIn('id', array_keys($allHandlerIds))
                        ->where('is_deleted', 0)
                        ->select();
                    foreach ($userRows as $u) {
                        $userNames[$u['id']] = $u['real_name'];
                    }
                    // 回退：对 tms_user 未命中的 ID，查 els_user
                    $foundIds = array_keys($userNames);
                    $missIds = array_diff(array_keys($allHandlerIds), $foundIds);
                    if (!empty($missIds)) {
                        $fallbackRows = \think\Db::name('user')->whereIn('id', $missIds)->select();
                        foreach ($fallbackRows as $u) {
                            $userNames[$u['id']] = $u['real_name'];
                        }
                    }
                }

                foreach ($enabledNodes as $fn) {
                    $nodeType = isset($fn['node_type']) ? $fn['node_type'] : 'review';
                    $isDraft = ($nodeType === 'draft');
                    $isEffect = ($nodeType === 'effect');

                    // 解析 handler_ids，支持多人（每个 handler 生成一条任务）
                    $handlerList = [];
                    if ($isDraft) {
                        $handlerList[] = ['id' => $drafterId, 'name' => $drafterName];
                    } elseif (!empty($fn['handler_ids'])) {
                        $ids = is_string($fn['handler_ids']) ? explode(',', $fn['handler_ids']) : [$fn['handler_ids']];
                        foreach ($ids as $hid) {
                            $hid = intval(trim($hid));
                            if ($hid > 0) {
                                $handlerList[] = [
                                    'id' => $hid,
                                    'name' => isset($userNames[$hid]) ? $userNames[$hid] : null,
                                ];
                            }
                        }
                    }

                    // 计算截止时间
                    $deadline = null;
                    if (!empty($fn['timeout_hours']) && intval($fn['timeout_hours']) > 0) {
                        $deadline = date('Y-m-d H:i:s', time() + intval($fn['timeout_hours']) * 3600);
                    }

                    // 无 handler 时（如"生效"节点）仍生成一条任务
                    if (empty($handlerList)) {
                        $handlerList[] = ['id' => null, 'name' => null];
                    }

                    foreach ($handlerList as $handler) {
                        $nodes[] = [
                            'node_name' => isset($fn['node_name']) ? $fn['node_name'] : '节点' . $order,
                            'node_type' => $nodeType,
                            'node_order' => $order,
                            'handler_id' => $handler['id'],
                            'handler_name' => $handler['name'],
                            'handler_role' => isset($fn['handler_role']) ? $fn['handler_role'] : '',
                            'status' => $isDraft ? 'passed' : 'pending',
                            'handle_time' => $isDraft ? date('Y-m-d H:i:s') : null,
                            'deadline' => $deadline,
                            'allow_return' => !empty($fn['allow_return']) ? 1 : 0,
                            'allow_countersign' => !empty($fn['allow_countersign']) ? 1 : 0,
                            'allow_withdraw' => !empty($fn['allow_withdraw']) ? 1 : 0,
                        ];
                    }
                    $order++;
                }
            }
        }

        // 回退到默认流程
        if (empty($nodes)) {
            $nodes = [
                [
                    'node_name' => '起草',
                    'node_type' => 'draft',
                    'node_order' => 1,
                    'handler_id' => $drafterId,
                    'handler_name' => $drafterName,
                    'handler_role' => '起草人',
                    'status' => 'passed',
                    'handle_time' => date('Y-m-d H:i:s'),
                    'allow_return' => 0,
                    'allow_countersign' => 0,
                    'allow_withdraw' => 0,
                ],
                [
                    'node_name' => '部门负责人审核',
                    'node_type' => 'review',
                    'node_order' => 2,
                    'handler_role' => '部门负责人',
                    'allow_return' => 1,
                    'allow_countersign' => 1,
                    'allow_withdraw' => 1,
                ],
                [
                    'node_name' => 'QA审核',
                    'node_type' => 'qa_review',
                    'node_order' => 3,
                    'handler_role' => 'QA',
                    'allow_return' => 1,
                    'allow_countersign' => 0,
                    'allow_withdraw' => 1,
                ],
                [
                    'node_name' => '质量负责人批准',
                    'node_type' => 'approve',
                    'node_order' => 4,
                    'handler_role' => '质量负责人',
                    'allow_return' => 1,
                    'allow_countersign' => 0,
                    'allow_withdraw' => 0,
                ],
                [
                    'node_name' => '培训确认',
                    'node_type' => 'training',
                    'node_order' => 5,
                    'handler_role' => '培训管理员',
                    'allow_return' => 0,
                    'allow_countersign' => 0,
                    'allow_withdraw' => 0,
                ],
                [
                    'node_name' => '生效',
                    'node_type' => 'effect',
                    'node_order' => 6,
                    'handler_role' => '系统',
                    'allow_return' => 0,
                    'allow_countersign' => 0,
                    'allow_withdraw' => 0,
                ],
            ];
        }

        foreach ($nodes as $node) {
            $task = new self();
            $task->draft_id = $draftId;
            $task->doc_code = $docCode;
            $task->node_name = $node['node_name'];
            $task->node_type = $node['node_type'];
            $task->node_order = $node['node_order'];
            $task->handler_id = isset($node['handler_id']) ? $node['handler_id'] : null;
            $task->handler_name = isset($node['handler_name']) ? $node['handler_name'] : null;
            $task->handler_role = isset($node['handler_role']) ? $node['handler_role'] : '';
            $task->status = isset($node['status']) ? $node['status'] : 'pending';
            $task->handle_time = isset($node['handle_time']) ? $node['handle_time'] : null;
            $task->deadline = isset($node['deadline']) ? $node['deadline'] : null;
            $task->allow_return = isset($node['allow_return']) ? $node['allow_return'] : 0;
            $task->allow_countersign = isset($node['allow_countersign']) ? $node['allow_countersign'] : 0;
            $task->allow_withdraw = isset($node['allow_withdraw']) ? $node['allow_withdraw'] : 0;
            $task->save();
        }

        return true;
    }

    /**
     * 获取草稿的审批任务列表
     * @param int $draftId 草稿ID
     * @return array
     */
    public function getTasksByDraft($draftId)
    {
        // LEFT JOIN tms_user 回填历史数据中缺失的 handler_name
        $list = \think\Db::query(
            "SELECT t.*, u.real_name as resolved_handler_name
             FROM els_dms_doc_approval_task t
             LEFT JOIN els_tms_user u ON t.handler_id = u.id
             WHERE t.draft_id = ?
             ORDER BY t.node_order ASC",
            [$draftId]
        );

        $result = [];
        foreach ($list as $row) {
            $row['handler_name'] = $row['handler_name'] ?: ($row['resolved_handler_name'] ?: null);
            $row['node_type_text'] = isset(self::$nodeTypeMap[$row['node_type']]) ? self::$nodeTypeMap[$row['node_type']] : $row['node_type'];
            $row['status_text'] = isset(self::$taskStatusMap[$row['status']]) ? self::$taskStatusMap[$row['status']] : $row['status'];
            unset($row['resolved_handler_name']);
            $result[] = $row;
        }

        return $result;
    }

    /**
     * 获取当前待处理的节点
     * @param int $draftId 草稿ID
     * @return array|null
     */
    public function getCurrentPendingTask($draftId)
    {
        $task = $this->where('draft_id', $draftId)
                     ->where('status', 'pending')
                     ->order('node_order asc')
                     ->find();
        return $task ? $task->toArray() : null;
    }

    /**
     * 检查是否所有节点都已通过
     * @param int $draftId 草稿ID
     * @return bool
     */
    public function isAllPassed($draftId)
    {
        $pendingCount = $this->where('draft_id', $draftId)
                            ->where('status', 'pending')
                            ->count();
        return $pendingCount === 0;
    }

    /**
     * 关联草稿
     */
    public function draft()
    {
        return $this->belongsTo('DocDraftModel', 'draft_id', 'id');
    }
}
