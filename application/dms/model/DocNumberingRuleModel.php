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
