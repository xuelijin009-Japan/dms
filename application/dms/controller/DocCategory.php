<?php
namespace app\dms\controller;

use think\Request;
use app\dms\model\DocCategoryModel;
use app\dms\model\DocNumberingRuleModel;
use app\dms\model\DocLifecycleRuleModel;
use app\dms\model\DocApprovalFlowModel;
use app\dms\model\DocTrainingRuleModel;
use app\dms\model\DocReviewRuleModel;
use app\dms\model\DocArchiveRuleModel;
use app\dms\model\DocPrintRuleModel;
use app\dms\model\DocSecurityLevelModel;
use app\dms\model\DocCategoryAuditModel;
use app\dms\model\DocTemplateModel;

/**
 * 文档分类配置控制器
 * Class DocCategory
 * @package app\dms\controller
 */
class DocCategory extends Base
{
    /**
     * 文档分类配置页
     */
    public function index()
    {
        return $this->fetch('doc_category/index');
    }

    /**
     * 获取分类树数据
     * @param Request $request
     * @return \think\response\Json
     */
    public function getTree(Request $request)
    {
        $keyword = $request->param('keyword', '', 'trim');
        $status = $request->param('status', -1, 'intval');

        $model = new DocCategoryModel();
        $tree = $model->getTreeData($keyword, $status);

        return json([
            'code' => 200,
            'msg' => 'success',
            'data' => $tree
        ]);
    }

    /**
     * 获取分类详情（含所有规则配置）
     * @param Request $request
     * @return \think\response\Json
     */
    public function getDetail(Request $request)
    {
        $id = $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocCategoryModel();
        $detail = $model->getDetail($id);

        if (!$detail) {
            return json(['code' => 404, 'msg' => '分类不存在']);
        }

        return json([
            'code' => 200,
            'msg' => 'success',
            'data' => $detail
        ]);
    }

    /**
     * 新增分类
     * @param Request $request
     * @return \think\response\Json
     */
    public function add(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $data = $request->post();

        // 校验必填字段
        if (empty($data['category_name'])) {
            return json(['code' => 400, 'msg' => '分类名称不能为空']);
        }
        if (empty($data['category_code'])) {
            return json(['code' => 400, 'msg' => '分类编码不能为空']);
        }

        $parentId = isset($data['parent_id']) ? intval($data['parent_id']) : 0;

        // 校验同级名称唯一
        $model = new DocCategoryModel();
        if ($model->checkNameExists($data['category_name'], $parentId)) {
            return json(['code' => 400, 'msg' => '同级分类名称已存在']);
        }

        // 校验同级编码唯一
        if ($model->checkCodeExists($data['category_code'], $parentId)) {
            return json(['code' => 400, 'msg' => '同级分类编码已存在']);
        }

        // 校验层级不超过5级
        if ($parentId > 0) {
            $parent = $model->where('id', $parentId)->find();
            if ($parent && $parent['category_level'] >= 5) {
                return json(['code' => 400, 'msg' => '分类层级不能超过5级']);
            }
            $level = $parent['category_level'] + 1;
            $parentPath = $parent['category_path'];
        } else {
            $level = 1;
            $parentPath = '';
        }

        $category = new DocCategoryModel();
        $category->parent_id = $parentId;
        $category->category_name = $data['category_name'];
        $category->category_code = $data['category_code'];
        $category->category_level = $level;
        $category->sort_order = isset($data['sort_order']) ? intval($data['sort_order']) : 0;
        $category->status = isset($data['status']) ? intval($data['status']) : 1;
        $category->is_leaf = isset($data['is_leaf']) ? intval($data['is_leaf']) : 1;
        $category->allow_create_file = isset($data['allow_create_file']) ? intval($data['allow_create_file']) : 1;
        $category->is_system = 0;
        $category->apply_org = isset($data['apply_org']) ? $data['apply_org'] : '';
        $category->apply_dept = isset($data['apply_dept']) ? $data['apply_dept'] : '';
        $category->category_manager = isset($data['category_manager']) ? $data['category_manager'] : '';
        $category->default_file_admin = isset($data['default_file_admin']) ? $data['default_file_admin'] : '';
        $category->description = isset($data['description']) ? $data['description'] : '';
        $category->create_user_id = $this->getUserId();
        $category->create_username = $this->getRealname();

        if ($category->save()) {
            // 更新路径
            $path = $parentPath ? $parentPath . '/' . $category->id : (string)$category->id;
            $category->where('id', $category->id)->update(['category_path' => $path]);

            // 如果添加了子分类，更新父级的is_leaf为0
            if ($parentId > 0) {
                $model->where('id', $parentId)->update(['is_leaf' => 0]);
            }

            // 记录审计日志
            DocCategoryAuditModel::addLog(
                $category->id, 'create', $category->category_name,
                '', json_encode($category->toArray(), JSON_UNESCAPED_UNICODE),
                '', $this->getUserId(), $this->getRealname()
            );

            return json(['code' => 200, 'msg' => '新增成功', 'data' => ['id' => $category->id]]);
        }

        return json(['code' => 500, 'msg' => '新增失败']);
    }

    /**
     * 编辑分类
     * @param Request $request
     * @return \think\response\Json
     */
    public function edit(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $data = $request->post();
        $id = isset($data['id']) ? intval($data['id']) : 0;

        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocCategoryModel();
        $category = $model->where('id', $id)->where('delete_time', null)->find();
        if (!$category) {
            return json(['code' => 404, 'msg' => '分类不存在']);
        }

        // 记录修改前内容
        $beforeContent = json_encode($category->toArray(), JSON_UNESCAPED_UNICODE);

        // 校验同级名称唯一
        if (!empty($data['category_name'])) {
            if ($model->checkNameExists($data['category_name'], $category['parent_id'], $id)) {
                return json(['code' => 400, 'msg' => '同级分类名称已存在']);
            }
        }

        // 校验同级编码唯一（已有关联文件的分类编码不允许修改）
        if (!empty($data['category_code']) && $data['category_code'] !== $category['category_code']) {
            if ($category['file_count'] > 0) {
                return json(['code' => 400, 'msg' => '已有关联文件的分类编码不允许修改']);
            }
            if ($model->checkCodeExists($data['category_code'], $category['parent_id'], $id)) {
                return json(['code' => 400, 'msg' => '同级分类编码已存在']);
            }
        }

        // 更新字段
        $allowFields = ['category_name', 'category_code', 'sort_order', 'status', 'is_leaf',
            'allow_create_file', 'apply_org', 'apply_dept', 'category_manager',
            'default_file_admin', 'description'];

        $updateData = [];
        foreach ($allowFields as $field) {
            if (isset($data[$field])) {
                $updateData[$field] = $data[$field];
            }
        }
        $updateData['update_user_id'] = $this->getUserId();
        $updateData['update_username'] = $this->getRealname();

        $changeReason = isset($data['change_reason']) ? $data['change_reason'] : '';

        if ($category->save($updateData)) {
            // 记录审计日志
            DocCategoryAuditModel::addLog(
                $id, 'edit', $category->category_name,
                $beforeContent, json_encode(array_merge($category->toArray(), $updateData), JSON_UNESCAPED_UNICODE),
                $changeReason, $this->getUserId(), $this->getRealname()
            );

            return json(['code' => 200, 'msg' => '编辑成功']);
        }

        return json(['code' => 500, 'msg' => '编辑失败']);
    }

    /**
     * 删除分类（软删除）
     * @param Request $request
     * @return \think\response\Json
     */
    public function delete(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id = $request->post('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocCategoryModel();
        $category = $model->where('id', $id)->where('delete_time', null)->find();
        if (!$category) {
            return json(['code' => 404, 'msg' => '分类不存在']);
        }

        // 校验：系统内置分类不允许删除
        if ($category['is_system'] == 1) {
            return json(['code' => 400, 'msg' => '系统内置分类不允许删除']);
        }

        // 校验：有子分类不允许删除
        if ($model->hasChildren($id)) {
            return json(['code' => 400, 'msg' => '该分类下存在子分类，请先删除子分类']);
        }

        // 校验：有关联文件不允许删除
        if ($model->hasFiles($id)) {
            return json(['code' => 400, 'msg' => '该分类下存在关联文件，不允许删除']);
        }

        // 软删除
        $category->where('id', $id)->update(['delete_time' => date('Y-m-d H:i:s')]);

        // 记录审计日志
        DocCategoryAuditModel::addLog(
            $id, 'delete', $category->category_name,
            json_encode($category->toArray(), JSON_UNESCAPED_UNICODE), '',
            '', $this->getUserId(), $this->getRealname()
        );

        return json(['code' => 200, 'msg' => '删除成功']);
    }

    /**
     * 启用/停用分类
     * @param Request $request
     * @return \think\response\Json
     */
    public function toggleStatus(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id = $request->post('id', 0, 'intval');
        $status = $request->post('status', 0, 'intval');

        $model = new DocCategoryModel();
        $category = $model->where('id', $id)->where('delete_time', null)->find();
        if (!$category) {
            return json(['code' => 404, 'msg' => '分类不存在']);
        }

        // 停用父分类时，检查子分类状态
        if ($status == 0 && $category['is_leaf'] == 0) {
            // 父级停用后，子级分类不可单独启用（此处仅做标记，不级联停用）
        }

        // 启用子分类时，检查父级是否已停用
        if ($status == 1 && $category['parent_id'] > 0) {
            $parent = $model->where('id', $category['parent_id'])->find();
            if ($parent && $parent['status'] == 0) {
                return json(['code' => 400, 'msg' => '父级分类已停用，子级分类不可单独启用']);
            }
        }

        $operateType = $status == 1 ? 'enable' : 'disable';
        $category->where('id', $id)->update(['status' => $status]);

        // 记录审计日志
        DocCategoryAuditModel::addLog(
            $id, $operateType, $category->category_name,
            '', '', '', $this->getUserId(), $this->getRealname()
        );

        return json(['code' => 200, 'msg' => $status == 1 ? '启用成功' : '停用成功']);
    }

    /**
     * 移动分类
     * @param Request $request
     * @return \think\response\Json
     */
    public function moveCategory(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id = $request->post('id', 0, 'intval');
        $targetParentId = $request->post('target_parent_id', 0, 'intval');

        $model = new DocCategoryModel();
        $category = $model->where('id', $id)->where('delete_time', null)->find();
        if (!$category) {
            return json(['code' => 404, 'msg' => '分类不存在']);
        }

        if ($category['parent_id'] == $targetParentId) {
            return json(['code' => 400, 'msg' => '目标位置与当前位置相同']);
        }

        // 校验层级不超过5级
        if ($targetParentId > 0) {
            $targetParent = $model->where('id', $targetParentId)->find();
            if (!$targetParent) {
                return json(['code' => 400, 'msg' => '目标分类不存在']);
            }
            $maxChildLevel = $this->getMaxChildLevel($model, $id);
            if ($targetParent['category_level'] + ($maxChildLevel - $category['category_level']) + 1 > 5) {
                return json(['code' => 400, 'msg' => '移动后分类层级将超过5级']);
            }
        }

        $beforeContent = json_encode(['parent_id' => $category['parent_id']], JSON_UNESCAPED_UNICODE);

        // 更新父级
        $newLevel = $targetParentId > 0 ? ($model->where('id', $targetParentId)->value('category_level') + 1) : 1;
        $category->where('id', $id)->update([
            'parent_id' => $targetParentId,
            'category_level' => $newLevel
        ]);

        // 重新计算路径
        $this->recalculatePaths($model, $id);

        // 记录审计日志
        DocCategoryAuditModel::addLog(
            $id, 'move', $category->category_name,
            $beforeContent, json_encode(['parent_id' => $targetParentId], JSON_UNESCAPED_UNICODE),
            '', $this->getUserId(), $this->getRealname()
        );

        return json(['code' => 200, 'msg' => '移动成功']);
    }

    /**
     * 更新排序
     * @param Request $request
     * @return \think\response\Json
     */
    public function updateSort(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $sortData = $request->post('sort_data', []);
        if (empty($sortData)) {
            return json(['code' => 400, 'msg' => '排序数据为空']);
        }

        $model = new DocCategoryModel();
        foreach ($sortData as $item) {
            if (isset($item['id']) && isset($item['sort_order'])) {
                $model->where('id', intval($item['id']))->update(['sort_order' => intval($item['sort_order'])]);
            }
        }

        // 记录审计日志
        DocCategoryAuditModel::addLog(
            0, 'sort', '批量排序',
            '', json_encode($sortData, JSON_UNESCAPED_UNICODE),
            '', $this->getUserId(), $this->getRealname()
        );

        return json(['code' => 200, 'msg' => '排序更新成功']);
    }

    /**
     * 保存编号规则
     * @param Request $request
     * @return \think\response\Json
     */
    public function saveNumberingRule(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $data = $request->post();
        $categoryId = isset($data['category_id']) ? intval($data['category_id']) : 0;

        if ($categoryId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocNumberingRuleModel();
        $rule = $model->where('category_id', $categoryId)->find();

        $beforeContent = $rule ? json_encode($rule->toArray(), JSON_UNESCAPED_UNICODE) : '';

        $fields = ['is_auto_numbering', 'rule_name', 'number_prefix', 'number_composition',
            'serial_digits', 'serial_reset_mode', 'version_rule', 'number_example',
            'allow_manual_adjust', 'unique_check', 'void_no_reuse'];

        if ($rule) {
            $updateData = [];
            foreach ($fields as $field) {
                if (isset($data[$field])) {
                    $updateData[$field] = $data[$field];
                }
            }
            $rule->save($updateData);
        } else {
            $newRule = new DocNumberingRuleModel();
            $newRule->category_id = $categoryId;
            foreach ($fields as $field) {
                if (isset($data[$field])) {
                    $newRule->$field = $data[$field];
                }
            }
            $newRule->save();
        }

        DocCategoryAuditModel::addLog(
            $categoryId, 'numbering', '编号规则',
            $beforeContent, json_encode($data, JSON_UNESCAPED_UNICODE),
            isset($data['change_reason']) ? $data['change_reason'] : '',
            $this->getUserId(), $this->getRealname()
        );

        return json(['code' => 200, 'msg' => '编号规则保存成功']);
    }

    /**
     * 保存生命周期规则
     * @param Request $request
     * @return \think\response\Json
     */
    public function saveLifecycleRule(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $data = $request->post();
        $categoryId = isset($data['category_id']) ? intval($data['category_id']) : 0;

        if ($categoryId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocLifecycleRuleModel();
        $rule = $model->where('category_id', $categoryId)->find();

        $beforeContent = $rule ? json_encode($rule->toArray(), JSON_UNESCAPED_UNICODE) : '';

        $fields = ['allow_draft', 'allow_revision', 'allow_void', 'allow_archive',
            'support_draft_status', 'support_withdraw', 'support_return',
            'support_countersign_add', 'support_countersign_multi',
            'training_before_effect', 'specify_effect_date',
            'auto_void_old_version', 'need_qa_confirm'];

        if ($rule) {
            $updateData = [];
            foreach ($fields as $field) {
                if (isset($data[$field])) {
                    $updateData[$field] = $data[$field];
                }
            }
            $rule->save($updateData);
        } else {
            $newRule = new DocLifecycleRuleModel();
            $newRule->category_id = $categoryId;
            foreach ($fields as $field) {
                if (isset($data[$field])) {
                    $newRule->$field = $data[$field];
                }
            }
            $newRule->save();
        }

        DocCategoryAuditModel::addLog(
            $categoryId, 'lifecycle', '生命周期规则',
            $beforeContent, json_encode($data, JSON_UNESCAPED_UNICODE),
            isset($data['change_reason']) ? $data['change_reason'] : '',
            $this->getUserId(), $this->getRealname()
        );

        return json(['code' => 200, 'msg' => '生命周期规则保存成功']);
    }

    /**
     * 保存审批流程配置
     * @param Request $request
     * @return \think\response\Json
     */
    public function saveApprovalFlow(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $data = $request->post();
        $categoryId = isset($data['category_id']) ? intval($data['category_id']) : 0;

        if ($categoryId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocApprovalFlowModel();
        $rule = $model->where('category_id', $categoryId)->find();

        $beforeContent = $rule ? json_encode($rule->toArray(), JSON_UNESCAPED_UNICODE) : '';

        $fields = ['default_draft_role', 'default_review_flow', 'default_approve_role',
            'need_qa_review', 'need_quality_head_approve', 'need_multi_dept_sign',
            'allow_temp_countersign', 'approval_deadline', 'overdue_escalation',
            'post_approval_action',
            // 引用 QRS 已发布流程及其带入的节点人员
            'workflow_id', 'workflow_version_id', 'node_assignees',
            // 5步骤可视化审批流字段
            'drafter_user_ids', 'editor_user_ids',
            'qadc_user_ids', 'qadc_enabled', 'qadc_timeout',
            'dept_head_user_ids', 'dept_head_enabled', 'dept_head_timeout',
            'quality_head_user_id', 'quality_head_timeout'];

        // node_assignees 允许传数组，统一序列化为 JSON 存储
        if (isset($data['node_assignees']) && is_array($data['node_assignees'])) {
            $data['node_assignees'] = json_encode($data['node_assignees'], JSON_UNESCAPED_UNICODE);
        }

        if ($rule) {
            $updateData = [];
            foreach ($fields as $field) {
                if (isset($data[$field])) {
                    $updateData[$field] = $data[$field];
                }
            }
            $rule->save($updateData);
        } else {
            $newRule = new DocApprovalFlowModel();
            $newRule->category_id = $categoryId;
            foreach ($fields as $field) {
                if (isset($data[$field])) {
                    $newRule->$field = $data[$field];
                }
            }
            $newRule->save();
        }

        DocCategoryAuditModel::addLog(
            $categoryId, 'approval', '审批流程',
            $beforeContent, json_encode($data, JSON_UNESCAPED_UNICODE),
            isset($data['change_reason']) ? $data['change_reason'] : '',
            $this->getUserId(), $this->getRealname()
        );

        return json(['code' => 200, 'msg' => '审批流程保存成功']);
    }

    /**
     * 获取用户列表（含部门名称），用于审批流人员选择
     * @param Request $request
     * @return \think\response\Json
     */
    public function getUserList(Request $request)
    {
        $keyword = $request->param('keyword', '', 'trim');

        $query = \think\Db::name('tms_user')
            ->alias('u')
            ->join('els_department d', 'u.department_id = d.id', 'LEFT')
            ->where('u.status', 1)
            ->where('u.is_deleted', 0)
            ->field('u.id, u.real_name, u.username, u.department_id, d.department_name');

        if ($keyword) {
            $query->where('u.real_name|u.username|d.department_name', 'like', '%' . $keyword . '%');
        }

        $list = $query->order('d.department_name ASC, u.id ASC')->select();

        return json(['code' => 200, 'data' => $list, 'msg' => '获取成功']);
    }

    /**
     * 获取 QRS 已发布流程列表（含各审批节点已配置的处理人/角色）
     * 供「审批流程」页选择流程后自动带入人员
     * @param Request $request
     * @return \think\response\Json
     */
    public function getPublishedWorkflowList(Request $request)
    {
        try {
            $model = new \app\qrs\model\WorkflowDefinitionModel();
            $list  = $model->getPublishedFlowOptions();

            return json(['code' => 200, 'msg' => '获取成功', 'data' => $list]);
        } catch (\Exception $e) {
            return json(['code' => 500, 'msg' => '获取已发布流程失败: ' . $e->getMessage()]);
        }
    }

    /**
     * 保存培训规则
     * @param Request $request
     * @return \think\response\Json
     */
    public function saveTrainingRule(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $data = $request->post();
        $categoryId = isset($data['category_id']) ? intval($data['category_id']) : 0;

        if ($categoryId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocTrainingRuleModel();
        $rule = $model->where('category_id', $categoryId)->find();

        $beforeContent = $rule ? json_encode($rule->toArray(), JSON_UNESCAPED_UNICODE) : '';

        $fields = ['need_training', 'training_trigger', 'training_affects_effect',
            'default_training_target', 'training_method', 'need_exam',
            'pass_score', 'retry_count', 'revision_need_retrain',
            'training_deadline', 'training_overdue_remind'];

        if ($rule) {
            $updateData = [];
            foreach ($fields as $field) {
                if (isset($data[$field])) {
                    $updateData[$field] = $data[$field];
                }
            }
            $rule->save($updateData);
        } else {
            $newRule = new DocTrainingRuleModel();
            $newRule->category_id = $categoryId;
            foreach ($fields as $field) {
                if (isset($data[$field])) {
                    $newRule->$field = $data[$field];
                }
            }
            $newRule->save();
        }

        DocCategoryAuditModel::addLog(
            $categoryId, 'training', '培训规则',
            $beforeContent, json_encode($data, JSON_UNESCAPED_UNICODE),
            isset($data['change_reason']) ? $data['change_reason'] : '',
            $this->getUserId(), $this->getRealname()
        );

        return json(['code' => 200, 'msg' => '培训规则保存成功']);
    }

    /**
     * 保存复核规则
     * @param Request $request
     * @return \think\response\Json
     */
    public function saveReviewRule(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $data = $request->post();
        $categoryId = isset($data['category_id']) ? intval($data['category_id']) : 0;

        if ($categoryId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocReviewRuleModel();
        $rule = $model->where('category_id', $categoryId)->find();

        $beforeContent = $rule ? json_encode($rule->toArray(), JSON_UNESCAPED_UNICODE) : '';

        $fields = ['need_periodic_review', 'review_cycle', 'advance_remind_days',
            'default_reviewer', 'default_reviewer_id',
            'review_approval_flow', 'review_workflow_id', 'review_conclusion',
            'overdue_escalation', 'overdue_escalation_id',
            'review_record_archive'];

        if ($rule) {
            $updateData = [];
            foreach ($fields as $field) {
                if (isset($data[$field])) {
                    $updateData[$field] = $data[$field];
                }
            }
            $rule->save($updateData);
        } else {
            $newRule = new DocReviewRuleModel();
            $newRule->category_id = $categoryId;
            foreach ($fields as $field) {
                if (isset($data[$field])) {
                    $newRule->$field = $data[$field];
                }
            }
            $newRule->save();
        }

        DocCategoryAuditModel::addLog(
            $categoryId, 'review', '复核规则',
            $beforeContent, json_encode($data, JSON_UNESCAPED_UNICODE),
            isset($data['change_reason']) ? $data['change_reason'] : '',
            $this->getUserId(), $this->getRealname()
        );

        return json(['code' => 200, 'msg' => '复核规则保存成功']);
    }

    /**
     * 保存归档规则
     * @param Request $request
     * @return \think\response\Json
     */
    public function saveArchiveRule(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $data = $request->post();
        $categoryId = isset($data['category_id']) ? intval($data['category_id']) : 0;

        if ($categoryId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocArchiveRuleModel();
        $rule = $model->where('category_id', $categoryId)->find();

        $beforeContent = $rule ? json_encode($rule->toArray(), JSON_UNESCAPED_UNICODE) : '';

        $fields = ['auto_archive', 'archive_trigger', 'retention_period',
            'retention_calc_method', 'expiry_remind', 'expiry_action',
            'archive_watermark', 'allow_history_download'];

        if ($rule) {
            $updateData = [];
            foreach ($fields as $field) {
                if (isset($data[$field])) {
                    $updateData[$field] = $data[$field];
                }
            }
            $rule->save($updateData);
        } else {
            $newRule = new DocArchiveRuleModel();
            $newRule->category_id = $categoryId;
            foreach ($fields as $field) {
                if (isset($data[$field])) {
                    $newRule->$field = $data[$field];
                }
            }
            $newRule->save();
        }

        DocCategoryAuditModel::addLog(
            $categoryId, 'archive', '归档规则',
            $beforeContent, json_encode($data, JSON_UNESCAPED_UNICODE),
            isset($data['change_reason']) ? $data['change_reason'] : '',
            $this->getUserId(), $this->getRealname()
        );

        return json(['code' => 200, 'msg' => '归档规则保存成功']);
    }

    /**
     * 保存打印规则
     * @param Request $request
     * @return \think\response\Json
     */
    public function savePrintRule(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $data = $request->post();
        $categoryId = isset($data['category_id']) ? intval($data['category_id']) : 0;

        if ($categoryId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocPrintRuleModel();
        $rule = $model->where('category_id', $categoryId)->find();

        $beforeContent = $rule ? json_encode($rule->toArray(), JSON_UNESCAPED_UNICODE) : '';

        $fields = ['allow_print', 'need_print_approval', 'default_watermark',
            'generate_controlled_copy', 'limit_print_count', 'max_print_count',
            'record_printer', 'record_print_time', 'require_recovery',
            'require_destroy_record'];

        if ($rule) {
            $updateData = [];
            foreach ($fields as $field) {
                if (isset($data[$field])) {
                    $updateData[$field] = $data[$field];
                }
            }
            $rule->save($updateData);
        } else {
            $newRule = new DocPrintRuleModel();
            $newRule->category_id = $categoryId;
            foreach ($fields as $field) {
                if (isset($data[$field])) {
                    $newRule->$field = $data[$field];
                }
            }
            $newRule->save();
        }

        DocCategoryAuditModel::addLog(
            $categoryId, 'print', '打印规则',
            $beforeContent, json_encode($data, JSON_UNESCAPED_UNICODE),
            isset($data['change_reason']) ? $data['change_reason'] : '',
            $this->getUserId(), $this->getRealname()
        );

        return json(['code' => 200, 'msg' => '打印规则保存成功']);
    }

    /**
     * 保存密级规则
     * @param Request $request
     * @return \think\response\Json
     */
    public function saveSecurityLevel(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $data = $request->post();
        $categoryId = isset($data['category_id']) ? intval($data['category_id']) : 0;

        if ($categoryId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocSecurityLevelModel();
        $rule = $model->where('category_id', $categoryId)->find();

        $beforeContent = $rule ? json_encode($rule->toArray(), JSON_UNESCAPED_UNICODE) : '';

        if ($rule) {
            $rule->save(['security_level' => $data['security_level']]);
        } else {
            $newRule = new DocSecurityLevelModel();
            $newRule->category_id = $categoryId;
            $newRule->security_level = $data['security_level'];
            $newRule->save();
        }

        DocCategoryAuditModel::addLog(
            $categoryId, 'security', '密级规则',
            $beforeContent, json_encode($data, JSON_UNESCAPED_UNICODE),
            '', $this->getUserId(), $this->getRealname()
        );

        return json(['code' => 200, 'msg' => '密级规则保存成功']);
    }

    /**
     * 获取审计追踪记录
     * @param Request $request
     * @return \think\response\Json
     */
    public function getAuditLogs(Request $request)
    {
        $categoryId = $request->param('category_id', 0, 'intval');
        $page = $request->param('page', 1, 'intval');
        $limit = $request->param('limit', 20, 'intval');

        $query = DocCategoryAuditModel::order('operate_time', 'desc');

        if ($categoryId > 0) {
            $query->where('category_id', $categoryId);
        }

        $list = $query->paginate($limit, false, ['page' => $page]);

        return json([
            'code' => 200,
            'msg' => 'success',
            'data' => [
                'list' => $list->items(),
                'total' => $list->total()
            ]
        ]);
    }

    /**
     * 批量操作
     * @param Request $request
     * @return \think\response\Json
     */
    public function batchAction(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $ids = $request->post('ids', '');
        $action = $request->post('action', '');
        $value = $request->post('value', '');

        if (empty($ids)) {
            return json(['code' => 400, 'msg' => '请选择要操作的分类']);
        }

        $idArr = explode(',', $ids);
        $model = new DocCategoryModel();

        switch ($action) {
            case 'enable':
                foreach ($idArr as $id) {
                    $model->where('id', intval($id))->where('delete_time', null)->update(['status' => 1]);
                    DocCategoryAuditModel::addLog(intval($id), 'enable', '批量启用', '', '', '', $this->getUserId(), $this->getRealname());
                }
                break;
            case 'disable':
                foreach ($idArr as $id) {
                    $model->where('id', intval($id))->where('delete_time', null)->update(['status' => 0]);
                    DocCategoryAuditModel::addLog(intval($id), 'disable', '批量停用', '', '', '', $this->getUserId(), $this->getRealname());
                }
                break;
            case 'set_manager':
                foreach ($idArr as $id) {
                    $model->where('id', intval($id))->where('delete_time', null)->update(['category_manager' => $value]);
                    DocCategoryAuditModel::addLog(intval($id), 'edit', '批量设置负责人', '', json_encode(['category_manager' => $value], JSON_UNESCAPED_UNICODE), '', $this->getUserId(), $this->getRealname());
                }
                break;
            default:
                return json(['code' => 400, 'msg' => '不支持的操作类型']);
        }

        return json(['code' => 200, 'msg' => '操作成功']);
    }

    /**
     * 获取子分类最大层级
     * @param DocCategoryModel $model
     * @param int $id
     * @return int
     */
    private function getMaxChildLevel($model, $id)
    {
        $maxLevel = $model->where('id', $id)->value('category_level');
        $children = $model->where('parent_id', $id)->where('delete_time', null)->select();
        foreach ($children as $child) {
            $childMax = $this->getMaxChildLevel($model, $child['id']);
            if ($childMax > $maxLevel) {
                $maxLevel = $childMax;
            }
        }
        return $maxLevel;
    }

    /**
     * 递归重新计算分类路径
     * @param DocCategoryModel $model
     * @param int $id
     */
    private function recalculatePaths($model, $id)
    {
        $category = $model->where('id', $id)->find();
        if (!$category) return;

        if ($category['parent_id'] > 0) {
            $parent = $model->where('id', $category['parent_id'])->find();
            $path = $parent ? $parent['category_path'] . '/' . $id : (string)$id;
            $level = $parent ? $parent['category_level'] + 1 : 1;
        } else {
            $path = (string)$id;
            $level = 1;
        }

        $model->where('id', $id)->update(['category_path' => $path, 'category_level' => $level]);

        // 递归更新子分类
        $children = $model->where('parent_id', $id)->where('delete_time', null)->select();
        foreach ($children as $child) {
            $this->recalculatePaths($model, $child['id']);
        }
    }

    // ========== 文档模板管理 ==========

    /**
     * 获取分类下的模板列表
     * @param Request $request
     * @return \think\response\Json
     */
    public function getTemplateList(Request $request)
    {
        $categoryId = $request->param('category_id', 0, 'intval');
        if ($categoryId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocTemplateModel();
        $list = $model->getListByCategory($categoryId);

        // 格式化文件大小
        $result = [];
        foreach ($list as $item) {
            $row = $item->toArray();
            $row['file_size_text'] = DocTemplateModel::formatFileSize($row['file_size']);
            $row['file_icon'] = DocTemplateModel::getFileIconType($row['file_extension']);
            $result[] = $row;
        }

        return json([
            'code' => 200,
            'msg' => 'success',
            'data' => $result
        ]);
    }

    /**
     * 上传文档模板
     * @param Request $request
     * @return \think\response\Json
     */
    public function uploadTemplate(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $categoryId = $request->post('category_id', 0, 'intval');
        if ($categoryId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        // 校验分类是否存在
        $categoryModel = new DocCategoryModel();
        $category = $categoryModel->where('id', $categoryId)->where('delete_time', null)->find();
        if (!$category) {
            return json(['code' => 404, 'msg' => '分类不存在']);
        }

        // 获取上传文件
        $file = $request->file('template_file');
        if (!$file) {
            return json(['code' => 400, 'msg' => '请选择要上传的模板文件']);
        }

        // 允许的文件类型
        $allowedExt = ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'pdf', 'txt', 'dotx', 'xltx', 'potx'];
        // [修复] Windows+phpStudy 下 $file->getExtension() 可能返回空串，改用原始文件名解析
        $originalName = $file->getInfo('name');
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedExt)) {
            return json(['code' => 400, 'msg' => '不支持的文件格式，仅支持: ' . implode('/', $allowedExt)]);
        }

        // [修复] getSize() 必须在 move() 之前调用，否则返回 0
        $fileSize = $file->getSize();

        // 限制文件大小 50MB
        if ($fileSize > 50 * 1024 * 1024) {
            return json(['code' => 400, 'msg' => '文件大小不能超过50MB']);
        }

        // 模板名称（可选，默认使用文件名）
        $templateName = $request->post('template_name', '', 'trim');
        if (empty($templateName)) {
            $templateName = pathinfo($originalName, PATHINFO_FILENAME);
        }

        $description = $request->post('description', '', 'trim');

        // 创建上传目录
        $uploadDir = ROOT_PATH . 'public' . DS . 'uploads' . DS . 'dms' . DS . 'templates' . DS . $categoryId;
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        // 移动文件
        $saveName = date('YmdHis') . '_' . mt_rand(1000, 9999) . '.' . $ext;
        $info = $file->move($uploadDir, $saveName);

        if ($info) {
            $relativePath = 'uploads/dms/templates/' . $categoryId . '/' . $saveName;

            $template = new DocTemplateModel();
            $template->category_id = $categoryId;
            $template->template_name = $templateName;
            $template->template_file = $relativePath;
            $template->original_filename = $originalName;
            $template->file_extension = $ext;
            $template->file_size = $fileSize;
            $template->description = $description;
            $template->upload_user_id = $this->getUserId();
            $template->upload_username = $this->getRealname();
            $template->save();

            // 记录审计日志
            DocCategoryAuditModel::addLog(
                $categoryId, 'template_upload', '上传模板: ' . $templateName,
                '', json_encode(['file' => $originalName, 'size' => $fileSize], JSON_UNESCAPED_UNICODE),
                '', $this->getUserId(), $this->getRealname()
            );

            return json([
                'code' => 200,
                'msg' => '模板上传成功',
                'data' => [
                    'id' => $template->id,
                    'template_name' => $templateName,
                    'file_extension' => $ext,
                    'file_size_text' => DocTemplateModel::formatFileSize($fileSize)
                ]
            ]);
        }

        return json(['code' => 500, 'msg' => '文件上传失败: ' . $file->getError()]);
    }

    /**
     * 删除文档模板（软删除）
     * @param Request $request
     * @return \think\response\Json
     */
    public function deleteTemplate(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id = $request->post('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocTemplateModel();
        $template = $model->where('id', $id)->where('delete_time', null)->find();
        if (!$template) {
            return json(['code' => 404, 'msg' => '模板不存在']);
        }

        // 软删除
        $template->where('id', $id)->update(['delete_time' => date('Y-m-d H:i:s')]);

        // 记录审计日志
        DocCategoryAuditModel::addLog(
            $template['category_id'], 'template_delete', '删除模板: ' . $template['template_name'],
            json_encode($template->toArray(), JSON_UNESCAPED_UNICODE), '',
            '', $this->getUserId(), $this->getRealname()
        );

        return json(['code' => 200, 'msg' => '模板删除成功']);
    }

    /**
     * 下载文档模板
     * @param Request $request
     * @return \think\response\File|\think\response\Json
     */
    public function downloadTemplate(Request $request)
    {
        $id = $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocTemplateModel();
        $template = $model->where('id', $id)->where('delete_time', null)->find();
        if (!$template) {
            return json(['code' => 404, 'msg' => '模板不存在']);
        }

        $filePath = ROOT_PATH . 'public' . DS . str_replace('/', DS, $template['template_file']);
        if (!file_exists($filePath)) {
            return json(['code' => 404, 'msg' => '模板文件不存在']);
        }

        // 更新下载次数
        $model->where('id', $id)->setInc('download_count');

        return download($filePath, $template['original_filename']);
    }

    /**
     * 编辑模板信息
     * @param Request $request
     * @return \think\response\Json
     */
    public function editTemplate(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id = $request->post('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocTemplateModel();
        $template = $model->where('id', $id)->where('delete_time', null)->find();
        if (!$template) {
            return json(['code' => 404, 'msg' => '模板不存在']);
        }

        $beforeContent = json_encode($template->toArray(), JSON_UNESCAPED_UNICODE);

        $updateData = [];
        if ($request->has('template_name')) {
            $updateData['template_name'] = $request->post('template_name', '', 'trim');
        }
        if ($request->has('description')) {
            $updateData['description'] = $request->post('description', '', 'trim');
        }
        if ($request->has('sort_order')) {
            $updateData['sort_order'] = $request->post('sort_order', 0, 'intval');
        }
        if ($request->has('status')) {
            $updateData['status'] = $request->post('status', 1, 'intval');
        }

        if (!empty($updateData)) {
            $template->save($updateData);

            // 记录审计日志
            DocCategoryAuditModel::addLog(
                $template['category_id'], 'template_edit', '编辑模板: ' . $template['template_name'],
                $beforeContent, json_encode($updateData, JSON_UNESCAPED_UNICODE),
                '', $this->getUserId(), $this->getRealname()
            );
        }

        return json(['code' => 200, 'msg' => '模板信息更新成功']);
    }
}
