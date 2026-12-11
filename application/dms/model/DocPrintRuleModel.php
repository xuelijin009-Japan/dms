<?php
namespace app\dms\model;

use think\Model;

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
