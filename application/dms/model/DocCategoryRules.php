<?php
namespace app\dms\model;

use think\Model;

/**
 * 文档分类编号规则模型
 */
class DocNumberingRuleModel extends Model
{
    protected $table = 'els_dms_doc_numbering_rule';
    protected $autoWriteTimestamp = 'datetime';
    protected $createTime = 'create_time';
    protected $updateTime = 'update_time';
    protected $dateFormat = 'Y-m-d H:i:s';

    public function category()
    {
        return $this->belongsTo('DocCategoryModel', 'category_id', 'id');
    }
}

/**
 * 文档分类生命周期规则模型
 */
class DocLifecycleRuleModel extends Model
{
    protected $table = 'els_dms_doc_lifecycle_rule';
    protected $autoWriteTimestamp = 'datetime';
    protected $createTime = 'create_time';
    protected $updateTime = 'update_time';
    protected $dateFormat = 'Y-m-d H:i:s';

    public function category()
    {
        return $this->belongsTo('DocCategoryModel', 'category_id', 'id');
    }
}

/**
 * 文档分类审批流程配置模型
 */
class DocApprovalFlowModel extends Model
{
    protected $table = 'els_dms_doc_approval_flow';
    protected $autoWriteTimestamp = 'datetime';
    protected $createTime = 'create_time';
    protected $updateTime = 'update_time';
    protected $dateFormat = 'Y-m-d H:i:s';

    public function category()
    {
        return $this->belongsTo('DocCategoryModel', 'category_id', 'id');
    }
}

/**
 * 文档分类培训规则模型
 */
class DocTrainingRuleModel extends Model
{
    protected $table = 'els_dms_doc_training_rule';
    protected $autoWriteTimestamp = 'datetime';
    protected $createTime = 'create_time';
    protected $updateTime = 'update_time';
    protected $dateFormat = 'Y-m-d H:i:s';

    public function category()
    {
        return $this->belongsTo('DocCategoryModel', 'category_id', 'id');
    }
}

/**
 * 文档分类定期复核规则模型
 */
class DocReviewRuleModel extends Model
{
    protected $table = 'els_dms_doc_review_rule';
    protected $autoWriteTimestamp = 'datetime';
    protected $createTime = 'create_time';
    protected $updateTime = 'update_time';
    protected $dateFormat = 'Y-m-d H:i:s';

    public function category()
    {
        return $this->belongsTo('DocCategoryModel', 'category_id', 'id');
    }
}

/**
 * 文档分类归档与保存规则模型
 */
class DocArchiveRuleModel extends Model
{
    protected $table = 'els_dms_doc_archive_rule';
    protected $autoWriteTimestamp = 'datetime';
    protected $createTime = 'create_time';
    protected $updateTime = 'update_time';
    protected $dateFormat = 'Y-m-d H:i:s';

    public function category()
    {
        return $this->belongsTo('DocCategoryModel', 'category_id', 'id');
    }
}

/**
 * 文档分类受控打印规则模型
 */
class DocPrintRuleModel extends Model
{
    protected $table = 'els_dms_doc_print_rule';
    protected $autoWriteTimestamp = 'datetime';
    protected $createTime = 'create_time';
    protected $updateTime = 'update_time';
    protected $dateFormat = 'Y-m-d H:i:s';

    public function category()
    {
        return $this->belongsTo('DocCategoryModel', 'category_id', 'id');
    }
}

/**
 * 文档分类密级规则模型
 */
class DocSecurityLevelModel extends Model
{
    protected $table = 'els_dms_doc_security_level';
    protected $autoWriteTimestamp = 'datetime';
    protected $createTime = 'create_time';
    protected $updateTime = 'update_time';
    protected $dateFormat = 'Y-m-d H:i:s';

    public function category()
    {
        return $this->belongsTo('DocCategoryModel', 'category_id', 'id');
    }
}

/**
 * 文档分类审计追踪模型
 */
class DocCategoryAuditModel extends Model
{
    protected $table = 'els_dms_doc_category_audit';
    protected $autoWriteTimestamp = false;

    /**
     * 记录审计日志
     * @param int $categoryId 分类ID
     * @param string $operateType 操作类型
     * @param string $operateObject 操作对象
     * @param string $beforeContent 修改前内容
     * @param string $afterContent 修改后内容
     * @param string $changeReason 变更原因
     * @param int $operatorId 操作人ID
     * @param string $operatorName 操作人姓名
     * @return bool
     */
    public static function addLog($categoryId, $operateType, $operateObject, $beforeContent = '', $afterContent = '', $changeReason = '', $operatorId = 0, $operatorName = '')
    {
        $log = new self();
        $log->category_id = $categoryId;
        $log->operator_id = $operatorId;
        $log->operator_name = $operatorName;
        $log->operate_time = date('Y-m-d H:i:s');
        $log->operate_type = $operateType;
        $log->operate_object = $operateObject;
        $log->before_content = $beforeContent;
        $log->after_content = $afterContent;
        $log->change_reason = $changeReason;
        $log->operate_ip = request()->ip();
        $log->operate_result = 'success';
        return $log->save();
    }

    public function category()
    {
        return $this->belongsTo('DocCategoryModel', 'category_id', 'id');
    }
}
