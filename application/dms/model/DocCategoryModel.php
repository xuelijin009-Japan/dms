<?php
namespace app\dms\model;

use think\Model;
use think\Db;

/**
 * 文档分类管理模型
 * Class DocCategoryModel
 * @package app\dms\model
 */
class DocCategoryModel extends Model
{
    // 设置当前模型对应的完整数据表名称
    protected $table = 'els_dms_doc_category';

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
        'parent_id' => 'integer',
        'category_name' => 'string',
        'category_code' => 'string',
        'category_path' => 'string',
        'category_level' => 'integer',
        'sort_order' => 'integer',
        'status' => 'integer',
        'is_leaf' => 'integer',
        'allow_create_file' => 'integer',
        'is_system' => 'integer',
        'file_count' => 'integer',
        'create_user_id' => 'integer',
        'update_user_id' => 'integer',
    ];

    /**
     * 获取树形结构数据
     * @param string $keyword 搜索关键词
     * @param int $status 状态过滤
     * @return array
     */
    public function getTreeData($keyword = '', $status = -1)
    {
        $query = $this->where('delete_time', null);

        if ($status >= 0) {
            $query->where('status', $status);
        }

        if (!empty($keyword)) {
            $query->where(function ($q) use ($keyword) {
                $q->where('category_name', 'like', '%' . $keyword . '%')
                  ->whereOr('category_code', 'like', '%' . $keyword . '%');
            });
        }

        $list = $query->order('sort_order asc, id asc')->select();
        return $this->buildTree($list);
    }

    /**
     * 构建树形结构
     * @param array $list 平铺列表
     * @param int $parentId 父级ID
     * @return array
     */
    private function buildTree($list, $parentId = 0)
    {
        $tree = [];
        foreach ($list as $item) {
            if ($item['parent_id'] == $parentId) {
                $children = $this->buildTree($list, $item['id']);
                $item['children'] = $children;
                $tree[] = $item;
            }
        }
        return $tree;
    }

    /**
     * 获取分类详情（含所有规则配置）
     * @param int $id 分类ID
     * @return array|null
     */
    public function getDetail($id)
    {
        $category = $this->where('id', $id)->where('delete_time', null)->find();
        if (!$category) {
            return null;
        }

        $data = $category->toArray();

        // 获取编号规则
        $numberingRule = (new DocNumberingRuleModel())->where('category_id', $id)->find();
        $data['numbering_rule'] = $numberingRule ? $numberingRule->toArray() : null;

        // 获取生命周期规则
        $lifecycleRule = (new DocLifecycleRuleModel())->where('category_id', $id)->find();
        $data['lifecycle_rule'] = $lifecycleRule ? $lifecycleRule->toArray() : null;

        // 获取审批流程
        $approvalFlow = (new DocApprovalFlowModel())->where('category_id', $id)->find();
        $data['approval_flow'] = $approvalFlow ? $approvalFlow->toArray() : null;

        // 获取培训规则
        $trainingRule = (new DocTrainingRuleModel())->where('category_id', $id)->find();
        $data['training_rule'] = $trainingRule ? $trainingRule->toArray() : null;

        // 获取复核规则
        $reviewRule = (new DocReviewRuleModel())->where('category_id', $id)->find();
        $data['review_rule'] = $reviewRule ? $reviewRule->toArray() : null;

        // 获取归档规则
        $archiveRule = (new DocArchiveRuleModel())->where('category_id', $id)->find();
        $data['archive_rule'] = $archiveRule ? $archiveRule->toArray() : null;

        // 获取打印规则
        $printRule = (new DocPrintRuleModel())->where('category_id', $id)->find();
        $data['print_rule'] = $printRule ? $printRule->toArray() : null;

        // 获取密级规则
        $securityLevel = (new DocSecurityLevelModel())->where('category_id', $id)->find();
        $data['security_level'] = $securityLevel ? $securityLevel->toArray() : null;

        return $data;
    }

    /**
     * 检查分类名称同级是否重复
     * @param string $name 分类名称
     * @param int $parentId 上级分类ID
     * @param int $excludeId 排除的记录ID
     * @return bool
     */
    public function checkNameExists($name, $parentId, $excludeId = 0)
    {
        $query = $this->where('category_name', '=', $name)
                      ->where('parent_id', '=', $parentId)
                      ->where('delete_time', null);
        if ($excludeId > 0) {
            $query->where('id', '<>', $excludeId);
        }
        return $query->count() > 0;
    }

    /**
     * 检查分类编码同级是否重复
     * @param string $code 分类编码
     * @param int $parentId 上级分类ID
     * @param int $excludeId 排除的记录ID
     * @return bool
     */
    public function checkCodeExists($code, $parentId, $excludeId = 0)
    {
        $query = $this->where('category_code', '=', $code)
                      ->where('parent_id', '=', $parentId)
                      ->where('delete_time', null);
        if ($excludeId > 0) {
            $query->where('id', '<>', $excludeId);
        }
        return $query->count() > 0;
    }

    /**
     * 检查分类是否有子分类
     * @param int $id 分类ID
     * @return bool
     */
    public function hasChildren($id)
    {
        return $this->where('parent_id', $id)->where('delete_time', null)->count() > 0;
    }

    /**
     * 检查分类下是否有文件
     * @param int $id 分类ID
     * @return bool
     */
    public function hasFiles($id)
    {
        $category = $this->where('id', $id)->find();
        return $category && $category['file_count'] > 0;
    }

    /**
     * 更新分类路径
     * @param int $id 分类ID
     * @return string
     */
    public function updateCategoryPath($id)
    {
        $category = $this->where('id', $id)->find();
        if (!$category) {
            return '';
        }

        $path = '';
        if ($category['parent_id'] > 0) {
            $parent = $this->where('id', $category['parent_id'])->find();
            if ($parent) {
                $path = $parent['category_path'] . '/' . $id;
            }
        } else {
            $path = (string)$id;
        }

        $this->where('id', $id)->update(['category_path' => $path]);
        return $path;
    }

    /**
     * 获取上级分类路径
     * @param int $parentId 上级分类ID
     * @return string
     */
    public function getParentPath($parentId)
    {
        if ($parentId <= 0) {
            return '';
        }
        $parent = $this->where('id', $parentId)->find();
        if ($parent) {
            return $parent['category_path'];
        }
        return '';
    }

    /**
     * 关联编号规则
     */
    public function numberingRule()
    {
        return $this->hasOne('DocNumberingRuleModel', 'category_id', 'id');
    }

    /**
     * 关联生命周期规则
     */
    public function lifecycleRule()
    {
        return $this->hasOne('DocLifecycleRuleModel', 'category_id', 'id');
    }

    /**
     * 关联审批流程
     */
    public function approvalFlow()
    {
        return $this->hasOne('DocApprovalFlowModel', 'category_id', 'id');
    }

    /**
     * 关联培训规则
     */
    public function trainingRule()
    {
        return $this->hasOne('DocTrainingRuleModel', 'category_id', 'id');
    }

    /**
     * 关联复核规则
     */
    public function reviewRule()
    {
        return $this->hasOne('DocReviewRuleModel', 'category_id', 'id');
    }

    /**
     * 关联归档规则
     */
    public function archiveRule()
    {
        return $this->hasOne('DocArchiveRuleModel', 'category_id', 'id');
    }

    /**
     * 关联打印规则
     */
    public function printRule()
    {
        return $this->hasOne('DocPrintRuleModel', 'category_id', 'id');
    }

    /**
     * 关联密级规则
     */
    public function securityLevel()
    {
        return $this->hasOne('DocSecurityLevelModel', 'category_id', 'id');
    }

    /**
     * 关联审计追踪
     */
    public function auditLogs()
    {
        return $this->hasMany('DocCategoryAuditModel', 'category_id', 'id');
    }
}
