<?php
namespace app\dms\model;

use think\Model;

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
