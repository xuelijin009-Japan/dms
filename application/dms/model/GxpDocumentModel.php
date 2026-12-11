<?php
namespace app\dms\model;

use think\Model;
use think\Db;
use app\dms\service\DocReviewService;

/**
 * GxP文档管理模型
 * 数据来源：els_dms_doc_draft 表中 status='effective' 的记录
 * Class GxpDocumentModel
 * @package app\dms\model
 */
class GxpDocumentModel extends Model
{
    // 复用文档起草主表
    protected $table = 'els_dms_doc_draft';

    // 自动写入时间戳
    protected $autoWriteTimestamp = 'datetime';
    protected $createTime = 'create_time';
    protected $updateTime = 'update_time';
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

    /**
     * 获取已生效文档列表（分页+筛选）
     * @param array $params 筛选参数
     * @param int $page 页码
     * @param int $limit 每页条数
     * @return array ['list' => [...], 'total' => int]
     */
    public function getEffectiveList($params = [], $page = 1, $limit = 15)
    {
        // 使用原生SQL避免TP5查询构建器的alias+count兼容性问题
        $where = "d.status = 'effective' AND d.delete_time IS NULL";
        $binds = [];

        // 文件废止闭环：已废止的文件必须从 GxP 文档列表中消失
        $abolished = $this->abolishedDocIds();
        if (!empty($abolished)) {
            $placeholders = [];
            foreach ($abolished as $i => $aid) {
                $key = 'abd' . $i;
                $placeholders[] = ':' . $key;
                $binds[$key] = (int) $aid;
            }
            $where .= " AND d.id NOT IN (" . implode(',', $placeholders) . ")";
        }

        // 定期复审闭环：到期待复审的文档从 GxP 文档列表隐藏，转入「复审管理」
        // （到期口径统一由 DocReviewService::dueReviewDocIds 提供）
        $dueReview = DocReviewService::dueReviewDocIds();
        if (!empty($dueReview)) {
            $placeholders = [];
            foreach ($dueReview as $i => $did) {
                $key = 'due' . $i;
                $placeholders[] = ':' . $key;
                $binds[$key] = (int) $did;
            }
            $where .= " AND d.id NOT IN (" . implode(',', $placeholders) . ")";
        }

        if (!empty($params['keyword'])) {
            $keyword = $params['keyword'];
            $where .= " AND (d.doc_name LIKE :kw1 OR d.doc_code LIKE :kw2)";
            $binds['kw1'] = '%' . $keyword . '%';
            $binds['kw2'] = '%' . $keyword . '%';
        }

        if (!empty($params['category_id'])) {
            $categoryId = intval($params['category_id']);
            $categoryIds = $this->getCategoryAndChildrenIds($categoryId);
            if (!empty($categoryIds)) {
                $placeholders = [];
                foreach ($categoryIds as $i => $cid) {
                    $key = 'cat' . $i;
                    $placeholders[] = ':' . $key;
                    $binds[$key] = $cid;
                }
                $where .= " AND d.category_id IN (" . implode(',', $placeholders) . ")";
            }
        }

        if (!empty($params['doc_type'])) {
            $where .= " AND d.doc_type = :doc_type";
            $binds['doc_type'] = $params['doc_type'];
        }

        if (!empty($params['security_level'])) {
            $where .= " AND d.security_level = :security_level";
            $binds['security_level'] = $params['security_level'];
        }

        if (!empty($params['effective_date_start'])) {
            $where .= " AND d.expected_effect_date >= :eff_start";
            $binds['eff_start'] = $params['effective_date_start'];
        }
        if (!empty($params['effective_date_end'])) {
            $where .= " AND d.expected_effect_date <= :eff_end";
            $binds['eff_end'] = $params['effective_date_end'];
        }

        if (!empty($params['drafter_name'])) {
            $where .= " AND d.drafter_name LIKE :drafter_name";
            $binds['drafter_name'] = '%' . $params['drafter_name'] . '%';
        }

        if (!empty($params['drafter_dept_name'])) {
            $where .= " AND dep.department_name LIKE :dept_name";
            $binds['dept_name'] = '%' . $params['drafter_dept_name'] . '%';
        }

        $joinSql = "LEFT JOIN `els_department` `dep` ON `d`.`drafter_dept_id` = `dep`.`id`";

        // 统计总数
        $countSql = "SELECT COUNT(*) AS tp_count FROM `els_dms_doc_draft` `d` {$joinSql} WHERE {$where}";
        $countResult = Db::query($countSql, $binds);
        $total = $countResult[0]['tp_count'];

        // 分页查询
        $offset = ($page - 1) * $limit;
        $listSql = "SELECT d.*, dep.department_name as drafter_dept_name FROM `els_dms_doc_draft` `d` {$joinSql} WHERE {$where} ORDER BY d.expected_effect_date DESC, d.update_time DESC LIMIT {$offset}, {$limit}";
        $list = Db::query($listSql, $binds);

        // 处理数据格式
        foreach ($list as &$item) {
            // 密级中文映射
            $item['security_level_text'] = $this->getSecurityLevelText($item['security_level']);
            // 状态中文映射
            $item['status_text'] = isset(DocDraftModel::$statusMap[$item['status']])
                ? DocDraftModel::$statusMap[$item['status']]
                : $item['status'];
        }

        return [
            'list' => $list ?: [],
            'total' => $total,
        ];
    }

    /**
     * 已废止的文件ID集合
     *
     * 「已废止」以 els_dms_doc_abolish.status = abolished 为准（废止流程闭环）：
     * 这样即使文件本身仍是 effective（保留历史可追溯），也不会再出现在 GxP 文档列表里。
     *
     * @return array
     */
    private function abolishedDocIds()
    {
        try {
            $rows = Db::table('els_dms_doc_abolish')
                ->where('status', 'abolished')
                ->whereNull('delete_time')
                ->column('draft_id');
            $rows = array_values(array_unique(array_filter(array_map('intval', $rows ?: []))));
            return $rows;
        } catch (\Exception $e) {
            // 表尚未建立（功能未启用）时不影响原列表
            return [];
        }
    }

    /**
     * 获取已生效文档总数
     * @param array $params 筛选参数
     * @return int
     */
    public function getEffectiveCount($params = [])
    {
        $query = Db::name('dms_doc_draft')
            ->where('status', 'effective')
            ->where('delete_time', null);

        // 已废止的文件不计入 GxP 文档
        $abolished = $this->abolishedDocIds();
        if (!empty($abolished)) {
            $query->whereNotIn('id', $abolished);
        }

        // 到期待复审的文件不计入 GxP 文档（转入复审管理）
        $dueReview = DocReviewService::dueReviewDocIds();
        if (!empty($dueReview)) {
            $query->whereNotIn('id', $dueReview);
        }

        if (!empty($params['category_id'])) {
            $categoryId = intval($params['category_id']);
            $categoryIds = $this->getCategoryAndChildrenIds($categoryId);
            if (!empty($categoryIds)) {
                $query->whereIn('category_id', $categoryIds);
            }
        }

        return $query->count();
    }

    /**
     * 获取文档详情
     * @param int $id 文档ID
     * @return array|null
     */
    public function getEffectiveDetail($id)
    {
        $detailSql = "SELECT d.*, dep.department_name as drafter_dept_name
            FROM `els_dms_doc_draft` `d`
            LEFT JOIN `els_department` `dep` ON `d`.`drafter_dept_id` = `dep`.`id`
            WHERE d.id = :id AND d.status = 'effective' AND d.delete_time IS NULL";
        $detailResult = Db::query($detailSql, ['id' => $id]);
        $detail = !empty($detailResult) ? $detailResult[0] : null;

        if (!$detail) {
            return null;
        }

        // 已废止的文件不再对外提供详情（与 GxP 列表口径一致）
        if (in_array((int) $detail['id'], $this->abolishedDocIds(), true)) {
            return null;
        }

        // 附加信息
        $detail['security_level_text'] = $this->getSecurityLevelText($detail['security_level']);
        $detail['status_text'] = isset(DocDraftModel::$statusMap[$detail['status']])
            ? DocDraftModel::$statusMap[$detail['status']]
            : $detail['status'];

        // 获取附件列表
        $detail['attachments'] = Db::name('dms_doc_draft_attachment')
            ->where('draft_id', $id)
            ->where('delete_time', null)
            ->order('sort_order asc, id asc')
            ->select();

        // 获取关联文件
        $detail['related_docs'] = Db::name('dms_doc_draft_related')
            ->where('draft_id', $id)
            ->select();

        // 获取正文内容
        $detail['content'] = Db::name('dms_doc_draft_content')
            ->where('draft_id', $id)
            ->find();

        // 如果正文为空或不存在，尝试从 docx 文件中提取并缓存
        if (empty($detail['content']['content_body']) && !empty($detail['work_file_path'])) {
            $syncedHtml = $this->syncContentFromDocx($id, $detail['work_file_path']);
            if ($syncedHtml) {
                $detail['content'] = Db::name('dms_doc_draft_content')
                    ->where('draft_id', $id)
                    ->find();
            }
        }

        // 获取版本历史
        $detail['versions'] = Db::name('dms_doc_draft_version')
            ->where('draft_id', $id)
            ->order('save_time desc')
            ->select();

        // 获取审批记录
        $detail['approval_tasks'] = Db::name('dms_doc_approval_task')
            ->where('draft_id', $id)
            ->order('node_order asc, id asc')
            ->select();

        return $detail;
    }

    /**
     * 从 docx 文件中提取正文内容并缓存到数据库
     * @param int $draftId 草稿ID
     * @param string $workFilePath docx 文件路径（相对于 public 目录）
     * @return string|null 提取的 HTML 内容，失败返回 null
     */
    private function syncContentFromDocx($draftId, $workFilePath)
    {
        $fullPath = ROOT_PATH . 'public' . $workFilePath;
        if (!file_exists($fullPath)) {
            return null;
        }

        try {
            $phpWord = \PhpOffice\PhpWord\IOFactory::load($fullPath);
            $htmlWriter = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'HTML');

            ob_start();
            $htmlWriter->save('php://output');
            $html = ob_get_clean();

            if (empty($html)) {
                return null;
            }

            // 提取 <body> 内容（PHPWord HTML writer 输出完整 HTML 页面）
            if (preg_match('/<body[^>]*>(.*?)<\/body>/is', $html, $matches)) {
                $html = trim($matches[1]);
            }

            // 保存到数据库
            $contentModel = new DocDraftContentModel();
            $contentModel->saveContent($draftId, $html, 'html');

            return $html;
        } catch (\Exception $e) {
            \think\Log::write('syncContentFromDocx failed for draft_id=' . $draftId . ': ' . $e->getMessage(), 'error');
            return null;
        }
    }

    /**
     * 获取指定分类及其所有子分类的ID列表
     * @param int $categoryId 分类ID
     * @return array
     */
    private function getCategoryAndChildrenIds($categoryId)
    {
        $ids = [$categoryId];

        // 递归获取所有子分类ID
        $children = Db::name('dms_doc_category')
            ->where('parent_id', $categoryId)
            ->where('delete_time', null)
            ->column('id');

        if (!empty($children)) {
            foreach ($children as $childId) {
                $ids = array_merge($ids, $this->getCategoryAndChildrenIds($childId));
            }
        }

        return $ids;
    }

    /**
     * 获取密级中文名称
     * @param string $level 密级代码
     * @return string
     */
    private function getSecurityLevelText($level)
    {
        $map = [
            'public' => '公开',
            'internal' => '内部',
            'controlled' => '受控',
            'confidential' => '机密',
            'top_secret' => '绝密',
        ];
        return isset($map[$level]) ? $map[$level] : $level;
    }

    /**
     * 获取所有文档类型列表（去重）
     * @return array
     */
    public function getDocTypeList()
    {
        $query = Db::name('dms_doc_draft')
            ->where('status', 'effective')
            ->where('delete_time', null);

        $abolished = $this->abolishedDocIds();
        if (!empty($abolished)) {
            $query->whereNotIn('id', $abolished);
        }

        return $query
            ->where('doc_type', '<>', '')
            ->distinct(true)
            ->column('doc_type');
    }

    // ==================== 关联文件图谱 ====================

    /**
     * 获取文档的关联文件图谱数据（AntV G6 格式）
     * 查询逻辑：当前文档 → 一级关联文件 → 二级关联文件
     * @param int $id 文档ID
     * @return array ['nodes' => [...], 'edges' => [...]]
     */
    public function getRelatedGraphData($id)
    {
        $nodes = [];
        $edges = [];
        $nodeMap = []; // 用于去重，key = 'doc_{id}'
        $edgeSet = []; // 用于边去重

        // 关联类型文本映射
        $relatedTypeMap = DocDraftRelatedModel::$relatedTypeMap;
        // 状态文本映射
        $statusMap = DocDraftModel::$statusMap;

        // 1. 获取当前文档作为中心节点
        $currentDoc = Db::name('dms_doc_draft')
            ->alias('d')
            ->field('d.id, d.doc_code, d.doc_name, d.doc_version, d.status, d.doc_type, d.category_name, d.expected_effect_date')
            ->where('d.id', $id)
            ->find();

        if (!$currentDoc) {
            return ['nodes' => [], 'edges' => []];
        }

        $currentDoc = is_object($currentDoc) ? $currentDoc->toArray() : $currentDoc;
        $centerKey = 'doc_' . $currentDoc['id'];
        $nodeMap[$centerKey] = true;
        $statusText = isset($statusMap[$currentDoc['status']]) ? $statusMap[$currentDoc['status']] : ($currentDoc['status'] ?: '');

        $nodes[] = [
            'id' => $centerKey,
            'label' => $this->truncateLabel($currentDoc['doc_name'], 16),
            'fullLabel' => $currentDoc['doc_name'],
            'docCode' => $currentDoc['doc_code'] ?: '',
            'docType' => $currentDoc['doc_type'] ?: 'document',
            'isCurrent' => true,
            'level' => 0,
            'relateLevel' => 'self',
            'relateLevelText' => '当前文件',
            'category' => $currentDoc['category_name'] ?: '',
            'effectDate' => !empty($currentDoc['expected_effect_date']) ? substr((string) $currentDoc['expected_effect_date'], 0, 10) : '-',
            'status' => $currentDoc['status'] ?: '',
            'statusText' => $statusText,
            'version' => $currentDoc['doc_version'] ?: '',
        ];

        // 2. 查询一级关联文件
        // ★ 必须双向查询：关联关系是「单向存储」的，A 把 B 记为上级时只在 A 上写一条记录。
        //   如果 B 的详情页只查 draft_id = B，就看不到任何关联文件（这正是 id=95 空白的根因）。
        //   所以这里同时查「本文件指向谁」和「谁指向本文件」两类记录。
        $firstLevel = Db::table('els_dms_doc_draft_related')
            ->where('draft_id', $id)
            ->select();

        // 反向：其他文件把本文件作为关联对象
        $reverseRows = Db::table('els_dms_doc_draft_related')
            ->where('related_doc_id', $id)
            ->select();

        if (empty($firstLevel) && empty($reverseRows)) {
            return ['nodes' => $nodes, 'edges' => $edges];
        }

        // 关联层级映射：parent=上级 / child=下级 / reference=参考
        // 详情页需要据此区分上下级，并让箭头方向体现「谁是谁的上级」
        $levelMap = DocDraftRelatedModel::$relateLevelMap;

        // 载入本文件直接关联的记录（含反向来源文件的实时信息，供反向节点展示）
        $firstLevelIds = [];
        foreach ($firstLevel as $rel) {
            $rel = is_object($rel) ? $rel->toArray() : $rel;
            if (!empty($rel['related_doc_id'])) {
                $firstLevelIds[] = (int) $rel['related_doc_id'];
            }
        }
        // 反向来源文件 ID 也一并载入，避免节点显示空白名称
        $reverseSourceIds = [];
        foreach ($reverseRows as $row) {
            $row = is_object($row) ? $row->toArray() : $row;
            if (!empty($row['draft_id'])) {
                $reverseSourceIds[] = (int) $row['draft_id'];
            }
        }

        $docInfoMap = [];
        $allIds = array_unique(array_merge($firstLevelIds, $reverseSourceIds));
        if (!empty($allIds)) {
            $docs = Db::name('dms_doc_draft')
                ->whereIn('id', $allIds)
                ->field('id, doc_code, doc_name, doc_version, status, doc_type, category_name, expected_effect_date')
                ->select();
            foreach ($docs as $doc) {
                $docInfoMap[(int) $doc['id']] = $doc;
            }
        }

        foreach ($firstLevel as $rel) {
            $rel = is_object($rel) ? $rel->toArray() : $rel;
            $relatedId = $rel['related_doc_id'];
            if (!$relatedId) continue;

            $nodeKey = 'doc_' . $relatedId;
            $relType = $rel['related_type'] ?: '';
            $relTypeText = isset($relatedTypeMap[$relType]) ? $relatedTypeMap[$relType] : $relType;

            // 关联层级（当前文件视角）
            $relateLevel = isset($rel['relate_level']) && $rel['relate_level'] !== '' ? $rel['relate_level'] : 'reference';
            if (!isset($levelMap[$relateLevel])) {
                $relateLevel = 'reference';
            }
            $relateLevelText = $levelMap[$relateLevel];

            // 节点展示优先用实时数据，缺失时回落到关联时的快照
            $info = isset($docInfoMap[(int) $relatedId]) ? $docInfoMap[(int) $relatedId] : null;
            $docName  = $info ? ($info['doc_name'] ?: '') : ($rel['related_doc_name'] ?: '');
            $docCode  = $info ? ($info['doc_code'] ?: '') : ($rel['related_doc_code'] ?: '');
            $docVer   = $info ? ($info['doc_version'] ?: '') : ($rel['related_doc_version'] ?: '');
            $docSt    = $info ? ($info['status'] ?: '') : ($rel['related_doc_status'] ?: '');

            // 添加一级关联节点
            if (!isset($nodeMap[$nodeKey])) {
                $nodeMap[$nodeKey] = true;
                $nodes[] = [
                    'id' => $nodeKey,
                    'docId' => (int) $relatedId,
                    'label' => $this->truncateLabel($docName, 16),
                    'fullLabel' => $docName,
                    'docCode' => $docCode,
                    'docType' => $relType,
                    'isCurrent' => false,
                    'level' => 1,
                    'relateLevel' => $relateLevel,
                    'relateLevelText' => $relateLevelText,
                    'category' => $info ? ($info['category_name'] ?: '') : '',
                    'effectDate' => ($info && !empty($info['expected_effect_date'])) ? substr((string) $info['expected_effect_date'], 0, 10) : '-',
                    'status' => $docSt,
                    'statusText' => isset($statusMap[$docSt]) ? $statusMap[$docSt] : ($docSt ?: '-'),
                    'version' => $docVer,
                ];
            }

            // 边的方向按上下级关系确定：
            //   上级：上级文件 → 当前文件
            //   下级：当前文件 → 下级文件
            //   参考：当前文件 → 参考文件（无箭头语义）
            $source = $centerKey;
            $target = $nodeKey;
            if ($relateLevel === 'parent') {
                $source = $nodeKey;
                $target = $centerKey;
            }

            $edgeKey = $source . '->' . $target . ':' . $relType;
            if (!isset($edgeSet[$edgeKey])) {
                $edgeSet[$edgeKey] = true;
                $edges[] = [
                    'source' => $source,
                    'target' => $target,
                    'relatedType' => $relType,
                    'relatedTypeText' => $relTypeText,
                    'relateLevel' => $relateLevel,
                    'relateLevelText' => $relateLevelText,
                    'label' => $relateLevelText,
                ];
            }
        }

        // 2.5 处理反向关系（关键）：其他文件把本文件当作关联对象
        // 关系是单向存储的——96 把 95 记为「上级」时，只在 96 上有一条记录。
        // 从 95 的详情页看，96 应该是 95 的「下级」，必须反推出来，否则 95 会显示为无关联文件。
        foreach ($reverseRows as $rev) {
            $rev = is_object($rev) ? $rev->toArray() : $rev;
            $sourceId = (int) $rev['draft_id'];
            if ($sourceId <= 0 || $sourceId === (int) $id) {
                continue;
            }

            // 对方记录的层级是「对方视角」，需要翻转成「当前文件视角」：
            //   对方把当前文件记为 parent（当前文件是对方的上级）=> 对方是当前文件的下级
            //   对方把当前文件记为 child （当前文件是对方的下级）=> 对方是当前文件的上级
            $theirLevel = isset($rev['relate_level']) && $rev['relate_level'] !== '' ? $rev['relate_level'] : 'reference';
            if (!isset($levelMap[$theirLevel])) {
                $theirLevel = 'reference';
            }
            if ($theirLevel === 'parent') {
                $relateLevel = 'child';
            } elseif ($theirLevel === 'child') {
                $relateLevel = 'parent';
            } else {
                $relateLevel = 'reference';
            }
            $relateLevelText = $levelMap[$relateLevel];

            $nodeKey = 'doc_' . $sourceId;
            $relType = $rev['related_type'] ?: '';
            $relTypeText = isset($relatedTypeMap[$relType]) ? $relatedTypeMap[$relType] : $relType;

            $info = isset($docInfoMap[$sourceId]) ? $docInfoMap[$sourceId] : null;
            $docName = $info ? ($info['doc_name'] ?: '') : '';
            $docCode = $info ? ($info['doc_code'] ?: '') : '';
            $docVer  = $info ? ($info['doc_version'] ?: '') : '';
            $docSt   = $info ? ($info['status'] ?: '') : '';

            // 文件已被删除则跳过，避免出现空节点
            if (!$info) {
                continue;
            }

            if (!isset($nodeMap[$nodeKey])) {
                $nodeMap[$nodeKey] = true;
                $nodes[] = [
                    'id' => $nodeKey,
                    'docId' => $sourceId,
                    'label' => $this->truncateLabel($docName, 16),
                    'fullLabel' => $docName,
                    'docCode' => $docCode,
                    'docType' => $relType,
                    'isCurrent' => false,
                    'level' => 1,
                    'relateLevel' => $relateLevel,
                    'relateLevelText' => $relateLevelText,
                    'category' => $info['category_name'] ?: '',
                    'effectDate' => !empty($info['expected_effect_date']) ? substr((string) $info['expected_effect_date'], 0, 10) : '-',
                    'status' => $docSt,
                    'statusText' => isset($statusMap[$docSt]) ? $statusMap[$docSt] : ($docSt ?: '-'),
                    'version' => $docVer,
                ];
            }

            // 边方向仍按「当前文件视角」的层级确定
            $source = $centerKey;
            $target = $nodeKey;
            if ($relateLevel === 'parent') {
                $source = $nodeKey;
                $target = $centerKey;
            }

            $edgeKey = $source . '->' . $target . ':' . $relType;
            if (!isset($edgeSet[$edgeKey])) {
                $edgeSet[$edgeKey] = true;
                $edges[] = [
                    'source' => $source,
                    'target' => $target,
                    'relatedType' => $relType,
                    'relatedTypeText' => $relTypeText,
                    'relateLevel' => $relateLevel,
                    'relateLevelText' => $relateLevelText,
                    'label' => $relateLevelText,
                ];
            }
        }

        // 3. 查询二级关联文件（每个一级关联文件的关联）
        // 一级节点可能来自正向记录，也可能来自反向记录，两者都要展开
        $levelOneIds = array_unique(array_merge($firstLevelIds, $reverseSourceIds));
        if (!empty($levelOneIds)) {
            $secondLevel = Db::table('els_dms_doc_draft_related')
                ->where('draft_id', 'in', $levelOneIds)
                ->select();

            foreach ($secondLevel as $rel2) {
                $rel2 = is_object($rel2) ? $rel2->toArray() : $rel2;
                $sourceId = $rel2['draft_id'];
                $targetId = $rel2['related_doc_id'];
                if (!$targetId) continue;
                // 跳过指向当前文件自身的记录，避免与一级边重复或形成自环
                if ((int) $targetId === (int) $id) continue;
                // 来源节点本身不在图上时不画边（避免悬空边）
                if (!isset($nodeMap['doc_' . $sourceId])) continue;

                $sourceKey = 'doc_' . $sourceId;
                $targetKey = 'doc_' . $targetId;
                $relType = $rel2['related_type'] ?: '';
                $relTypeText = isset($relatedTypeMap[$relType]) ? $relatedTypeMap[$relType] : $relType;

                // 添加二级关联节点
                if (!isset($nodeMap[$targetKey])) {
                    $nodeMap[$targetKey] = true;
                    $nodes[] = [
                        'id' => $targetKey,
                        'label' => $this->truncateLabel($rel2['related_doc_name'] ?: '', 16),
                        'fullLabel' => $rel2['related_doc_name'] ?: '',
                        'docCode' => $rel2['related_doc_code'] ?: '',
                        'docType' => $relType,
                        'isCurrent' => false,
                        'level' => 2,
                        'relateLevel' => isset($rel2['relate_level']) && $rel2['relate_level'] !== '' ? $rel2['relate_level'] : 'reference',
                        'status' => $rel2['related_doc_status'] ?: '',
                        'version' => $rel2['related_doc_version'] ?: '',
                    ];
                }

                // 添加边：一级节点 → 二级节点（避免重复边）
                $edgeKey = $sourceKey . '->' . $targetKey . ':' . $relType;
                if (!isset($edgeSet[$edgeKey])) {
                    $edgeSet[$edgeKey] = true;
                    $edges[] = [
                        'source' => $sourceKey,
                        'target' => $targetKey,
                        'relatedType' => $relType,
                        'relatedTypeText' => $relTypeText,
                        'label' => $relTypeText,
                    ];
                }
            }
        }

        return ['nodes' => $nodes, 'edges' => $edges];
    }

    // ==================== 版本号升版 ====================

    /**
     * 版本号自动升版
     * 支持格式：
     *   - 纯数字：00→01, 01→02, 09→10
     *   - X.Y：1.0→2.0, 2.3→3.3
     *   - 带V前缀：V1.0→V2.0, V01→V02
     * @param string $currentVersion 当前版本号
     * @return string 升版后的版本号
     */
    public static function incrementVersion($currentVersion)
    {
        if (empty($currentVersion)) {
            return '01';
        }

        $version = trim($currentVersion);

        // 模式1：带V前缀 + X.Y 格式（如 V1.0, V2.3）
        if (preg_match('/^V(\d+)\.(\d+)$/i', $version, $m)) {
            $major = intval($m[1]) + 1;
            $minor = $m[2];
            return 'V' . $major . '.' . $minor;
        }

        // 模式2：带V前缀 + 纯数字（如 V01, V02）
        if (preg_match('/^V(\d+)$/i', $version, $m)) {
            $num = intval($m[1]) + 1;
            $padLen = strlen($m[1]); // 保持原有位数（如01→02, 001→002）
            return 'V' . str_pad($num, $padLen, '0', STR_PAD_LEFT);
        }

        // 模式3：X.Y 格式（如 1.0, 2.3）
        if (preg_match('/^(\d+)\.(\d+)$/', $version, $m)) {
            $major = intval($m[1]) + 1;
            $minor = $m[2];
            return $major . '.' . $minor;
        }

        // 模式4：纯数字（如 00, 01, 001）
        if (preg_match('/^(\d+)$/', $version, $m)) {
            $num = intval($m[1]) + 1;
            $padLen = strlen($m[1]);
            return str_pad($num, $padLen, '0', STR_PAD_LEFT);
        }

        // 无法识别的格式，追加 .1
        return $version . '.1';
    }

    /**
     * 截断标签文本，超长部分用...替代
     */
    private function truncateLabel($text, $maxLen = 16)
    {
        if (empty($text)) return '未知文档';
        $len = mb_strlen($text, 'UTF-8');
        if ($len <= $maxLen) return $text;
        return mb_substr($text, 0, $maxLen, 'UTF-8') . '...';
    }
}
