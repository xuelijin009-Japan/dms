<?php
namespace app\dms\model;

use think\Model;
use think\Db;

/**
 * 文档起草主表模型
 * Class DocDraftModel
 * @package app\dms\model
 */
class DocDraftModel extends Model
{
    // 设置当前模型对应的完整数据表名称
    protected $table = 'els_dms_doc_draft';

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
        'category_id' => 'integer',
        'owner_dept_id' => 'integer',
        'drafter_id' => 'integer',
        'drafter_dept_id' => 'integer',
        'need_training' => 'integer',
        'need_periodic_review' => 'integer',
        'review_cycle' => 'integer',
        'retention_period' => 'integer',
        'allow_print' => 'integer',
        'allow_download' => 'integer',
        'template_id' => 'integer',
        'copy_from_id' => 'integer',
        'approval_flow_id' => 'integer',
        'create_user_id' => 'integer',
    ];

    // 状态映射
    const STATUS_DRAFT = 'draft';
    const STATUS_SAVED = 'saved';
    const STATUS_PENDING_SUBMIT = 'pending_submit';
    const STATUS_PENDING_REVIEW = 'pending_review';
    const STATUS_REVIEWING = 'reviewing';
    const STATUS_WITHDRAWN = 'withdrawn';
    const STATUS_DELETED = 'deleted';
    const STATUS_REJECTED = 'rejected';
    const STATUS_APPROVED = 'approved';
    const STATUS_EFFECTIVE = 'effective';
    const STATUS_PENDING_TRAINING = 'pending_training';

    // 状态中文映射
    public static $statusMap = [
        'draft' => '草稿',
        'saved' => '已保存',
        'pending_submit' => '待提交',
        'pending_review' => '待审核',
        'reviewing' => '审核中',
        'approved' => '已批准',
        'effective' => '已生效',
        'pending_training' => '待培训',
        'withdrawn' => '已撤回',
        'deleted' => '已删除',
        'rejected' => '已驳回',
    ];

    // 创建方式映射
    public static $createMethodMap = [
        'new' => '基于模板新建',
        'upload' => '上传本地文件',
        'copy' => '复制已有文件',
        'revision' => '历史版本修订',
        'external' => '外来文件转化',
        'qms_trigger' => 'QMS流程触发',
        'ai' => 'AI辅助生成',
    ];

    /**
     * 获取草稿列表（分页+筛选）
     * @param array $params 查询参数
     * @param int $page 页码
     * @param int $limit 每页条数
     * @return array
     */
    public function getList($params = [], $page = 1, $limit = 15)
    {
        // 统计与取列表必须各用一份独立的查询构造器：
        // TP5 中 count() 会在同一 Query 对象上改写字段与绑定参数，若复用该对象再 select()，
        // 条件会整体失效、返回未过滤的全表数据。这里显式重建，避免列表与总数口径不一致。
        $total = $this->buildListQuery($params)->count();

        $list = $this->buildListQuery($params)
                     ->order('create_time', 'desc')
                     ->page($page, $limit)
                     ->select();

        // 格式化列表数据
        $result = [];
        foreach ($list as $item) {
            $row = $item->toArray();
            $row['status_text'] = isset(self::$statusMap[$row['status']]) ? self::$statusMap[$row['status']] : $row['status'];
            $row['create_method_text'] = isset(self::$createMethodMap[$row['create_method']]) ? self::$createMethodMap[$row['create_method']] : $row['create_method'];
            $row['need_training_text'] = $row['need_training'] ? '是' : '否';
            $row['need_periodic_review_text'] = $row['need_periodic_review'] ? '是' : '否';
            $result[] = $row;
        }

        return [
            'list' => $result,
            'total' => $total
        ];
    }

    /**
     * 构建草稿箱列表的查询条件（每次调用返回全新的 Query 对象）
     *
     * 单独抽出的原因：TP5 的 count() 会改写同一个 Query 实例的字段与绑定参数，
     * 若「统计总数」与「取分页数据」共用一个对象，后者的 where 条件会整体失效。
     * 因此两个环节各自调用一次本方法，保证条件完全一致且互不干扰。
     *
     * @param array $params 查询参数
     * @return \think\db\Query
     */
    private function buildListQuery($params = [])
    {
        $query = $this->where('delete_time', null);

        // 草稿箱只展示流程未走完的文件：已生效文件由「GxP 文档」模块统一查阅，
        // 这里排除，避免同一份文件在两个模块重复出现、造成「到底以哪份为准」的歧义。
        $query->where('status', '<>', 'effective');

        // 文件名称模糊搜索
        if (!empty($params['doc_name'])) {
            $query->where('doc_name', 'like', '%' . $params['doc_name'] . '%');
        }

        // 文件编号精确/模糊搜索
        if (!empty($params['doc_code'])) {
            $query->where('doc_code', 'like', '%' . $params['doc_code'] . '%');
        }

        // 文档分类筛选
        if (!empty($params['category_id'])) {
            $query->where('category_id', intval($params['category_id']));
        }

        // 文件类型筛选
        if (!empty($params['doc_type'])) {
            $query->where('doc_type', $params['doc_type']);
        }

        // 起草人筛选
        if (!empty($params['drafter_name'])) {
            $query->where('drafter_name', 'like', '%' . $params['drafter_name'] . '%');
        }

        // 起草部门筛选
        if (!empty($params['drafter_dept_name'])) {
            $query->where('drafter_dept_name', 'like', '%' . $params['drafter_dept_name'] . '%');
        }

        // 状态筛选
        if (!empty($params['status'])) {
            $query->where('status', $params['status']);
        }

        // 密级筛选
        if (!empty($params['security_level'])) {
            $query->where('security_level', $params['security_level']);
        }

        // 是否需要培训
        if (isset($params['need_training']) && $params['need_training'] !== '') {
            $query->where('need_training', intval($params['need_training']));
        }

        // 创建时间范围
        if (!empty($params['create_time_start'])) {
            $query->where('create_time', '>=', $params['create_time_start']);
        }
        if (!empty($params['create_time_end'])) {
            $query->where('create_time', '<=', $params['create_time_end'] . ' 23:59:59');
        }

        // 最后修改时间范围
        if (!empty($params['update_time_start'])) {
            $query->where('update_time', '>=', $params['update_time_start']);
        }
        if (!empty($params['update_time_end'])) {
            $query->where('update_time', '<=', $params['update_time_end'] . ' 23:59:59');
        }

        return $query;
    }

    /**
     * 获取草稿详情（含正文、附件、关联文件等）
     * @param int $id 草稿ID
     * @return array|null
     */
    public function getDetail($id)
    {
        $draft = $this->where('id', $id)->where('delete_time', null)->find();
        if (!$draft) {
            return null;
        }

        $data = $draft->toArray();
        $data['status_text'] = isset(self::$statusMap[$data['status']]) ? self::$statusMap[$data['status']] : $data['status'];

        // 获取正文内容
        $content = (new DocDraftContentModel())->where('draft_id', $id)->find();
        $data['content'] = $content ? $content->toArray() : null;

        // 获取附件列表
        $attachments = (new DocDraftAttachmentModel())->where('draft_id', $id)
            ->where('delete_time', null)
            ->order('sort_order asc, id asc')
            ->select();
        $data['attachments'] = [];
        foreach ($attachments as $att) {
            $data['attachments'][] = $att->toArray();
        }

        // 获取关联文件（含关联层级、被关联文件版本/生效时间等展示字段）
        $data['related_docs'] = (new DocDraftRelatedModel())->getListByDraft($id);

        // 获取审批任务（LEFT JOIN tms_user 回填历史数据中缺失的 handler_name）
        $tasks = \think\Db::query(
            "SELECT t.*, u.real_name as resolved_handler_name
             FROM els_dms_doc_approval_task t
             LEFT JOIN els_tms_user u ON t.handler_id = u.id
             WHERE t.draft_id = ?
             ORDER BY t.node_order ASC",
            [$id]
        );
        $data['approval_tasks'] = [];
        foreach ($tasks as $row) {
            $row['handler_name'] = $row['handler_name'] ?: ($row['resolved_handler_name'] ?: null);
            $row['node_type_text'] = isset(DocApprovalTaskModel::$nodeTypeMap[$row['node_type']]) ? DocApprovalTaskModel::$nodeTypeMap[$row['node_type']] : $row['node_type'];
            $row['status_text'] = isset(DocApprovalTaskModel::$taskStatusMap[$row['status']]) ? DocApprovalTaskModel::$taskStatusMap[$row['status']] : $row['status'];
            unset($row['resolved_handler_name']);
            $data['approval_tasks'][] = $row;
        }

        // 获取版本历史
        $versions = (new DocDraftVersionModel())->where('draft_id', $id)
            ->order('save_time desc')
            ->select();
        $data['versions'] = [];
        foreach ($versions as $ver) {
            $data['versions'][] = $ver->toArray();
        }

        return $data;
    }

    /**
     * 检查文件编号是否已存在
     * @param string $docCode 文件编号
     * @param string $docVersion 文件版本
     * @param int $excludeId 排除的记录ID
     * @return bool
     */
    public function checkCodeExists($docCode, $docVersion = '', $excludeId = 0)
    {
        $query = $this->where('doc_code', '=', $docCode)
                      ->where('delete_time', null);
        if (!empty($docVersion)) {
            $query->where('doc_version', '=', $docVersion);
        }
        if ($excludeId > 0) {
            $query->where('id', '<>', $excludeId);
        }
        return $query->count() > 0;
    }

    /**
     * 根据分类编号规则生成文件编号
     * @param int $categoryId 文档分类ID
     * @return string
     */
    public function generateDocCode($categoryId)
    {
        // 获取分类的编号规则
        $numberingRule = (new DocNumberingRuleModel())->where('category_id', $categoryId)->find();

        if (!$numberingRule) {
            // 无编号规则时生成默认编号
            return 'DOC-' . date('Ymd') . '-' . str_pad(mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);
        }

        $prefix       = $numberingRule['number_prefix'] ?: 'DOC';
        $serialDigits = (int) $numberingRule['serial_digits'];
        if ($serialDigits < 1 || $serialDigits > 10) {
            $serialDigits = 4;
        }
        $resetMode   = $numberingRule['serial_reset_mode'] ?: 'never';
        $composition = trim((string) $numberingRule['number_composition']);
        $versionRule = (string) $numberingRule['version_rule'];

        // 未配置组成规则时，沿用“前缀+流水号”的默认形式
        if ($composition === '') {
            $composition = '前缀+流水号';
        }

        // 拆分组成规则（兼容 + 与 ＋ 两种连接符）
        $segments = preg_split('/[+＋]/u', $composition);
        $segments = array_values(array_filter(array_map('trim', $segments), function ($s) {
            return $s !== '';
        }));

        // 组成规则中缺少流水号时补在末尾，保证编号始终可用
        if (!in_array('流水号', $segments, true)) {
            $segments[] = '流水号';
        }

        $hasDatePart = false;
        foreach ($segments as $seg) {
            if (in_array($seg, ['年', '年月', '年月日', '月日'], true)) {
                $hasDatePart = true;
                break;
            }
        }

        // 流水号之前的固定部分，用于检索同批次既有编号
        $serialIndex    = array_search('流水号', $segments, true);
        $beforeSegments = array_slice($segments, 0, $serialIndex);
        $beforeCode     = $this->renderCompositionSegments($beforeSegments, $prefix, $versionRule);

        $query = $this->where('category_id', $categoryId)->where('delete_time', null);

        // 组成规则不含日期时，按重置方式限定统计周期
        if (!$hasDatePart) {
            switch ($resetMode) {
                case 'year':
                case 'yearly':
                    $query->where('create_time', '>=', date('Y') . '-01-01 00:00:00');
                    break;
                case 'month':
                    $query->where('create_time', '>=', date('Y-m') . '-01 00:00:00');
                    break;
                case 'day':
                    $query->where('create_time', '>=', date('Y-m-d') . ' 00:00:00');
                    break;
            }
        }

        if ($beforeCode !== '') {
            $query->whereLike('doc_code', $beforeCode . '%');
        }

        $codes = $query->column('doc_code');

        // 提取既有编号中的最大流水号（流水号位于编号末尾，前面为固定部分 + 分隔符 "-"）
        // 末尾锚定可避免把“前缀+年月+流水号”这类历史编号中的年月误识别为流水号
        $nextSerial = 1;
        $serialPattern = '/^' . ($beforeCode !== '' ? preg_quote($beforeCode, '/') . '-' : '') . '(\d+)$/';
        foreach ((array) $codes as $code) {
            if (preg_match($serialPattern, (string) $code, $matches)) {
                $num = (int) $matches[1];
                if ($num >= $nextSerial) {
                    $nextSerial = $num + 1;
                }
            }
        }

        return $this->renderCompositionSegments(
            $segments,
            $prefix,
            $versionRule,
            str_pad((string) $nextSerial, $serialDigits, '0', STR_PAD_LEFT)
        );
    }

    /**
     * 渲染编号组成规则的各个片段，片段之间使用“-”连接
     *
     * 支持的片段：前缀 / 年 / 年月 / 年月日 / 月日 / 版本号 / 流水号，
     * 其余片段按固定文字原样保留（兼容历史自定义配置）。
     *
     * @param array  $segments       组成规则片段
     * @param string $prefix         编号前缀
     * @param string $version        版本号
     * @param string $serial         流水号，为空表示流水号不参与本次渲染
     * @return string
     */
    protected function renderCompositionSegments(array $segments, $prefix, $version, $serial = '')
    {
        $parts = [];
        foreach ($segments as $seg) {
            switch ($seg) {
                case '前缀':
                    $parts[] = (string) $prefix;
                    break;
                case '年':
                    $parts[] = date('Y');
                    break;
                case '年月':
                    $parts[] = date('Ym');
                    break;
                case '年月日':
                    $parts[] = date('Ymd');
                    break;
                case '月日':
                    $parts[] = date('md');
                    break;
                case '版本号':
                case '版本':
                    $parts[] = (string) $version;
                    break;
                case '流水号':
                    $parts[] = (string) $serial;
                    break;
                default:
                    $parts[] = $seg;
                    break;
            }
        }

        $parts = array_values(array_filter($parts, function ($p) {
            return $p !== '';
        }));

        return implode('-', $parts);
    }

    /**
     * 提交审核前校验
     * @param int $id 草稿ID
     * @return array 校验结果 ['pass' => bool, 'errors' => []]
     */
    public function validateForSubmit($id)
    {
        $draft = $this->where('id', $id)->where('delete_time', null)->find();
        if (!$draft) {
            return ['pass' => false, 'errors' => ['草稿不存在']];
        }

        $errors = [];

        if (empty($draft['doc_name'])) {
            $errors[] = '文件名称不能为空';
        }
        if (empty($draft['category_id'])) {
            $errors[] = '文档分类不能为空';
        }
        if (empty($draft['doc_code'])) {
            $errors[] = '文件编号不能为空';
        }
        if (empty($draft['doc_version'])) {
            $errors[] = '文件版本不能为空';
        }

        // 正文内容不能为空（Collabora Online 编辑的 docx 文件或 HTML 正文均可）
        $hasContent = false;
        // 优先检查 Collabora 工作副本文件
        if (!empty($draft['work_file_path'])) {
            $workFile = ROOT_PATH . 'public' . $draft['work_file_path'];
            if (file_exists($workFile) && filesize($workFile) > 0) {
                $hasContent = true;
            }
        }
        // 回退检查 HTML 正文
        if (!$hasContent) {
            $content = (new DocDraftContentModel())->where('draft_id', $id)->find();
            if ($content && !empty($content['content_body'])) {
                $hasContent = true;
            }
        }
        if (!$hasContent) {
            $errors[] = '正文内容不能为空';
        }

        // 审批流程必须存在（模板流程或自定义流程均可）
        $hasFlow = !empty($draft['approval_flow_id']);
        if (!$hasFlow && !empty($draft['custom_approval_flow'])) {
            $customFlow = json_decode($draft['custom_approval_flow'], true);
            if ($customFlow && !empty($customFlow['nodes'])) {
                $hasFlow = true;
            }
        }
        if (!$hasFlow) {
            $errors[] = '审批流程未配置，不能提交审核';
        }

        // 审批节点处理人校验：必须保证每个需要人工处理的节点都指定了有效处理人，
        // 否则提交后会生成 handler_id=NULL 的待办任务，该节点永远无人可办，流程卡死。
        // （draft 起草节点由起草人自动承担，effect 生效节点由系统自动处理，均无需处理人）
        if ($hasFlow) {
            $missingHandlers = $this->findNodesWithoutHandler($id);
            if (!empty($missingHandlers)) {
                $errors[] = '审批节点未指定处理人：' . implode('、', $missingHandlers)
                          . '，请先在审批流程中设置处理人后再提交';
            }
        }

        // 文件编号唯一性校验
        if (!empty($draft['doc_code']) && !empty($draft['doc_version'])) {
            $exists = $this->where('doc_code', $draft['doc_code'])
                          ->where('doc_version', $draft['doc_version'])
                          ->where('id', '<>', $id)
                          ->where('delete_time', null)
                          ->count();
            if ($exists > 0) {
                $errors[] = '文件编号已存在';
            }
        }

        // 关联文件有效性校验
        $relatedDocs = (new DocDraftRelatedModel())->where('draft_id', $id)->select();
        foreach ($relatedDocs as $rel) {
            if ($rel['related_doc_status'] === 'void') {
                $errors[] = '关联文件[' . $rel['related_doc_name'] . ']已作废，不能提交审核';
            }
        }

        return [
            'pass' => empty($errors),
            'errors' => $errors
        ];
    }

    /**
     * 找出审批流程中「需要人工处理却没有指定有效处理人」的节点名称
     *
     * 与 DocApprovalTaskModel::generateTasks() 的解析口径保持一致：
     *   - enabled === false 的节点被禁用，直接跳过；
     *   - node_type = draft 由起草人承担，node_type = effect 由系统自动处理，不要求处理人；
     *   - 其余节点（review / countersign / qa_review / approve / training 等）
     *     的 handler_ids 若解析后没有任何 id > 0 的用户，则该节点无人可办。
     *
     * @param int $id 草稿ID
     * @return array 缺失处理人的节点名称列表（为空表示全部节点都已指定处理人）
     */
    public function findNodesWithoutHandler($id)
    {
        $draft = $this->where('id', $id)->where('delete_time', null)->find();
        if (!$draft) {
            return [];
        }

        // 取实际将生效的审批流程：优先草稿自定义流程，否则回退到分类默认流程
        $flow = null;
        if (!empty($draft['custom_approval_flow'])) {
            $decoded = json_decode($draft['custom_approval_flow'], true);
            if (is_array($decoded) && !empty($decoded['nodes'])) {
                $flow = $decoded;
            }
        }
        if ($flow === null && !empty($draft['category_id'])) {
            $flow = $this->getCategoryApprovalFlow($draft['category_id']);
        }
        if (empty($flow['nodes']) || !is_array($flow['nodes'])) {
            // 流程为空时由 generateTasks() 使用内置默认流程（各节点均无处理人），
            // 这种情况同样会卡死，因此需要提示。
            return ['默认流程各节点'];
        }

        $missing = [];
        foreach ($flow['nodes'] as $node) {
            if (isset($node['enabled']) && $node['enabled'] === false) {
                continue;
            }

            $nodeType = isset($node['node_type']) ? $node['node_type'] : 'review';
            if ($nodeType === 'draft' || $nodeType === 'effect') {
                continue;
            }

            $handlerIds = isset($node['handler_ids']) ? $node['handler_ids'] : '';
            $ids = is_array($handlerIds) ? $handlerIds : explode(',', (string) $handlerIds);

            $hasValid = false;
            foreach ($ids as $hid) {
                if (intval(trim((string) $hid)) > 0) {
                    $hasValid = true;
                    break;
                }
            }

            if (!$hasValid) {
                $nodeName = !empty($node['node_name']) ? $node['node_name'] : '未命名节点';
                $missing[] = $nodeName;
            }
        }

        return $missing;
    }

    // ========== 关联关系 ==========

    /**
     * 构建文档关联关系图谱数据（供前端 G6 渲染）
     *
     * 节点：
     *   - 当前文件（isCurrent = true）
     *   - 关联层级为「上级」的文件：当前文件的上位文件
     *   - 关联层级为「下级」的文件：当前文件的下位文件
     *   - 关联层级为「参考」的文件：无方向参考关系
     * 边：
     *   - level = parent：上级文件 → 当前文件（箭头指向当前文件）
     *   - level = child ：当前文件 → 下级文件（箭头指向下级文件）
     *   - level = reference：无箭头连线
     *
     * 同时会回溯一级：若 A 的「上级」恰好也关联了当前文件，则在当前文件位置正确反转方向，
     * 保证同一对文件无论从哪一侧录入，图谱上的箭头方向一致。
     *
     * @param int $draftId 文档ID
     * @return array ['nodes' => [], 'edges' => []]
     */
    public function getRelatedGraphData($draftId)
    {
        $draftId = (int) $draftId;
        $empty = ['nodes' => [], 'edges' => []];

        $current = Db::name('dms_doc_draft')
            ->where('id', $draftId)
            ->where('delete_time', null)
            ->field('id, doc_code, doc_name, doc_version, status, doc_type, category_name, expected_effect_date')
            ->find();
        if (!$current) {
            return $empty;
        }

        $levelMap = DocDraftRelatedModel::$relateLevelMap;

        // 当前文件节点
        $nodes = [];
        $nodeMap = [];
        $nodes[] = $this->buildGraphNode($current, true, 'self');
        $nodeMap[$draftId] = true;

        $edges = [];
        $edgeSet = [];

        // 读取本文件的关联记录
        $records = Db::name('dms_doc_draft_related')
            ->where('draft_id', $draftId)
            ->order('id asc')
            ->select();

        $relatedIds = [];
        foreach ($records as $rel) {
            if (!empty($rel['related_doc_id'])) {
                $relatedIds[] = (int) $rel['related_doc_id'];
            }
        }

        // 一次性取出被关联文件信息
        $docMap = [];
        if (!empty($relatedIds)) {
            $docs = Db::name('dms_doc_draft')
                ->whereIn('id', array_unique($relatedIds))
                ->where('delete_time', null)
                ->field('id, doc_code, doc_name, doc_version, status, doc_type, category_name, expected_effect_date')
                ->select();
            foreach ($docs as $doc) {
                $docMap[(int) $doc['id']] = $doc;
            }
        }

        // 反向查询：哪些文件把当前文件当作关联对象（用于方向纠正）
        $reverse = [];
        $reverseRows = Db::name('dms_doc_draft_related')
            ->where('related_doc_id', $draftId)
            ->select();
        foreach ($reverseRows as $row) {
            $sourceId = (int) $row['draft_id'];
            if ($sourceId === $draftId) {
                continue;
            }
            $reverse[$sourceId] = $row['relate_level'] ?: 'reference';
        }

        $sourcesToLoad = [];
        foreach ($reverse as $sourceId => $lv) {
            $sourcesToLoad[] = $sourceId;
        }
        if (!empty($sourcesToLoad) && empty($docMap)) {
            // 兜底：仅反向场景时也需文件信息
            $docs = Db::name('dms_doc_draft')
                ->whereIn('id', $sourcesToLoad)
                ->where('delete_time', null)
                ->field('id, doc_code, doc_name, doc_version, status, doc_type, category_name, expected_effect_date')
                ->select();
            foreach ($docs as $doc) {
                $docMap[(int) $doc['id']] = $doc;
            }
        } elseif (!empty($sourcesToLoad)) {
            $missing = array_diff($sourcesToLoad, array_keys($docMap));
            if (!empty($missing)) {
                $docs = Db::name('dms_doc_draft')
                    ->whereIn('id', $missing)
                    ->where('delete_time', null)
                    ->field('id, doc_code, doc_name, doc_version, status, doc_type, category_name, expected_effect_date')
                    ->select();
                foreach ($docs as $doc) {
                    $docMap[(int) $doc['id']] = $doc;
                }
            }
        }

        // 当前文件编号，用于识别「上级/下级」的录入方向（编号前缀法：上级编号通常更短/更靠前）
        foreach ($records as $rel) {
            $relatedId = (int) $rel['related_doc_id'];
            if ($relatedId <= 0 || $relatedId === $draftId || !isset($docMap[$relatedId])) {
                continue;
            }

            $level = $rel['relate_level'] ?: 'reference';
            if (!isset($levelMap[$level])) {
                $level = 'reference';
            }

            if (!isset($nodeMap[$relatedId])) {
                $node = $this->buildGraphNode($docMap[$relatedId], false, $level);
                $node['relation'] = $levelMap[$level];
                $nodes[] = $node;
                $nodeMap[$relatedId] = true;
            }

            // 方向判定
            $source = $draftId;
            $target = $relatedId;
            $edgeLevel = $level;
            if ($level === 'parent') {
                // 当前文件 + 上级文件：箭头从上级指向当前文件
                $source = $relatedId;
                $target = $draftId;
            } elseif ($level === 'child') {
                // 当前文件 + 下级文件：箭头从当前文件指向下级文件
                $source = $draftId;
                $target = $relatedId;
            }

            $key = 'edge_' . $source . '_' . $target . '_' . $edgeLevel;
            if (!isset($edgeSet[$key])) {
                $edgeSet[$key] = true;
                $edges[] = $this->buildGraphEdge($key, $source, $target, $edgeLevel, $levelMap[$edgeLevel]);
            }
        }

        // 补充反向关系（其他文件把本文件作为上级/下级/参考）
        foreach ($reverse as $sourceId => $level) {
            if (!isset($docMap[$sourceId]) || !isset($levelMap[$level])) {
                continue;
            }
            if (!isset($nodeMap[$sourceId])) {
                $node = $this->buildGraphNode($docMap[$sourceId], false, $level);
                $node['relation'] = $levelMap[$level];
                $nodes[] = $node;
                $nodeMap[$sourceId] = true;
            }

            // A 把当前文件记为「上级」= 当前文件是 A 的上级 → 当前文件 → A
            // A 把当前文件记为「下级」= 当前文件是 A 的下级 → A → 当前文件
            $source = $draftId;
            $target = $sourceId;
            $edgeLevel = $level;
            if ($level === 'parent') {
                $source = $draftId;
                $target = $sourceId;
            } elseif ($level === 'child') {
                $source = $sourceId;
                $target = $draftId;
            } else {
                $source = $draftId;
                $target = $sourceId;
                $edgeLevel = 'reference';
            }

            $key = 'edge_' . $source . '_' . $target . '_' . $edgeLevel;
            if (isset($edgeSet[$key])) {
                continue;
            }
            // 避免与已有正向边方向冲突（例如已有 parent 边 A→当前，这里又生成 当前→A）
            $conflictKey = 'edge_' . $target . '_' . $source . '_' . $edgeLevel;
            if (isset($edgeSet[$conflictKey])) {
                continue;
            }
            $edgeSet[$key] = true;
            $edges[] = $this->buildGraphEdge($key, $source, $target, $edgeLevel, $levelMap[$edgeLevel]);
        }

        return ['nodes' => $nodes, 'edges' => $edges];
    }

    /**
     * 构造图谱节点
     * @param array  $doc       文档数据
     * @param bool   $isCurrent 是否当前文件
     * @param string $level     关联层级
     * @return array
     */
    private function buildGraphNode($doc, $isCurrent, $level)
    {
        $statusMap = self::$statusMap;
        $status = $doc['status'] ?: '';

        return [
            'id'          => (string) $doc['id'],
            'docId'       => (int) $doc['id'],
            'label'       => $this->graphLabel($doc['doc_name'] ?: $doc['doc_code']),
            'fullLabel'   => $doc['doc_name'] ?: '',
            'docCode'     => $doc['doc_code'] ?: '',
            'version'     => $doc['doc_version'] ?: '',
            'docType'     => $doc['doc_type'] ?: '',
            'category'    => $doc['category_name'] ?: '',
            'status'      => $status,
            'statusText'  => isset($statusMap[$status]) ? $statusMap[$status] : ($status ?: '-'),
            'effectDate'  => $doc['expected_effect_date'] ? substr($doc['expected_effect_date'], 0, 10) : '-',
            'isCurrent'   => (bool) $isCurrent,
            'level'       => $level,
        ];
    }

    /**
     * 构造图谱边
     */
    private function buildGraphEdge($key, $source, $target, $level, $levelText)
    {
        // 参考关系：无箭头连线
        $hasArrow = $level !== 'reference';
        $color = '#999999';
        if ($level === 'parent') {
            $color = '#1890ff'; // 上级：蓝色
        } elseif ($level === 'child') {
            $color = '#fa8c16'; // 下级：橙色
        }

        return [
            'id'         => $key,
            'source'     => (string) $source,
            'target'     => (string) $target,
            'level'      => $level,
            'levelText'  => $levelText,
            'hasArrow'   => $hasArrow,
            'color'      => $color,
            'label'      => $levelText,
        ];
    }

    /**
     * 图谱节点标签截断（过长换行难以阅读）
     */
    private function graphLabel($text, $len = 12)
    {
        $text = trim((string) $text);
        if ($text === '') {
            return '';
        }
        return mb_strlen($text, 'utf-8') > $len ? mb_substr($text, 0, $len, 'utf-8') . '…' : $text;
    }

    public function content()
    {
        return $this->hasOne('DocDraftContentModel', 'draft_id', 'id');
    }

    public function attachments()
    {
        return $this->hasMany('DocDraftAttachmentModel', 'draft_id', 'id');
    }

    public function relatedDocs()
    {
        return $this->hasMany('DocDraftRelatedModel', 'draft_id', 'id');
    }

    public function auditLogs()
    {
        return $this->hasMany('DocDraftAuditModel', 'draft_id', 'id');
    }

    public function versions()
    {
        return $this->hasMany('DocDraftVersionModel', 'draft_id', 'id');
    }

    public function approvalTasks()
    {
        return $this->hasMany('DocApprovalTaskModel', 'draft_id', 'id');
    }

    /**
     * 获取分类的审批流程配置并转换为标准节点列表
     * @param int $categoryId 文档分类ID
     * @return array|null 包含 source_category_id, source_category_name, nodes
     */
    public function getCategoryApprovalFlow($categoryId)
    {
        $flow = (new DocApprovalFlowModel())->where('category_id', $categoryId)->find();
        if (!$flow) {
            return null;
        }

        // 获取分类名称
        $category = (new DocCategoryModel())->where('id', $categoryId)->find();
        $categoryName = $category ? $category['category_name'] : '';

        $flowData = $flow->toArray();

        $result = [
            'source_category_id' => $categoryId,
            'source_category_name' => $categoryName,
            'synced_at' => date('Y-m-d H:i:s'),
            'is_customized' => false,
            'nodes' => self::buildFlowNodes($flowData),
        ];

        // 若引用了 QRS 已发布流程，一并返回流程信息与节点人员绑定，
        // 便于前端在草稿/审批预览中展示"带入的人员"
        if (!empty($flowData['workflow_id'])) {
            $workflow = Db::name('workflow_definition')
                ->where('id', $flowData['workflow_id'])
                ->where('delete_time', null)
                ->find();
            if ($workflow) {
                $result['source_workflow'] = [
                    'id'            => (int)$workflow['id'],
                    'workflow_code' => $workflow['workflow_code'],
                    'workflow_name' => $workflow['workflow_name'],
                    'version_id'    => isset($flowData['workflow_version_id']) ? (int)$flowData['workflow_version_id'] : 0,
                ];
            }
            $result['node_assignees'] = self::parseNodeAssignees($flowData);
        }

        return $result;
    }

    /**
     * 解析审批流配置里保存的节点人员绑定 JSON
     * @param array $flowData 审批流配置数据
     * @return array node_key => 节点人员配置
     */
    public static function parseNodeAssignees($flowData)
    {
        if (empty($flowData['node_assignees'])) {
            return [];
        }
        $raw = $flowData['node_assignees'];
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
        } else {
            $decoded = $raw;
        }
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * 按节点名称关键词把流程节点的人员匹配到固定审批步骤（兼容历史数据）
     *
     * 匹配优先级：质量负责人 > 起草 > 编辑 > QA > 部门负责人
     * 质量负责人类关键词必须最先判定，否则「质量负责人」会被「负责人」抢走。
     *
     * @param array $nodeAssignees 节点人员绑定（node_key => 配置）
     * @return array 步骤键 => 用户ID数组，如 ['deptHead' => [3,4]]
     */
    private static function matchAssigneesByKeyword($nodeAssignees)
    {
        $rules = [
            'drafter'     => ['起草', '编制', '拟定'],
            'editor'      => ['编辑', '修改'],
            'qualityHead' => ['质量负责人', '质量授权人', '质量受权人', '质量总监', '批准', '放行'],
            'qadc'        => ['qa', 'qadc', '质量保证', '质量管理'],
            'deptHead'    => ['部门', '经理', '主管', '部长', '科室长', '车间主任', '负责人'],
        ];

        $result = [];

        foreach ($nodeAssignees as $item) {
            if (!is_array($item) || empty($item['node_name'])) {
                continue;
            }
            $type = isset($item['node_type']) ? $item['node_type'] : '';
            if ($type !== 'approval' && $type !== 'review') {
                continue;
            }

            $lowerName = mb_strtolower($item['node_name'], 'UTF-8');
            $matched   = self::matchStepByKeywords($lowerName, $rules);
            if ($matched === null) {
                continue;
            }

            $ids = isset($item['resolved_user_ids']) && is_array($item['resolved_user_ids'])
                ? array_values(array_filter(array_map('intval', $item['resolved_user_ids'])))
                : [];
            if (empty($ids)) {
                continue;
            }

            // 质量负责人是单选步骤，只取第一个
            if ($matched === 'qualityHead') {
                if (!isset($result['qualityHead'])) {
                    $result['qualityHead'] = [$ids[0]];
                }
                continue;
            }

            if (!isset($result[$matched])) {
                $result[$matched] = [];
            }
            foreach ($ids as $id) {
                if (!in_array($id, $result[$matched], true)) {
                    $result[$matched][] = $id;
                }
            }
        }

        return $result;
    }

    /**
     * 用关键词规则判定节点名属于哪个审批步骤
     *
     * @param string $lowerName 已转小写的节点名
     * @param array  $rules     步骤 => 关键词数组
     * @return string|null 命中的步骤键，未命中返回 null
     */
    private static function matchStepByKeywords($lowerName, $rules)
    {
        // 质量负责人优先，避免被 'qa'/'部门'/'负责人' 误判
        foreach ($rules['qualityHead'] as $k) {
            if (mb_strpos($lowerName, mb_strtolower($k, 'UTF-8'), 0, 'UTF-8') !== false) {
                return 'qualityHead';
            }
        }

        // 其余步骤按固定顺序匹配，与前端 applyWorkflowAssignees 保持一致
        foreach (['drafter', 'editor', 'qadc', 'deptHead'] as $stepKey) {
            foreach ($rules[$stepKey] as $k) {
                if (mb_strpos($lowerName, mb_strtolower($k, 'UTF-8'), 0, 'UTF-8') !== false) {
                    return $stepKey;
                }
            }
        }

        return null;
    }

    /**
     * 将分类审批流程字段映射为标准节点数组
     * @param array $flowData 审批流程配置数据
     * @return array 节点数组
     */
    public static function buildFlowNodes($flowData)
    {
        $nodes = [];
        $order = 1;

        // 引用了 QRS 已发布流程时，节点人员以流程配置带入的人员为准
        $hasLinkedWorkflow = !empty($flowData['workflow_id']);
        $nodeAssignees = $hasLinkedWorkflow ? self::parseNodeAssignees($flowData) : [];

        // ① 优先读取前端确认后写入的「步骤绑定」（step_drafter / step_qadc / ...）
        //    这是最权威的来源：用户在 DMS 页面点「按流程带入人员」并保存后的结果
        $stepBindings = [];
        foreach ($nodeAssignees as $key => $item) {
            if (strpos((string)$key, 'step_') !== 0 || !is_array($item)) {
                continue;
            }
            $stepKey = substr((string)$key, 5);   // 去掉 step_ 前缀
            $ids = isset($item['resolved_user_ids']) && is_array($item['resolved_user_ids'])
                ? $item['resolved_user_ids'] : [];
            $ids = array_values(array_filter(array_map('intval', $ids)));
            $stepBindings[$stepKey] = $ids;
        }

        /**
         * 按步骤取处理人ID串：步骤绑定 > 固定字段
         */
        $resolveStepIds = function ($stepKey, $fallback) use ($stepBindings) {
            if (isset($stepBindings[$stepKey])) {
                $ids = $stepBindings[$stepKey];
                if (!empty($ids)) {
                    return implode(',', $ids);
                }
            }
            return $fallback;
        };

        // ② 若没有步骤绑定，退化为按流程节点名称关键词匹配（兼容历史数据）
        $keywordMatch = empty($stepBindings) && !empty($nodeAssignees)
            ? self::matchAssigneesByKeyword($nodeAssignees)
            : [];

        $resolveIds = function ($stepKey, $fallback) use ($resolveStepIds, $keywordMatch) {
            if (isset($keywordMatch[$stepKey]) && !empty($keywordMatch[$stepKey])) {
                return implode(',', $keywordMatch[$stepKey]);
            }
            return $resolveStepIds($stepKey, $fallback);
        };

        // 节点1: 起草（始终存在）
        $nodes[] = [
            'node_name' => '起草',
            'node_type' => 'draft',
            'node_order' => $order++,
            'handler_role' => '起草人',
            'handler_ids' => $resolveIds('drafter', isset($flowData['drafter_user_ids']) ? $flowData['drafter_user_ids'] : ''),
            'allow_return' => false,
            'allow_countersign' => false,
            'allow_withdraw' => false,
            'required' => true,
            'enabled' => true,
        ];

        // 节点2: 部门负责人审核（可启用/禁用）
        $deptHeadEnabled = isset($flowData['dept_head_enabled']) ? (bool)$flowData['dept_head_enabled'] : true;
        $deptHandlerIds = $resolveIds('deptHead', isset($flowData['dept_head_user_ids']) ? $flowData['dept_head_user_ids'] : '');
        $nodes[] = [
            'node_name' => '部门负责人审核',
            'node_type' => 'review',
            'node_order' => $order++,
            'handler_role' => '部门负责人',
            'handler_ids' => $deptHandlerIds,
            'allow_return' => true,
            'allow_countersign' => true,
            'allow_withdraw' => true,
            'required' => false,
            'enabled' => $deptHeadEnabled,
            'timeout_hours' => isset($flowData['dept_head_timeout']) ? (int)$flowData['dept_head_timeout'] : 0,
        ];

        // 节点3: QADC/QA审核（可启用/禁用）
        $qadcEnabled = isset($flowData['qadc_enabled']) ? (bool)$flowData['qadc_enabled'] : true;
        $qadcHandlerIds = $resolveIds('qadc', isset($flowData['qadc_user_ids']) ? $flowData['qadc_user_ids'] : '');
        $nodes[] = [
            'node_name' => 'QA审核',
            'node_type' => 'qa_review',
            'node_order' => $order++,
            'handler_role' => 'QA',
            'handler_ids' => $qadcHandlerIds,
            'allow_return' => true,
            'allow_countersign' => false,
            'allow_withdraw' => true,
            'required' => false,
            'enabled' => $qadcEnabled,
            'timeout_hours' => isset($flowData['qadc_timeout']) ? (int)$flowData['qadc_timeout'] : 0,
        ];

        // 节点4: 质量负责人批准（始终存在）
        $qualityHandlerIds = $resolveIds('qualityHead', isset($flowData['quality_head_user_id']) ? $flowData['quality_head_user_id'] : '');
        $nodes[] = [
            'node_name' => '质量负责人批准',
            'node_type' => 'approve',
            'node_order' => $order++,
            'handler_role' => '质量负责人',
            'handler_ids' => $qualityHandlerIds,
            'allow_return' => true,
            'allow_countersign' => false,
            'allow_withdraw' => false,
            'required' => true,
            'enabled' => true,
            'timeout_hours' => isset($flowData['quality_head_timeout']) ? (int)$flowData['quality_head_timeout'] : 0,
        ];

        // ③ 追加流程里「未被任何固定步骤承接」的审批节点，保证流程中配置的人员不丢失。
        //    判定依据：该节点 node_key 不在任何 step_ 绑定里，且用了 step_ 绑定时直接跳过；
        //    仅用关键词模式时，按人员是否已被固定步骤覆盖来判断。
        if (!empty($nodeAssignees)) {
            $fixedSteps = ['drafter', 'editor', 'qadc', 'deptHead', 'qualityHead'];

            // 已用于固定步骤的流程节点 key（关键词模式下用于去重）
            $usedWorkflowNodeKeys = [];
            foreach ($nodeAssignees as $key => $item) {
                if (strpos((string)$key, 'step_') === 0 && is_array($item)) {
                    $srcKey = isset($item['source_node_key']) ? $item['source_node_key'] : '';
                    if ($srcKey !== '') {
                        $usedWorkflowNodeKeys[$srcKey] = true;
                    }
                }
            }

            $coveredIds = [];
            foreach (['drafter', 'deptHead', 'qadc', 'qualityHead'] as $sk) {
                $idsStr = $resolveIds($sk, '');
                foreach (array_filter(array_map('intval', explode(',', (string)$idsStr))) as $cid) {
                    $coveredIds[$cid] = true;
                }
            }

            foreach ($nodeAssignees as $key => $item) {
                if (!is_array($item)) {
                    continue;
                }
                if (strpos((string)$key, 'step_') === 0) {
                    continue;   // step_* 是汇总记录，不是流程节点
                }
                $type = isset($item['node_type']) ? $item['node_type'] : '';
                if ($type !== 'approval' && $type !== 'review') {
                    continue;
                }
                $nodeKey = isset($item['node_key']) ? $item['node_key'] : (string)$key;
                if (!empty($usedWorkflowNodeKeys[$nodeKey])) {
                    continue;
                }
                $ids = isset($item['resolved_user_ids']) && is_array($item['resolved_user_ids'])
                    ? array_values(array_filter(array_map('intval', $item['resolved_user_ids'])))
                    : [];
                if (empty($ids)) {
                    continue;
                }

                // 关键词模式下：人员已全部被固定步骤覆盖时视为不需要额外节点
                if (empty($stepBindings)) {
                    $allCovered = true;
                    foreach ($ids as $id) {
                        if (empty($coveredIds[$id])) { $allCovered = false; break; }
                    }
                    if ($allCovered) {
                        continue;
                    }
                }

                $nodeName = isset($item['node_name']) ? $item['node_name'] : '';
                $nodes[] = [
                    'node_name' => $nodeName !== '' ? $nodeName : ('审批节点' . $order),
                    'node_type' => 'review',
                    'node_order' => $order++,
                    'handler_role' => isset($item['assignee_text']) && $item['assignee_text'] !== ''
                        ? $item['assignee_text'] : '审批人',
                    'handler_ids' => implode(',', $ids),
                    'allow_return' => !empty($item['allow_reject']),
                    'allow_countersign' => false,
                    'allow_withdraw' => true,
                    'required' => false,
                    'enabled' => true,
                    'timeout_hours' => isset($item['deadline']) ? (int)$item['deadline'] : 0,
                    'source_workflow_node_key' => $nodeKey,
                ];
                foreach ($ids as $id) { $coveredIds[$id] = true; }
            }
        }

        // 节点5: 培训确认（根据配置决定是否添加）
        $postAction = isset($flowData['post_approval_action']) ? $flowData['post_approval_action'] : '';
        if ($postAction === 'training') {
            $nodes[] = [
                'node_name' => '培训确认',
                'node_type' => 'training',
                'node_order' => $order++,
                'handler_role' => '培训管理员',
                'handler_ids' => '',
                'allow_return' => false,
                'allow_countersign' => false,
                'allow_withdraw' => false,
                'required' => false,
                'enabled' => true,
            ];
        }

        // 节点6: 生效（始终存在）
        $nodes[] = [
            'node_name' => '生效',
            'node_type' => 'effect',
            'node_order' => $order++,
            'handler_role' => '系统',
            'handler_ids' => '',
            'allow_return' => false,
            'allow_countersign' => false,
            'allow_withdraw' => false,
            'required' => true,
            'enabled' => true,
        ];

        return $nodes;
    }
}
