<?php
namespace app\dms\model;

use think\Model;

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
