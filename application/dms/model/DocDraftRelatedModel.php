<?php
namespace app\dms\model;

use think\Model;

/**
 * 关联文件模型
 * Class DocDraftRelatedModel
 * @package app\dms\model
 */
class DocDraftRelatedModel extends Model
{
    // 设置当前模型对应的完整数据表名称
    protected $table = 'els_dms_doc_draft_related';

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
        'related_doc_id' => 'integer',
    ];

    // 关联层级映射：上级 = 当前文件的上位文件；下级 = 当前文件的下位文件；参考 = 平级参考
    public static $relateLevelMap = [
        'parent'    => '上级',
        'child'     => '下级',
        'reference' => '参考',
    ];

    // 关联类型映射
    public static $relatedTypeMap = [
        'sop' => '相关SOP',
        'record_form' => '记录表单',
        'inspection' => '检验规程',
        'process' => '工艺规程',
        'validation_plan' => '验证方案',
        'validation_report' => '验证报告',
        'external_regulation' => '外来法规',
        'deviation' => '偏差记录',
        'change' => '变更记录',
        'capa' => 'CAPA记录',
        'equipment' => '设备主数据',
        'product' => '产品主数据',
        'material' => '物料主数据',
    ];

    /**
     * 获取草稿的关联文件列表
     * 会按 related_doc_id 回查被关联文件的最新编号/名称/版本/生效时间/状态，
     * 避免关联当时快照过旧导致列表中版本、生效时间展示失真
     * @param int $draftId 草稿ID
     * @return array
     */
    public function getListByDraft($draftId)
    {
        $list = $this->where('draft_id', $draftId)
                     ->order('id asc')
                     ->select();

        $rows = [];
        $docIds = [];
        foreach ($list as $item) {
            $row = $item->toArray();
            if (!empty($row['related_doc_id'])) {
                $docIds[] = (int) $row['related_doc_id'];
            }
            $rows[] = $row;
        }

        // 一次性回查被关联文件的实时信息
        $docMap = [];
        if (!empty($docIds)) {
            $docs = \think\Db::name('dms_doc_draft')
                ->whereIn('id', array_unique($docIds))
                ->where('delete_time', null)
                ->field('id, doc_code, doc_name, doc_version, status, expected_effect_date, category_name')
                ->select();
            foreach ($docs as $doc) {
                $docMap[(int) $doc['id']] = $doc;
            }
        }

        $result = [];
        foreach ($rows as $row) {
            $result[] = $this->decorate($row, $docMap);
        }

        return $result;
    }

    /**
     * 为单条关联记录补充展示字段
     * @param array $row   关联表原始记录
     * @param array $docMap [id => 被关联文件实时信息]
     * @return array
     */
    public function decorate(array $row, array $docMap = [])
    {
        $docId = isset($row['related_doc_id']) ? (int) $row['related_doc_id'] : 0;
        $doc = isset($docMap[$docId]) ? $docMap[$docId] : null;

        // 被关联文件的编号/名称/版本：优先使用实时数据，缺失时回落到关联时的快照
        $row['doc_code'] = ($doc && !empty($doc['doc_code'])) ? $doc['doc_code'] : ($row['related_doc_code'] ?: '');
        $row['doc_name'] = ($doc && !empty($doc['doc_name'])) ? $doc['doc_name'] : ($row['related_doc_name'] ?: '');
        $row['doc_version'] = ($doc && !empty($doc['doc_version'])) ? $doc['doc_version'] : ($row['related_doc_version'] ?: '-');

        // 生效时间：取被关联文件的预计生效日期
        // 说明：调用方若未查出 expected_effect_date，这里退回 '-' 而不是留空，
        // 避免前端表格出现空白单元格，也便于区分「未设置日期」
        $effectDate = '';
        if ($doc && !empty($doc['expected_effect_date'])) {
            $effectDate = substr((string) $doc['expected_effect_date'], 0, 10);
        }
        $row['effect_date'] = $effectDate !== '' ? $effectDate : '-';

        // 文件状态
        $status = ($doc && !empty($doc['status'])) ? $doc['status'] : ($row['related_doc_status'] ?: '');
        $row['doc_status'] = $status;
        $row['doc_status_text'] = isset(DocDraftModel::$statusMap[$status]) ? DocDraftModel::$statusMap[$status] : ($status ?: '-');

        // 关联层级
        $level = $row['relate_level'] ?: 'reference';
        $row['relate_level'] = $level;
        $row['relate_level_text'] = isset(self::$relateLevelMap[$level]) ? self::$relateLevelMap[$level] : $level;

        // 关联类型
        $row['related_type_text'] = isset(self::$relatedTypeMap[$row['related_type']]) ? self::$relatedTypeMap[$row['related_type']] : ($row['related_type'] ?: '-');

        // 关联时间
        $row['relate_time'] = $row['create_time'] ?: '-';

        // 是否可跳转详情（只有实时存在且已生效的文件才有详情页）
        $row['detail_url'] = ($doc && $doc['status'] === 'effective') ? '/dms/gxp_document/detail?id=' . $docId : '';

        return $row;
    }

    /**
     * 关联草稿
     */
    public function draft()
    {
        return $this->belongsTo('DocDraftModel', 'draft_id', 'id');
    }
}
