<?php
namespace app\dms\model;

use think\Model;

/**
 * 版本历史模型
 * Class DocDraftVersionModel
 * @package app\dms\model
 */
class DocDraftVersionModel extends Model
{
    // 设置当前模型对应的完整数据表名称
    protected $table = 'els_dms_doc_draft_version';

    // 不自动写入时间戳（手动写入save_time）
    protected $autoWriteTimestamp = false;

    // 字段类型转换
    protected $type = [
        'id' => 'integer',
        'draft_id' => 'integer',
        'save_user_id' => 'integer',
    ];

    /**
     * 保存版本快照
     * @param int $draftId 草稿ID
     * @param string $versionLabel 版本标签
     * @param string $contentSnapshot 正文快照
     * @param array $metadataSnapshot 元数据快照
     * @param int $saveUserId 保存人ID
     * @param string $saveUsername 保存人姓名
     * @param string $saveRemark 保存备注
     * @return bool
     */
    public function saveVersion($draftId, $versionLabel, $contentSnapshot, $metadataSnapshot = [], $saveUserId = 0, $saveUsername = '', $saveRemark = '')
    {
        $version = new self();
        $version->draft_id = $draftId;
        $version->version_label = $versionLabel;
        $version->content_snapshot = $contentSnapshot;
        $version->metadata_snapshot = json_encode($metadataSnapshot, JSON_UNESCAPED_UNICODE);
        $version->save_user_id = $saveUserId;
        $version->save_username = $saveUsername;
        $version->save_time = date('Y-m-d H:i:s');
        $version->save_remark = $saveRemark;
        return $version->save();
    }

    /**
     * 获取草稿的版本历史
     * @param int $draftId 草稿ID
     * @return array
     */
    public function getVersionsByDraft($draftId)
    {
        $list = $this->where('draft_id', $draftId)
                     ->order('save_time desc')
                     ->select();

        $result = [];
        foreach ($list as $item) {
            $row = $item->toArray();
            // 不返回大字段内容到列表
            unset($row['content_snapshot'], $row['metadata_snapshot']);
            $result[] = $row;
        }

        return $result;
    }

    /**
     * 获取指定版本的完整快照
     * @param int $id 版本ID
     * @return array|null
     */
    public function getVersionDetail($id)
    {
        $version = $this->where('id', $id)->find();
        if (!$version) {
            return null;
        }

        $data = $version->toArray();
        $data['metadata_snapshot'] = json_decode($data['metadata_snapshot'], true);
        return $data;
    }

    /**
     * 关联草稿
     */
    public function draft()
    {
        return $this->belongsTo('DocDraftModel', 'draft_id', 'id');
    }
}
