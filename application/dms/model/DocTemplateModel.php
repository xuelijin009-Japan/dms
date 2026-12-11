<?php
namespace app\dms\model;

use think\Model;

/**
 * 文档模板模型
 */
class DocTemplateModel extends Model
{
    protected $table = 'els_dms_doc_template';
    protected $autoWriteTimestamp = 'datetime';
    protected $createTime = 'create_time';
    protected $updateTime = 'update_time';
    protected $dateFormat = 'Y-m-d H:i:s';

    /**
     * 关联分类
     */
    public function category()
    {
        return $this->belongsTo('DocCategoryModel', 'category_id', 'id');
    }

    /**
     * 获取分类下的模板列表
     * @param int $categoryId
     * @return array
     */
    public function getListByCategory($categoryId)
    {
        return $this->where('category_id', $categoryId)
            ->where('delete_time', null)
            ->order('sort_order asc, id desc')
            ->select();
    }

    /**
     * 获取文件扩展名对应的图标类型
     * @param string $ext
     * @return string
     */
    public static function getFileIconType($ext)
    {
        $ext = strtolower($ext);
        $map = [
            'doc' => 'word', 'docx' => 'word',
            'xls' => 'excel', 'xlsx' => 'excel',
            'ppt' => 'ppt', 'pptx' => 'ppt',
            'pdf' => 'pdf',
            'txt' => 'text',
        ];
        return isset($map[$ext]) ? $map[$ext] : 'file';
    }

    /**
     * 格式化文件大小
     * @param int $bytes
     * @return string
     */
    public static function formatFileSize($bytes)
    {
        if ($bytes < 1024) return $bytes . ' B';
        if ($bytes < 1024 * 1024) return round($bytes / 1024, 1) . ' KB';
        return round($bytes / (1024 * 1024), 2) . ' MB';
    }
}
