<?php
namespace app\dms\model;

use think\Model;

/**
 * 文档正文内容模型
 * Class DocDraftContentModel
 * @package app\dms\model
 */
class DocDraftContentModel extends Model
{
    // 设置当前模型对应的完整数据表名称
    protected $table = 'els_dms_doc_draft_content';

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
        'draft_id' => 'integer',
        'word_count' => 'integer',
    ];

    /**
     * 保存或更新正文内容
     * @param int $draftId 草稿ID
     * @param string $contentBody 正文内容
     * @param string $contentType 内容类型
     * @return bool
     */
    public function saveContent($draftId, $contentBody, $contentType = 'html')
    {
        $content = $this->where('draft_id', $draftId)->find();

        $data = [
            'content_body' => $contentBody,
            'content_type' => $contentType,
            'content_hash' => hash('sha256', $contentBody),
            'word_count' => $this->countWords($contentBody),
        ];

        if ($content) {
            return $content->save($data);
        } else {
            $newContent = new self();
            $newContent->draft_id = $draftId;
            $newContent->content_type = $contentType;
            $newContent->content_body = $contentBody;
            $newContent->content_hash = hash('sha256', $contentBody);
            $newContent->word_count = $this->countWords($contentBody);
            return $newContent->save();
        }
    }

    /**
     * 统计字数（去除HTML标签后统计）
     * @param string $content 内容
     * @return int
     */
    private function countWords($content)
    {
        $text = strip_tags($content);
        $text = preg_replace('/\s+/', '', $text);
        return mb_strlen($text, 'UTF-8');
    }

    /**
     * 获取草稿的正文内容
     * @param int $draftId 草稿ID
     * @return array|null
     */
    public function getContent($draftId)
    {
        $content = $this->where('draft_id', $draftId)->find();
        return $content ? $content->toArray() : null;
    }

    /**
     * 关联草稿
     */
    public function draft()
    {
        return $this->belongsTo('DocDraftModel', 'draft_id', 'id');
    }
}
