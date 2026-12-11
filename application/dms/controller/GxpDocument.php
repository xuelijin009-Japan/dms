<?php
namespace app\dms\controller;

use think\Request;
use think\Db;
use app\dms\model\GxpDocumentModel;
use app\dms\model\DocCategoryModel;
use app\dms\model\DocDraftModel;
use app\dms\model\DocDraftAttachmentModel;
use app\dms\model\DocDraftAuditModel;
use app\dms\service\DocShareFlowService;

/**
 * GxP文档管理控制器
 * 展示已生效的文档列表，右侧展示文档分类树形菜单
 * Class GxpDocument
 * @package app\dms\controller
 */
class GxpDocument extends Base
{
    /**
     * GxP文档列表页面
     */
    public function index()
    {
        return $this->fetch('gxp_document/index');
    }

    /**
     * GxP文档详情页面（独立页面查看）
     */
    public function detail()
    {
        $id = input('id', 0, 'intval');
        if ($id <= 0) {
            $this->error('参数错误');
        }
        return $this->fetch('gxp_document/detail', ['doc_id' => $id]);
    }

    /**
     * 获取已生效文档列表（分页+筛选）
     * @param Request $request
     * @return \think\response\Json
     */
    public function getList(Request $request)
    {
        $page = $request->param('page', 1, 'intval');
        $limit = $request->param('limit', 15, 'intval');

        $params = [
            'keyword' => $request->param('keyword', '', 'trim'),
            'category_id' => $request->param('category_id', 0, 'intval'),
            'doc_type' => $request->param('doc_type', '', 'trim'),
            'security_level' => $request->param('security_level', '', 'trim'),
            'effective_date_start' => $request->param('effective_date_start', '', 'trim'),
            'effective_date_end' => $request->param('effective_date_end', '', 'trim'),
            'drafter_name' => $request->param('drafter_name', '', 'trim'),
            'drafter_dept_name' => $request->param('drafter_dept_name', '', 'trim'),
        ];

        $model = new GxpDocumentModel();
        $result = $model->getEffectiveList($params, $page, $limit);

        return json([
            'code' => 200,
            'msg' => 'success',
            'data' => $result,
        ]);
    }

    /**
     * 获取文档分类树数据（复用DocCategoryModel）
     * @param Request $request
     * @return \think\response\Json
     */
    public function getTree(Request $request)
    {
        $keyword = $request->param('keyword', '', 'trim');

        $model = new DocCategoryModel();
        $tree = $model->getTreeData($keyword, 1); // 仅获取启用状态的分类

        // 为每个分类节点附加生效文档数量
        $tree = $this->attachEffectiveCount($tree);

        return json([
            'code' => 200,
            'msg' => 'success',
            'data' => $tree,
        ]);
    }

    /**
     * 获取文档详情（只读查看）
     * @param Request $request
     * @return \think\response\Json
     */
    public function getDetail(Request $request)
    {
        $id = $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model = new GxpDocumentModel();
        $detail = $model->getEffectiveDetail($id);

        if (!$detail) {
            return json(['code' => 404, 'msg' => '文档不存在或尚未生效']);
        }

        return json([
            'code' => 200,
            'msg' => 'success',
            'data' => $detail,
        ]);
    }

    /**
     * 下载文档附件
     * @param Request $request
     * @return \think\response\Json|\think\response\File
     */
    public function download(Request $request)
    {
        $attachmentId = $request->param('attachment_id', 0, 'intval');
        if ($attachmentId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $attachment = Db::name('dms_doc_draft_attachment')
            ->where('id', $attachmentId)
            ->where('delete_time', null)
            ->find();

        if (!$attachment) {
            return json(['code' => 404, 'msg' => '附件不存在']);
        }

        // 验证该附件属于已生效文档
        $draft = Db::name('dms_doc_draft')
            ->where('id', $attachment['draft_id'])
            ->where('status', 'effective')
            ->where('delete_time', null)
            ->find();

        if (!$draft) {
            return json(['code' => 403, 'msg' => '无权下载此附件']);
        }

        // 废止流程中的文件不允许下载：
        // 提交废止后该文件进入纸质副本回收环节，若仍可下载会不断产生新副本，
        // 回收无法闭环。这里与「文件废止」页保持同一拒绝口径（双端一致）。
        if (\app\dms\service\DocAbolishFlowService::isDocFrozen((int) $draft['id'])) {
            return json([
                'code' => 403,
                'msg'  => '该文件处于废止流程中（或已废止），不允许下载',
            ]);
        }

        $filePath = ROOT_PATH . 'public' . DS . $attachment['file_path'];
        if (!file_exists($filePath)) {
            return json(['code' => 404, 'msg' => '文件不存在']);
        }

        return download($filePath, $attachment['original_filename']);
    }

    /**
     * 获取文档简单列表（仅供下拉选择使用）
     * @return \think\response\Json
     */
    public function getSimpleList()
    {
        $query = Db::name('dms_doc_draft')
            ->where('status', 'effective')
            ->whereNull('delete_time');

        // 已废止文件不再作为可选项（与 GxP 列表口径一致）
        try {
            $abolished = Db::table('els_dms_doc_abolish')
                ->where('status', 'abolished')
                ->whereNull('delete_time')
                ->column('draft_id');
            $abolished = array_values(array_unique(array_filter(array_map('intval', $abolished ?: []))));
            if (!empty($abolished)) {
                $query->whereNotIn('id', $abolished);
            }
        } catch (\Exception $e) {
            // 废止功能未启用时不影响原下拉
        }

        $list = $query->field('id, doc_code, doc_name as document_name')
            ->order('doc_name')
            ->select();
        return json(['code' => 200, 'data' => $list ?: []]);
    }

    /**
     * 获取文档类型列表（去重，用于筛选下拉）
     * @return \think\response\Json
     */
    public function getDocTypes()
    {
        $model = new GxpDocumentModel();
        $types = $model->getDocTypeList();

        return json([
            'code' => 200,
            'msg' => 'success',
            'data' => $types ?: [],
        ]);
    }

    /**
     * 导出已生效文档列表
     * @param Request $request
     * @return \think\response\Json
     */
    public function exportExcel(Request $request)
    {
        $params = [
            'keyword' => $request->param('keyword', '', 'trim'),
            'category_id' => $request->param('category_id', 0, 'intval'),
            'doc_type' => $request->param('doc_type', '', 'trim'),
            'security_level' => $request->param('security_level', '', 'trim'),
            'effective_date_start' => $request->param('effective_date_start', '', 'trim'),
            'effective_date_end' => $request->param('effective_date_end', '', 'trim'),
        ];

        $model = new GxpDocumentModel();
        // 导出时不分页，获取全部数据
        $result = $model->getEffectiveList($params, 1, 10000);

        $list = $result['list'];
        if (empty($list)) {
            return json(['code' => 400, 'msg' => '没有符合条件的数据可导出']);
        }

        // 构建CSV内容
        $header = ['文档编号', '文档名称', '文档分类', '版本', '文档类型', '密级', '生效日期', '起草人', '起草部门', '状态'];
        $rows = [];
        foreach ($list as $item) {
            $rows[] = [
                $item['doc_code'],
                $item['doc_name'],
                $item['category_name'],
                $item['doc_version'],
                $item['doc_type'],
                $item['security_level_text'],
                $item['expected_effect_date'],
                $item['drafter_name'],
                $item['drafter_dept_name'],
                $item['status_text'],
            ];
        }

        // 输出CSV
        $filename = 'GxP生效文档_' . date('YmdHis') . '.csv';
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . iconv('UTF-8', 'GBK//IGNORE', $filename) . '"');

        $output = fopen('php://output', 'w');
        // BOM头，确保Excel正确识别UTF-8
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, $header);
        foreach ($rows as $row) {
            fputcsv($output, $row);
        }
        fclose($output);
        exit;
    }

    /**
     * 为分类树节点附加生效文档数量
     * @param array $tree 树形数据
     * @return array
     */
    private function attachEffectiveCount($tree)
    {
        // 到期待复审的文档已从 GxP 列表隐藏，树节点计数同样剔除，保持口径一致
        $dueReview = \app\dms\service\DocReviewService::dueReviewDocIds();

        foreach ($tree as &$node) {
            // 统计该分类（含子分类）下的生效文档数量
            $categoryIds = $this->getCategoryIdsRecursive($node);
            $query = Db::name('dms_doc_draft')
                ->whereIn('category_id', $categoryIds)
                ->where('status', 'effective')
                ->where('delete_time', null);
            if (!empty($dueReview)) {
                $query->whereNotIn('id', $dueReview);
            }
            $node['file_count'] = $query->count();

            if (!empty($node['children'])) {
                $node['children'] = $this->attachEffectiveCount($node['children']);
            }
        }
        return $tree;
    }

    /**
     * 递归获取分类及其所有子分类的ID
     * @param array $node 分类节点
     * @return array
     */
    private function getCategoryIdsRecursive($node)
    {
        $ids = [$node['id']];
        if (!empty($node['children'])) {
            foreach ($node['children'] as $child) {
                $ids = array_merge($ids, $this->getCategoryIdsRecursive($child));
            }
        }
        return $ids;
    }

    // ========================================================================
    // 文档修订功能
    // ========================================================================

    /**
     * 文档修订页面
     */
    public function revision()
    {
        $id = input('id', 0, 'intval');
        if ($id <= 0) {
            $this->error('参数错误');
        }
        return $this->fetch('gxp_document/revision', ['doc_id' => $id]);
    }

    /**
     * 创建修订草稿
     * POST /dms/gxp_document/createRevision
     * @param Request $request
     * @return \think\response\Json
     */
    public function createRevision(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $sourceId = $request->post('source_id', 0, 'intval');
        if ($sourceId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        // 验证源文档存在且已生效
        $source = Db::name('dms_doc_draft')
            ->where('id', $sourceId)
            ->where('delete_time', null)
            ->find();

        if (!$source) {
            return json(['code' => 404, 'msg' => '源文档不存在']);
        }

        if ($source['status'] !== 'effective') {
            return json(['code' => 400, 'msg' => '只有已生效的文档才能修订']);
        }

        // 检查是否已有未完成的修订（避免重复创建）
        $existingRevision = Db::name('dms_doc_draft')
            ->where('copy_from_id', $sourceId)
            ->where('create_method', 'revision')
            ->where('delete_time', null)
            ->whereIn('status', ['draft', 'saved', 'pending_review', 'reviewing', 'withdrawn', 'rejected'])
            ->find();

        if ($existingRevision) {
            return json([
                'code' => 400,
                'msg' => '该文档已有进行中的修订（ID: ' . $existingRevision['id'] . '，状态: ' . (isset(DocDraftModel::$statusMap[$existingRevision['status']]) ? DocDraftModel::$statusMap[$existingRevision['status']] : $existingRevision['status']) . '），请先完成或取消现有修订',
                'data' => ['existing_id' => $existingRevision['id']]
            ]);
        }

        // 自动升版
        $newVersion = GxpDocumentModel::incrementVersion($source['doc_version']);

        Db::startTrans();
        try {
            // 1. 创建新草稿记录
            $newDraft = new DocDraftModel();
            $newDraft->doc_name = $source['doc_name'];
            $newDraft->doc_code = $source['doc_code']; // 保留原编号
            $newDraft->doc_version = $newVersion;
            $newDraft->category_id = $source['category_id'];
            $newDraft->category_name = $source['category_name'];
            $newDraft->doc_type = $source['doc_type'];
            $newDraft->security_level = $source['security_level'];
            $newDraft->owner_dept_id = $source['owner_dept_id'];
            $newDraft->owner_dept_name = $source['owner_dept_name'];
            $newDraft->apply_dept = $source['apply_dept'];
            $newDraft->apply_position = $source['apply_position'];
            $newDraft->apply_product = $source['apply_product'];
            $newDraft->apply_area = $source['apply_area'];
            $newDraft->apply_equipment = $source['apply_equipment'];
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
            $newDraft->expected_effect_date = null; // 修订时清空预计生效日期
            $newDraft->need_training = $source['need_training'];
            $newDraft->need_periodic_review = $source['need_periodic_review'];
            $newDraft->review_cycle = $source['review_cycle'];
            $newDraft->retention_period = $source['retention_period'];
            $newDraft->allow_print = $source['allow_print'];
            $newDraft->allow_download = $source['allow_download'];
            $newDraft->remark = $source['remark'];
            $newDraft->electronic_dept = $source['electronic_dept'];
            $newDraft->paper_dept_list = $source['paper_dept_list'];
            $newDraft->status = 'draft';
            $newDraft->template_id = $source['template_id'];
            $newDraft->template_name = $source['template_name'];
            $newDraft->copy_from_id = $sourceId;
            $newDraft->create_method = 'revision';
            $newDraft->create_user_id = $this->getUserId();
            $newDraft->last_save_time = date('Y-m-d H:i:s');
            $newDraft->custom_approval_flow = $source['custom_approval_flow'];
            $newDraft->save();

            $newId = $newDraft->id;

            // 2. 复制正文内容
            $sourceContent = Db::name('dms_doc_draft_content')
                ->where('draft_id', $sourceId)
                ->find();
            if ($sourceContent) {
                Db::name('dms_doc_draft_content')->insert([
                    'draft_id' => $newId,
                    'content_type' => $sourceContent['content_type'],
                    'content_body' => $sourceContent['content_body'],
                    'content_hash' => $sourceContent['content_hash'],
                    'word_count' => $sourceContent['word_count'],
                    'create_time' => date('Y-m-d H:i:s'),
                ]);
            }

            // 3. 复制附件
            $attachments = Db::name('dms_doc_draft_attachment')
                ->where('draft_id', $sourceId)
                ->where('delete_time', null)
                ->select();
            foreach ($attachments as $att) {
                Db::name('dms_doc_draft_attachment')->insert([
                    'draft_id' => $newId,
                    'attachment_name' => $att['attachment_name'],
                    'attachment_type' => $att['attachment_type'],
                    'attachment_desc' => $att['attachment_desc'],
                    'file_path' => $att['file_path'],
                    'original_filename' => $att['original_filename'],
                    'file_extension' => $att['file_extension'],
                    'file_size' => $att['file_size'],
                    'version' => $att['version'],
                    'sort_order' => $att['sort_order'],
                    'upload_user_id' => $this->getUserId(),
                    'upload_username' => $this->getRealname(),
                    'create_time' => date('Y-m-d H:i:s'),
                ]);
            }

            // 4. 复制关联文件
            $relatedDocs = Db::name('dms_doc_draft_related')
                ->where('draft_id', $sourceId)
                ->select();
            foreach ($relatedDocs as $rel) {
                Db::name('dms_doc_draft_related')->insert([
                    'draft_id' => $newId,
                    'related_doc_id' => $rel['related_doc_id'],
                    'related_doc_code' => $rel['related_doc_code'],
                    'related_doc_name' => $rel['related_doc_name'],
                    'related_doc_version' => $rel['related_doc_version'],
                    'related_doc_status' => $rel['related_doc_status'],
                    'related_type' => $rel['related_type'],
                    'relate_reason' => $rel['relate_reason'],
                    'create_time' => date('Y-m-d H:i:s'),
                ]);
            }

            // 5. 记录审计日志
            DocDraftAuditModel::addLog(
                $newId, 'create_draft', '创建修订草稿: 来源ID=' . $sourceId . ', 版本 ' . $source['doc_version'] . ' → ' . $newVersion,
                '', json_encode(['source_id' => $sourceId, 'old_version' => $source['doc_version'], 'new_version' => $newVersion], JSON_UNESCAPED_UNICODE),
                '', $this->getUserId(), $this->getRealname(),
                $source['doc_code'], $newVersion
            );

            // 6. 复制工作文件（.docx）用于 Collabora 编辑器
            if (!empty($source['work_file_path'])) {
                $srcFile = ROOT_PATH . 'public' . $source['work_file_path'];
                if (file_exists($srcFile)) {
                    $copyDir = ROOT_PATH . 'public' . DS . 'uploads' . DS . 'dms' . DS . 'drafts' . DS . $newId . DS;
                    if (!is_dir($copyDir)) mkdir($copyDir, 0755, true);
                    $ext = pathinfo($srcFile, PATHINFO_EXTENSION);
                    $newFileName = 'draft_' . $newId . '_' . time() . '.' . $ext;
                    $newFilePath = $copyDir . $newFileName;
                    $newRelPath = '/uploads/dms/drafts/' . $newId . '/' . $newFileName;
                    if (@copy($srcFile, $newFilePath)) {
                        Db::name('dms_doc_draft')->where('id', $newId)->update(['work_file_path' => $newRelPath]);
                    }
                }
            }

            Db::commit();

            return json([
                'code' => 200,
                'msg' => '修订草稿创建成功，版本已升为 ' . $newVersion,
                'data' => [
                    'id' => $newId,
                    'source_id' => $sourceId,
                    'old_version' => $source['doc_version'],
                    'new_version' => $newVersion,
                ]
            ]);

        } catch (\Exception $e) {
            Db::rollback();
            return json(['code' => 500, 'msg' => '创建修订草稿失败: ' . $e->getMessage()]);
        }
    }

    /**
     * 获取文档版本历史（同编号的所有版本）
     * GET /dms/gxp_document/getVersionHistory?doc_code=xxx
     * @param Request $request
     * @return \think\response\Json
     */
    public function getVersionHistory(Request $request)
    {
        $docCode = $request->param('doc_code', '', 'trim');
        $currentId = $request->param('current_id', 0, 'intval');

        if (empty($docCode)) {
            return json(['code' => 400, 'msg' => '缺少文档编号参数']);
        }

        $versions = Db::name('dms_doc_draft')
            ->where('doc_code', $docCode)
            ->where('delete_time', null)
            ->where('id', '<>', $currentId ?: 0)
            ->field('id, doc_code, doc_version, status, expected_effect_date, drafter_name, drafter_dept_name, create_time, create_method')
            ->order('create_time desc')
            ->select();

        // 格式化
        foreach ($versions as &$v) {
            $v['status_text'] = isset(DocDraftModel::$statusMap[$v['status']])
                ? DocDraftModel::$statusMap[$v['status']]
                : $v['status'];
            $v['create_method_text'] = isset(DocDraftModel::$createMethodMap[$v['create_method']])
                ? DocDraftModel::$createMethodMap[$v['create_method']]
                : ($v['create_method'] ?: '-');
        }

        return json([
            'code' => 200,
            'msg' => 'success',
            'data' => $versions ?: [],
        ]);
    }

    /**
     * 获取指定版本的正文内容（用于版本比对）
     * GET /dms/gxp_document/getVersionContent?draft_id=1
     * @param Request $request
     * @return \think\response\Json
     */
    public function getVersionContent(Request $request)
    {
        $draftId = $request->param('draft_id', 0, 'intval');
        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        // 获取正文内容
        $content = Db::name('dms_doc_draft_content')
            ->where('draft_id', $draftId)
            ->find();

        // 获取草稿基本信息
        $draft = Db::name('dms_doc_draft')
            ->where('id', $draftId)
            ->where('delete_time', null)
            ->field('id, doc_name, doc_code, doc_version, status, drafter_name')
            ->find();

        if (!$draft) {
            return json(['code' => 404, 'msg' => '文档不存在']);
        }

        $html = '';
        if ($content && !empty($content['content_body'])) {
            $html = $content['content_body'];
        } else {
            // 尝试从 docx 文件提取
            $fullDraft = Db::name('dms_doc_draft')->where('id', $draftId)->find();
            if ($fullDraft && !empty($fullDraft['work_file_path'])) {
                $fullPath = ROOT_PATH . 'public' . $fullDraft['work_file_path'];
                if (file_exists($fullPath)) {
                    try {
                        $phpWord = \PhpOffice\PhpWord\IOFactory::load($fullPath);
                        $htmlWriter = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'HTML');
                        ob_start();
                        $htmlWriter->save('php://output');
                        $rawHtml = ob_get_clean();
                        if (preg_match('/<body[^>]*>(.*?)<\/body>/is', $rawHtml, $matches)) {
                            $html = trim($matches[1]);
                        }
                    } catch (\Exception $e) {
                        // 静默失败
                    }
                }
            }
        }

        return json([
            'code' => 200,
            'msg' => 'success',
            'data' => [
                'draft' => $draft,
                'content_html' => $html,
            ],
        ]);
    }

    /**
     * 获取文档关联文件图谱数据（AntV G6 格式）
     * GET /dms/gxp_document/getRelatedGraph?id=1
     */
    public function getRelatedGraph()
    {
        try {
            $id = input('id', 0, 'intval');
            if (!$id) {
                return json(['code' => 400, 'msg' => '缺少文档ID参数']);
            }

            $model = new GxpDocumentModel();
            $data = $model->getRelatedGraphData($id);

            return json(['code' => 200, 'msg' => 'success', 'data' => $data]);
        } catch (\Exception $e) {
            return json(['code' => 500, 'msg' => '获取关联图谱失败：' . $e->getMessage()]);
        }
    }

    // ========================================================================
    // 文件外部分享（审批流 WF202612020001）
    //   分享 → 审批通过后上传七牛云并生成一次性链接 → 按钮变为「复制链接」
    //   链接被外部人员提取一次后，密码失效、对象存储文件删除
    // ========================================================================

    /**
     * 查询文档的分享状态（详情页按钮据此决定显示「分享」还是「复制链接」）
     * GET /dms/gxp_document/get_share_state?id=1
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function getShareState(Request $request)
    {
        $docId = (int) $request->param('id', 0, 'intval');
        if ($docId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $draft = $this->findEffectiveDoc($docId);
        if (!$draft) {
            return json(['code' => 404, 'msg' => '文档不存在或尚未生效']);
        }

        try {
            $state = DocShareFlowService::detailState($docId);
        } catch (\Exception $e) {
            \think\Log::error('[GxpDocument getShareState] ' . $e->getMessage());
            return json(['code' => 500, 'msg' => '读取分享状态失败：' . $e->getMessage()]);
        }

        // 当前用户在该分享流程上的待办（申请人本身也是审批人时，可直接在详情页处理）
        $myTask = null;
        if ($state['status'] === DocShareFlowService::SHARE_APPLYING) {
            $instance = DocShareFlowService::runningInstance($docId);
            if ($instance && (int) $instance['current_node_id'] > 0) {
                $task = Db::name('workflow_task')
                    ->where('instance_id', (int) $instance['id'])
                    ->where('node_id', (int) $instance['current_node_id'])
                    ->where('assignee_id', $this->getUserId())
                    ->where('status', 'pending')
                    ->find();
                if ($task) {
                    $node = Db::name('workflow_node')->where('id', (int) $task['node_id'])->find();
                    $myTask = [
                        'task_id'       => (int) $task['id'],
                        'node_name'     => $node ? $node['node_name'] : '',
                        'instance_code' => $instance['instance_code'],
                    ];
                }
            }
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => array_merge($state, [
                'my_task'       => $myTask,
                'workflow_code' => DocShareFlowService::WORKFLOW_CODE,
            ]),
        ]);
    }

    /**
     * 发起分享申请（点击「分享」按钮）
     * POST /dms/gxp_document/apply_share { id }
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function applyShare(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $docId = (int) $request->param('id', 0, 'intval');
        if ($docId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $draft = $this->findEffectiveDoc($docId);
        if (!$draft) {
            return json(['code' => 404, 'msg' => '文档不存在或尚未生效']);
        }

        try {
            $result = DocShareFlowService::startShareApply(
                $draft,
                $this->getUserId(),
                $this->getRealname() ?: $this->getUsername()
            );
        } catch (\Exception $e) {
            \think\Log::error('[GxpDocument applyShare] ' . $e->getMessage());
            return json(['code' => 500, 'msg' => '发起分享申请失败：' . $e->getMessage()]);
        }

        // 附带最新状态，前端据此直接刷新按钮态
        if ($result['code'] === 200) {
            $result['data']['state'] = DocShareFlowService::detailState($docId);
        }

        return json($result);
    }

    /**
     * 生成「复制链接」文案
     * GET /dms/gxp_document/get_share_text?id=1
     *
     * 文案：{分享人}给您共享了一个文件{文件名}；下载链接为：{地址}，提取密码为{6位密码}，请尽快打开；只允许下载一次。
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function getShareText(Request $request)
    {
        $docId = (int) $request->param('id', 0, 'intval');
        if ($docId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $draft = $this->findEffectiveDoc($docId);
        if (!$draft) {
            return json(['code' => 404, 'msg' => '文档不存在或尚未生效']);
        }

        try {
            return json(DocShareFlowService::copyPayload($docId));
        } catch (\Exception $e) {
            \think\Log::error('[GxpDocument getShareText] ' . $e->getMessage());
            return json(['code' => 500, 'msg' => '生成分享文案失败：' . $e->getMessage()]);
        }
    }

    /**
     * 分享审批处理（详情页直接处理自己的待办）
     * POST /dms/gxp_document/approval { task_id, action(pass|reject), opinion }
     *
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

        $result = DocShareFlowService::handleTask(
            $taskId,
            $this->getUserId(),
            $this->getRealname() ?: $this->getUsername(),
            $action,
            $opinion
        );

        return json($result);
    }

    /**
     * 读取已生效文档（分享相关接口共用）
     *
     * @param int $docId
     * @return array|null
     */
    private function findEffectiveDoc($docId)
    {
        return Db::name('dms_doc_draft')
            ->where('id', (int) $docId)
            ->where('status', 'effective')
            ->whereNull('delete_time')
            ->find() ?: null;
    }
}