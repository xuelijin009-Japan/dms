<?php
namespace app\dms\controller;

use think\Request;
use think\Db;
use think\facade\Log;
use app\dms\model\DocDraftModel;
use app\dms\model\DocDraftContentModel;
use app\dms\model\DocDraftAttachmentModel;
use app\dms\model\DocDraftRelatedModel;
use app\dms\model\DocDraftAuditModel;
use app\dms\model\DocDraftVersionModel;
use app\dms\model\DocApprovalTaskModel;
use app\dms\model\DocCategoryModel;
use app\dms\model\DocNumberingRuleModel;
use app\dms\model\DocApprovalFlowModel;
use app\dms\model\DocTrainingRuleModel;
use app\dms\model\DocReviewRuleModel;
use app\dms\model\DocArchiveRuleModel;
use app\dms\model\DocPrintRuleModel;
use app\dms\model\DocSecurityLevelModel;
use app\dms\model\DocTemplateModel;

/**
 * 文档起草控制器
 * Class DocDraft
 * @package app\dms\controller
 */
class DocDraft extends Base
{
    /**
     * 获取当前用户的所有可能 handler_id（兼容 els_tms_user 和 els_user 两套ID）
     * 系统登录使用 els_tms_user，但审批任务 handler_id 可能来自 els_user
     * @return array 包含所有可能的用户ID
     */
    private function getHandlerIds()
    {
        $currentUserId = $this->getUserId();
        $handlerIds = [$currentUserId];

        // 通过 username 交叉查找：els_tms_user → els_user
        $tmsUser = Db::name('tms_user')->where('id', $currentUserId)->field('username')->find();
        if ($tmsUser) {
            $elsUser = Db::name('user')->where('username', $tmsUser['username'])->field('id')->find();
            if ($elsUser && !in_array($elsUser['id'], $handlerIds)) {
                $handlerIds[] = $elsUser['id'];
            }
        }
        // 反向查找：els_user → els_tms_user
        $elsUserReverse = Db::name('user')->where('id', $currentUserId)->field('username')->find();
        if ($elsUserReverse) {
            $tmsUserReverse = Db::name('tms_user')->where('username', $elsUserReverse['username'])->field('id')->find();
            if ($tmsUserReverse && !in_array($tmsUserReverse['id'], $handlerIds)) {
                $handlerIds[] = $tmsUserReverse['id'];
            }
        }

        return $handlerIds;
    }

    /**
     * 草稿箱列表页面
     */
    public function index()
    {
        return $this->fetch('doc_draft/index');
    }

    /**
     * 文件起草页面（新增/编辑）
     */
    public function draft()
    {
        return $this->fetch('doc_draft/draft');
    }

    /**
     * 获取草稿列表（分页+筛选）
     * @param Request $request
     * @return \think\response\Json
     */
    public function getList(Request $request)
    {
        $page = $request->param('page', 1, 'intval');
        $limit = $request->param('limit', 15, 'intval');

        $params = [
            'doc_name' => $request->param('doc_name', '', 'trim'),
            'doc_code' => $request->param('doc_code', '', 'trim'),
            'category_id' => $request->param('category_id', 0, 'intval'),
            'doc_type' => $request->param('doc_type', '', 'trim'),
            'drafter_name' => $request->param('drafter_name', '', 'trim'),
            'drafter_dept_name' => $request->param('drafter_dept_name', '', 'trim'),
            'status' => $request->param('status', '', 'trim'),
            'security_level' => $request->param('security_level', '', 'trim'),
            'need_training' => $request->param('need_training', '', 'trim'),
            'create_time_start' => $request->param('create_time_start', '', 'trim'),
            'create_time_end' => $request->param('create_time_end', '', 'trim'),
            'update_time_start' => $request->param('update_time_start', '', 'trim'),
            'update_time_end' => $request->param('update_time_end', '', 'trim'),
        ];

        $model = new DocDraftModel();
        $result = $model->getList($params, $page, $limit);

        return json([
            'code' => 200,
            'msg' => 'success',
            'data' => $result
        ]);
    }

    /**
     * 获取当前登录用户信息（供前端 Collabora WOPI URL 透传身份使用）
     *
     * 为什么要单独一个接口：Collabora 的 WOPI 请求由容器服务端发起、不带 Cookie，
     * 后端 CheckFileInfo 读不到 Session，必须由前端把身份带到 WOPI URL 上。
     * 前端在页面初始化时就调用本接口，避免与 getDetail 抢时序。
     *
     * @return \think\response\Json
     */
    public function getCurrentUser()
    {
        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'user_id'   => $this->getUserId(),
                'username'  => $this->getUsername(),
                'real_name' => $this->getRealname(),
            ],
        ]);
    }

    /**
     * 获取草稿详情
     * @param Request $request
     * @return \think\response\Json
     */
    public function getDetail(Request $request)
    {
        $id = $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocDraftModel();
        $detail = $model->getDetail($id);

        if (!$detail) {
            return json(['code' => 404, 'msg' => '草稿不存在']);
        }

        // 附加当前登录用户信息，供前端判断审批权限
        $detail['current_user_id'] = $this->getUserId();
        $detail['current_username'] = $this->getRealname();

        // 计算当前用户是否有待处理的审批任务
        // 兼容 els_tms_user 和 els_user 两套用户ID体系
        $handlerIds = $this->getHandlerIds();
        $myPendingTask = (new DocApprovalTaskModel())
            ->where('draft_id', $id)
            ->whereIn('handler_id', $handlerIds)
            ->where('status', 'pending')
            ->find();
        $detail['can_approve'] = $myPendingTask ? true : false;
        $detail['my_pending_task'] = $myPendingTask ? $myPendingTask->toArray() : null;

        return json([
            'code' => 200,
            'msg' => 'success',
            'data' => $detail
        ]);
    }

    /**
     * 保存草稿（新增/更新）
     * @param Request $request
     * @return \think\response\Json
     */
    public function save(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $data = $request->post();
        $id = isset($data['id']) ? intval($data['id']) : 0;

        $model = new DocDraftModel();

        if ($id > 0) {
            // 更新草稿
            $draft = $model->where('id', $id)->where('delete_time', null)->find();
            if (!$draft) {
                return json(['code' => 404, 'msg' => '草稿不存在']);
            }

            // 校验状态
            if (!in_array($draft['status'], ['draft', 'saved', 'withdrawn', 'rejected'])) {
                return json(['code' => 400, 'msg' => '当前状态不允许编辑']);
            }

            // 记录修改前内容
            $beforeContent = json_encode($draft->toArray(), JSON_UNESCAPED_UNICODE);

            // 更新字段
            // 注意：文档编号 doc_code 必须在此白名单内，否则从「上传文件起草」等途径创建、
            // 初始编号为空的草稿，在起草页点击「自动编号」或手动填写后，保存时会被静默丢弃，
            // 导致提交审核时一直提示「文件编号不能为空」。
            $allowFields = ['doc_name', 'doc_code', 'doc_version', 'category_id', 'category_name', 'doc_type',
                'security_level', 'owner_dept_id', 'owner_dept_name', 'apply_dept', 'apply_position',
                'apply_product', 'apply_area', 'apply_equipment', 'doc_owner', 'default_file_admin',
                'doc_source', 'doc_purpose', 'apply_scope', 'keywords', 'doc_summary',
                'expected_effect_date', 'need_training', 'need_periodic_review', 'review_cycle',
                'retention_period', 'allow_print', 'allow_download', 'remark', 'template_id',
                'template_name', 'electronic_dept', 'paper_dept_list'];

            $updateData = [];
            foreach ($allowFields as $field) {
                if (isset($data[$field])) {
                    $updateData[$field] = $data[$field];
                }
            }
            // 日期字段：空字符串转为null，避免MySQL严格模式报错
            if (isset($updateData['expected_effect_date']) && $updateData['expected_effect_date'] === '') {
                $updateData['expected_effect_date'] = null;
            }
            // paper_dept_list: 数组转JSON字符串
            if (isset($updateData['paper_dept_list']) && is_array($updateData['paper_dept_list'])) {
                $updateData['paper_dept_list'] = json_encode($updateData['paper_dept_list'], JSON_UNESCAPED_UNICODE);
            }
            // 兜底：本次保存后编号仍为空且已选分类时，按分类编号规则自动生成，
            // 避免草稿长期无编号、卡在「提交审核」校验上
            $finalCode = array_key_exists('doc_code', $updateData) ? $updateData['doc_code'] : $draft['doc_code'];
            $finalCategoryId = array_key_exists('category_id', $updateData) ? $updateData['category_id'] : $draft['category_id'];
            if (trim((string) $finalCode) === '' && !empty($finalCategoryId)) {
                $updateData['doc_code'] = $model->generateDocCode($finalCategoryId);
            }
            $updateData['last_save_time'] = date('Y-m-d H:i:s');

            if ($draft->save($updateData)) {
                // 保存正文内容（仅当显式传入非空正文时才保存，防止空字符串覆盖 Collabora/WOPI 已保存的内容）
                if (isset($data['content_body']) && $data['content_body'] !== '') {
                    $contentModel = new DocDraftContentModel();
                    $contentModel->saveContent($id, $data['content_body'], isset($data['content_type']) ? $data['content_type'] : 'html');
                }

                // 记录审计日志
                DocDraftAuditModel::addLog(
                    $id, 'save_draft', '保存草稿: ' . $draft['doc_name'],
                    $beforeContent, json_encode(array_merge($draft->toArray(), $updateData), JSON_UNESCAPED_UNICODE),
                    '', $this->getUserId(), $this->getRealname(),
                    $draft['doc_code'], $draft['doc_version']
                );

                return json(['code' => 200, 'msg' => '保存成功', 'data' => ['id' => $id]]);
            }

            return json(['code' => 500, 'msg' => '保存失败']);
        } else {
            // 新增草稿
            if (empty($data['doc_name'])) {
                return json(['code' => 400, 'msg' => '文件名称不能为空']);
            }

            $draft = new DocDraftModel();
            $draft->doc_name = $data['doc_name'];
            $draft->doc_code = isset($data['doc_code']) ? $data['doc_code'] : '';
            $draft->doc_version = isset($data['doc_version']) ? $data['doc_version'] : 'V1.0';
            $draft->category_id = isset($data['category_id']) ? intval($data['category_id']) : null;
            $draft->category_name = isset($data['category_name']) ? $data['category_name'] : '';
            $draft->doc_type = isset($data['doc_type']) ? $data['doc_type'] : '';
            $draft->security_level = isset($data['security_level']) ? $data['security_level'] : 'internal';
            $draft->owner_dept_id = isset($data['owner_dept_id']) ? intval($data['owner_dept_id']) : null;
            $draft->owner_dept_name = isset($data['owner_dept_name']) ? $data['owner_dept_name'] : '';
            $draft->apply_dept = isset($data['apply_dept']) ? $data['apply_dept'] : '';
            $draft->apply_position = isset($data['apply_position']) ? $data['apply_position'] : '';
            $draft->apply_product = isset($data['apply_product']) ? $data['apply_product'] : '';
            $draft->apply_area = isset($data['apply_area']) ? $data['apply_area'] : '';
            $draft->apply_equipment = isset($data['apply_equipment']) ? $data['apply_equipment'] : '';
            $draft->drafter_id = $this->getUserId();
            $draft->drafter_name = $this->getRealname();
            $draft->drafter_dept_id = $this->getDepartmentId();
            $draft->drafter_dept_name = $this->getDepartmentId()
                ? Db::name('department')->where('id', $this->getDepartmentId())->value('department_name') ?: ''
                : '';
            $draft->doc_owner = isset($data['doc_owner']) ? $data['doc_owner'] : '';
            $draft->default_file_admin = isset($data['default_file_admin']) ? $data['default_file_admin'] : '';
            $draft->doc_source = isset($data['doc_source']) ? $data['doc_source'] : '';
            $draft->doc_purpose = isset($data['doc_purpose']) ? $data['doc_purpose'] : '';
            $draft->apply_scope = isset($data['apply_scope']) ? $data['apply_scope'] : '';
            $draft->keywords = isset($data['keywords']) ? $data['keywords'] : '';
            $draft->doc_summary = isset($data['doc_summary']) ? $data['doc_summary'] : '';
            $draft->expected_effect_date = !empty($data['expected_effect_date']) ? $data['expected_effect_date'] : null;
            $draft->need_training = isset($data['need_training']) ? intval($data['need_training']) : 0;
            $draft->need_periodic_review = isset($data['need_periodic_review']) ? intval($data['need_periodic_review']) : 0;
            $draft->review_cycle = isset($data['review_cycle']) ? intval($data['review_cycle']) : null;
            $draft->retention_period = isset($data['retention_period']) ? intval($data['retention_period']) : null;
            $draft->allow_print = isset($data['allow_print']) ? intval($data['allow_print']) : 1;
            $draft->allow_download = isset($data['allow_download']) ? intval($data['allow_download']) : 1;
            $draft->remark = isset($data['remark']) ? $data['remark'] : '';
            $draft->electronic_dept = isset($data['electronic_dept']) ? $data['electronic_dept'] : '';
            $draft->paper_dept_list = isset($data['paper_dept_list']) ? (is_array($data['paper_dept_list']) ? json_encode($data['paper_dept_list'], JSON_UNESCAPED_UNICODE) : $data['paper_dept_list']) : '';
            $draft->status = 'draft';
            $draft->template_id = isset($data['template_id']) ? intval($data['template_id']) : null;
            $draft->template_name = isset($data['template_name']) ? $data['template_name'] : '';
            $draft->copy_from_id = isset($data['copy_from_id']) ? intval($data['copy_from_id']) : 0;
            $draft->create_method = isset($data['create_method']) ? $data['create_method'] : 'new';
            $draft->create_user_id = $this->getUserId();
            $draft->last_save_time = date('Y-m-d H:i:s');

            if ($draft->save()) {
                // 如果未提供文件编号，自动生成
                if (empty($draft->doc_code) && !empty($draft->category_id)) {
                    $autoCode = $model->generateDocCode($draft->category_id);
                    $draft->where('id', $draft->id)->update(['doc_code' => $autoCode]);
                }

                // 保存正文内容（仅当显式传入非空正文时才保存）
                if (isset($data['content_body']) && $data['content_body'] !== '') {
                    $contentModel = new DocDraftContentModel();
                    $contentModel->saveContent($draft->id, $data['content_body'], isset($data['content_type']) ? $data['content_type'] : 'html');
                }

                // 记录审计日志
                DocDraftAuditModel::addLog(
                    $draft->id, 'create_draft', '新建草稿: ' . $draft->doc_name,
                    '', json_encode($draft->toArray(), JSON_UNESCAPED_UNICODE),
                    '', $this->getUserId(), $this->getRealname(),
                    $draft->doc_code, $draft->doc_version
                );

                return json(['code' => 200, 'msg' => '新建成功', 'data' => ['id' => $draft->id]]);
            }

            return json(['code' => 500, 'msg' => '新建失败']);
        }
    }

    /**
     * 自动保存
     * @param Request $request
     * @return \think\response\Json
     */
    public function autoSave(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $data = $request->post();
        $id = isset($data['id']) ? intval($data['id']) : 0;

        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocDraftModel();
        $draft = $model->where('id', $id)->where('delete_time', null)->find();
        if (!$draft) {
            return json(['code' => 404, 'msg' => '草稿不存在']);
        }

        // 校验状态
        if (!in_array($draft['status'], ['draft', 'saved', 'withdrawn', 'rejected'])) {
            return json(['code' => 400, 'msg' => '当前状态不允许编辑']);
        }

        // 更新保存时间和正文
        $updateData = ['last_save_time' => date('Y-m-d H:i:s')];
        $draft->where('id', $id)->update($updateData);

        // 保存正文内容（仅当显式传入非空正文时才保存）
        if (isset($data['content_body']) && $data['content_body'] !== '') {
            $contentModel = new DocDraftContentModel();
            $contentModel->saveContent($id, $data['content_body'], isset($data['content_type']) ? $data['content_type'] : 'html');
        }

        return json([
            'code' => 200,
            'msg' => '自动保存成功',
            'data' => ['last_save_time' => date('Y-m-d H:i:s')]
        ]);
    }

    /**
     * 提交审核
     * @param Request $request
     * @return \think\response\Json
     */
    public function submitReview(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id = $request->post('id', 0, 'intval');
        $opinion = $request->post('opinion', '', 'trim');

        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocDraftModel();
        $draft = $model->where('id', $id)->where('delete_time', null)->find();
        if (!$draft) {
            return json(['code' => 404, 'msg' => '草稿不存在']);
        }

        // 校验状态
        if (!in_array($draft['status'], ['draft', 'saved', 'withdrawn', 'rejected'])) {
            return json(['code' => 400, 'msg' => '当前状态不允许提交审核']);
        }

        // 提交前校验
        $validation = $model->validateForSubmit($id);
        if (!$validation['pass']) {
            return json(['code' => 400, 'msg' => implode('；', $validation['errors'])]);
        }

        // 更新状态为待审核
        $draft->where('id', $id)->update([
            'status' => 'pending_review',
            'current_handler' => '待分配审核人'
        ]);

        // 解析自定义审批流程（如果有）
        $customFlow = null;
        if (!empty($draft['custom_approval_flow'])) {
            $customFlow = json_decode($draft['custom_approval_flow'], true);
        }

        // 生成审批任务（优先使用自定义流程）
        $taskModel = new DocApprovalTaskModel();
        $taskModel->generateTasks($id, $draft['doc_code'], $customFlow, $this->getUserId(), $this->getRealname());

        // 记录审计日志
        DocDraftAuditModel::addLog(
            $id, 'submit_review', '提交审核: ' . $draft['doc_name'],
            json_encode(['status' => $draft['status']], JSON_UNESCAPED_UNICODE),
            json_encode(['status' => 'pending_review'], JSON_UNESCAPED_UNICODE),
            $opinion, $this->getUserId(), $this->getRealname(),
            $draft['doc_code'], $draft['doc_version']
        );

        return json(['code' => 200, 'msg' => '提交审核成功']);
    }

    /**
     * 撤回
     * @param Request $request
     * @return \think\response\Json
     */
    public function withdraw(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id = $request->post('id', 0, 'intval');
        $reason = $request->post('reason', '', 'trim');

        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        if (empty($reason)) {
            return json(['code' => 400, 'msg' => '请填写撤回原因']);
        }

        $model = new DocDraftModel();
        $draft = $model->where('id', $id)->where('delete_time', null)->find();
        if (!$draft) {
            return json(['code' => 404, 'msg' => '草稿不存在']);
        }

        // 校验状态
        if (!in_array($draft['status'], ['pending_review', 'reviewing'])) {
            return json(['code' => 400, 'msg' => '当前状态不允许撤回']);
        }

        // 权限校验：只有起草人可以撤回
        $userId = $this->getUserId();
        if ($draft['drafter_id'] != $userId && $draft['create_user_id'] != $userId) {
            return json(['code' => 403, 'msg' => '只有起草人可以撤回']);
        }

        // 检查是否有审批人已处理
        $taskModel = new DocApprovalTaskModel();
        $pendingTask = $taskModel->getCurrentPendingTask($id);
        if ($pendingTask && $pendingTask['node_order'] > 2) {
            return json(['code' => 400, 'msg' => '审批已处理，不允许撤回']);
        }

        // 更新状态为已撤回
        $beforeStatus = $draft['status'];
        $draft->where('id', $id)->update([
            'status' => 'withdrawn',
            'current_handler' => ''
        ]);

        // 更新审批任务状态
        $taskModel->where('draft_id', $id)->where('status', 'pending')->update(['status' => 'withdrawn']);

        // 记录审计日志
        DocDraftAuditModel::addLog(
            $id, 'withdraw', '撤回文件: ' . $draft['doc_name'],
            json_encode(['status' => $beforeStatus], JSON_UNESCAPED_UNICODE),
            json_encode(['status' => 'withdrawn'], JSON_UNESCAPED_UNICODE),
            $reason, $this->getUserId(), $this->getRealname(),
            $draft['doc_code'], $draft['doc_version']
        );

        return json(['code' => 200, 'msg' => '撤回成功']);
    }

    /**
     * 获取当前用户的电子签名信息（供审批弹窗展示待签名人身份）
     *
     * Part 11 §11.50 要求签名包含签名人姓名，因此签名前先把「将以谁的身份签署」
     * 明确展示给操作者确认，避免代人签或签错账号。
     *
     * @return \think\response\Json
     */
    public function getSignInfo()
    {
        $userId = $this->getUserId();
        if ($userId <= 0) {
            return json(['code' => 401, 'msg' => '未登录']);
        }

        $user = Db::name('tms_user')->where('id', $userId)->find();
        if (!$user) {
            return json(['code' => 404, 'msg' => '用户不存在']);
        }

        // 岗位（尽力取，取不到不影响签名）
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
                'user_id'     => (int) $user['id'],
                'username'    => $user['username'],
                'real_name'   => $user['real_name'],
                'position'    => $position,
                'department'  => $this->getRealname() ? '' : '',
                // 密码错误次数过多时前端可提前提示，避免用户反复试
                'locked_hint' => false,
            ],
        ]);
    }

    /**
     * 审批处理（通过/驳回）
     * @param Request $request
     * @return \think\response\Json
     */
    public function handleApproval(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $draftId = $request->post('draft_id', 0, 'intval');
        $action = $request->post('action', '', 'trim'); // pass 或 reject
        $opinion = $request->post('opinion', '', 'trim');
        // 电子签名密码（GMP / 21 CFR Part 11 §11.200 要求签名时重新认证）
        $signPassword = $request->post('sign_password', '', 'trim');
        $signMeaning  = $request->post('sign_meaning', '', 'trim');

        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }
        if (!in_array($action, ['pass', 'reject'])) {
            return json(['code' => 400, 'msg' => '操作类型错误']);
        }
        if ($action === 'reject' && empty($opinion)) {
            return json(['code' => 400, 'msg' => '驳回时必须填写审批意见']);
        }
        // 审批必须完成电子签名：先挡住，避免走到后面才报错
        if ($signPassword === '') {
            return json([
                'code' => 400,
                'msg'  => '审批需完成电子签名，请输入签名密码（21 CFR Part 11 §11.200）',
                'need_sign' => true,
            ]);
        }

        $model = new DocDraftModel();
        $draft = $model->where('id', $draftId)->where('delete_time', null)->find();
        if (!$draft) {
            return json(['code' => 404, 'msg' => '草稿不存在']);
        }

        // 校验状态
        if (!in_array($draft['status'], ['pending_review', 'reviewing'])) {
            return json(['code' => 400, 'msg' => '当前状态不允许审批']);
        }

        // 查找当前用户负责的 pending 任务（兼容两套用户ID体系）
        $handlerIds = $this->getHandlerIds();
        $realname = $this->getRealname();
        $taskModel = new DocApprovalTaskModel();
        $myTask = $taskModel->where('draft_id', $draftId)
            ->whereIn('handler_id', $handlerIds)
            ->where('status', 'pending')
            ->order('node_order asc')
            ->find();

        if (!$myTask) {
            return json(['code' => 403, 'msg' => '当前没有您需要处理的审批任务']);
        }

        // 检查是否是当前最小 node_order 的 pending 任务（必须按顺序审批）
        $firstPending = $taskModel->where('draft_id', $draftId)
            ->where('status', 'pending')
            ->order('node_order asc')
            ->find();
        if ($firstPending && $firstPending['node_order'] < $myTask['node_order']) {
            return json(['code' => 400, 'msg' => '请等待前置节点完成审批']);
        }

        // ==================== 电子签名（GMP / 21 CFR Part 11） ====================
        // 顺序很关键：先验签通过，再改动任何业务状态。
        // 否则密码错了但状态已经流转，会产生「未签名的审批」这种合规上不可接受的脏数据。
        $signResult = \app\dms\service\DmsSignService::signApproval([
            'draft_id' => $draftId,
            'action'   => $action,
            'task_id'  => $myTask['id'],
            'opinion'  => $opinion,
            'password' => $signPassword,
            'meaning'  => $signMeaning,
        ]);
        if (!is_array($signResult) || (int) $signResult['code'] !== 200) {
            return json([
                'code' => isset($signResult['code']) ? $signResult['code'] : 400,
                'msg'  => isset($signResult['msg']) ? $signResult['msg'] : '电子签名失败，审批未执行',
                'need_sign' => true,
            ]);
        }
        $signature = $signResult['data'];

        $now = date('Y-m-d H:i:s');
        $beforeStatus = $draft['status'];

        if ($action === 'pass') {
            // 通过：标记当前节点所有 pending 任务为 passed
            $currentNodeOrder = $myTask['node_order'];
            $taskModel->where('draft_id', $draftId)
                ->where('node_order', $currentNodeOrder)
                ->where('status', 'pending')
                ->update([
                    'status' => 'passed',
                    'opinion' => $opinion ?: '同意',
                    'handle_time' => $now,
                    // 签名字段回写到审批任务（§11.50：姓名/时间/含义三者齐全）
                    'signature_id'      => $signature['signature_id'],
                    'signature_no'      => $signature['signature_no'],
                    'signer_name'       => $signature['signer_name'],
                    'signer_title'      => $signature['signer_title'],
                    'sign_meaning'      => $signature['meaning'],
                    'sign_time'         => $signature['sign_time'],
                    'sign_content_hash' => $signature['content_hash'],
                ]);

            // 自动处理后续的系统自动节点（如"生效"节点，handler_id=NULL，node_type=effect）
            $lastProcessedOrder = $currentNodeOrder;
            while (true) {
                $nextPending = $taskModel->where('draft_id', $draftId)
                    ->where('status', 'pending')
                    ->where('node_order', '>', $lastProcessedOrder)
                    ->order('node_order asc')
                    ->find();

                if (!$nextPending || $nextPending['node_type'] !== 'effect') {
                    break;
                }

                // 系统自动节点：自动标记为已通过
                $taskModel->where('draft_id', $draftId)
                    ->where('node_order', $nextPending['node_order'])
                    ->where('status', 'pending')
                    ->update([
                        'status' => 'passed',
                        'opinion' => '系统自动处理',
                        'handle_time' => $now,
                    ]);

                // 记录审计日志
                DocDraftAuditModel::addLog(
                    $draftId, 'auto_effect', '系统自动生效: ' . $draft['doc_name'] . ' [' . $nextPending['node_name'] . ']',
                    json_encode(['status' => 'reviewing'], JSON_UNESCAPED_UNICODE),
                    json_encode(['status' => 'effective'], JSON_UNESCAPED_UNICODE),
                    '系统自动处理', $this->getUserId(), '系统',
                    $draft['doc_code'], $draft['doc_version']
                );

                $lastProcessedOrder = $nextPending['node_order'];
            }

            // 重新检查是否还有需要人工处理的 pending 节点
            $nextPending = $taskModel->where('draft_id', $draftId)
                ->where('status', 'pending')
                ->where('node_order', '>', $lastProcessedOrder)
                ->order('node_order asc')
                ->find();

            if ($nextPending) {
                // 还有下一节点，更新草稿状态为 reviewing
                $newHandler = $nextPending['handler_name'] ?: $nextPending['handler_role'];
                $draft->where('id', $draftId)->update([
                    'status' => 'reviewing',
                    'current_handler' => $newHandler,
                ]);
            } else {
                // 所有节点已完成（包括自动生效节点）
                if ($draft['need_training'] == 1) {
                    // 培训要求已勾选：文件审批完成后进入"待培训"状态，并自动生成临时培训计划
                    $draft->where('id', $draftId)->update([
                        'status' => 'pending_training',
                        'current_handler' => '',
                    ]);

                    try {
                        $this->createTrainingPlanForDraft($draftId);
                    } catch (\Exception $e) {
                        // 培训计划生成失败不影响审批流转，记录日志
                        \think\Log::error('生成临时培训计划失败: draft_id=' . $draftId . ' error=' . $e->getMessage());
                    }
                } else {
                    // 文档直接生效
                    $effectDate = !empty($draft['expected_effect_date']) ? $draft['expected_effect_date'] : date('Y-m-d');
                    $draft->where('id', $draftId)->update([
                        'status' => 'effective',
                        'current_handler' => '',
                        'expected_effect_date' => $effectDate,
                    ]);

                    // 生效时固化正文哈希作为基线：
                    // 之后任何人改动正文，都能与「生效时的内容」比对，判断是否绕过审批改了内容（§11.70）。
                    try {
                        $hashInfo = \app\dms\service\DmsSignService::contentOf($draftId);
                        if ($hashInfo !== null) {
                            Db::name('dms_doc_draft_content')
                                ->where('draft_id', $draftId)
                                ->update([
                                    'approved_hash'      => $hashInfo['hash'],
                                    'approved_hash_time' => $now,
                                ]);
                        }
                    } catch (\Exception $e) {
                        \think\Log::error('生效哈希固化失败: draft_id=' . $draftId . ' error=' . $e->getMessage());
                    }

                    // === 新增：自动在 docx 中插入签批记录表格 ===
                    try {
                        $this->insertApprovalSignatureTable($draftId);
                    } catch (\Exception $e) {
                        // 签批表插入失败不影响生效流程，记录日志
                        \think\Log::error('签批记录表格插入失败: draft_id=' . $draftId . ' error=' . $e->getMessage());
                    }
                }
            }
        } else {
            // 驳回：标记当前任务为 rejected，草稿回到 rejected 状态
            $myTask->save([
                'status' => 'rejected',
                'opinion' => $opinion,
                'handle_time' => $now,
                // 驳回同样必须留签名（GMP 要求任何审批结论都可追溯到具体的人）
                'signature_id'      => $signature['signature_id'],
                'signature_no'      => $signature['signature_no'],
                'signer_name'       => $signature['signer_name'],
                'signer_title'      => $signature['signer_title'],
                'sign_meaning'      => $signature['meaning'],
                'sign_time'         => $signature['sign_time'],
                'sign_content_hash' => $signature['content_hash'],
            ]);

            // 将后续 pending 任务也标记为 cancelled
            $taskModel->where('draft_id', $draftId)
                ->where('node_order', '>', $myTask['node_order'])
                ->where('status', 'pending')
                ->update(['status' => 'withdrawn']);

            $draft->where('id', $draftId)->update([
                'status' => 'rejected',
                'current_handler' => '',
            ]);
        }

        // 记录审计日志
        $actionText = $action === 'pass' ? '审批通过' : '审批驳回';
        DocDraftAuditModel::addLog(
            $draftId, $action === 'pass' ? 'approve_pass' : 'approve_reject',
            $actionText . ': ' . $draft['doc_name'] . ' [' . $myTask['node_name'] . ']',
            json_encode(['status' => $beforeStatus], JSON_UNESCAPED_UNICODE),
            json_encode(['status' => $draft['status']], JSON_UNESCAPED_UNICODE),
            $opinion, $this->getUserId(), $realname,
            $draft['doc_code'], $draft['doc_version']
        );

        return json(['code' => 200, 'msg' => $actionText . '成功']);
    }

    /**
     * 文档审批通过后，若勾选了"文件生效前需要完成培训确认"，自动生成临时培训计划
     * 流程：创建文档课时 -> 创建课程（关联课时）-> 创建临时培训计划（按部门培训对象）
     * @param int $draftId 文档起草ID
     * @throws \Exception
     */
    private function createTrainingPlanForDraft($draftId)
    {
        $draft = Db::name('dms_doc_draft')->where('id', $draftId)->find();
        if (!$draft) {
            throw new \Exception('文档起草记录不存在');
        }

        $docName = $draft['doc_name'];
        $docVersion = !empty($draft['doc_version']) ? $draft['doc_version'] : 'V1.0';
        // 课程/课时名称 = 文件名称 + 版本号
        $nameSuffix = $docName . ' ' . $docVersion;
        $now = date('Y-m-d H:i:s');

        // 期望生效时间（作为培训结束时间）
        $effectDate = !empty($draft['expected_effect_date']) ? $draft['expected_effect_date'] : date('Y-m-d');
        $planEndTime = (strlen($effectDate) > 10) ? $effectDate : ($effectDate . ' 23:59:59');

        // 解析培训对象部门：电子文档发放部门 + 纸质文档发放部门
        $deptIds = [];
        $deptNameMap = [];

        // 电子文档发放部门（逗号分隔的部门名称）
        if (!empty($draft['electronic_dept'])) {
            $names = array_filter(array_map('trim', explode(',', $draft['electronic_dept'])));
            if (!empty($names)) {
                $rows = Db::name('department')->whereIn('department_name', $names)->field('id, department_name')->select();
                foreach ($rows as $r) {
                    if (!isset($deptNameMap[$r['id']])) {
                        $deptIds[] = $r['id'];
                        $deptNameMap[$r['id']] = $r['department_name'];
                    }
                }
            }
        }

        // 纸质文档发放部门（JSON: [{dept_id, copies}]）
        if (!empty($draft['paper_dept_list'])) {
            $paperList = json_decode($draft['paper_dept_list'], true);
            if (is_array($paperList)) {
                $paperIds = [];
                foreach ($paperList as $p) {
                    if (!empty($p['dept_id'])) {
                        $paperIds[] = intval($p['dept_id']);
                    }
                }
                if (!empty($paperIds)) {
                    $rows = Db::name('department')->whereIn('id', $paperIds)->field('id, department_name')->select();
                    foreach ($rows as $r) {
                        if (!isset($deptNameMap[$r['id']])) {
                            $deptIds[] = $r['id'];
                            $deptNameMap[$r['id']] = $r['department_name'];
                        }
                    }
                }
            }
        }

        $departmentIds = array_map('intval', $deptIds);
        $departmentNames = array_values($deptNameMap);

        // 文档文件：优先使用工作副本，其次使用源附件
        $documentUrl = !empty($draft['work_file_path']) ? $draft['work_file_path'] : '';
        if (empty($documentUrl)) {
            $srcAtt = Db::name('dms_doc_draft_attachment')
                ->where('draft_id', $draftId)
                ->where('attachment_type', 'source')
                ->whereNull('delete_time')
                ->order('id desc')
                ->value('file_path');
            if ($srcAtt) {
                $documentUrl = $srcAtt;
            }
        }

        // 1. 创建文档课时（类型=文档）
        $lessonId = Db::name('lesson')->where('lesson_name', $nameSuffix)->where('is_deleted', 0)->value('id');
        if (!$lessonId) {
            $lessonCode = (new \app\tms\model\Lesson())->generateLessonCode();
            $lessonId = Db::name('lesson')->insertGetId([
                'lesson_code' => $lessonCode,
                'lesson_name' => $nameSuffix,
                'lesson_type' => 3, // 文档
                'document_url' => $documentUrl,
                'create_time' => $now,
                'update_time' => $now,
                'is_deleted' => 0,
            ]);
        }

        // 2. 创建课程并关联课时
        $courseId = Db::name('course')->where('course_name', $nameSuffix)->where('is_deleted', 0)->value('id');
        $courseCode = '';
        if (!$courseId) {
            $courseCode = (new \app\tms\model\Course())->generateCourseCode();
            // 课程分类：优先 GMP体系，不存在则取第一个可用分类
            $categoryId = Db::name('course_category')->where('is_deleted', 0)->where('id', 2)->value('id');
            if (!$categoryId) {
                $categoryId = Db::name('course_category')->where('is_deleted', 0)->order('id asc')->value('id');
            }
            $courseId = Db::name('course')->insertGetId([
                'course_code' => $courseCode,
                'course_name' => $nameSuffix,
                'category_id' => $categoryId ? intval($categoryId) : 0,
                'credits' => 0,
                'version' => 'V1.0',
                'learn_mode' => 1,
                'credit_method' => 1,
                'repeat_learn' => 2,
                'create_time' => $now,
                'update_time' => $now,
                'is_deleted' => 0,
            ]);

            if ($lessonId) {
                $linked = Db::name('course_lesson')->where('course_id', $courseId)->where('lesson_id', $lessonId)->find();
                if (!$linked) {
                    Db::name('course_lesson')->insert([
                        'course_id' => $courseId,
                        'lesson_id' => $lessonId,
                        'sort_order' => 1,
                        'create_time' => $now,
                    ]);
                }
            }
        }
        if (empty($courseCode)) {
            $courseCode = Db::name('course')->where('id', $courseId)->value('course_code');
        }

        // 3. 创建临时培训计划
        $planName = $nameSuffix . ' 培训';
        $planId = Db::name('temporary_training_plan')->where('plan_name', $planName)->where('is_deleted', 0)->value('id');
        if (!$planId) {
            $planCode = (new \app\tms\model\TemporaryTrainingPlan())->generatePlanCode();

            $createUserId = !empty($draft['drafter_id']) ? intval($draft['drafter_id']) : 1;
            if ($createUserId != 1) {
                $tmsUserExists = Db::name('tms_user')->where('id', $createUserId)->value('id');
                if (!$tmsUserExists) {
                    $createUserId = 1;
                }
            }

            $planId = Db::name('temporary_training_plan')->insertGetId([
                'plan_code' => $planCode,
                'plan_name' => $planName,
                'plan_start_time' => $now,
                'plan_end_time' => $planEndTime,
                'status' => 1,
                'version' => '1.0',
                'create_user_id' => $createUserId,
                'create_time' => $now,
                'update_time' => $now,
                'is_deleted' => 0,
            ]);

            Db::name('temporary_training_plan_content')->insert([
                'plan_id' => $planId,
                'course_id' => intval($courseId),
                'course_code' => $courseCode,
                'course_name' => $nameSuffix,
                'content_start_time' => $now,
                'content_end_time' => $planEndTime,
                'target_type' => 2, // 按部门
                'position_ids' => null,
                'department_ids' => json_encode($departmentIds, JSON_UNESCAPED_UNICODE),
                'position_names' => null,
                'department_names' => json_encode($departmentNames, JSON_UNESCAPED_UNICODE),
                'create_time' => $now,
                'update_time' => $now,
                'is_deleted' => 0,
            ]);
        }

        // 记录审计日志
        DocDraftAuditModel::addLog(
            $draftId, 'create_training_plan', '审批通过自动生成临时培训计划: ' . $planName,
            json_encode(['status' => 'pending_training'], JSON_UNESCAPED_UNICODE),
            json_encode(['plan_id' => $planId, 'course_id' => $courseId, 'lesson_id' => $lessonId], JSON_UNESCAPED_UNICODE),
            '', $this->getUserId(), $this->getRealname(),
            $draft['doc_code'], $draft['doc_version']
        );

        \think\Log::info('文档待培训：draft_id=' . $draftId . ' plan_id=' . $planId . ' course_id=' . $courseId . ' lesson_id=' . $lessonId);
    }

    /**
     * 删除草稿（软删除）
     * @param Request $request
     * @return \think\response\Json
     */
    public function delete(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id = $request->post('id', 0, 'intval');
        $reason = $request->post('reason', '', 'trim');

        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        if (empty($reason)) {
            return json(['code' => 400, 'msg' => '请填写删除原因']);
        }

        $model = new DocDraftModel();
        $draft = $model->where('id', $id)->where('delete_time', null)->find();
        if (!$draft) {
            return json(['code' => 404, 'msg' => '草稿不存在']);
        }

        // 校验状态 - 已提交审核的不可直接删除
        if (in_array($draft['status'], ['pending_review', 'reviewing'])) {
            return json(['code' => 400, 'msg' => '已提交审核的文件不可直接删除']);
        }

        // 权限校验
        $userId = $this->getUserId();
        if ($draft['drafter_id'] != $userId && $draft['create_user_id'] != $userId) {
            return json(['code' => 403, 'msg' => '无权删除此草稿']);
        }

        // 软删除
        $draft->where('id', $id)->update([
            'delete_time' => date('Y-m-d H:i:s'),
            'status' => 'deleted'
        ]);

        // 记录审计日志
        DocDraftAuditModel::addLog(
            $id, 'delete_draft', '删除草稿: ' . $draft['doc_name'],
            json_encode($draft->toArray(), JSON_UNESCAPED_UNICODE), '',
            $reason, $this->getUserId(), $this->getRealname(),
            $draft['doc_code'], $draft['doc_version']
        );

        return json(['code' => 200, 'msg' => '删除成功']);
    }

    /**
     * 复制起草
     * @param Request $request
     * @return \think\response\Json
     */
    public function copyDraft(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $sourceId = $request->post('source_id', 0, 'intval');
        $copyContent = $request->post('copy_content', 1, 'intval');
        $copyAttachments = $request->post('copy_attachments', 1, 'intval');
        $copyRelated = $request->post('copy_related', 1, 'intval');

        if ($sourceId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocDraftModel();
        $source = $model->where('id', $sourceId)->where('delete_time', null)->find();
        if (!$source) {
            return json(['code' => 404, 'msg' => '源文件不存在']);
        }

        // 创建新草稿
        $newDraft = new DocDraftModel();
        $newDraft->doc_name = $source['doc_name'] . '(副本)';
        $newDraft->doc_version = 'V1.0';
        $newDraft->category_id = $source['category_id'];
        $newDraft->category_name = $source['category_name'];
        $newDraft->doc_type = $source['doc_type'];
        $newDraft->security_level = $source['security_level'];
        $newDraft->owner_dept_id = $source['owner_dept_id'];
        $newDraft->owner_dept_name = $source['owner_dept_name'];
        $newDraft->drafter_id = $this->getUserId();
        $newDraft->drafter_name = $this->getRealname();
        $newDraft->drafter_dept_id = $this->getDepartmentId();
        $newDraft->drafter_dept_name = $this->getDepartmentId()
            ? Db::name('department')->where('id', $this->getDepartmentId())->value('department_name') ?: ''
            : '';
        $newDraft->doc_owner = $source['doc_owner'];
        $newDraft->default_file_admin = $source['default_file_admin'];
        $newDraft->doc_source = $source['doc_source'];
        $newDraft->doc_purpose = $source['doc_purpose'];
        $newDraft->apply_scope = $source['apply_scope'];
        $newDraft->keywords = $source['keywords'];
        $newDraft->doc_summary = $source['doc_summary'];
        $newDraft->need_training = $source['need_training'];
        $newDraft->need_periodic_review = $source['need_periodic_review'];
        $newDraft->review_cycle = $source['review_cycle'];
        $newDraft->retention_period = $source['retention_period'];
        $newDraft->allow_print = $source['allow_print'];
        $newDraft->allow_download = $source['allow_download'];
        $newDraft->electronic_dept = $source['electronic_dept'];
        $newDraft->paper_dept_list = $source['paper_dept_list'];
        $newDraft->status = 'draft';
        $newDraft->copy_from_id = $sourceId;
        $newDraft->create_method = 'copy';
        $newDraft->create_user_id = $this->getUserId();
        $newDraft->last_save_time = date('Y-m-d H:i:s');
        $newDraft->save();

        // 自动生成新编号
        if (!empty($source['category_id'])) {
            $autoCode = $model->generateDocCode($source['category_id']);
            $newDraft->where('id', $newDraft->id)->update(['doc_code' => $autoCode]);
        }

        // 复制正文
        if ($copyContent) {
            $sourceContent = (new DocDraftContentModel())->where('draft_id', $sourceId)->find();
            if ($sourceContent) {
                $contentModel = new DocDraftContentModel();
                $contentModel->saveContent($newDraft->id, $sourceContent['content_body'], $sourceContent['content_type']);
            }
        }

        // 复制附件
        if ($copyAttachments) {
            $attachments = (new DocDraftAttachmentModel())->where('draft_id', $sourceId)->where('delete_time', null)->select();
            foreach ($attachments as $att) {
                $newAtt = new DocDraftAttachmentModel();
                $newAtt->draft_id = $newDraft->id;
                $newAtt->attachment_name = $att['attachment_name'];
                $newAtt->attachment_type = $att['attachment_type'];
                $newAtt->attachment_desc = $att['attachment_desc'];
                $newAtt->file_path = $att['file_path'];
                $newAtt->original_filename = $att['original_filename'];
                $newAtt->file_extension = $att['file_extension'];
                $newAtt->file_size = $att['file_size'];
                $newAtt->version = $att['version'];
                $newAtt->sort_order = $att['sort_order'];
                $newAtt->upload_user_id = $this->getUserId();
                $newAtt->upload_username = $this->getRealname();
                $newAtt->save();
            }
        }

        // 复制关联文件
        if ($copyRelated) {
            $relatedDocs = (new DocDraftRelatedModel())->where('draft_id', $sourceId)->select();
            foreach ($relatedDocs as $rel) {
                $newRel = new DocDraftRelatedModel();
                $newRel->draft_id = $newDraft->id;
                $newRel->related_doc_id = $rel['related_doc_id'];
                $newRel->related_doc_code = $rel['related_doc_code'];
                $newRel->related_doc_name = $rel['related_doc_name'];
                $newRel->related_doc_version = $rel['related_doc_version'];
                $newRel->related_doc_status = $rel['related_doc_status'];
                $newRel->related_type = $rel['related_type'];
                $newRel->save();
            }
        }

        // 记录审计日志
        DocDraftAuditModel::addLog(
            $newDraft->id, 'copy_draft', '复制起草: 来源ID=' . $sourceId,
            '', json_encode(['copy_from_id' => $sourceId, 'copy_content' => $copyContent, 'copy_attachments' => $copyAttachments, 'copy_related' => $copyRelated], JSON_UNESCAPED_UNICODE),
            '', $this->getUserId(), $this->getRealname(),
            $newDraft->doc_code, $newDraft->doc_version
        );

        return json(['code' => 200, 'msg' => '复制成功', 'data' => ['id' => $newDraft->id]]);
    }

    /**
     * 生成文件编号
     * @param Request $request
     * @return \think\response\Json
     */
    public function generateCode(Request $request)
    {
        $categoryId = $request->param('category_id', 0, 'intval');
        if ($categoryId <= 0) {
            return json(['code' => 400, 'msg' => '请选择文档分类']);
        }

        // 检查分类是否存在且为末级
        $categoryModel = new DocCategoryModel();
        $category = $categoryModel->where('id', $categoryId)->where('delete_time', null)->find();
        if (!$category) {
            return json(['code' => 404, 'msg' => '文档分类不存在']);
        }
        if ($category['is_leaf'] == 0) {
            return json(['code' => 400, 'msg' => '非末级分类不能新建文件']);
        }
        if ($category['status'] == 0) {
            return json(['code' => 400, 'msg' => '当前分类已停用，不能新建文件']);
        }

        // 检查编号规则
        $numberingRule = (new DocNumberingRuleModel())->where('category_id', $categoryId)->find();
        if (!$numberingRule) {
            return json(['code' => 400, 'msg' => '当前分类未配置编号规则，不能新建文件']);
        }

        $model = new DocDraftModel();
        $code = $model->generateDocCode($categoryId);

        return json([
            'code' => 200,
            'msg' => 'success',
            'data' => ['doc_code' => $code]
        ]);
    }

    /**
     * 上传附件
     * @param Request $request
     * @return \think\response\Json
     */
    public function uploadAttachment(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $draftId = $request->post('draft_id', 0, 'intval');
        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        // 获取上传文件
        $file = $request->file('attachment_file');
        if (!$file) {
            return json(['code' => 400, 'msg' => '请选择要上传的文件']);
        }

        // 校验文件格式
        $originalName = $file->getInfo('name');
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!DocDraftAttachmentModel::isValidExtension($ext)) {
            return json(['code' => 400, 'msg' => '不支持的文件格式']);
        }

        // 校验文件大小
        $fileSize = $file->getSize();
        if (!DocDraftAttachmentModel::isValidSize($fileSize)) {
            return json(['code' => 400, 'msg' => '文件大小不能超过50MB']);
        }

        // 附件名称和分类
        $attachmentName = $request->post('attachment_name', '', 'trim');
        if (empty($attachmentName)) {
            $attachmentName = pathinfo($originalName, PATHINFO_FILENAME);
        }
        $attachmentType = $request->post('attachment_type', 'other', 'trim');
        $attachmentDesc = $request->post('attachment_desc', '', 'trim');

        // 创建上传目录
        $uploadDir = ROOT_PATH . 'public' . DS . 'uploads' . DS . 'dms' . DS . 'attachments' . DS . $draftId;
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        // 移动文件
        $saveName = date('YmdHis') . '_' . mt_rand(1000, 9999) . '.' . $ext;
        $info = $file->move($uploadDir, $saveName);

        if ($info) {
            $relativePath = 'uploads/dms/attachments/' . $draftId . '/' . $saveName;

            $attachment = new DocDraftAttachmentModel();
            $attachment->draft_id = $draftId;
            $attachment->attachment_name = $attachmentName;
            $attachment->attachment_type = $attachmentType;
            $attachment->attachment_desc = $attachmentDesc;
            $attachment->file_path = $relativePath;
            $attachment->original_filename = $originalName;
            $attachment->file_extension = $ext;
            $attachment->file_size = $fileSize;
            $attachment->upload_user_id = $this->getUserId();
            $attachment->upload_username = $this->getRealname();
            $attachment->save();

            // 记录审计日志
            $draft = (new DocDraftModel())->where('id', $draftId)->find();
            DocDraftAuditModel::addLog(
                $draftId, 'upload_attachment', '上传附件: ' . $attachmentName,
                '', json_encode(['file' => $originalName, 'size' => $fileSize], JSON_UNESCAPED_UNICODE),
                '', $this->getUserId(), $this->getRealname(),
                $draft ? $draft['doc_code'] : '', $draft ? $draft['doc_version'] : ''
            );

            return json([
                'code' => 200,
                'msg' => '上传成功',
                'data' => [
                    'id' => $attachment->id,
                    'attachment_name' => $attachmentName,
                    'original_filename' => $originalName,
                    'file_extension' => $ext,
                    'file_size' => $fileSize,
                    'file_size_text' => DocDraftAttachmentModel::formatFileSize($fileSize),
                    'attachment_type' => $attachmentType,
                    'create_time' => date('Y-m-d H:i:s'),
                ]
            ]);
        }

        return json(['code' => 500, 'msg' => '文件上传失败: ' . $file->getError()]);
    }

    /**
     * 删除附件（软删除）
     * @param Request $request
     * @return \think\response\Json
     */
    public function deleteAttachment(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id = $request->post('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocDraftAttachmentModel();
        $attachment = $model->where('id', $id)->where('delete_time', null)->find();
        if (!$attachment) {
            return json(['code' => 404, 'msg' => '附件不存在']);
        }

        // 校验草稿状态
        $draft = (new DocDraftModel())->where('id', $attachment['draft_id'])->find();
        if ($draft && in_array($draft['status'], ['pending_review', 'reviewing'])) {
            return json(['code' => 400, 'msg' => '审核中的文件不允许删除附件']);
        }

        // 软删除
        $attachment->where('id', $id)->update(['delete_time' => date('Y-m-d H:i:s')]);

        // 记录审计日志
        DocDraftAuditModel::addLog(
            $attachment['draft_id'], 'delete_attachment', '删除附件: ' . $attachment['attachment_name'],
            json_encode($attachment->toArray(), JSON_UNESCAPED_UNICODE), '',
            '', $this->getUserId(), $this->getRealname(),
            $draft ? $draft['doc_code'] : '', $draft ? $draft['doc_version'] : ''
        );

        return json(['code' => 200, 'msg' => '附件删除成功']);
    }

    /**
     * 上传本地文件起草
     * @param Request $request
     * @return \think\response\Json
     */
    public function uploadFile(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $file = $request->file('upload_file');
        if (!$file) {
            return json(['code' => 400, 'msg' => '请选择要上传的文件']);
        }

        $originalName = $file->getInfo('name');
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $allowedExt = ['doc', 'docx', 'xls', 'xlsx', 'pdf'];
        if (!in_array($ext, $allowedExt)) {
            return json(['code' => 400, 'msg' => '仅支持Word、Excel、PDF格式']);
        }

        $fileSize = $file->getSize();
        if ($fileSize > 50 * 1024 * 1024) {
            return json(['code' => 400, 'msg' => '文件大小不能超过50MB']);
        }

        // 创建上传目录
        $uploadDir = ROOT_PATH . 'public' . DS . 'uploads' . DS . 'dms' . DS . 'upload_drafts';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $saveName = date('YmdHis') . '_' . mt_rand(1000, 9999) . '.' . $ext;
        $info = $file->move($uploadDir, $saveName);

        if ($info) {
            $relativePath = 'uploads/dms/upload_drafts/' . $saveName;
            $fileName = pathinfo($originalName, PATHINFO_FILENAME);

            // 创建草稿
            $draft = new DocDraftModel();
            $draft->doc_name = $fileName;
            $draft->doc_version = 'V1.0';
            $draft->drafter_id = $this->getUserId();
            $draft->drafter_name = $this->getRealname();
            $draft->drafter_dept_id = $this->getDepartmentId();
            $draft->drafter_dept_name = $this->getDepartmentId()
                ? Db::name('department')->where('id', $this->getDepartmentId())->value('department_name') ?: ''
                : '';
            $draft->status = 'draft';
            $draft->create_method = 'upload';
            $draft->create_user_id = $this->getUserId();
            $draft->last_save_time = date('Y-m-d H:i:s');
            $draft->save();

            // 保存为附件
            $attachment = new DocDraftAttachmentModel();
            $attachment->draft_id = $draft->id;
            $attachment->attachment_name = $fileName;
            $attachment->attachment_type = 'source';
            $attachment->file_path = $relativePath;
            $attachment->original_filename = $originalName;
            $attachment->file_extension = $ext;
            $attachment->file_size = $fileSize;
            $attachment->upload_user_id = $this->getUserId();
            $attachment->upload_username = $this->getRealname();
            $attachment->save();

            // 记录审计日志
            DocDraftAuditModel::addLog(
                $draft->id, 'create_draft', '上传文件起草: ' . $fileName,
                '', json_encode(['file' => $originalName, 'size' => $fileSize], JSON_UNESCAPED_UNICODE),
                '', $this->getUserId(), $this->getRealname()
            );

            return json([
                'code' => 200,
                'msg' => '上传成功',
                'data' => ['id' => $draft->id, 'doc_name' => $fileName]
            ]);
        }

        return json(['code' => 500, 'msg' => '文件上传失败']);
    }

    /**
     * 获取审计追踪记录
     * @param Request $request
     * @return \think\response\Json
     */
    public function getAuditLogs(Request $request)
    {
        $draftId = $request->param('draft_id', 0, 'intval');
        $page = $request->param('page', 1, 'intval');
        $limit = $request->param('limit', 20, 'intval');

        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new DocDraftAuditModel();
        $result = $model->getLogsByDraft($draftId, $page, $limit);

        return json([
            'code' => 200,
            'msg' => 'success',
            'data' => $result
        ]);
    }

    /**
     * 获取分类配置（编号规则、审批流程、培训规则等）
     * @param Request $request
     * @return \think\response\Json
     */
    public function getCategoryConfig(Request $request)
    {
        $categoryId = $request->param('category_id', 0, 'intval');
        if ($categoryId <= 0) {
            return json(['code' => 400, 'msg' => '请选择文档分类']);
        }

        $categoryModel = new DocCategoryModel();
        $detail = $categoryModel->getDetail($categoryId);

        if (!$detail) {
            return json(['code' => 404, 'msg' => '文档分类不存在']);
        }

        return json([
            'code' => 200,
            'msg' => 'success',
            'data' => $detail
        ]);
    }

    /**
     * AI辅助起草
     * @param Request $request
     * @return \think\response\Json
     */
    public function aiAssistDraft(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $draftId = $request->post('draft_id', 0, 'intval');
        $action = $request->post('action', '', 'trim');
        $params = $request->post('params/a', []);

        if (empty($action)) {
            return json(['code' => 400, 'msg' => '请指定AI操作类型']);
        }

        // 记录审计日志
        if ($draftId > 0) {
            $draft = (new DocDraftModel())->where('id', $draftId)->find();
            DocDraftAuditModel::addLog(
                $draftId, 'ai_assist', 'AI辅助: ' . $action,
                '', json_encode($params, JSON_UNESCAPED_UNICODE),
                '', $this->getUserId(), $this->getRealname(),
                $draft ? $draft['doc_code'] : '', $draft ? $draft['doc_version'] : ''
            );
        }

        // 调用AI模型接口（转发到已配置的AI模型）
        try {
            $aiUrl = '/qrs/ai_model_config/callModel';
            $aiParams = [
                'action' => $action,
                'doc_type' => isset($params['doc_type']) ? $params['doc_type'] : '',
                'category' => isset($params['category']) ? $params['category'] : '',
                'title' => isset($params['title']) ? $params['title'] : '',
                'content' => isset($params['content']) ? $params['content'] : '',
                'prompt' => isset($params['prompt']) ? $params['prompt'] : '',
            ];

            // 通过内部HTTP调用AI模型
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, 'http://localhost:8081' . $aiUrl);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($aiParams));
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 130);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr  = curl_error($ch);
            curl_close($ch);

            if ($curlErr) {
                \think\Log::error('[DocDraft::aiAssistDraft] cURL error: ' . $curlErr);
                return json(['code' => 500, 'msg' => 'AI模型连接失败: ' . $curlErr]);
            }

            if ($httpCode === 200 && $response) {
                $result = json_decode($response, true);
                // callModel 业务层返回非200时，透传错误信息给前端
                if (isset($result['code']) && $result['code'] !== 200) {
                    return json([
                        'code' => $result['code'],
                        'msg'  => isset($result['msg']) ? $result['msg'] : 'AI生成失败'
                    ]);
                }
                // 成功时只传递 data 部分给前端
                $aiData = isset($result['data']) ? $result['data'] : $result;
                return json([
                    'code' => 200,
                    'msg'  => 'AI生成成功，请人工确认后使用',
                    'data' => $aiData
                ]);
            }

            return json(['code' => 500, 'msg' => 'AI模型调用失败（HTTP ' . $httpCode . '），请稍后重试']);
        } catch (\Exception $e) {
            return json(['code' => 500, 'msg' => 'AI辅助功能异常: ' . $e->getMessage()]);
        }
    }

    /**
     * 审批流程预览
     * @param Request $request
     * @return \think\response\Json
     */
    public function getApprovalPreview(Request $request)
    {
        $draftId = $request->param('draft_id', 0, 'intval');
        $categoryId = $request->param('category_id', 0, 'intval');

        if ($draftId > 0) {
            // 已有草稿，获取已生成的审批任务
            $taskModel = new DocApprovalTaskModel();
            $tasks = $taskModel->getTasksByDraft($draftId);
            return json(['code' => 200, 'msg' => 'success', 'data' => ['tasks' => $tasks]]);
        }

        if ($categoryId > 0) {
            // 根据分类获取审批流程配置
            $flowModel = new DocApprovalFlowModel();
            $flow = $flowModel->where('category_id', $categoryId)->find();
            if ($flow) {
                return json(['code' => 200, 'msg' => 'success', 'data' => ['flow' => $flow->toArray()]]);
            }
        }

        return json(['code' => 200, 'msg' => 'success', 'data' => ['tasks' => [], 'flow' => null]]);
    }

    /**
     * 获取模板列表
     * @param Request $request
     * @return \think\response\Json
     */
    public function getTemplateList(Request $request)
    {
        $categoryId = $request->param('category_id', 0, 'intval');
        $keyword = $request->param('keyword', '', 'trim');

        $model = new DocTemplateModel();
        $query = $model->where('delete_time', null);

        if ($categoryId > 0) {
            $query->where('category_id', $categoryId);
        }

        if (!empty($keyword)) {
            $query->where(function ($q) use ($keyword) {
                $q->where('template_name', 'like', '%' . $keyword . '%');
            });
        }

        $list = $query->order('sort_order asc, id desc')->select();
        $result = [];
        foreach ($list as $item) {
            $row = $item->toArray();
            $row['file_size_text'] = DocTemplateModel::formatFileSize($row['file_size']);
            $result[] = $row;
        }

        return json([
            'code' => 200,
            'msg' => 'success',
            'data' => $result
        ]);
    }

    /**
     * 预览正文
     * @param Request $request
     * @return \think\response\Json
     */
    public function previewContent(Request $request)
    {
        $draftId = $request->param('draft_id', 0, 'intval');
        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $contentModel = new DocDraftContentModel();
        $content = $contentModel->getContent($draftId);

        if (!$content) {
            return json(['code' => 404, 'msg' => '正文内容为空']);
        }

        $draft = (new DocDraftModel())->where('id', $draftId)->find();

        return json([
            'code' => 200,
            'msg' => 'success',
            'data' => [
                'content' => $content,
                'draft' => $draft ? [
                    'doc_name' => $draft['doc_name'],
                    'doc_code' => $draft['doc_code'],
                    'doc_version' => $draft['doc_version'],
                    'drafter_name' => $draft['drafter_name'],
                ] : null
            ]
        ]);
    }

    /**
     * 保存版本快照
     * @param Request $request
     * @return \think\response\Json
     */
    public function saveVersion(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $draftId = $request->post('draft_id', 0, 'intval');
        $versionLabel = $request->post('version_label', '', 'trim');
        $saveRemark = $request->post('save_remark', '', 'trim');

        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        if (empty($versionLabel)) {
            return json(['code' => 400, 'msg' => '请输入版本标签']);
        }

        // 获取草稿
        $draft = (new DocDraftModel())->where('id', $draftId)->where('delete_time', null)->find();
        if (!$draft) {
            return json(['code' => 404, 'msg' => '草稿不存在']);
        }

        // 获取正文内容（优先 HTML 正文，为空时从 docx 工作副本提取，确保 Collabora 文档也能留存正文快照）
        $contentSnapshot = $this->getDraftContentHtml($draftId);

        // 构建元数据快照
        $metadataSnapshot = [
            'doc_name' => $draft['doc_name'],
            'doc_code' => $draft['doc_code'],
            'doc_version' => $draft['doc_version'],
            'category_name' => $draft['category_name'],
            'doc_type' => $draft['doc_type'],
            'security_level' => $draft['security_level'],
            'drafter_name' => $draft['drafter_name'],
            'status' => $draft['status'],
        ];

        $versionModel = new DocDraftVersionModel();
        $result = $versionModel->saveVersion(
            $draftId, $versionLabel, $contentSnapshot, $metadataSnapshot,
            $this->getUserId(), $this->getRealname(), $saveRemark
        );

        if ($result) {
            // 记录审计日志
            DocDraftAuditModel::addLog(
                $draftId, 'save_draft', '保存版本: ' . $versionLabel,
                '', json_encode(['version_label' => $versionLabel, 'remark' => $saveRemark], JSON_UNESCAPED_UNICODE),
                $saveRemark, $this->getUserId(), $this->getRealname(),
                $draft['doc_code'], $draft['doc_version']
            );

            return json(['code' => 200, 'msg' => '版本保存成功']);
        }

        return json(['code' => 500, 'msg' => '版本保存失败']);
    }

    /**
     * 获取版本列表
     * @param Request $request
     * @return \think\response\Json
     */
    public function getVersions(Request $request)
    {
        $draftId = $request->param('draft_id', 0, 'intval');
        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $versionModel = new DocDraftVersionModel();
        $list = $versionModel->getVersionsByDraft($draftId);

        return json([
            'code' => 200,
            'msg' => 'success',
            'data' => $list
        ]);
    }

    /**
     * 获取版本详情（快照）
     * @param Request $request
     * @return \think\response\Json
     */
    public function getVersionDetail(Request $request)
    {
        $id = $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $versionModel = new DocDraftVersionModel();
        $detail = $versionModel->getVersionDetail($id);

        if (!$detail) {
            return json(['code' => 404, 'msg' => '版本不存在']);
        }

        return json([
            'code' => 200,
            'msg' => 'success',
            'data' => $detail
        ]);
    }

    /**
     * 版本比对：返回两个版本的正文内容（version_id 传 0 表示当前草稿）
     * GET /dms/doc_draft/compareVersions?draft_id=9&version_a_id=1&version_b_id=0
     * @param Request $request
     * @return \think\response\Json
     */
    public function compareVersions(Request $request)
    {
        $draftId = $request->param('draft_id', 0, 'intval');
        $versionAId = $request->param('version_a_id', 0, 'intval');
        $versionBId = $request->param('version_b_id', 0, 'intval');

        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }
        if ($versionAId <= 0 && $versionBId <= 0) {
            return json(['code' => 400, 'msg' => '请至少选择一个版本进行比对']);
        }
        if ($versionAId > 0 && $versionAId === $versionBId) {
            return json(['code' => 400, 'msg' => '请选择两个不同的版本进行比对']);
        }

        $versionModel = new DocDraftVersionModel();

        // 加载单个比对侧：versionId=0 → 当前草稿；否则读取版本快照
        $loadSide = function ($versionId) use ($draftId, $versionModel) {
            if ($versionId <= 0) {
                $draft = (new DocDraftModel())->where('id', $draftId)->where('delete_time', null)->find();
                if (!$draft) {
                    return null;
                }
                return [
                    'label' => '当前草稿（' . ($draft['doc_version'] ?: '未定版') . '）',
                    'save_username' => $draft['drafter_name'] ?: '',
                    'save_time' => !empty($draft['last_save_time']) ? $draft['last_save_time'] : '',
                    'save_remark' => '当前最新内容',
                    'content_html' => $this->getDraftContentHtml($draftId),
                ];
            }

            $detail = $versionModel->getVersionDetail($versionId);
            if (!$detail || $detail['draft_id'] != $draftId) {
                return null;
            }
            return [
                'label' => $detail['version_label'],
                'save_username' => $detail['save_username'],
                'save_time' => $detail['save_time'],
                'save_remark' => $detail['save_remark'],
                'content_html' => isset($detail['content_snapshot']) ? $detail['content_snapshot'] : '',
            ];
        };

        $sideA = $loadSide($versionAId);
        $sideB = $loadSide($versionBId);

        if ($sideA === null || $sideB === null) {
            return json(['code' => 404, 'msg' => '版本不存在或不属于当前草稿']);
        }

        return json([
            'code' => 200,
            'msg' => 'success',
            'data' => [
                'version_a' => $sideA,
                'version_b' => $sideB,
            ],
        ]);
    }

    /**
     * 获取草稿正文 HTML（优先 content_body，为空时从 docx 工作副本提取纯文本 HTML）
     * @param int $draftId 草稿ID
     * @return string
     */
    private function getDraftContentHtml($draftId)
    {
        // 1. 优先读取已保存的 HTML 正文
        $content = Db::name('dms_doc_draft_content')->where('draft_id', $draftId)->find();
        if ($content && !empty($content['content_body'])) {
            return $content['content_body'];
        }

        // 2. 为空时从 docx 工作副本提取
        $draft = Db::name('dms_doc_draft')->where('id', $draftId)->find();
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
        } catch (\Exception $e) {
            \think\Log::warning('[DocDraft getDraftContentHtml] docx 提取失败: draftId=' . $draftId . ' error=' . $e->getMessage());
        }

        return '';
    }

    // ========================================================================
    // Collabora Online 工作副本管理
    // ========================================================================

    /**
     * 创建/获取文档工作副本
     * 每个文档起草独立一份可编辑副本，供 Collabora Online 在线编辑
     *
     * 逻辑流程：
     * 1. 检查是否已有 work_file_path 且文件存在 → 直接返回
     * 2. 确定源文件：
     *    a. template_id > 0 → 从 els_dms_doc_template.template_file 复制模板文件
     *    b. 有 source 类型附件 → 从 els_dms_doc_draft_attachment 找已上传的源文件
     *    c. 以上都没有 → 返回错误提示
     * 3. 复制到 public/uploads/dms/drafts/{draftId}/draft_{draftId}_{timestamp}.{ext}
     * 4. 更新 els_dms_doc_draft.work_file_path
     * 5. 返回 {file_path, file_name}
     */
    public function createWorkCopy(Request $request)
    {
        try {
            $draftId = $request->param('draft_id', 0, 'intval');
            if ($draftId <= 0) {
                return json(['code' => 400, 'msg' => '缺少文档起草ID']);
            }

            $result = $this->ensureWorkCopy($draftId);

            if (!$result) {
                return json(['code' => 404, 'msg' => '文档不存在或无可用的模板/源文件']);
            }

            return json(['code' => 200, 'data' => $result]);
        } catch (\Exception $e) {
            \think\Log::error('[DocDraft createWorkCopy] 异常: ' . $e->getMessage());
            return json(['code' => 500, 'msg' => '创建工作副本失败: ' . $e->getMessage()]);
        }
    }

    /**
     * 强制重新生成工作副本
     * 旧文件重命名为 .pending_delete_{timestamp}（避免 Collabora 文件锁冲突）
     */
    public function regenerateWorkCopy(Request $request)
    {
        try {
            $draftId = $request->param('draft_id', 0, 'intval');
            if ($draftId <= 0) {
                return json(['code' => 400, 'msg' => '缺少文档起草ID']);
            }

            $result = $this->ensureWorkCopy($draftId, true);

            if (!$result) {
                return json(['code' => 404, 'msg' => '文档不存在或无可用的模板/源文件']);
            }

            return json(['code' => 200, 'data' => $result]);
        } catch (\Exception $e) {
            \think\Log::error('[DocDraft regenerateWorkCopy] 异常: ' . $e->getMessage());
            return json(['code' => 500, 'msg' => '重新生成文档失败: ' . $e->getMessage()]);
        }
    }

    /**
     * 确保工作副本存在
     * @param int  $draftId 文档起草ID
     * @param bool $force   是否强制重新生成
     * @return array|null   {file_path, file_name} 或 null
     */
    private function ensureWorkCopy($draftId, $force = false)
    {
        $draft = Db::name('dms_doc_draft')->where('id', $draftId)->whereNull('delete_time')->find();
        if (!$draft) {
            return null;
        }

        // 如果已有工作副本且文件存在，直接返回（除非强制重新生成）
        if (!$force && !empty($draft['work_file_path'])) {
            $fullPath = ROOT_PATH . 'public' . $draft['work_file_path'];
            if (file_exists($fullPath)) {
                return [
                    'file_path' => $draft['work_file_path'],
                    'file_name' => basename($fullPath),
                ];
            }
        }

        // 强制重新生成时，将旧文件 rename 移走（避免 Collabora 文件锁导致 unlink/copy 失败）
        $pendingDeletePath = null;
        if ($force && !empty($draft['work_file_path'])) {
            $oldPath = ROOT_PATH . 'public' . $draft['work_file_path'];
            if (file_exists($oldPath)) {
                $pendingDeletePath = $oldPath . '.pending_delete_' . time();
                @rename($oldPath, $pendingDeletePath);
            }
        }

        // 确定源文件
        $sourcePath = '';
        $sourceName = '';

        // 方案 a: 从模板文件复制
        if (!empty($draft['template_id'])) {
            $template = Db::name('dms_doc_template')
                ->where('id', $draft['template_id'])
                ->whereNull('delete_time')
                ->find();

            if ($template && !empty($template['template_file'])) {
                $sourcePath = ROOT_PATH . 'public' . DS . $template['template_file'];
                $sourceName = isset($template['original_filename']) ? $template['original_filename'] : basename($template['template_file']);
            }
        }

        // 方案 b: 从已上传的源文件（attachment_type = 'source'）复制
        if (empty($sourcePath) || !file_exists($sourcePath)) {
            $sourceAttachment = Db::name('dms_doc_draft_attachment')
                ->where('draft_id', $draftId)
                ->where('attachment_type', 'source')
                ->whereNull('delete_time')
                ->order('id', 'desc')
                ->find();

            if ($sourceAttachment && !empty($sourceAttachment['file_path'])) {
                $sourcePath = ROOT_PATH . 'public' . DS . $sourceAttachment['file_path'];
                $sourceName = $sourceAttachment['original_filename'] ?: basename($sourceAttachment['file_path']);
            }
        }

        // 方案 c: 如果都没有，无法创建工作副本
        if (empty($sourcePath) || !file_exists($sourcePath)) {
            \think\Log::info('[DocDraft ensureWorkCopy] draftId=' . $draftId . ' 无可用源文件');
            return null;
        }

        // 创建工作副本目录
        $copyDir = ROOT_PATH . 'public' . DS . 'uploads' . DS . 'dms' . DS . 'drafts' . DS . $draftId . DS;
        if (!is_dir($copyDir)) {
            mkdir($copyDir, 0755, true);
        }

        // 复制文件（文件名带时间戳，避免与 Collabora 正在使用的旧文件冲突）
        $ext = pathinfo($sourcePath, PATHINFO_EXTENSION);
        $copyFileName = 'draft_' . $draftId . '_' . time() . '.' . $ext;
        $copyFilePath = $copyDir . $copyFileName;
        $copyRelPath  = '/uploads/dms/drafts/' . $draftId . '/' . $copyFileName;

        if (!@copy($sourcePath, $copyFilePath)) {
            \think\Log::error('[DocDraft ensureWorkCopy] copy failed from ' . $sourcePath . ' to ' . $copyFilePath);
            return null;
        }

        // 主流程成功后，清理被 rename 的旧文件
        if ($pendingDeletePath && file_exists($pendingDeletePath)) {
            @unlink($pendingDeletePath);
        }

        // 更新文档起草记录
        Db::name('dms_doc_draft')
            ->where('id', $draftId)
            ->update([
                'work_file_path' => $copyRelPath,
                'update_time'    => date('Y-m-d H:i:s'),
            ]);

        \think\Log::info('[DocDraft ensureWorkCopy] draftId=' . $draftId . ' 工作副本创建成功: ' . $copyRelPath);

        return [
            'file_path' => $copyRelPath,
            'file_name' => $sourceName ?: $copyFileName,
        ];
    }

    /**
     * 获取部门列表（多选下拉用）
     */
    public function getDepartmentList()
    {
        $keyword = $this->request->param('keyword', '');
        $query = Db::name('department')
            ->where('status', 1)
            ->field('id, department_name, department_code');
        if ($keyword) {
            $query->where('department_name', 'like', '%' . $keyword . '%');
        }
        $list = $query->order('sort_order asc, id asc')->select();
        return json(['code' => 200, 'data' => $list, 'msg' => '获取成功']);
    }

    /**
     * 获取TMS用户列表（多选下拉用）
     */
    public function getTmsUserList()
    {
        $keyword = $this->request->param('keyword', '');
        $query = Db::name('tms_user')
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
     * 获取岗位列表（多选下拉用）
     */
    public function getPositionList()
    {
        $keyword = $this->request->param('keyword', '');
        $query = Db::name('position')
            ->where('is_deleted', 0)
            ->field('id, position_name, position_code');
        if ($keyword) {
            $query->where('position_name', 'like', '%' . $keyword . '%');
        }
        $list = $query->order('id asc')->select();
        return json(['code' => 200, 'data' => $list, 'msg' => '获取成功']);
    }

    /**
     * 获取产品列表（多选下拉用）
     */
    public function getProductList()
    {
        $keyword = $this->request->param('keyword', '');
        $query = Db::name('product')
            ->where('status', 1)
            ->field('id, product_name, product_code');
        if ($keyword) {
            $query->where('product_name|product_code', 'like', '%' . $keyword . '%');
        }
        $list = $query->order('product_name asc')->select();
        return json(['code' => 200, 'data' => $list, 'msg' => '获取成功']);
    }

    /**
     * 获取洁净区列表（多选下拉用）
     */
    public function getCleanZoneList()
    {
        $keyword = $this->request->param('keyword', '');
        $query = Db::name('clean_zone')
            ->where('delete_time', null)
            ->field('id, zone_name, zone_code');
        if ($keyword) {
            $query->where('zone_name|zone_code', 'like', '%' . $keyword . '%');
        }
        $list = $query->order('id asc')->select();
        return json(['code' => 200, 'data' => $list, 'msg' => '获取成功']);
    }

    /**
     * 获取设备台账列表（多选下拉用）
     */
    public function getEquipmentList()
    {
        $keyword = $this->request->param('keyword', '');
        $query = Db::name('equipment_ledger')
            ->where('status', 1)
            ->field('id, equipment_name, equipment_code');
        if ($keyword) {
            $query->where('equipment_name|equipment_code', 'like', '%' . $keyword . '%');
        }
        $list = $query->order('id asc')->select();
        return json(['code' => 200, 'data' => $list, 'msg' => '获取成功']);
    }

    // ========================================================================
    // 审批流程同步与自定义
    // ========================================================================

    /**
     * 从分类同步审批流程到草稿
     * @param Request $request
     * @return \think\response\Json
     */
    public function syncApprovalFlow(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        // 兼容 JSON body 和 form-encoded
        $draftId = $request->param('draft_id', 0, 'intval');
        if ($draftId <= 0) {
            $rawContent = $request->getContent();
            $jsonBody = json_decode($rawContent, true);
            $draftId = isset($jsonBody['draft_id']) ? intval($jsonBody['draft_id']) : 0;
        }
        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $draft = (new DocDraftModel())->where('id', $draftId)->where('delete_time', null)->find();
        if (!$draft) {
            return json(['code' => 404, 'msg' => '草稿不存在']);
        }

        // 校验状态
        if (!in_array($draft['status'], ['draft', 'saved', 'withdrawn', 'rejected'])) {
            return json(['code' => 400, 'msg' => '当前状态不允许修改审批流程']);
        }

        $categoryId = $draft['category_id'];
        if (empty($categoryId)) {
            return json(['code' => 400, 'msg' => '请先选择文档分类']);
        }

        $model = new DocDraftModel();
        $flowData = $model->getCategoryApprovalFlow($categoryId);

        if (!$flowData) {
            return json(['code' => 400, 'msg' => '当前分类未配置审批流程']);
        }

        // 保存到草稿
        $draft->where('id', $draftId)->update([
            'custom_approval_flow' => json_encode($flowData, JSON_UNESCAPED_UNICODE),
        ]);

        // 记录审计日志
        DocDraftAuditModel::addLog(
            $draftId, 'edit_basic', '同步审批流程: 来源分类=' . $flowData['source_category_name'],
            '', json_encode($flowData, JSON_UNESCAPED_UNICODE),
            '', $this->getUserId(), $this->getRealname(),
            $draft['doc_code'], $draft['doc_version']
        );

        return json([
            'code' => 200,
            'msg' => '同步成功',
            'data' => $flowData,
        ]);
    }

    /**
     * 获取草稿当前审批流程（优先返回自定义，否则返回分类）
     * @param Request $request
     * @return \think\response\Json
     */
    public function getDraftApprovalFlow(Request $request)
    {
        $draftId = $request->param('draft_id', 0, 'intval');
        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $draft = (new DocDraftModel())->where('id', $draftId)->where('delete_time', null)->find();
        if (!$draft) {
            return json(['code' => 404, 'msg' => '草稿不存在']);
        }

        // 优先返回自定义流程
        if (!empty($draft['custom_approval_flow'])) {
            $flowData = json_decode($draft['custom_approval_flow'], true);
            if ($flowData && !empty($flowData['nodes'])) {
                // 同时获取分类原始流程作为对比参考
                $categoryFlow = null;
                if (!empty($draft['category_id'])) {
                    $model = new DocDraftModel();
                    $categoryFlow = $model->getCategoryApprovalFlow($draft['category_id']);
                }
                return json([
                    'code' => 200,
                    'msg' => 'success',
                    'data' => [
                        'custom_flow' => $flowData,
                        'category_flow' => $categoryFlow,
                        'is_customized' => !empty($flowData['is_customized']),
                    ],
                ]);
            }
        }

        // 没有自定义流程，返回分类默认流程
        if (!empty($draft['category_id'])) {
            $model = new DocDraftModel();
            $categoryFlow = $model->getCategoryApprovalFlow($draft['category_id']);
            if ($categoryFlow) {
                return json([
                    'code' => 200,
                    'msg' => 'success',
                    'data' => [
                        'custom_flow' => $categoryFlow,
                        'category_flow' => $categoryFlow,
                        'is_customized' => false,
                    ],
                ]);
            }
        }

        return json([
            'code' => 200,
            'msg' => '当前分类未配置审批流程',
            'data' => [
                'custom_flow' => null,
                'category_flow' => null,
                'is_customized' => false,
            ],
        ]);
    }

    /**
     * 保存草稿自定义审批流程
     * @param Request $request
     * @return \think\response\Json
     */
    public function saveDraftApprovalFlow(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $data = $request->post();
        $draftId = isset($data['draft_id']) ? intval($data['draft_id']) : 0;
        $flowData = isset($data['flow_data']) ? $data['flow_data'] : null;

        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }
        if (empty($flowData)) {
            return json(['code' => 400, 'msg' => '流程数据不能为空']);
        }

        $draft = (new DocDraftModel())->where('id', $draftId)->where('delete_time', null)->find();
        if (!$draft) {
            return json(['code' => 404, 'msg' => '草稿不存在']);
        }

        // 校验状态
        if (!in_array($draft['status'], ['draft', 'saved', 'withdrawn', 'rejected'])) {
            return json(['code' => 400, 'msg' => '当前状态不允许修改审批流程']);
        }

        // 如果 flow_data 是字符串，先解析验证格式
        if (is_string($flowData)) {
            $flowData = json_decode($flowData, true);
            if (!$flowData) {
                return json(['code' => 400, 'msg' => '流程数据格式错误']);
            }
        }

        // 校验节点数据
        if (empty($flowData['nodes']) || !is_array($flowData['nodes'])) {
            return json(['code' => 400, 'msg' => '流程节点不能为空']);
        }

        // 标记为已自定义
        $flowData['is_customized'] = true;

        // 重新编号节点顺序
        $order = 1;
        foreach ($flowData['nodes'] as &$node) {
            $node['node_order'] = $order++;
        }
        unset($node);

        // 保存到草稿
        $beforeFlow = $draft['custom_approval_flow'];
        $draft->where('id', $draftId)->update([
            'custom_approval_flow' => json_encode($flowData, JSON_UNESCAPED_UNICODE),
        ]);

        // 记录审计日志
        DocDraftAuditModel::addLog(
            $draftId, 'edit_basic', '保存自定义审批流程',
            $beforeFlow, json_encode($flowData, JSON_UNESCAPED_UNICODE),
            '', $this->getUserId(), $this->getRealname(),
            $draft['doc_code'], $draft['doc_version']
        );

        return json(['code' => 200, 'msg' => '保存成功', 'data' => $flowData]);
    }

    /**
     * 重置草稿流程为分类默认
     * @param Request $request
     * @return \think\response\Json
     */
    public function resetDraftApprovalFlow(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        // 兼容 JSON body 和 form-encoded
        $draftId = $request->param('draft_id', 0, 'intval');
        if ($draftId <= 0) {
            $rawContent = $request->getContent();
            $jsonBody = json_decode($rawContent, true);
            $draftId = isset($jsonBody['draft_id']) ? intval($jsonBody['draft_id']) : 0;
        }
        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $draft = (new DocDraftModel())->where('id', $draftId)->where('delete_time', null)->find();
        if (!$draft) {
            return json(['code' => 404, 'msg' => '草稿不存在']);
        }

        // 校验状态
        if (!in_array($draft['status'], ['draft', 'saved', 'withdrawn', 'rejected'])) {
            return json(['code' => 400, 'msg' => '当前状态不允许修改审批流程']);
        }

        if (empty($draft['category_id'])) {
            return json(['code' => 400, 'msg' => '请先选择文档分类']);
        }

        $model = new DocDraftModel();
        $categoryFlow = $model->getCategoryApprovalFlow($draft['category_id']);

        if (!$categoryFlow) {
            return json(['code' => 400, 'msg' => '当前分类未配置审批流程']);
        }

        // 重置为分类默认（is_customized = false）
        $beforeFlow = $draft['custom_approval_flow'];
        $draft->where('id', $draftId)->update([
            'custom_approval_flow' => json_encode($categoryFlow, JSON_UNESCAPED_UNICODE),
        ]);

        // 记录审计日志
        DocDraftAuditModel::addLog(
            $draftId, 'edit_basic', '重置审批流程为分类默认',
            $beforeFlow, json_encode($categoryFlow, JSON_UNESCAPED_UNICODE),
            '', $this->getUserId(), $this->getRealname(),
            $draft['doc_code'], $draft['doc_version']
        );

        return json([
            'code' => 200,
            'msg' => '已重置为分类默认流程',
            'data' => $categoryFlow,
        ]);
    }

    /**
     * 搜索已生效文档（用于关联文件选择）
     * @param Request $request
     * @return \think\response\Json
     */
    public function searchDocuments(Request $request)
    {
        $keyword = $request->param('keyword', '', 'trim');
        $limit = $request->param('limit', 10, 'intval');

        if (empty($keyword)) {
            return json(['code' => 200, 'data' => []]);
        }

        $list = Db::name('dms_doc_draft')
            ->where('status', 'effective')
            ->where('delete_time', null)
            ->where(function ($q) use ($keyword) {
                $q->where('doc_code', 'like', '%' . $keyword . '%')
                  ->whereOr('doc_name', 'like', '%' . $keyword . '%');
            })
            ->field('id, doc_code, doc_name, doc_version, category_name, doc_type, expected_effect_date')
            ->order('doc_code asc')
            ->limit($limit)
            ->select();

        return json(['code' => 200, 'data' => $list ?: []]);
    }

    /**
     * 添加关联文件
     * @param Request $request
     * @return \think\response\Json
     */
    public function addRelatedDoc(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $data = $request->post();
        $draftId = isset($data['draft_id']) ? intval($data['draft_id']) : 0;

        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        // 校验草稿存在且可编辑
        $draft = (new DocDraftModel())->where('id', $draftId)->where('delete_time', null)->find();
        if (!$draft) {
            return json(['code' => 404, 'msg' => '草稿不存在']);
        }
        if (!in_array($draft['status'], ['draft', 'saved', 'withdrawn', 'rejected'])) {
            return json(['code' => 400, 'msg' => '当前状态不允许编辑']);
        }

        // 校验必填字段
        $relatedType = isset($data['related_type']) ? trim($data['related_type']) : '';
        $relateLevel = isset($data['relate_level']) ? trim($data['relate_level']) : '';
        $relatedDocCode = isset($data['related_doc_code']) ? trim($data['related_doc_code']) : '';
        $relatedDocName = isset($data['related_doc_name']) ? trim($data['related_doc_name']) : '';
        $relatedDocId = isset($data['related_doc_id']) ? intval($data['related_doc_id']) : 0;

        if (empty($relateLevel)) {
            return json(['code' => 400, 'msg' => '请选择关联层级']);
        }
        // 校验关联层级合法性
        if (!isset(DocDraftRelatedModel::$relateLevelMap[$relateLevel])) {
            return json(['code' => 400, 'msg' => '关联层级不合法']);
        }
        if (empty($relatedType)) {
            return json(['code' => 400, 'msg' => '请选择关联类型']);
        }
        if (empty($relatedDocCode) && empty($relatedDocName)) {
            return json(['code' => 400, 'msg' => '请输入关联文件信息']);
        }

        // 校验关联类型合法性
        if (!isset(DocDraftRelatedModel::$relatedTypeMap[$relatedType])) {
            return json(['code' => 400, 'msg' => '关联类型不合法']);
        }

        // 不允许关联自己
        if ($relatedDocId > 0 && $relatedDocId === $draftId) {
            return json(['code' => 400, 'msg' => '不能关联文件自身']);
        }

        // 同一文件在同一层级下不允许重复关联
        if ($relatedDocId > 0) {
            $exists = (new DocDraftRelatedModel())
                ->where('draft_id', $draftId)
                ->where('related_doc_id', $relatedDocId)
                ->where('relate_level', $relateLevel)
                ->find();
            if ($exists) {
                return json(['code' => 400, 'msg' => '该文件已存在相同层级的关联记录']);
            }
        }

        // 回查被关联文件的实时信息，写入版本/状态快照
        $relatedDoc = null;
        if ($relatedDocId > 0) {
            $relatedDoc = Db::name('dms_doc_draft')
                ->where('id', $relatedDocId)
                ->where('delete_time', null)
                // expected_effect_date 必须一并查出，decorate() 依赖它渲染列表的「生效时间」列，
                // 漏查会导致新添加的这一行生效时间显示为空
                ->field('id, doc_code, doc_name, doc_version, status, expected_effect_date, category_name')
                ->find();
            if (!$relatedDoc) {
                return json(['code' => 404, 'msg' => '被关联文件不存在或已删除']);
            }
            // 以库中的编号/名称为准，防止前端传错
            $relatedDocCode = $relatedDoc['doc_code'];
            $relatedDocName = $relatedDoc['doc_name'];
        }

        // 插入关联记录
        $related = new DocDraftRelatedModel();
        $related->draft_id = $draftId;
        $related->related_doc_id = $relatedDocId > 0 ? $relatedDocId : null;
        $related->related_doc_code = $relatedDocCode;
        $related->related_doc_name = $relatedDocName;
        $related->related_doc_version = $relatedDoc ? $relatedDoc['doc_version'] : null;
        $related->related_doc_status = $relatedDoc ? $relatedDoc['status'] : null;
        $related->related_type = $relatedType;
        $related->relate_level = $relateLevel;

        if ($related->save()) {
            $row = $related->toArray();
            $docMap = $relatedDoc ? [$relatedDocId => $relatedDoc] : [];
            $row = (new DocDraftRelatedModel())->decorate($row, $docMap);

            DocDraftAuditModel::addLog(
                $draftId, 'edit_basic',
                '添加关联文件(' . $row['relate_level_text'] . '): ' . $relatedDocCode . ' ' . $relatedDocName,
                '', json_encode($row, JSON_UNESCAPED_UNICODE),
                '', $this->getUserId(), $this->getRealname(),
                $draft['doc_code'], $draft['doc_version']
            );

            return json(['code' => 200, 'msg' => '添加成功', 'data' => $row]);
        }

        return json(['code' => 500, 'msg' => '添加失败']);
    }

    /**
     * 获取关联文件图谱数据
     * GET /dms/doc_draft/getRelatedGraph?id=文档ID
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function getRelatedGraph(Request $request)
    {
        $draftId = (int) $request->param('id', 0, 'intval');
        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $draft = (new DocDraftModel())->where('id', $draftId)->where('delete_time', null)->find();
        if (!$draft) {
            return json(['code' => 404, 'msg' => '文档不存在']);
        }

        try {
            $data = (new DocDraftModel())->getRelatedGraphData($draftId);
            return json(['code' => 200, 'msg' => 'success', 'data' => $data]);
        } catch (\Exception $e) {
            Log::error('[DocDraft getRelatedGraph] ' . $e->getMessage());
            return json(['code' => 500, 'msg' => '获取关联图谱失败：' . $e->getMessage()]);
        }
    }

    /**
     * 获取关联文件列表明细（前端切回列表视图或状态校验时刷新）
     * GET /dms/doc_draft/getRelatedDocs?id=文档ID
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function getRelatedDocs(Request $request)
    {
        $draftId = (int) $request->param('id', 0, 'intval');
        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $list = (new DocDraftRelatedModel())->getListByDraft($draftId);
        return json(['code' => 200, 'msg' => 'success', 'data' => $list]);
    }

    /**
     * 移除关联文件
     * @param Request $request
     * @return \think\response\Json
     */
    public function removeRelatedDoc(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $data = $request->post();
        $id = isset($data['id']) ? intval($data['id']) : 0;

        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $related = (new DocDraftRelatedModel())->where('id', $id)->find();
        if (!$related) {
            return json(['code' => 404, 'msg' => '关联记录不存在']);
        }

        // 校验草稿可编辑
        $draft = (new DocDraftModel())->where('id', $related['draft_id'])->where('delete_time', null)->find();
        if (!$draft || !in_array($draft['status'], ['draft', 'saved', 'withdrawn', 'rejected'])) {
            return json(['code' => 400, 'msg' => '当前状态不允许编辑']);
        }

        $beforeInfo = $related['related_doc_code'] . ' ' . $related['related_doc_name'];

        if ($related->delete()) {
            DocDraftAuditModel::addLog(
                $related['draft_id'], 'edit_basic', '移除关联文件: ' . $beforeInfo,
                json_encode($related->toArray(), JSON_UNESCAPED_UNICODE), '',
                '', $this->getUserId(), $this->getRealname(),
                $draft['doc_code'], $draft['doc_version']
            );

            return json(['code' => 200, 'msg' => '移除成功']);
        }

        return json(['code' => 500, 'msg' => '移除失败']);
    }

    /**
     * 在生效文档末尾插入签批记录表格
     * 横向表头：部门、姓名、签名、日期
     * 纵向表头：起草、审核（review/qa_review）、批准
     * @param int $draftId 草稿ID
     */
    private function insertApprovalSignatureTable($draftId)
    {
        // 1. 获取草稿及docx路径
        $draft = Db::name('dms_doc_draft')->where('id', $draftId)->find();
        if (!$draft || empty($draft['work_file_path'])) {
            return;
        }

        $docxPath = ROOT_PATH . 'public' . $draft['work_file_path'];
        if (!file_exists($docxPath)) {
            \think\Log::error('签批记录: docx文件不存在: ' . $docxPath);
            return;
        }

        // 2. 查询所有已通过任务（含部门、姓名、签名图片）
        $tasks = Db::query(
            "SELECT t.node_type, t.handle_time, u.real_name, d.department_name, eu.signature_image
             FROM els_dms_doc_approval_task t
             LEFT JOIN els_tms_user u ON t.handler_id = u.id
             LEFT JOIN els_department d ON u.department_id = d.id
             LEFT JOIN els_user eu ON u.username = eu.username
             WHERE t.draft_id = ? AND t.status = 'passed'
             ORDER BY t.node_order ASC",
            [$draftId]
        );

        // 3. 按类型分组：draft→起草、review/qa_review→审核、approve→批准
        $groups = ['draft' => [], 'review' => [], 'approve' => []];
        foreach ($tasks as $task) {
            $type = $task['node_type'];
            if ($type === 'draft') {
                $groups['draft'][] = $task;
            } elseif (in_array($type, ['review', 'qa_review'])) {
                $groups['review'][] = $task;
            } elseif ($type === 'approve') {
                $groups['approve'][] = $task;
            }
            // effect 节点不加入签批表
        }

        // 4. 加载 docx 文件
        $phpWord = \PhpOffice\PhpWord\IOFactory::load($docxPath);
        $sections = $phpWord->getSections();
        if (empty($sections)) {
            return;
        }
        $section = end($sections);

        // 5. 添加分页符和标题
        $section->addPageBreak();
        $section->addText('签批记录', [
            'bold' => true,
            'size' => 14,
            'name' => '宋体',
        ]);

        // 6. 创建签批表格（4列：部门/姓名/签名/日期）
        $table = $section->addTable([
            'borderSize'  => 6,
            'borderColor' => '000000',
            'cellMargin'  => 40,
            'width'       => 9000,
            'unit'        => \PhpOffice\PhpWord\Style\Table::WIDTH_TWIP,
        ]);

        $cellBaseStyle = ['valign' => 'center'];
        $headerFont    = ['bold' => true, 'size' => 10, 'name' => '宋体'];
        $normalFont    = ['size' => 10, 'name' => '宋体'];

        // 表头行
        $table->addRow(380);
        foreach (['部门', '姓名', '签名', '日期'] as $h) {
            $cell = $table->addCell(2250, array_merge($cellBaseStyle, ['bgColor' => 'D9E2F3']));
            $cell->addText($h, $headerFont, ['alignment' => 'center']);
        }

        // 数据行：起草 / 审核 / 批准（每组按人数展开多行，标签仅显示在首行）
        $rowConfig = [
            'draft'   => ['label' => '起草', 'height' => 800],
            'review'  => ['label' => '审核', 'height' => 800],
            'approve' => ['label' => '批准', 'height' => 800],
        ];

        foreach ($rowConfig as $key => $cfg) {
            $group   = $groups[$key];
            $entries = !empty($group) ? $group : [null];

            foreach ($entries as $idx => $task) {
                $isFirst = ($idx === 0);
                $table->addRow($cfg['height']);

                // —— 部门列 ——
                $deptCell = $table->addCell(2250, $cellBaseStyle);
                if ($isFirst) {
                    if ($task) {
                        $deptCell->addText($task['department_name'] ?: '', $normalFont, ['alignment' => 'center']);
                    }
                    $deptCell->addText('(' . $cfg['label'] . ')', [
                        'size' => 9, 'name' => '宋体', 'color' => '666666',
                    ], ['alignment' => 'center']);
                } elseif ($task) {
                    // 后续行仅显示部门名称（无标签）
                    $deptCell->addText($task['department_name'] ?: '', $normalFont, ['alignment' => 'center']);
                }

                // —— 姓名列 ——
                $nameCell = $table->addCell(2250, $cellBaseStyle);
                $nameCell->addText($task ? ($task['real_name'] ?: '') : '', $normalFont, ['alignment' => 'center']);

                // —— 签名图片列 ——
                $sigCell = $table->addCell(2250, $cellBaseStyle);
                if ($task && !empty($task['signature_image'])) {
                    $sigFullPath = ROOT_PATH . 'public' . $task['signature_image'];
                    if (file_exists($sigFullPath)) {
                        try {
                            $sigCell->addImage($sigFullPath, [
                                'width'  => 80,
                                'align'  => 'center',
                                'wrappingStyle' => 'inline',
                            ]);
                        } catch (\Exception $e) {
                            \think\Log::error('签批记录: 签名图片插入失败: ' . $e->getMessage());
                        }
                    }
                }

                // —— 日期列 ——
                $dateCell = $table->addCell(2250, $cellBaseStyle);
                $dateStr = '';
                if ($task && !empty($task['handle_time'])) {
                    $ts = strtotime($task['handle_time']);
                    $dateStr = $ts ? date('Y-m-d', $ts) : '';
                }
                $dateCell->addText($dateStr, $normalFont, ['alignment' => 'center']);
            }
        }

        // 7. 安全保存：先备份 → 写临时文件 → 验证 ZIP 完整性 → 替换原文件
        $backupPath = $docxPath . '.bak_' . date('YmdHis');
        copy($docxPath, $backupPath);

        $tmpPath = $docxPath . '.tmp_' . getmypid();
        $writer  = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007');
        $writer->save($tmpPath);

        // 验证 ZIP 结构：docx 必须包含 [Content_Types].xml，缺失说明写入过程已损坏
        $verifyZip = new \ZipArchive();
        $canOpen   = $verifyZip->open($tmpPath) === true;
        $hasTypes  = $canOpen && ($verifyZip->locateName('[Content_Types].xml') !== false);
        if ($canOpen) {
            $verifyZip->close();
        }

        if (!$hasTypes) {
            // ZIP 损坏：删除临时文件，用备份恢复原文件
            @unlink($tmpPath);
            copy($backupPath, $docxPath);
            throw new \Exception(
                'docx 写入后 ZIP 验证失败，已从备份恢复原文件 (backup=' . basename($backupPath) . ')'
            );
        }

        // ZIP 验证通过，替换原文件（同目录 rename 在 Windows/Linux 均为原子操作）
        if (!@rename($tmpPath, $docxPath)) {
            // rename 失败（罕见，跨卷等），改用 copy+unlink
            copy($tmpPath, $docxPath);
            @unlink($tmpPath);
        }

        \think\Log::info('签批记录表格插入成功: draft_id=' . $draftId);
    }
}
