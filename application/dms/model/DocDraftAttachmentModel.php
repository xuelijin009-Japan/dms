<?php
namespace app\dms\model;

use think\Model;

/**
 * 草稿附件模型
 * Class DocDraftAttachmentModel
 * @package app\dms\model
 */
class DocDraftAttachmentModel extends Model
{
    // 设置当前模型对应的完整数据表名称
    protected $table = 'els_dms_doc_draft_attachment';

    // 自动写入时间戳
    protected $autoWriteTimestamp = 'datetime';

    // 创建时间字段
    protected $createTime = 'create_time';

    // 更新时间字段
    protected $updateTime = false;

    // 时间格式
    protected $dateFormat = 'Y-m-d H:i:s';

    // 字段类型转换
    protected $type = [
        'id' => 'integer',
        'draft_id' => 'integer',
        'file_size' => 'integer',
        'sort_order' => 'integer',
        'upload_user_id' => 'integer',
    ];

    // 附件分类映射
    public static $typeMap = [
        'regulation' => '参考法规',
        'validation' => '验证资料',
        'drawing' => '图纸',
        'picture' => '图片',
        'data_table' => '数据表',
        'external_standard' => '外部标准',
        'meeting_minutes' => '会议纪要',
        'approval_basis' => '审批依据',
        'other' => '其他',
    ];

    // 允许的文件扩展名
    public static $allowedExtensions = [
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
        'pdf', 'txt', 'jpg', 'jpeg', 'png', 'gif',
        'zip', 'rar', '7z', 'csv', 'dotx', 'xltx', 'potx'
    ];

    // 文件大小限制（50MB）
    const MAX_FILE_SIZE = 52428800;

    /**
     * 获取草稿的附件列表
     * @param int $draftId 草稿ID
     * @return array
     */
    public function getListByDraft($draftId)
    {
        $list = $this->where('draft_id', $draftId)
                     ->where('delete_time', null)
                     ->order('sort_order asc, id asc')
                     ->select();

        $result = [];
        foreach ($list as $item) {
            $row = $item->toArray();
            $row['attachment_type_text'] = isset(self::$typeMap[$row['attachment_type']]) ? self::$typeMap[$row['attachment_type']] : $row['attachment_type'];
            $row['file_size_text'] = self::formatFileSize($row['file_size']);
            $result[] = $row;
        }

        return $result;
    }

    /**
     * 格式化文件大小
     * @param int $bytes 字节数
     * @return string
     */
    public static function formatFileSize($bytes)
    {
        if ($bytes <= 0) return '0 B';
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = floor(log($bytes, 1024));
        return round($bytes / pow(1024, $i), 2) . ' ' . $units[$i];
    }

    /**
     * 校验文件格式
     * @param string $extension 文件扩展名
     * @return bool
     */
    public static function isValidExtension($extension)
    {
        return in_array(strtolower($extension), self::$allowedExtensions);
    }

    /**
     * 校验文件大小
     * @param int $size 文件大小（字节）
     * @return bool
     */
    public static function isValidSize($size)
    {
        return $size <= self::MAX_FILE_SIZE;
    }

    /**
     * 关联草稿
     */
    public function draft()
    {
        return $this->belongsTo('DocDraftModel', 'draft_id', 'id');
    }
}
