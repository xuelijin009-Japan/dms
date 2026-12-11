<?php
namespace app\dms\model;

use think\Model;

/**
 * 起草阶段审计追踪模型
 * Class DocDraftAuditModel
 * @package app\dms\model
 */
class DocDraftAuditModel extends Model
{
    // 设置当前模型对应的完整数据表名称
    protected $table = 'els_dms_doc_draft_audit';

    // 不自动写入时间戳（手动写入）
    protected $autoWriteTimestamp = false;

    // 字段类型转换
    protected $type = [
        'id' => 'integer',
        'draft_id' => 'integer',
        'operator_id' => 'integer',
    ];

    // 操作类型映射
    public static $operateTypeMap = [
        'create_draft' => '新建草稿',
        'save_draft' => '保存草稿',
        'edit_basic' => '编辑基础信息',
        'edit_category' => '修改文档分类',
        'edit_code' => '修改文件编号',
        'edit_name' => '修改文件名称',
        'edit_content' => '修改正文内容',
        'upload_attachment' => '上传附件',
        'delete_attachment' => '删除附件',
        'add_related' => '关联文件',
        'remove_related' => '取消关联文件',
        'copy_draft' => '复制起草',
        'submit_review' => '提交审核',
        'withdraw' => '撤回文件',
        'delete_draft' => '删除草稿',
        'ai_assist' => 'AI辅助生成',
        'change_permission' => '权限变更',
        'change_template' => '模板变更',
    ];

    /**
     * 记录审计日志
     * @param int $draftId 草稿ID
     * @param string $operateType 操作类型
     * @param string $operateObject 操作对象描述
     * @param string $beforeContent 修改前内容（JSON）
     * @param string $afterContent 修改后内容（JSON）
     * @param string $changeReason 操作原因
     * @param int $operatorId 操作人ID
     * @param string $operatorName 操作人姓名
     * @param string $docCode 文件编号
     * @param string $docVersion 文件版本
     * @return bool
     */
    public static function addLog($draftId, $operateType, $operateObject, $beforeContent = '', $afterContent = '', $changeReason = '', $operatorId = 0, $operatorName = '', $docCode = '', $docVersion = '')
    {
        $log = new self();
        $log->draft_id = $draftId;
        $log->doc_code = $docCode;
        $log->doc_version = $docVersion;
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

    /**
     * 获取草稿的审计日志
     * @param int $draftId 草稿ID
     * @param int $page 页码
     * @param int $limit 每页条数
     * @return array
     */
    public function getLogsByDraft($draftId, $page = 1, $limit = 20)
    {
        $query = $this->where('draft_id', $draftId);
        $total = $query->count();
        $list = $query->order('operate_time', 'desc')
                      ->page($page, $limit)
                      ->select();

        $result = [];
        foreach ($list as $item) {
            $row = $item->toArray();
            $row['operate_type_text'] = isset(self::$operateTypeMap[$row['operate_type']]) ? self::$operateTypeMap[$row['operate_type']] : $row['operate_type'];
            $result[] = $row;
        }

        return [
            'list' => $result,
            'total' => $total
        ];
    }

    /**
     * 关联草稿
     */
    public function draft()
    {
        return $this->belongsTo('DocDraftModel', 'draft_id', 'id');
    }
}
